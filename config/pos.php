<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Zero-Auth Sandbox Anti-Spam & Resource Protection
    |--------------------------------------------------------------------------
    | Protects the public portfolio database from automated bot loops (Python,
    | cURL, scrapers) while staying completely frictionless for real HR tests.
    */

    // Max API/web requests per IP per minute
    'rate_limits' => [
        'checkout_per_minute' => (int) env('POS_LIMIT_CHECKOUT_PER_MIN', 15),
        'checkout_per_hour' => (int) env('POS_LIMIT_CHECKOUT_PER_HOUR', 80),
        'reset_per_minute' => (int) env('POS_LIMIT_RESET_PER_MIN', 4),
        'reset_per_hour' => (int) env('POS_LIMIT_RESET_PER_HOUR', 20),
        'rollback_per_minute' => (int) env('POS_LIMIT_ROLLBACK_PER_MIN', 10),
        'state_per_minute' => (int) env('POS_LIMIT_STATE_PER_MIN', 45),
        'api_write_per_minute' => (int) env('POS_LIMIT_API_WRITE_PER_MIN', 10),
    ],

    // Minimum seconds between consecutive Reset Demo clicks on the same sandbox
    'reset_cooldown_seconds' => (int) env('POS_RESET_COOLDOWN_SECONDS', 5),

    // Max distinct sandboxes a single IP can auto-seed within 30 minutes
    // (Stops cookie-less Python GET / floods from bloating the DB)
    'max_new_sandboxes_per_ip' => (int) env('POS_MAX_SANDBOXES_PER_IP', 3),
    'ip_sandbox_window_minutes' => (int) env('POS_IP_SANDBOX_WINDOW_MIN', 30),

    // Max transactions allowed inside a single sandbox before requiring Reset Demo
    'max_transactions_per_sandbox' => (int) env('POS_MAX_TX_PER_SANDBOX', 50),

    // Automatic DB self-cleaning bounds (opportunistic prune + artisan command)
    'sandbox_ttl_hours' => (int) env('POS_SANDBOX_TTL_HOURS', 24),
    'max_active_sandboxes' => (int) env('POS_MAX_ACTIVE_SANDBOXES', 60),

    // Only honor arbitrary X-Sandbox-Token headers outside production (or when explicitly enabled)
    'allow_header_token' => (bool) env('POS_ALLOW_HEADER_TOKEN', false),
];
