<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Password Policy Configuration
    |--------------------------------------------------------------------------
    |
    | This configuration defines the password complexity requirements
    | for user authentication across the application.
    |
    */

    'min_length' => env('PASSWORD_MIN_LENGTH', 8),
    'max_length' => env('PASSWORD_MAX_LENGTH', 255),

    'require_uppercase' => env('PASSWORD_REQUIRE_UPPERCASE', true),
    'require_lowercase' => env('PASSWORD_REQUIRE_LOWERCASE', true),
    'require_number' => env('PASSWORD_REQUIRE_NUMBER', true),
    'require_special_char' => env('PASSWORD_REQUIRE_SPECIAL_CHAR', true),

    // Prevent common weak patterns
    'prevent_common_patterns' => env('PASSWORD_PREVENT_COMMON_PATTERNS', true),

    // Password history (prevent reuse of last N passwords)
    'history_count' => env('PASSWORD_HISTORY_COUNT', 5),

    // Password expiry (days, 0 = never expires)
    'expiry_days' => env('PASSWORD_EXPIRY_DAYS', 90),

    // Lockout after failed attempts
    'lockout_after_attempts' => env('PASSWORD_LOCKOUT_ATTEMPTS', 5),
    'lockout_duration_minutes' => env('PASSWORD_LOCKOUT_DURATION_MINUTES', 15),

    // Minimum age before password can be changed again (days)
    'min_age_days' => env('PASSWORD_MIN_AGE_DAYS', 1),
];