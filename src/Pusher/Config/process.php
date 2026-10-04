<?php

return [
    'server' => [
        'handler' => Triangle\Pusher::class,
        'listen' => config('plugin.triangle.push.app.websocket'),
        'count' => 1,
        'reloadable' => false,
        'constructor' => [
            'api_listen' => config('plugin.triangle.push.app.api'),
            'app_info' => [
                config('plugin.triangle.push.app.app_key') => [
                    'channel_hook' => config('plugin.triangle.push.app.channel_hook'),
                    'app_secret' => config('plugin.triangle.push.app.app_secret'),
                ],
            ]
        ]
    ]
];