<?php
declare(strict_types=1);

return [
    'app' => [
        'name' => 'Notify System SMS Gateway',
        'base_url' => '/Notify_System',
        'timezone' => 'Asia/Karachi',
    ],
    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'notify_system',
        'user' => 'root',
        'password' => '',
        'charset' => 'utf8mb4',
    ],
    'sms_gateway' => [
        'base_url' => 'http://192.168.1.50:8080',
        'endpoint' => '/send-sms',
        'method' => 'POST',
        'payload_format' => 'form',
        'phone_field' => 'phone',
        'message_field' => 'message',
        'auth_header' => '',
        'auth_token' => '',
        'extra_payload' => [
            'sim_slot' => '1',
        ],
        'request_timeout' => 20,
        'throttle_seconds' => 5,
        'success_http_codes' => [200, 201, 202],
    ],
];
