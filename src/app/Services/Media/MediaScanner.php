<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class MediaScanner
{
    private array $config;

    public function __construct(
        private readonly MediaMetadataService $metadataService,
        private readonly ThumbnailService $thumbnailService,
        array $config = [],
    ) {
        $this->config = $config ?: config('media');
    }

    /**
     * Scan a directory and persist all files into the media_assets table.
     *
     * @param  callable|null  $progress  callback receiving the current path
     */
    public function scan(string $path, bool $regenerateThumbnails = false, ?callable $progress = null): int
    {
        $root = realpath($path) ?: $path;

        if (! File::isDirectory($root)) {
            throw new \InvalidArgumentException("Folder [{$path}] is not accessible.");
        }

        $startedAt = CarbonImmutable::now();
        $processed = 0;

        $iterator = $this->buildIterator($root);

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $fullPath = $file->getPathname();

            if (! $this->shouldInclude($fullPath)) {
                continue;
            }

            $progress && $progress($fullPath);

            $relative = $this->relativePath($root, $fullPath);

            try {
                $metadata = $this->metadataService->extract($fullPath);

                $asset = $this->locateAsset($fullPath, $metadata['checksum']);

                if (! $asset) {
                    $asset = new MediaAsset([
                        'original_path' => $fullPath,
                    ]);
                }

                $asset->fill([
                    'source_root' => $root,
                    'current_path' => $fullPath,
                    'relative_path' => $relative,
                    'filename' => $metadata['filename'],
                    'extension' => $metadata['extension'],
                    'mime_type' => $metadata['mime_type'],
                    'size_bytes' => $metadata['size_bytes'],
                    'media_category' => $metadata['media_category'],
                    'width' => $metadata['width'],
                    'height' => $metadata['height'],
                    'duration_ms' => $metadata['duration_ms'],
                    'captured_at' => $metadata['captured_at'],
                    'camera_make' => $metadata['camera_make'],
                    'camera_model' => $metadata['camera_model'],
                    'iso' => $metadata['iso'],
                    'aperture' => $metadata['aperture'],
                    'shutter_speed' => $metadata['shutter_speed'],
                    'focal_length' => $metadata['focal_length'],
                    'gps_latitude' => $metadata['gps_latitude'],
                    'gps_longitude' => $metadata['gps_longitude'],
                    'video_codec' => $metadata['video_codec'],
                    'audio_codec' => $metadata['audio_codec'],
                    'frame_rate' => $metadata['frame_rate'],
                    'bitrate' => $metadata['bitrate'],
                    'audio_channels' => $metadata['audio_channels'],
                    'audio_sample_rate' => $metadata['audio_sample_rate'],
                    'rotation' => $metadata['rotation'],
                    'metadata' => array_merge($asset->metadata ?? [], $metadata['metadata'] ?? []),
                    'exif' => $metadata['exif'],
                    'checksum' => $metadata['checksum'],
                    'last_modified_at' => $metadata['last_modified_at'],
                    'last_scanned_at' => CarbonImmutable::now(),
                    'status' => 'active',
                    'missing_since' => null,
                ]);

                $asset->save();

                if ($asset->isImage() || $asset->isVideo()) {
                    $thumbnail = $this->thumbnailService->ensure($asset, $regenerateThumbnails);

                    if ($thumbnail) {
                        $asset->thumbnail_path = $thumbnail;
                        $asset->thumbnail_checksum = File::exists($thumbnail) ? hash_file('sha256', $thumbnail) : null;
                        $asset->thumbnail_generated_at = CarbonImmutable::now();
                        $asset->needs_thumbnail = false;
                        $asset->save();
                    } else {
                        $asset->needs_thumbnail = true;
                        $asset->save();
                    }
                }
            } catch (\Throwable $exception) {
                Log::warning('Failed to index media file', [
                    'file' => $fullPath,
                    'message' => $exception->getMessage(),
                ]);

                continue;
            }

            $processed++;
        }

        $this->markMissing($root, $startedAt);

        return $processed;
    }

    private function locateAsset(string $path, ?string $checksum): ?MediaAsset
    {
        $asset = MediaAsset::where('current_path', $path)->first();

        if ($asset || ! $checksum) {
            return $asset;
        }

        return MediaAsset::where('checksum', $checksum)->first();
    }

    private function buildIterator(string $root): RecursiveIteratorIterator
    {
        $directoryIterator = new RecursiveDirectoryIterator(
            $root,
            RecursiveDirectoryIterator::SKIP_DOTS | ($this->config['scanner']['follow_symlinks'] ? RecursiveDirectoryIterator::FOLLOW_SYMLINKS : 0)
        );

        return new RecursiveIteratorIterator($directoryIterator);
    }

    private function relativePath(string $root, string $path): string
    {
        return Str::of($path)->after($root)->ltrim(DIRECTORY_SEPARATOR)->value();
    }

    private function shouldInclude(string $path): bool
    {
        $extension = Str::of($path)->afterLast('.')->lower()->value();

        $ignored = $this->config['scanner']['ignored_extensions'] ?? [];
        if ($extension && in_array($extension, $ignored, true)) {
            return false;
        }

        $allowed = $this->config['scanner']['allowed_extensions'] ?? [];
        if ($allowed && $extension && ! in_array($extension, $allowed, true)) {
            return false;
        }

        return true;
    }

    private function markMissing(string $root, CarbonImmutable $startedAt): void
    {
        MediaAsset::where('source_root', $root)
            ->where(function ($query) use ($startedAt) {
                $query->whereNull('last_scanned_at')
                    ->orWhere('last_scanned_at', '<', $startedAt);
            })
            ->update([
                'status' => 'missing',
                'missing_since' => CarbonImmutable::now(),
            ]);
    }
}
