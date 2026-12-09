<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Social videos phase 2: a video is a script of shots (each a photo, a camera prompt, an on-screen line and a length),
 * stitched together and captioned on Klipmill, with an English post caption and hashtags.
 * shots: [{image_id, prompt, line, duration, job_id?, file_id?, error?}]. stage: shots → compose → captions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_videos', function (Blueprint $table) {
            $table->json('shots')->nullable()->after('duration_sec');
            $table->boolean('captions_on')->default(true)->after('shots');
            $table->text('caption')->nullable()->after('captions_on');
            $table->json('hashtags')->nullable()->after('caption');
            $table->string('stage', 16)->nullable()->after('status');
            $table->string('stage_job_id', 80)->nullable()->after('stage');
        });
        // Phase 1 videos were one shot without an on-screen line
        foreach (DB::table('social_videos')->whereNull('shots')->get() as $v) {
            DB::table('social_videos')->where('id', $v->id)->update(['captions_on' => false, 'shots' => json_encode([[
                'image_id' => $v->product_image_id, 'prompt' => $v->prompt, 'line' => '', 'duration' => (int) $v->duration_sec,
                'job_id' => $v->klipmill_job_id, 'file_id' => null,
            ]])]);
        }
    }

    public function down(): void
    {
        Schema::table('social_videos', function (Blueprint $table) {
            $table->dropColumn(['shots', 'captions_on', 'caption', 'hashtags', 'stage', 'stage_job_id']);
        });
    }
};
