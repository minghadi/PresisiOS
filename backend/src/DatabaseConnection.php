<?php
namespace App;

use PDO;

/** Connection settings stay in the server environment, never in browser payloads. */
final class DatabaseConnection
{
    public static function settings(): array
    {
        $url = $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: '';
        if ($url === '') {
            return ['driver' => 'sqlite', 'path' => $_ENV['DATABASE_PATH'] ?? getenv('DATABASE_PATH') ?: dirname(__DIR__).'/var/kamalaya.sqlite3'];
        }
        $parts = parse_url($url);
        if (!$parts || !in_array($parts['scheme'] ?? '', ['postgres', 'postgresql', 'pgsql', 'mysql'], true)) {
            throw new \RuntimeException('DATABASE_URL harus memakai skema mysql:// atau postgresql://.');
        }
        parse_str($parts['query'] ?? '', $query);
        $host = $parts['host'] ?? '';
        $database = rawurldecode(ltrim($parts['path'] ?? '', '/'));
        if (($_ENV['APP_ENV'] ?? getenv('APP_ENV')) === 'test'
            && (!in_array($host, ['localhost','127.0.0.1','::1','[::1]'], true) || !preg_match('/^(?:(?:kamalaya|presisios)_test_|test_presisios_)[a-z0-9_]+$/D', $database))) {
            throw new \RuntimeException('Test environment hanya dapat memakai database uji khusus di loopback.');
        }
        $mysql = $parts['scheme'] === 'mysql';
        $port = $parts['port'] ?? ($mysql ? 3306 : 5432);
        $sslmode = $query['sslmode'] ?? (in_array($host, ['localhost', '127.0.0.1', '::1'], true) ? 'disable' : 'require');
        if ($host === '' || $database === '' || (!$mysql && !in_array($sslmode, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true))) {
            throw new \RuntimeException('Host, nama database, atau sslmode PostgreSQL tidak valid.');
        }
        foreach ([$host, $database] as $value) {
            if (preg_match('/[;\x00-\x20]/', $value)) throw new \RuntimeException('Konfigurasi PostgreSQL tidak valid.');
        }
        return ['driver' => $mysql ? 'mysql' : 'pgsql', 'host' => $host, 'port' => $port, 'database' => $database,
            'user' => rawurldecode($parts['user'] ?? ''), 'password' => rawurldecode($parts['pass'] ?? ''), 'sslmode' => $sslmode];
    }

    public static function connect(array $settings): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES => false];
        if ($settings['driver'] === 'sqlite') {
            if (!is_dir(dirname($settings['path']))) mkdir(dirname($settings['path']), 0700, true);
            $pdo = new PDO('sqlite:'.$settings['path'], null, null, $options);
            $pdo->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=15000; PRAGMA journal_mode=WAL;');
            return $pdo;
        }
        if ($settings['driver'] === 'mysql') {
            if (!in_array('mysql', PDO::getAvailableDrivers(), true)) throw new \RuntimeException('Extension PHP pdo_mysql belum aktif.');
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
            $options[PDO::ATTR_TIMEOUT] = 5;
            $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $settings['host'], $settings['port'], $settings['database']), $settings['user'], $settings['password'], $options);
            $pdo->exec("SET SESSION sql_mode='ANSI_QUOTES,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'; SET time_zone='+07:00'; SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED; SET SESSION innodb_lock_wait_timeout=15");
            return $pdo;
        }
        if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) throw new \RuntimeException('Extension PHP pdo_pgsql belum aktif.');
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=5', $settings['host'], $settings['port'], $settings['database'], $settings['sslmode']);
        $options[PDO::ATTR_EMULATE_PREPARES] = false;
        $pdo = new PDO($dsn, $settings['user'], $settings['password'], $options);
        $pdo->exec("SET TIME ZONE 'Asia/Jakarta'; SET client_encoding TO 'UTF8'; SET lock_timeout TO '15s'");
        return $pdo;
    }
}
