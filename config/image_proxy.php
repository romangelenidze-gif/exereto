<?php

return [
    'driver' => env('IMAGE_PROXY_DRIVER', 'local'),
    'queue_key' => env('IMAGE_PROXY_QUEUE_KEY', 'exereto:img_warm:queue'),
    'queue_max_size' => (int) env('IMAGE_PROXY_QUEUE_MAX', 5000),
    'deny_hosts' => array_values(array_filter(array_map(
        static fn (string $h): string => strtolower(trim($h)),
        explode(',', (string) env('IMAGE_PROXY_DENY_HOSTS', ''))
    ))),
];
