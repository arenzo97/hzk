<?php

// Only the keys we override; Livewire merges the other top-level keys from its defaults.

return [

    'temporary_file_upload' => [
        'disk' => null,
        // Livewire's default is 12MB; raise it to the asset limit (in KB).
        'rules' => ['required', 'file', 'max:'.((int) env('ASSET_MAX_UPLOAD_MB', 25) * 1024)],
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],

];
