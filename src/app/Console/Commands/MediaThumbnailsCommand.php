<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Services\Media\ThumbnailService;
use Illuminate\Console\Command;

class MediaThumbnailsCommand extends Command
{
    protected $signature = 'media:thumbnails {path? : Optional path filter} {--force : Regenerate even when a thumbnail exists}';

    protected $description = 'Ensure thumbnails exist (rebuild if the cache folder was cleaned up).';

    public function handle(ThumbnailService $thumbnails): int
    {
        $pathFilter = $this->argument('path');
        $force = (bool) $this->option('force');

        $query = MediaAsset::query()
            ->whereIn('media_category', ['image', 'video']);

        if ($pathFilter) {
            $query->where('current_path', 'like', rtrim($pathFilter, DIRECTORY_SEPARATOR) . '%');
        }

        if (! $force) {
            $query->where(function ($builder) {
                $builder->whereNull('thumbnail_path')
                    ->orWhere('needs_thumbnail', true);
            });
        }

        $count = 0;

        $query->orderBy('id')
            ->chunk(50, function ($assets) use ($thumbnails, $force, &$count) {
                foreach ($assets as $asset) {
                    $path = $thumbnails->ensure($asset, $force);
                    if (! $path) {
                        $this->warn("Unable to build thumbnail for {$asset->current_path}");
                        continue;
                    }

                    $asset->thumbnail_path = $path;
                    $asset->thumbnail_checksum = hash_file('sha256', $path);
                    $asset->thumbnail_generated_at = now();
                    $asset->needs_thumbnail = false;
                    $asset->save();
                    $count++;
                }
            });

        $this->components->twoColumnDetail('Thumbnails updated', (string) $count);

        return self::SUCCESS;
    }
}
