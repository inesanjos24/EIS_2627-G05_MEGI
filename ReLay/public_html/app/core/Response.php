<?php
/**
 * Response — JSON answers of the api/ endpoints.
 *
 *   success → {"data": …}                       Response::json($data, 200|201)
 *   error   → {"error": "message"}              Response::error($msg, 401|403|404…)
 *   422     → {"error": "message", "fields": {field: message}}
 *                                               Response::error($msg, 422, $fields)
 *
 * js/api.js reads this shape: "data" on success, "error" and "fields" on error.
 */
class Response
{
    /** Sends {"data": $data} and stops. */
    public static function json($data, int $status = 200): void
    {
        self::send(['data' => $data], $status);
    }

    /** Sends {"error": $message} (and "fields" when given) and stops. */
    public static function error(string $message, int $status = 400, ?array $fields = null): void
    {
        $body = ['error' => $message];
        if ($fields) {
            $body['fields'] = $fields;     // e.g. ['plate' => 'This plate is already registered.']
        }
        self::send($body, $status);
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