<?php

namespace App\Console\Commands;

use App\Services\Media\FileWatcher;
use App\Services\Media\MediaScanner;
use Illuminate\Console\Command;

class MediaWatchCommand extends Command
{
    protected $signature = 'media:watch {path? : Folder to monitor. Defaults to MEDIA_SOURCE_PATH} {--debounce=}';

    protected $description = 'Watch a folder via FSEvents/Inotify/Fanotify and re-scan when items change.';

    public function handle(FileWatcher $watcher, MediaScanner $scanner): int
    {
        $path = $this->argument('path') ?? config('media.paths.source');
        $debounce = $this->option('debounce') ?? config('media.watch.debounce_seconds', 2);
        $debounce = max(1, (int) $debounce);

        $this->components->info("Watching {$path} (debounce {$debounce}s)");

        $lastRun = microtime(true) - $debounce;

        try {
            $watcher->watch($path, function (array $event) use (&$lastRun, $debounce, $scanner, $path): void {
                $this->line(sprintf('[%s] %s', $event['event'], $event['path']));

                if ((microtime(true) - $lastRun) < $debounce) {
                    return;
                }

                $lastRun = microtime(true);

                $this->components->task('Refreshing index', function () use ($scanner, $path): void {
                    $scanner->scan($path);
                });
            });
        } catch (\Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
