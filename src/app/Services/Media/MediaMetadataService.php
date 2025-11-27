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
            'captured_at' => null,
            'camera_make' => null,
            'camera_model' => null,
            'iso' => null,
            'aperture' => null,
            'shutter_speed' => null,
            'focal_length' => null,
            'gps_latitude' => null,
            'gps_longitude' => null,
            'video_codec' => null,
            'audio_codec' => null,
            'frame_rate' => null,
            'bitrate' => null,
            'audio_channels' => null,
            'audio_sample_rate' => null,
            'rotation' => null,
        ];

        $payload['checksum'] = $this->hashFile($path);
        $payload['metadata']['hashes'] = [
            'md5' => $this->hashFile($path, 'md5'),
            'sha1' => $this->hashFile($path, 'sha1'),
            'sha256' => $payload['checksum'],
        ];

        if (Str::startsWith((string) $mimeType, 'image/')) {
            $imageData = $this->extractImageData($path);

            if (isset($imageData['exiftool_raw'])) {
                $payload['metadata']['exiftool'] = $imageData['exiftool_raw'];
                unset($imageData['exiftool_raw']);
            }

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
        $rawImageExtensions = ['heic', 'heif', 'nef', 'cr2', 'arw', 'dng', 'orf', 'rw2', 'raf', 'raw'];

        return match (true) {
            str_starts_with((string) $mime, 'image/') => 'image',
            str_starts_with((string) $mime, 'video/') => 'video',
            str_starts_with((string) $mime, 'audio/') => 'audio',
            in_array($extension, $rawImageExtensions, true) => 'image',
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
            'captured_at' => null,
            'camera_make' => null,
            'camera_model' => null,
            'iso' => null,
            'aperture' => null,
            'shutter_speed' => null,
            'focal_length' => null,
            'gps_latitude' => null,
            'gps_longitude' => null,
        ];

        $dimensions = @getimagesize($path);

        if ($dimensions !== false) {
            $result['width'] = $dimensions[0] ?? null;
            $result['height'] = $dimensions[1] ?? null;
        } else {
            $imagickData = $this->extractImagickFallback($path);
            if ($imagickData) {
                $result['width'] = $result['width'] ?? $imagickData['width'] ?? null;
                $result['height'] = $result['height'] ?? $imagickData['height'] ?? null;
                $result['exif'] = $result['exif'] ?? $imagickData['exif'] ?? null;
            }
        }

        if (function_exists('exif_read_data')) {
            try {
                $exif = @exif_read_data($path, null, true);
                if ($exif !== false) {
                    $result['exif'] = json_decode(json_encode($exif, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

                    $parsed = $this->parseExifPayload($result['exif']);
                    foreach ($parsed as $key => $value) {
                        if ($value !== null) {
                            $result[$key] = $value;
                        }
                    }
                }
            } catch (\Throwable $exception) {
                Log::debug('EXIF read failed', [
                    'file' => $path,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if (! $result['exif'] && ! isset($imagickData)) {
            $imagickData = $this->extractImagickFallback($path);
            if ($imagickData) {
                $result['exif'] = $imagickData['exif'] ?? null;
                $result['width'] = $result['width'] ?? $imagickData['width'] ?? null;
                $result['height'] = $result['height'] ?? $imagickData['height'] ?? null;
            }
        }

        $exifToolData = $this->extractExifToolData($path);
        if ($exifToolData) {
            $result['exiftool_raw'] = $exifToolData;

            $parsed = $this->parseExifToolPayload($exifToolData);
            foreach ($parsed as $key => $value) {
                if ($value === null) {
                    continue;
                }

                if ($key === 'captured_at') {
                    $result[$key] = $result[$key] ?? $value;
                    continue;
                }

                $result[$key] ??= $value;
            }

            if (! $result['exif']) {
                $result['exif'] = ['exiftool' => $exifToolData];
            }
        }

        return $result;
    }

    /**
     * @return array{width?:int,height?:int,exif?:array}|null
     */
    private function extractImagickFallback(string $path): ?array
    {
        if (! class_exists(\Imagick::class)) {
            return null;
        }

        try {
            $imagick = new \Imagick($path);
            $data = [
                'width' => $imagick->getImageWidth(),
                'height' => $imagick->getImageHeight(),
            ];

            $properties = $imagick->getImageProperties('exif:*');
            if ($properties) {
                $data['exif'] = $this->normalizeImagickExif($properties);
            }

            $imagick->clear();
            $imagick->destroy();

            return $data;
        } catch (\Throwable $exception) {
            Log::debug('Imagick metadata extraction failed', [
                'file' => $path,
                'message' => $exception->getMessage(),
            ]);
        }

        return null;
    }

    private function extractExifToolData(string $path): ?array
    {
        $config = $this->config['metadata']['exiftool'] ?? [];
        $enabled = $config['enabled'] ?? true;
        if (! $enabled) {
            return null;
        }

        $binary = $config['binary'] ?? 'exiftool';
        if (! $this->binaryExists($binary)) {
            return null;
        }

        $process = new Process([
            $binary,
            '-json',
            '-n',
            $path,
        ]);
        $process->setTimeout($config['timeout'] ?? 5);

        try {
            $process->mustRun();
            $payload = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($payload) || ! isset($payload[0]) || ! is_array($payload[0])) {
                return null;
            }

            return $payload[0];
        } catch (ProcessFailedException|\JsonException|\Throwable $exception) {
            Log::debug('ExifTool metadata extraction failed', [
                'file' => $path,
                'message' => $exception->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function parseExifToolPayload(array $data): array
    {
        $captured = $this->parseExifDate($data['DateTimeOriginal'] ?? $data['CreateDate'] ?? null);

        return [
            'width' => $this->normalizeIntegerValue($data['ImageWidth'] ?? $data['SourceImageWidth'] ?? null),
            'height' => $this->normalizeIntegerValue($data['ImageHeight'] ?? $data['SourceImageHeight'] ?? null),
            'captured_at' => $captured,
            'camera_make' => $this->normalizeStringValue($data['Make'] ?? null),
            'camera_model' => $this->normalizeStringValue($data['Model'] ?? null),
            'iso' => $this->normalizeIntegerValue($data['ISO'] ?? null),
            'aperture' => $this->normalizeFractionValue($data['FNumber'] ?? null),
            'shutter_speed' => $this->normalizeStringValue($data['ExposureTime'] ?? $data['ShutterSpeedValue'] ?? null),
            'focal_length' => $this->normalizeFractionValue($data['FocalLength'] ?? null),
            'gps_latitude' => isset($data['GPSLatitude']) ? (float) $data['GPSLatitude'] : null,
            'gps_longitude' => isset($data['GPSLongitude']) ? (float) $data['GPSLongitude'] : null,
        ];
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

            $streams = collect($payload['streams'] ?? []);
            $videoStream = $streams->first(fn ($stream) => ($stream['codec_type'] ?? null) === 'video');
            $audioStream = $streams->first(fn ($stream) => ($stream['codec_type'] ?? null) === 'audio');

            $duration = (float) ($payload['format']['duration'] ?? $videoStream['duration'] ?? 0);
            $bitrate = $this->normalizeIntegerValue($payload['format']['bit_rate'] ?? $videoStream['bit_rate'] ?? $audioStream['bit_rate'] ?? null);
            $frameRate = $this->normalizeFractionValue($videoStream['avg_frame_rate'] ?? $videoStream['r_frame_rate'] ?? null);

            return [
                'width' => (int) ($videoStream['width'] ?? null),
                'height' => (int) ($videoStream['height'] ?? null),
                'duration_ms' => $duration > 0 ? (int) round($duration * 1000) : null,
                'video_codec' => $videoStream['codec_name'] ?? null,
                'audio_codec' => $audioStream['codec_name'] ?? null,
                'frame_rate' => $frameRate,
                'bitrate' => $bitrate,
                'audio_channels' => isset($audioStream['channels']) ? (int) $audioStream['channels'] : null,
                'audio_sample_rate' => isset($audioStream['sample_rate']) ? (int) $audioStream['sample_rate'] : null,
                'rotation' => $this->extractRotation($videoStream),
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

    /**
     * @param  array<string, mixed>  $exif
     * @return array<string, mixed>
     */
    private function parseExifPayload(array $exif): array
    {
        $captured = $this->parseExifDate($this->valueFromExif($exif, [
            'EXIF.DateTimeOriginal',
            'EXIF.CreateDate',
            'IFD0.DateTime',
        ]));

        $focal = $this->normalizeFractionValue($this->valueFromExif($exif, ['EXIF.FocalLength']));
        $aperture = $this->normalizeFractionValue($this->valueFromExif($exif, ['COMPUTED.ApertureFNumber', 'EXIF.FNumber']));
        $iso = $this->normalizeIntegerValue($this->valueFromExif($exif, ['EXIF.ISOSpeedRatings', 'EXIF.PhotographicSensitivity']));
        $shutter = $this->normalizeStringValue($this->valueFromExif($exif, ['EXIF.ExposureTime', 'ExposureTime']));

        $gpsLat = $this->valueFromExif($exif, ['GPS.GPSLatitude']);
        $gpsLatRef = $this->valueFromExif($exif, ['GPS.GPSLatitudeRef']);
        $gpsLng = $this->valueFromExif($exif, ['GPS.GPSLongitude']);
        $gpsLngRef = $this->valueFromExif($exif, ['GPS.GPSLongitudeRef']);

        return [
            'captured_at' => $captured,
            'camera_make' => $this->normalizeStringValue($this->valueFromExif($exif, ['IFD0.Make', '0th.Make'])),
            'camera_model' => $this->normalizeStringValue($this->valueFromExif($exif, ['IFD0.Model', '0th.Model'])),
            'iso' => $iso,
            'aperture' => $aperture,
            'shutter_speed' => $shutter,
            'focal_length' => $focal,
            'gps_latitude' => is_array($gpsLat) ? $this->convertGpsCoordinate($gpsLat, $gpsLatRef) : null,
            'gps_longitude' => is_array($gpsLng) ? $this->convertGpsCoordinate($gpsLng, $gpsLngRef) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $exif
     * @param  array<int, string>  $paths
     */
    private function valueFromExif(array $exif, array $paths): mixed
    {
        foreach ($paths as $path) {
            $segments = explode('.', $path);
            $value = $exif;
            foreach ($segments as $segment) {
                if (! is_array($value) || ! array_key_exists($segment, $value)) {
                    $value = null;
                    break;
                }

                $value = $value[$segment];
            }

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function parseExifDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $candidates = ['Y:m:d H:i:s', 'Y-m-d H:i:s'];
        foreach ($candidates as $format) {
            try {
                return CarbonImmutable::createFromFormat($format, $value);
            } catch (\Throwable) {
                // continue
            }
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeFractionValue(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        if (is_string($value)) {
            $sanitized = trim($value);
            if ($sanitized === '') {
                return null;
            }

            // Remove trailing units such as " mm"
            $sanitized = preg_replace('/[^0-9.\/\-]/', '', $sanitized) ?? $sanitized;

            if (str_contains($sanitized, '/')) {
                [$numerator, $denominator] = array_pad(explode('/', $sanitized, 2), 2, null);
                $numerator = $numerator !== null ? (float) $numerator : null;
                $denominator = $denominator !== null ? (float) $denominator : null;
                if ($numerator !== null && $denominator && $denominator != 0.0) {
                    return $numerator / $denominator;
                }
            }

            if (is_numeric($sanitized)) {
                return (float) $sanitized;
            }
        }

        if (is_array($value)) {
            $value = array_values($value);
            if (count($value) === 2 && $value[1]) {
                $numerator = is_numeric($value[0]) ? (float) $value[0] : null;
                $denominator = is_numeric($value[1]) ? (float) $value[1] : null;
                if ($numerator !== null && $denominator && $denominator != 0.0) {
                    return $numerator / $denominator;
                }
            }
        }

        return null;
    }

    private function normalizeIntegerValue(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $value = array_shift($value);
        }

        if (is_numeric($value)) {
            return (int) round((float) $value);
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) round((float) $value);
        }

        return null;
    }

    private function normalizeStringValue(mixed $value): ?string
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            return $trimmed === '' ? null : $trimmed;
        }

        if (is_numeric($value)) {
            return (string) $value;
        }

        return null;
    }

    private function convertGpsCoordinate(array $coordinate, mixed $hemisphere): ?float
    {
        if (count($coordinate) < 3) {
            return null;
        }

        $parts = array_values($coordinate);
        $degrees = $this->normalizeFractionValue($parts[0]);
        $minutes = $this->normalizeFractionValue($parts[1]);
        $seconds = $this->normalizeFractionValue($parts[2]);

        if ($degrees === null || $minutes === null || $seconds === null) {
            return null;
        }

        $decimal = $degrees + ($minutes / 60) + ($seconds / 3600);

        $hemisphere = is_string($hemisphere) ? strtoupper($hemisphere) : null;
        if (in_array($hemisphere, ['S', 'W'], true)) {
            $decimal *= -1;
        }

        return $decimal;
    }

    private function extractRotation(?array $videoStream): ?int
    {
        if (! is_array($videoStream)) {
            return null;
        }

        $rotateTag = $videoStream['tags']['rotate'] ?? null;
        if ($rotateTag !== null && is_numeric($rotateTag)) {
            return (int) $rotateTag;
        }

        $sideData = $videoStream['side_data_list'] ?? [];
        if (is_array($sideData)) {
            foreach ($sideData as $item) {
                if (is_array($item) && isset($item['rotation']) && is_numeric($item['rotation'])) {
                    return (int) $item['rotation'];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $properties
     */
    private function normalizeImagickExif(array $properties): array
    {
        $result = [];

        foreach ($properties as $key => $value) {
            $segments = explode(':', $key, 2);
            $group = $segments[0] ?? 'EXIF';
            $prop = $segments[1] ?? $group;

            $result[$group][$prop] = $value;
        }

        return $result;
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
