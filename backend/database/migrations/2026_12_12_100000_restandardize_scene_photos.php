<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Scene photos standardized with the old margin are redone on the queue (see RestandardizeScenePhotos). */
return new class extends Migration
{
    public function up(): void
    {
        if (! app()->runningUnitTests()) {
            Artisan::queue('lumee:restandardize-scene-photos');
        }
    }

    public function down(): void {}
};
