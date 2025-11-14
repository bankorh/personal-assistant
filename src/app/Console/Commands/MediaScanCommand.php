<?php

namespace App\Console\Commands;

use App\Services\Media\MediaScanner;
use Illuminate\Console\Command;

class MediaScanCommand extends Command
{
    protected $signature = 'media:scan {path? : Folder to scan. Defaults to MEDIA_SOURCE_PATH} {--regenerate-thumbnails}';

    protected $description = 'Scan a directory, extract metadata and keep the media_assets table up to date.';

    public function handle(MediaScanner $scanner): int
    {
        $path = $this->argument('path') ?? config('media.paths.source');

        $this->components->info("Scanning {$path}");

        $callback = $this->output->isVerbose()
            ? function (string $file): void {
                $this->line(" • {$file}");
            }
            : null;

        try {
            $count = $scanner->scan($path, (bool) $this->option('regenerate-thumbnails'), $callback);
        } catch (\Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Files processed', (string) $count);

        return self::SUCCESS;
    }
}
