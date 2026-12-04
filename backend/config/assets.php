<?php

/*
| Uploadable assets (pictures, files and documents) that editors attach to pages.
| The max size is shared with Livewire's temporary upload rule (config/livewire.php)
| and the PHP ini limits in the backend Dockerfile, so keep them in step.
*/

return [

    'disk' => env('ASSETS_DISK', 'public'),

    'directory' => 'assets',

    /*
     * Public base URL of uploaded files (served by nginx at <domain>/documents/).
     * The fallback keeps tests and bare installs on the /storage symlink.
     */
    'public_url' => env('ASSETS_PUBLIC_URL', rtrim(env('APP_URL', 'http://localhost'), '/').'/storage/assets'),

    'max_upload_mb' => (int) env('ASSET_MAX_UPLOAD_MB', 25),

    /*
     * Allow-list checked against the file's real content type. SVG and HTML are
     * deliberately excluded: they are served from the site's own origin and can
     * carry scripts.
     */
    'accepted_mime_types' => [
        // Images
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/vnd.microsoft.icon', // .ico, for the favicon
        'image/x-icon',
        // Documents
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
        'text/plain',
        'text/csv',
        // Audio / video
        'audio/mpeg',
        'audio/mp4',
        'audio/x-m4a',
        'video/mp4',
    ],

];
