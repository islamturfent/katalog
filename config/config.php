<?php
declare(strict_types=1);

return [
    'app_name' => 'CatalogMatch B2B API',
    'version'  => '1.0.0',
    'db' => [
        'host'     => getenv('KM_DB_HOST') ?: '127.0.0.1',
        'port'     => (int)(getenv('KM_DB_PORT') ?: 3306),
        'database' => getenv('KM_DB_NAME') ?: 'katalog_match_api',
        'username' => getenv('KM_DB_USER') ?: 'root',
        'password' => getenv('KM_DB_PASS') ?: '',
        'charset'  => 'utf8mb4',
    ],
    'defaults' => [
        'auto_match_threshold' => 0.82,
        'review_threshold'     => 0.52,
        'ai_ambiguity_low'     => 0.42,
        'ai_ambiguity_high'    => 0.85,
        'demo_api_key'         => 'km_live_demo_b2b_2027',
    ],
];
