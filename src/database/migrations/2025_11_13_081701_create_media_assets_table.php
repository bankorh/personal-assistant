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
        Schema::create('media_assets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->string('source_root')->index();
            $table->string('current_path')->unique();
            $table->string('original_path');
            $table->string('relative_path')->nullable()->index();

            $table->string('filename');
            $table->string('extension', 32)->nullable();
            $table->string('mime_type', 128)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('media_category', 32)->default('other')->index();

            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->json('metadata')->nullable();
            $table->json('exif')->nullable();

            $table->string('checksum', 128)->nullable()->index();
            $table->timestamp('last_modified_at')->nullable();
            $table->timestamp('last_scanned_at')->nullable();
            $table->string('status', 32)->default('active')->index();
            $table->timestamp('missing_since')->nullable();

            $table->string('thumbnail_path')->nullable();
            $table->string('thumbnail_checksum', 128)->nullable();
            $table->timestamp('thumbnail_generated_at')->nullable();
            $table->boolean('needs_thumbnail')->default(false);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('media_assets');
    }
};
