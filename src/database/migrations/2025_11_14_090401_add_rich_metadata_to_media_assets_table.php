<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('media_assets', function (Blueprint $table) {
            $table->timestamp('captured_at')->nullable()->after('duration_ms');
            $table->string('camera_make', 128)->nullable()->after('captured_at');
            $table->string('camera_model', 128)->nullable()->after('camera_make');
            $table->unsignedInteger('iso')->nullable()->after('camera_model');
            $table->decimal('aperture', 5, 2)->nullable()->after('iso');
            $table->string('shutter_speed', 32)->nullable()->after('aperture');
            $table->decimal('focal_length', 6, 2)->nullable()->after('shutter_speed');
            $table->decimal('gps_latitude', 10, 7)->nullable()->after('focal_length');
            $table->decimal('gps_longitude', 10, 7)->nullable()->after('gps_latitude');
            $table->string('video_codec', 64)->nullable()->after('gps_longitude');
            $table->string('audio_codec', 64)->nullable()->after('video_codec');
            $table->decimal('frame_rate', 8, 3)->nullable()->after('audio_codec');
            $table->unsignedBigInteger('bitrate')->nullable()->after('frame_rate');
            $table->unsignedTinyInteger('audio_channels')->nullable()->after('bitrate');
            $table->unsignedInteger('audio_sample_rate')->nullable()->after('audio_channels');
            $table->smallInteger('rotation')->nullable()->after('audio_sample_rate');

            $table->index(['gps_latitude', 'gps_longitude']);
            $table->index('video_codec');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('media_assets', function (Blueprint $table) {
            $table->dropIndex('media_assets_gps_latitude_gps_longitude_index');
            $table->dropIndex('media_assets_video_codec_index');

            $table->dropColumn([
                'captured_at',
                'camera_make',
                'camera_model',
                'iso',
                'aperture',
                'shutter_speed',
                'focal_length',
                'gps_latitude',
                'gps_longitude',
                'video_codec',
                'audio_codec',
                'frame_rate',
                'bitrate',
                'audio_channels',
                'audio_sample_rate',
                'rotation',
            ]);
        });
    }
};
