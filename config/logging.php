<?php

declare(strict_types=1);

use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [
    'default'             => env('LOG_CHANNEL', 'stack'),
    'deprecations'        => [
        'channel'          => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace'            => (bool) env('LOG_DEPRECATIONS_TRACE', false),
    ],

    'channels' => [
        'stack' => [
            'driver'            => 'stack',
            'channels'          => explode(',', (string) env('LOG_STACK', 'single')),
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver'     => 'single',
            'path'       => storage_path('logs/laravel.log'),
            'level'      => env('LOG_LEVEL', 'info'),
            'replace_placeholders' => true,
        ],

        'daily' => [
            'driver'     => 'daily',
            'path'       => storage_path('logs/laravel.log'),
            'level'      => env('LOG_LEVEL', 'info'),
            'days'       => (int) env('LOG_DAILY_DAYS', 14),
            'replace_placeholders' => true,
        ],

        'stderr' => [
            'driver'   => 'monolog',
            'level'    => env('LOG_LEVEL', 'info'),
            'handler'  => StreamHandler::class,
            'with'     => ['stream' => 'php://stderr'],
            'formatter'=> env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'null' => [
            'driver'  => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],
    ],
];
