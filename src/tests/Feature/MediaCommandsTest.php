<?php

use App\Models\MediaAsset;
use Illuminate\Support\Facades\File;

it('indexes files via the media:scan command', function () {
    $tempDir = storage_path('app/tests/media-source');
    File::deleteDirectory($tempDir);
    File::ensureDirectoryExists($tempDir);

    file_put_contents($tempDir . '/sample.txt', 'hello world');

    config()->set('media.paths.source', $tempDir);

    $this->artisan('media:scan')
        ->assertSuccessful();

    expect(MediaAsset::count())->toBe(1)
        ->and(MediaAsset::first()->current_path)->toEndWith('sample.txt');
});

it('can rebuild thumbnails on demand', function () {
    if (! function_exists('imagecreatetruecolor')) {
        $this->markTestSkipped('GD extension is required for thumbnail generation.');
    }

    $tempDir = storage_path('app/tests/media-images');
    File::deleteDirectory($tempDir);
    File::ensureDirectoryExists($tempDir);

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWP4//8/AAX+Av5Y8msOAAAAAElFTkSuQmCC', true);
    file_put_contents($tempDir . '/pixel.png', $png);

    config()->set('media.paths.source', $tempDir);
    config()->set('media.paths.thumbnails', storage_path('app/tests/media-thumbnails'));

    $this->artisan('media:scan')->assertSuccessful();

    $asset = MediaAsset::first();
    if ($asset->thumbnail_path && File::exists($asset->thumbnail_path)) {
        File::delete($asset->thumbnail_path);
    }
    $asset->thumbnail_path = null;
    $asset->needs_thumbnail = true;
    $asset->save();

    $this->artisan('media:thumbnails')->assertSuccessful();

    $asset->refresh();
    expect($asset->thumbnail_path)->not->toBeNull()
        ->and(File::exists($asset->thumbnail_path))->toBeTrue();
});
