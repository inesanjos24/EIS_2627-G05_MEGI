<?php
/**
 * Database — the PDO connection shared by every DAO (one per request).
 *
 * MINIMAL VERSION made for WP1 while the shared core is not in the
 * repository. When the final core/Database.php arrives, keep the
 * method getConnection() (AdminDAO and PaymentDAO call it).
 *
 * Settings: the 'db' array of app/config/config.php.
 */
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
            // same clock for PHP and MySQL (paid_at, created_at)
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
