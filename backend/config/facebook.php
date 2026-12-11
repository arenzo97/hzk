<?php

return [
    'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v24.0'),

    'posts_limit' => 6,

    'cache_minutes' => 10,

    // Short on purpose: a slow Facebook must not hold up a page render.
    'timeout_seconds' => 5,
];
