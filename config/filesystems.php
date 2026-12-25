<?php

return [
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // No addresses for reading or uploading files.
            'serve' => false,
            'throw' => true,
        ],
    ],
];
