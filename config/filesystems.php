<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    /*
    | Where uploaded images (book covers, author photos) are stored: `public` (this server's disk, fine locally) or
    | `r2` in production. Set MEDIA_DISK=r2 on Render together with the R2_* values.
    */
    'media_disk' => env('MEDIA_DISK', 'public'),
    'ingest_catalog_covers' => env('CATALOG_INGEST_COVERS', false),

    // Where ebook PDFs and their rendered pages are kept (private). See the ebooks design.
    'ebook_disk' => env('EBOOK_DISK', 'local'),

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Cloudflare R2 (S3-compatible): where uploaded covers live in production, because the host's own disk is wiped
        // at every deploy. R2_PUBLIC_URL is the bucket's public address (r2.dev URL or a custom domain).
        'r2' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_BUCKET'),
            'url' => env('R2_PUBLIC_URL'),
            'endpoint' => env('R2_ENDPOINT'),
            'use_path_style_endpoint' => false,
            // No per-file visibility: R2 has no object ACLs; the bucket's public access setting decides.
            'throw' => true,
            'report' => false,
        ],

        // Ebook files (master PDFs and rendered pages) must never be public. Production: a separate PRIVATE R2 bucket
        // (EBOOK_DISK=r2_private). Locally and in tests the private `local` disk is used.
        'r2_private' => [
            'driver' => 's3',
            'key' => env('R2_PRIVATE_ACCESS_KEY_ID') ?: env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_PRIVATE_SECRET_ACCESS_KEY') ?: env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_PRIVATE_BUCKET'),
            'endpoint' => env('R2_PRIVATE_ENDPOINT') ?: env('R2_ENDPOINT'),
            'use_path_style_endpoint' => false,
            'throw' => true,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
