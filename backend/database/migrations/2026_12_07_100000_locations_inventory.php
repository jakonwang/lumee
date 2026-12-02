<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Locations (门店 / 仓库): physical shops, warehouses and pop-ups, each with its own stock per variant
 * (inventory_levels). product_variants.inventory_quantity stays as the denormalised total (SUM of the levels),
 * so the storefront, feeds and smart collections keep reading one number. Stock transfers move goods between
 * locations; orders record the location that fulfils them (markets pick their warehouses, see App\Inventory).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('code', 16);
            $table->string('type', 12)->default('warehouse');       // store | warehouse | popup
            $table->char('country', 2)->nullable();
            $table->json('address')->nullable();                     // {address1, address2, city, province, zip, phone}
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->json('hours')->nullable();                       // {days: [{day 0-6, open, close, closed}], note}
            $table->string('timezone', 64)->nullable();
            $table->boolean('pickup_enabled')->default(false);
            $table->unsignedInteger('pickup_lead_minutes')->default(120);
            $table->string('pickup_instructions', 300)->nullable();
            $table->boolean('ships_online')->default(false);         // fulfils web orders
            $table->json('market_ids')->nullable();                  // null = every market
            $table->integer('priority')->default(0);                 // lower ships first
            $table->boolean('active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['store_id', 'code']);
        });

        Schema::create('inventory_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('available')->default(0);
            $table->integer('reserved')->default(0);
            $table->timestamps();
            $table->unique(['location_id', 'variant_id']);
            $table->index(['store_id', 'variant_id']);
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('from_location_id')->constrained('locations')->cascadeOnDelete();
            $table->foreignId('to_location_id')->constrained('locations')->cascadeOnDelete();
            $table->string('status', 12)->default('draft');          // draft | in_transit | received | cancelled
            $table->json('items');                                   // [{variant_id, sku, title, quantity, received}]
            $table->string('note', 1000)->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('created_by', 40)->nullable();            // user name, or "AI 店长"
            $table->timestamps();
            $table->unique(['store_id', 'number']);
        });

        Schema::table('inventory_adjustments', function (Blueprint $table) {
            $table->unsignedBigInteger('location_id')->nullable()->after('variant_id');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('location_id')->nullable();   // where it was fulfilled or sold
            $table->index(['store_id', 'location_id']);
        });
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('location_id')->nullable();   // where the goods are received
        });

        $this->backfill();
    }

    /** One default warehouse per store holding today's stock, plus the old pickup points as shops. */
    public function backfill(): void
    {
        $now = now();
        foreach (DB::table('stores')->get(['id', 'settings', 'timezone']) as $store) {
            if (DB::table('locations')->where('store_id', $store->id)->exists()) {
                continue;
            }
            $locationId = DB::table('locations')->insertGetId([
                'store_id' => $store->id, 'name' => 'Default warehouse', 'code' => 'MAIN', 'type' => 'warehouse',
                'ships_online' => true, 'active' => true, 'priority' => 0, 'position' => 0, 'timezone' => $store->timezone,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('product_variants')->where('store_id', $store->id)->orderBy('id')
                ->chunk(500, function ($variants) use ($store, $locationId, $now) {
                    DB::table('inventory_levels')->insert($variants->map(fn ($v) => [
                        'store_id' => $store->id, 'location_id' => $locationId, 'variant_id' => $v->id,
                        'available' => (int) $v->inventory_quantity, 'reserved' => 0, 'created_at' => $now, 'updated_at' => $now,
                    ])->all());
                });

            $settings = json_decode((string) $store->settings, true) ?: [];
            foreach (array_values((array) ($settings['pickup']['locations'] ?? [])) as $i => $p) {   // the settings key stays (rollback)
                DB::table('locations')->insert([
                    'store_id' => $store->id, 'name' => mb_substr((string) ($p['name'] ?? 'Pickup'), 0, 80), 'code' => 'SHOP'.($i + 1), 'type' => 'store',
                    'address' => json_encode(['address1' => (string) ($p['address'] ?? '')]),
                    'hours' => json_encode(['days' => [], 'note' => (string) ($p['hours'] ?? '')]),
                    'pickup_instructions' => $p['instructions'] ?? null, 'pickup_enabled' => (bool) ($settings['pickup']['enabled'] ?? false), 'ships_online' => false,
                    'active' => true, 'priority' => 10 + $i, 'position' => $i + 1, 'timezone' => $store->timezone,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->dropColumn('location_id'));
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'location_id']);
            $table->dropColumn('location_id');
        });
        Schema::table('inventory_adjustments', fn (Blueprint $table) => $table->dropColumn('location_id'));
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('inventory_levels');
        Schema::dropIfExists('locations');
    }
};
