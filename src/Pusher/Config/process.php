<?php

return [
    'process' => [
        'pusher' => [
            'handler' => Triangle\Pusher::class,
            'listen' => config('plugin.triangle.pusher.app.websocket'),
            'count' => 1,
            'reloadable' => false,
            'constructor' => [
                'api_listen' => config('plugin.triangle.pusher.app.api'),
                'app_info' => [
                    config('plugin.triangle.pusher.app.app_key') => [
                        'channel_hook' => config('plugin.triangle.pusher.app.channel_hook'),
                        'app_secret' => config('plugin.triangle.pusher.app.app_secret'),
                    ],
                ],
            ],
        ],
    ]
];
