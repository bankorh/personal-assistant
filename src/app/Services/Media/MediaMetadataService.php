<?php

namespace App\Services\Media;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

class MediaMetadataService
{
    private array $config;

    public function __construct(array $config = [])
    {
        $this->config = $config ?: config('media');
    }

    /**
     * Extracts metadata for a single file and returns a normalized payload.
     *
     * @return array{
     *     filename:string,
     *     extension:?string,
     *     mime_type:?string,
     *     media_category:string,
     *     size_bytes:int,
     *     width:?int,
     *     height:?int,
     *     duration_ms:?int,
     *     checksum:?string,
     *     metadata:array<string,mixed>,
     *     exif:?array,
     *     last_modified_at:?CarbonImmutable
     * }
     */
    public function extract(string $path): array
    {
        clearstatcache(true, $path);

        $stat = @stat($path);

        $size = $stat['size'] ?? 0;
        $modifiedAt = isset($stat['mtime']) ? CarbonImmutable::createFromTimestamp($stat['mtime']) : null;
        $filename = basename($path);
        $extension = Str::of($filename)->afterLast('.')->lower()->value() ?: null;
        $mimeType = $this->determineMime($path);
        $category = $this->detectCategory($mimeType, $extension);

        $payload = [
            'filename' => $filename,
            'extension' => $extension,
            'mime_type' => $mimeType,
            'media_category' => $category,
            'size_bytes' => (int) $size,
            'width' => null,
            'height' => null,
            'duration_ms' => null,
            'checksum' => null,
            'metadata' => [],
            'exif' => null,
            'last_modified_at' => $modifiedAt,
        ];

        $payload['checksum'] = $this->hashFile($path);
        $payload['metadata']['hashes'] = [
            'md5' => $this->hashFile($path, 'md5'),
            'sha1' => $this->hashFile($path, 'sha1'),
            'sha256' => $payload['checksum'],
        ];

        if (Str::startsWith((string) $mimeType, 'image/')) {
            $imageData = $this->extractImageData($path);
            $payload = array_merge($payload, $imageData);
        }

        if (Str::startsWith((string) $mimeType, 'video/') || Str::startsWith((string) $mimeType, 'audio/')) {
            $videoData = $this->extractVideoData($path);

            if (isset($videoData['metadata'])) {
                $payload['metadata']['av'] = $videoData['metadata'];
                unset($videoData['metadata']);
            }

            $payload = array_merge($payload, array_filter($videoData, fn ($value) => $value !== null));
        }

        $payload['metadata']['filesystem'] = [
            'permissions' => decoct($stat['mode'] ?? 0),
            'owner' => [
                'uid' => $stat['uid'] ?? null,
                'gid' => $stat['gid'] ?? null,
            ],
            'timestamps' => [
                'accessed_at' => isset($stat['atime']) ? CarbonImmutable::createFromTimestamp($stat['atime'])->toIso8601String() : null,
                'changed_at' => isset($stat['ctime']) ? CarbonImmutable::createFromTimestamp($stat['ctime'])->toIso8601String() : null,
            ],
        ];

        return $payload;
    }

    private function determineMime(string $path): ?string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if (! $finfo) {
            return null;
        }

        $mime = finfo_file($finfo, $path) ?: null;
        finfo_close($finfo);

        return $mime;
    }

    private function detectCategory(?string $mime, ?string $extension): string
    {
        return match (true) {
            str_starts_with((string) $mime, 'image/') => 'image',
            str_starts_with((string) $mime, 'video/') => 'video',
            str_starts_with((string) $mime, 'audio/') => 'audio',
            str_contains((string) $mime, 'pdf') => 'document',
            in_array($extension, ['doc', 'docx', 'txt', 'md', 'rtf'], true) => 'document',
            in_array($extension, ['zip', 'rar', '7z', 'tar', 'gz'], true) => 'archive',
            default => 'other',
        };
    }

    private function hashFile(string $path, string $algo = 'sha256'): ?string
    {
        if (! is_readable($path)) {
            return null;
        }

        return @hash_file($algo, $path) ?: null;
    }

    private function extractImageData(string $path): array
    {
        $result = [
            'width' => null,
            'height' => null,
            'exif' => null,
        ];

        $dimensions = @getimagesize($path);

        if ($dimensions !== false) {
            $result['width'] = $dimensions[0] ?? null;
            $result['height'] = $dimensions[1] ?? null;
        }

        if (function_exists('exif_read_data')) {
            try {
                $exif = @exif_read_data($path, null, true);
                if ($exif !== false) {
                    $result['exif'] = json_decode(json_encode($exif, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
                }
            } catch (\Throwable $exception) {
                Log::debug('EXIF read failed', [
                    'file' => $path,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $result;
    }

    private function extractVideoData(string $path): array
    {
        if (! ($this->config['ffmpeg']['enabled'] ?? true)) {
            return [
                'duration_ms' => null,
                'width' => null,
                'height' => null,
            ];
        }

        $ffprobeBinary = $this->config['ffmpeg']['ffprobe_binary'] ?? 'ffprobe';

        if (! $this->binaryExists($ffprobeBinary)) {
            return [
                'duration_ms' => null,
                'width' => null,
                'height' => null,
            ];
        }

        $process = new Process([
            $ffprobeBinary,
            '-v',
            'quiet',
            '-print_format',
            'json',
            '-show_streams',
            '-show_format',
            $path,
        ]);

        $process->setTimeout($this->config['ffmpeg']['timeout'] ?? 15);

        try {
            $process->mustRun();
            $payload = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

            $videoStream = collect($payload['streams'] ?? [])
                ->first(fn ($stream) => ($stream['codec_type'] ?? null) === 'video');

            $duration = (float) ($payload['format']['duration'] ?? $videoStream['duration'] ?? 0);

            return [
                'width' => (int) ($videoStream['width'] ?? null),
                'height' => (int) ($videoStream['height'] ?? null),
                'duration_ms' => $duration > 0 ? (int) round($duration * 1000) : null,
                'metadata' => [
                    'streams' => $payload['streams'] ?? null,
                    'format' => $payload['format'] ?? null,
                ],
            ];
        } catch (ProcessFailedException|\JsonException|\Throwable $exception) {
            Log::debug('Unable to read video metadata', [
                'file' => $path,
                'message' => $exception->getMessage(),
            ]);
        }

        return [
            'duration_ms' => null,
            'width' => null,
            'height' => null,
        ];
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
