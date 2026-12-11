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

    // WP1 — MockGateway (https://mockgateway.com), gateway made from the Mollie template
    'mockgateway' => [
        // Integration tab of the gateway: base URL of the API, slug included, no "/" at the end
        // (for the Mollie template: https://mockgateway.com/api/base/mollie-<slug>)
        'base_url'   => 'https://mockgateway.com/api/base/mollie-your-slug',
        'slug'       => 'mollie-your-slug',
        'secret_key' => 'test_...',
        // where MockGateway sends the client back after paying
        // (set the same URL in the Settings tab of the gateway)
        'return_url' => 'http://localhost/ReLay/payment-return.php',
        'currency'   => 'EUR',
        'timeout'    => 15,      // seconds
        // the amount goes in euros (4.82); true only if the gateway wants cents (482)
        'amount_in_cents' => false,
        // a base_url with /api/base/mollie-… uses Mollie's paths (v2/payments) on its own
    ],
];
