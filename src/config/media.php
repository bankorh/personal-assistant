<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Primary folders
    |--------------------------------------------------------------------------
    |
    | Source: where scans start (folder A)
    | Organized: destination for curated files (folder B)
    | Thumbnails: cache for generated previews (folder C)
    |
    */
    'paths' => [
        'source' => env('MEDIA_SOURCE_PATH', storage_path('app/media/source')),
        'organized' => env('MEDIA_ORGANIZED_PATH', storage_path('app/media/organized')),
        'thumbnails' => env('MEDIA_THUMBNAIL_PATH', storage_path('app/media/thumbnails')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Thumbnail defaults
    |--------------------------------------------------------------------------
    */
    'thumbnail' => [
        'width' => (int) env('MEDIA_THUMBNAIL_WIDTH', 512),
        'height' => (int) env('MEDIA_THUMBNAIL_HEIGHT', 512),
        'quality' => (int) env('MEDIA_THUMBNAIL_QUALITY', 82),
        'cli_binary' => env('MEDIA_IMAGE_CLI_BINARY', env('MEDIA_IMAGEMAGICK_BINARY', 'magick')), // magick or convert
    ],

    /*
    |--------------------------------------------------------------------------
    | Scanner options
    |--------------------------------------------------------------------------
    */
    'scanner' => [
        'follow_symlinks' => (bool) env('MEDIA_FOLLOW_SYMLINKS', false),
        'max_depth' => (int) env('MEDIA_MAX_SCAN_DEPTH', 64),
        'allowed_extensions' => array_filter(array_map('trim', explode(',', (string) env('MEDIA_ALLOWED_EXTENSIONS', '')))),
        'ignored_extensions' => array_filter(array_map('trim', explode(',', (string) env('MEDIA_IGNORED_EXTENSIONS', 'tmp,crdownload,part,ds_store')))),
    ],

    /*
    |--------------------------------------------------------------------------
    | External tooling
    |--------------------------------------------------------------------------
    */
    'ffmpeg' => [
        'enabled' => (bool) env('MEDIA_FFMPEG_ENABLED', true),
        'ffmpeg_binary' => env('MEDIA_FFMPEG_PATH', 'ffmpeg'),
        'ffprobe_binary' => env('MEDIA_FFPROBE_PATH', 'ffprobe'),
        'timeout' => (int) env('MEDIA_FFMPEG_TIMEOUT', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Metadata helpers
    |--------------------------------------------------------------------------
    */
    'metadata' => [
        'exiftool' => [
            'enabled' => (bool) env('MEDIA_EXIFTOOL_ENABLED', true),
            'binary' => env('MEDIA_EXIFTOOL_PATH', 'exiftool'),
            'timeout' => (int) env('MEDIA_EXIFTOOL_TIMEOUT', 5),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Watcher configuration
    |--------------------------------------------------------------------------
    */
    'watch' => [
        'debounce_seconds' => (int) env('MEDIA_WATCH_DEBOUNCE', 2),
        'preferred_driver' => env('MEDIA_WATCH_DRIVER'), // fswatch, inotifywait, fanotifywatch
    ],
];
