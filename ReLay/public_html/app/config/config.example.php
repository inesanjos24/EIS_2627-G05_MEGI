<?php
/**
 * config.example.php — template of app/config/config.php
 *
 * Copy this file to config.php (same folder) and fill in your values.
 * config.php is in .gitignore: the MockGateway secret key never goes
 * to GitHub. Each member keeps their own copy.
 */
return [
    // MySQL / MariaDB of XAMPP (phpMyAdmin)
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'relay',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],

    // WP1 — MockGateway (https://mockgateway.com), gateway made from the Stripe template
    'mockgateway' => [
        // Integration tab of the gateway: base URL of the API, slug included, no "/" at the end
        // (the docs show https://mockgateway.com/api/pg/<slug>)
        'base_url'   => 'https://mockgateway.com/api/pg/your-slug',
        'slug'       => 'your-slug',
        'secret_key' => 'sk_test_...',
        // where MockGateway sends the client back after paying
        // (set the same URL in the Settings tab of the gateway)
        'return_url' => 'http://localhost/ReLay/payment-return.php',
        'currency'   => 'EUR',
        'timeout'    => 15,      // seconds
        // the amount goes in euros (4.82); true only if the gateway wants cents (482)
        'amount_in_cents' => false,
        // a base_url with /api/base/mollie-… uses Mollie's paths (v2/payments) on its own
    ],

    // Only while there is no login page with PHP: id of the user that
    // Auth::user() uses when nobody is signed in. Leave null in the final version.
    'dev_user_id' => null,
];
