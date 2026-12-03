<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Jobs queued on "slow" while no worker read it go back to the main queue (see App\Support\Queues). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jobs')) {
            DB::table('jobs')->where('queue', 'slow')->update(['queue' => 'default']);
        }
    }

    public function down(): void {}
};
