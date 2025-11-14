<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

class FileWatcher
{
    private array $config;

    public function __construct(array $config = [])
    {
        $this->config = $config ?: config('media');
    }

    /**
     * @param  callable(array{path:string,event:string})  $callback
     */
    public function watch(string $path, callable $callback): void
    {
        $root = realpath($path) ?: $path;

        if (! File::isDirectory($root)) {
            throw new RuntimeException("Folder [{$path}] is not accessible.");
        }

        $driver = $this->resolveDriver();

        if (! $driver) {
            throw new RuntimeException('No compatible watcher binary (fswatch/inotifywait/fanotifywatch) was found on the system.');
        }

        $process = new Process($this->commandForDriver($driver, $root));
        $process->setTimeout(null);
        $process->start();

        $buffer = '';

        while ($process->isRunning()) {
            $buffer .= $process->getIncrementalOutput();

            [$events, $buffer] = $this->extractEvents($driver, $buffer);

            foreach ($events as $event) {
                $callback($event);
            }

            usleep(100_000);
        }

        if (! $process->isSuccessful()) {
            Log::warning('Watcher terminated unexpectedly', [
                'driver' => $driver,
                'path' => $root,
                'error' => $process->getErrorOutput(),
            ]);
        }
    }

    private function resolveDriver(): ?string
    {
        $preferred = $this->config['watch']['preferred_driver'] ?? null;

        if ($preferred && $this->binaryExists($preferred)) {
            return $preferred;
        }

        if (PHP_OS_FAMILY === 'Darwin' && $this->binaryExists('fswatch')) {
            return 'fswatch';
        }

        if (PHP_OS_FAMILY === 'Linux') {
            if ($this->binaryExists('fanotifywatch')) {
                return 'fanotifywatch';
            }

            if ($this->binaryExists('inotifywait')) {
                return 'inotifywait';
            }
        }

        return null;
    }

    private function commandForDriver(string $driver, string $path): array
    {
        return match ($driver) {
            'fswatch' => ['fswatch', '-0', '-r', $path],
            'inotifywait' => [
                'inotifywait',
                '-m',
                '-r',
                '-e',
                'create',
                '-e',
                'modify',
                '-e',
                'close_write',
                '-e',
                'move',
                '-e',
                'delete',
                '--format',
                '%w%f|%e',
                $path,
            ],
            'fanotifywatch' => [
                'fanotifywatch',
                '-r',
                '-e',
                'open,close,access,modify,attrib,move,delete',
                $path,
            ],
            default => throw new RuntimeException("Unsupported watcher driver [{$driver}]"),
        };
    }

    /**
     * @return array{0:array<int,array{path:string,event:string}>,1:string}
     */
    private function extractEvents(string $driver, string $buffer): array
    {
        $events = [];

        if ($driver === 'fswatch') {
            while (($pos = strpos($buffer, "\0")) !== false) {
                $path = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 1);
                if ($path === '') {
                    continue;
                }

                $events[] = [
                    'path' => trim($path),
                    'event' => 'modified',
                ];
            }

            return [$events, $buffer];
        }

        if ($driver === 'inotifywait') {
            $lines = explode(PHP_EOL, $buffer);
            $buffer = array_pop($lines);

            foreach ($lines as $line) {
                if (! str_contains($line, '|')) {
                    continue;
                }
                [$path, $event] = explode('|', $line, 2);
                $events[] = [
                    'path' => trim($path),
                    'event' => trim($event),
                ];
            }

            return [$events, $buffer];
        }

        // fanotifywatch outputs "FAN_EVENT mask file"
        $lines = explode(PHP_EOL, $buffer);
        $buffer = array_pop($lines);

        foreach ($lines as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) < 3) {
                continue;
            }

            $events[] = [
                'event' => $parts[0] ?? 'event',
                'path' => $parts[count($parts) - 1],
            ];
        }

        return [$events, $buffer];
    }

    private function binaryExists(string $binary): bool
    {
        if (str_contains($binary, DIRECTORY_SEPARATOR)) {
            return file_exists($binary);
        }

        $process = Process::fromShellCommandline(sprintf('command -v %s', escapeshellarg($binary)));
        $process->run();

        return $process->isSuccessful();
    }
}
