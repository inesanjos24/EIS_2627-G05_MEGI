<?php
/**
 * Request: reads the HTTP request that reached an api/ endpoint.
 */
require_once __DIR__ . '/Response.php';

class Request
{
    private static ?array $body = null;

    /** HTTP method of the request, in capitals. */
    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    /** A parameter of the URL (?name=value), trimmed, or $default. */
    public static function query(string $name, $default = null)
    {
        if (!isset($_GET[$name])) {
            return $default;
        }
        return is_string($_GET[$name]) ? trim($_GET[$name]) : $_GET[$name];
    }

    /**
     * The JSON body as an associative array.
     * Empty body → [].  Body that is not valid JSON → stops with 422.
     */
    public static function body(): array
    {
        if (self::$body === null) {
            $raw = file_get_contents('php://input');
            if ($raw === false || trim($raw) === '') {
                self::$body = [];
            } else {
                $data = json_decode($raw, true);
                if (!is_array($data)) {
                    Response::error('The request body must be JSON.', 422);
                }
                self::$body = $data;
            }
        }
        return self::$body;
    }
}
