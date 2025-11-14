<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class MediaAsset extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'source_root',
        'current_path',
        'original_path',
        'relative_path',
        'filename',
        'extension',
        'mime_type',
        'size_bytes',
        'media_category',
        'width',
        'height',
        'duration_ms',
        'metadata',
        'exif',
        'checksum',
        'last_modified_at',
        'last_scanned_at',
        'status',
        'missing_since',
        'thumbnail_path',
        'thumbnail_checksum',
        'thumbnail_generated_at',
        'needs_thumbnail',
    ];

    protected $casts = [
        'metadata' => 'array',
        'exif' => 'array',
        'last_modified_at' => 'datetime',
        'last_scanned_at' => 'datetime',
        'missing_since' => 'datetime',
        'thumbnail_generated_at' => 'datetime',
        'needs_thumbnail' => 'bool',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $model): void {
            if (blank($model->uuid)) {
                $model->uuid = (string) Str::orderedUuid();
            }
        });
    }

    /**
     * Determine if the file is considered an image.
     */
    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime_type, 'image/');
    }

    /**
     * Determine if the file is considered a video.
     */
    public function isVideo(): bool
    {
        return str_starts_with((string) $this->mime_type, 'video/');
    }

    /**
     * Helper attribute for the public url when the organized directory
     * is served via the storage facade. This can be adapted later.
     */
    public function publicUrl(): Attribute
    {
        return Attribute::get(fn () => $this->metadata['public_url'] ?? null);
    }
}
