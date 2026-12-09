<?php
/**
 * Database — the PDO connection shared by every DAO (one per request).
 *
 *   Database::getConnection()  → PDO
 *     ERRMODE_EXCEPTION   an SQL error throws PDOException (caught in api/)
 *     FETCH_ASSOC         rows come as ['column' => value]
 *     EMULATE_PREPARES off real prepared statements in MySQL (no SQL injection)
 *     utf8mb4             accents and symbols (João, €, m³)
 *
 * Settings: the 'db' array of app/config/config.php (see config.example.php).
 */

// Portuguese time for date() in PHP and NOW() in MySQL (XAMPP comes with Berlin)
date_default_timezone_set('Europe/Lisbon');

class Database
{
    private static ?PDO $pdo = null;

    public static function getConnection(): PDO
    {
        if (self::$pdo === null) {
            $db = Config::get('db');
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $db['host'] ?? '127.0.0.1', (int) ($db['port'] ?? 3306),
                $db['name'] ?? 'relay', $db['charset'] ?? 'utf8mb4');
            self::$pdo = new PDO($dsn, $db['user'] ?? 'root', $db['pass'] ?? '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            // same clock for PHP and MySQL (paid_at, created_at, submitted_at)
            self::$pdo->exec("SET time_zone = '" . date('P') . "'");
        }
        return self::$pdo;
    }
}

/**
 * Config — reads app/config/config.php once.
 */
class Config
{
    private static ?array $values = null;

    /** @return mixed the value of $key, or $default */
    public static function get(string $key, $default = null)
    {
        if (self::$values === null) {
            $file = __DIR__ . '/../config/config.php';
            $values = is_file($file) ? require $file : null;
            if (!is_array($values)) {
                throw new RuntimeException('app/config/config.php is missing or does not return an array (see config.example.php).');
            }
            self::$values = $values;
        }
        return self::$values[$key] ?? $default;
    }
}