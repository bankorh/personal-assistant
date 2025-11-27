<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

class ThumbnailService
{
    private array $config;

    public function __construct(array $config = [])
    {
        $this->config = $config ?: config('media');
    }

    /**
     * Ensure a thumbnail exists for the provided asset.
     */
    public function ensure(MediaAsset $asset, bool $force = false): ?string
    {
        if (! $asset->isImage() && ! $asset->isVideo()) {
            return null;
        }

        $basePath = $this->config['paths']['thumbnails'] ?? storage_path('app/media/thumbnails');
        $filename = $this->buildRelativeThumbnailPath($asset);
        $absolutePath = $basePath . DIRECTORY_SEPARATOR . $filename;

        if (! $force && $asset->thumbnail_path && File::exists($asset->thumbnail_path)) {
            return $asset->thumbnail_path;
        }

        File::ensureDirectoryExists(dirname($absolutePath));

        $created = $asset->isImage()
            ? $this->createImageThumbnail($asset->current_path, $absolutePath)
            : $this->createVideoThumbnail($asset->current_path, $absolutePath);

        if (! $created) {
            return null;
        }

        return $absolutePath;
    }

    private function buildRelativeThumbnailPath(MediaAsset $asset): string
    {
        $name = ($asset->checksum ?: $asset->uuid ?? Str::random(40)) . '.jpg';
        $prefix = Str::substr($name, 0, 2);

        return $prefix . DIRECTORY_SEPARATOR . $name;
    }

    private function createImageThumbnail(string $source, string $destination): bool
    {
        if ($this->createImageThumbnailWithGd($source, $destination)) {
            return true;
        }

        if ($this->createImageThumbnailWithImagick($source, $destination)) {
            return true;
        }

        if ($this->createImageThumbnailWithCli($source, $destination)) {
            return true;
        }

        return false;
    }

    private function createImageThumbnailWithGd(string $source, string $destination): bool
    {
        $imageInfo = @getimagesize($source);

        if ($imageInfo === false) {
            return false;
        }

        [$width, $height] = $imageInfo;
        $mime = $imageInfo['mime'] ?? null;

        $createMap = [
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png' => 'imagecreatefrompng',
            'image/gif' => 'imagecreatefromgif',
            'image/webp' => 'imagecreatefromwebp',
            'image/bmp' => 'imagecreatefrombmp',
        ];

        if (! isset($createMap[$mime])) {
            return false;
        }

        $createFn = $createMap[$mime];
        if (! function_exists($createFn)) {
            return false;
        }

        $image = @$createFn($source);

        if (! $image) {
            return false;
        }

        $targetWidth = $this->config['thumbnail']['width'] ?? 512;
        $targetHeight = $this->config['thumbnail']['height'] ?? 512;

        $ratio = min($targetWidth / $width, $targetHeight / $height, 1);
        $newWidth = (int) ($width * $ratio);
        $newHeight = (int) ($height * $ratio);

        $thumbnail = imagecreatetruecolor($newWidth, $newHeight);

        if (in_array($mime, ['image/png', 'image/gif', 'image/webp'], true)) {
            imagealphablending($thumbnail, false);
            imagesavealpha($thumbnail, true);
            $transparent = imagecolorallocatealpha($thumbnail, 0, 0, 0, 127);
            imagefilledrectangle($thumbnail, 0, 0, $newWidth, $newHeight, $transparent);
        }

        imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        $quality = $this->config['thumbnail']['quality'] ?? 82;
        $result = imagejpeg($thumbnail, $destination, $quality);

        imagedestroy($thumbnail);
        imagedestroy($image);

        return (bool) $result;
    }

    private function createImageThumbnailWithImagick(string $source, string $destination): bool
    {
        if (! class_exists(\Imagick::class)) {
            return false;
        }

        try {
            $imagick = new \Imagick($source);

            if (method_exists($imagick, 'autoOrient')) {
                $imagick->autoOrient();
            }

            $targetWidth = $this->config['thumbnail']['width'] ?? 512;
            $targetHeight = $this->config['thumbnail']['height'] ?? 512;
            $quality = $this->config['thumbnail']['quality'] ?? 82;

            if (method_exists($imagick, 'setImageFormat')) {
                $imagick->setImageFormat('jpeg');
            }

            $imagick->setImageCompressionQuality($quality);
            $imagick->thumbnailImage($targetWidth, $targetHeight, true, true);
            $imagick->writeImage($destination);

            $imagick->clear();
            $imagick->destroy();

            return true;
        } catch (\Throwable $exception) {
            Log::debug('Imagick thumbnail generation failed', [
                'file' => $source,
                'message' => $exception->getMessage(),
            ]);
        }

        return false;
    }

    private function createImageThumbnailWithCli(string $source, string $destination): bool
    {
        $binary = $this->config['thumbnail']['cli_binary'] ?? null;

        if (! $binary) {
            return false;
        }

        $binaries = is_array($binary) ? $binary : [$binary, 'convert'];

        $selected = null;
        foreach ($binaries as $candidate) {
            if ($this->binaryExists($candidate)) {
                $selected = $candidate;
                break;
            }
        }

        if (! $selected) {
            return false;
        }

        $targetWidth = $this->config['thumbnail']['width'] ?? 512;
        $targetHeight = $this->config['thumbnail']['height'] ?? 512;
        $quality = $this->config['thumbnail']['quality'] ?? 82;

        $arguments = [$selected];
        if ($selected === 'magick') {
            $arguments[] = 'convert';
        }

        array_push(
            $arguments,
            $source,
            '-auto-orient',
            '-thumbnail', sprintf('%dx%d>', $targetWidth, $targetHeight),
            '-quality', (string) $quality,
            $destination
        );

        $process = new Process($arguments);
        $process->setTimeout(20);

        try {
            $process->mustRun();

            return true;
        } catch (ProcessFailedException|\Throwable $exception) {
            Log::debug('CLI thumbnail generation failed', [
                'file' => $source,
                'binary' => $selected,
                'message' => $exception->getMessage(),
            ]);
        }

        return false;
    }

    private function createVideoThumbnail(string $source, string $destination): bool
    {
        $ffmpegBinary = $this->config['ffmpeg']['ffmpeg_binary'] ?? 'ffmpeg';

        if (! $this->binaryExists($ffmpegBinary)) {
            $this->generatePlaceholder($destination);

            return true;
        }

        $targetWidth = $this->config['thumbnail']['width'] ?? 512;

        $process = new Process([
            $ffmpegBinary,
            '-y',
            '-i',
            $source,
            '-frames:v',
            '1',
            '-vf',
            sprintf('scale=%d:-1', $targetWidth),
            $destination,
        ]);

        $process->setTimeout($this->config['ffmpeg']['timeout'] ?? 15);

        try {
            $process->mustRun();

            return true;
        } catch (ProcessFailedException|\Throwable $exception) {
            Log::debug('Unable to create video thumbnail', [
                'file' => $source,
                'message' => $exception->getMessage(),
            ]);
        }

        $this->generatePlaceholder($destination);

        return true;
    }

    private function generatePlaceholder(string $destination): void
    {
        $width = $this->config['thumbnail']['width'] ?? 512;
        $height = $this->config['thumbnail']['height'] ?? 512;

        $image = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($image, 32, 32, 32);
        $fg = imagecolorallocate($image, 220, 220, 220);

        imagefilledrectangle($image, 0, 0, $width, $height, $bg);

        $text = 'PREVIEW';
        $fontSize = 5;
        $textWidth = imagefontwidth($fontSize) * strlen($text);
        $textHeight = imagefontheight($fontSize);

        $x = (int) (($width - $textWidth) / 2);
        $y = (int) (($height - $textHeight) / 2);

        imagestring($image, $fontSize, $x, $y, $text, $fg);

        imagejpeg($image, $destination, 70);
        imagedestroy($image);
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
