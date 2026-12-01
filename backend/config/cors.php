<?php

$rawFrontendUrl = env('FRONTEND_URL', 'http://localhost:5173,http://localhost:3000,http://localhost,http://127.0.0.1:5173,http://127.0.0.1');
$frontendOrigins = array_values(array_filter(array_map('trim', explode(',', $rawFrontendUrl))));

// Production should set FRONTEND_URL to exact origins (e.g. https://app.installment365.com)
// Remove wildcards from allowed_origins_patterns in production!

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    | SECURITY NOTES:
    | - Never use '*' for allowed_methods or allowed_headers with supports_credentials=true
    | - In production, set FRONTEND_URL to exact origins only
    | - The local network patterns below are for DEVELOPMENT ONLY
    |   Disable them in production by setting ALLOW_LOCAL_NETWORK=false
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie', 'login', 'logout'],

    // Restrict to only required HTTP methods
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    // Explicit allowed origins from FRONTEND_URL env var
    'allowed_origins' => $frontendOrigins,

    // Local network patterns - ONLY for development!
    // Set ALLOW_LOCAL_NETWORK=false in production .env to disable
    'allowed_origins_patterns' => (env('ALLOW_LOCAL_NETWORK', 'true') === 'true') ? [
        // Allow any localhost or loopback port (e.g. Vite :5173, Apache :80, :8000, etc.)
        '#^https?://localhost(:[0-9]+)?$#',
        '#^https?://127\.0\.0\.1(:[0-9]+)?$#',

        // Allow local network device access (tablets, mobile van POS, showroom terminals)
        // Subnets: 192.168.x.x, 10.x.x.x, 172.16.x.x - 172.31.x.x
        // WARNING: Only safe in controlled LAN environments!
        '#^https?://192\.168\.\d{1,3}\.\d{1,3}(:[0-9]+)?$#',
        '#^https?://10\.\d{1,3}\.\d{1,3}\.\d{1,3}(:[0-9]+)?$#',
        '#^https?://172\.(1[6-9]|2[0-9]|3[0-1])\.\d{1,3}\.\d{1,3}(:[0-9]+)?$#',

        // Allow local network hostnames (e.g. http://pos.local, http://installment365.test)
        '#^https?://[a-zA-Z0-9-]+\.(local|test|internal|lan)(:[0-9]+)?$#',
    ] : [],

    // Restrict to only required headers
    'allowed_headers' => [
        'Authorization',
        'Content-Type',
        'X-Requested-With',
        'Accept',
        'Origin',
        'X-CSRF-TOKEN',
        'X-Request-ID',
    ],

    'exposed_headers' => [
        'X-Request-ID',
        'Authorization',
        'Content-Disposition',
    ],

    'max_age' => 86400,

    // Credentials support requires explicit origins (no wildcards)
    // In production, ensure FRONTEND_URL contains exact HTTPS origins only
    'supports_credentials' => true,

];
