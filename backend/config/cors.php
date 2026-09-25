<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => [
        'https://beta.talimi.co',
        'https://talimi.co',
        'https://www.talimi.co',
        'https://talilmi-ai-study-nexus.lovable.app',
        'https://talilmi-learn-flow.lovable.app',
        'http://localhost:8080',
        'http://localhost:3000',
        'capacitor://localhost',
    ],

    'allowed_origins_patterns' => [
        '#^https://.*\.lovable\.app$#',
        '#^https://.*\.lovableproject\.com$#',
        '#^https://.*\.talimi\.co$#',
    ],


    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Origin',
        'X-Requested-With',
        'X-Socket-ID',
        'X-XSRF-TOKEN',
    ],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
