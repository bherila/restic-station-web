<?php

// Everything else is the framework's default.
return [
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => true,
            // Two requests that write at once wait for each other. By default one of them fails.
            'busy_timeout' => 5000,
            'transaction_mode' => 'IMMEDIATE',
        ],
    ],
];
