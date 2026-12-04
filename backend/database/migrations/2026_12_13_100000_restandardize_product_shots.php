<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Product shots standardized with a visible backdrop box are redone on the queue (see RestandardizeProductShots). */
return new class extends Migration
{
    public function up(): void
    {
        if (! app()->runningUnitTests()) {
            Artisan::queue('lumee:restandardize-product-shots');
        }
    }

    public function down(): void {}
};
