<?php
/**
 * Response — JSON answers of the api/ endpoints.
 *
 *   success → {"data": …}
 *   error   → {"error": "message"}
 *
 * MINIMAL VERSION made for WP1 while the shared core is not in the
 * repository (same shape the admin endpoints already use).
 */
class Response
{
    /** Sends {"data": $data} and stops. */
    public static function json($data, int $status = 200): void
    {
        self::send(['data' => $data], $status);
    }

    /** Sends {"error": $message} and stops. */
    public static function error(string $message, int $status = 400): void
    {
        self::send(['error' => $message], $status);
    }

    private static function send(array $body, int $status): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
