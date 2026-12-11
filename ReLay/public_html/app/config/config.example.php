<?php
/**
 * Template of app/config/config.php: copy it to config.php and fill in your
 * values. config.php is not in Git because it has the MockGateway key.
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
        // base URL of the Integration tab, without "/" at the end (Mollie: …/api/base/mollie-<slug>)
        'base_url'   => 'https://mockgateway.com/api/base/mollie-your-slug',
        'slug'       => 'mollie-your-slug',
        'secret_key' => 'test_...',
        // where MockGateway sends the client back (the same URL in the gateway's Settings tab)
        'return_url' => 'http://localhost/ReLay/payment-return.php',
        'currency'   => 'EUR',
        'timeout'    => 15,      // seconds
        // true only if the gateway wants cents (482 instead of 4.82)
        'amount_in_cents' => false,
    ],
];
