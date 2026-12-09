<?php
/**
 * api/health.php is going to check that the server is working
 */
require_once __DIR__ . '/../app/core/Request.php';
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Database.php';

if (Request::method() !== 'GET') {
    Response::error('Only GET is allowed here.', 405);
}

try {
    $pdo = Database::getConnection();
    Response::json([
        'status'        => 'ok',
        'php_version'   => PHP_VERSION,
        'mysql_version' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
        'database'      => Config::get('db')['name'] ?? null,
        'time'          => date('c'),
    ], 200);
} catch (Throwable $e) {
    Response::error('Database connection failed: ' . $e->getMessage(), 500);
}
