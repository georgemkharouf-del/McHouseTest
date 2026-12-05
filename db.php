<?php

declare(strict_types=1);

function database(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $configPath = 'C:/xampp/private/mchouse_db.php';
    $config = is_file($configPath) ? require $configPath : [];
    $dsn = $config['dsn'] ?? getenv('MCHOUSE_DB_DSN');
    $username = $config['username'] ?? getenv('MCHOUSE_DB_USERNAME');
    $password = $config['password'] ?? getenv('MCHOUSE_DB_PASSWORD');
    if (!is_string($dsn) || !is_string($username) || !is_string($password)) {
        throw new RuntimeException('Database connection is not configured.');
    }

    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}
