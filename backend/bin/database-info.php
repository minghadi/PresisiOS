<?php
require dirname(__DIR__).'/vendor/autoload.php';
if (is_file(dirname(__DIR__).'/.env.local')) (new Symfony\Component\Dotenv\Dotenv())->load(dirname(__DIR__).'/.env.local');
try {
    $settings = App\DatabaseConnection::settings();
    if (in_array('--driver', $argv, true)) { echo $settings['driver']; exit; }
    $pdo = in_array('--initialize', $argv, true) ? (new App\Database())->pdo : App\DatabaseConnection::connect($settings);
    $pdo->query('SELECT 1')->fetchColumn();
    echo 'Database '.$settings['driver'].' terhubung.'.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Koneksi database gagal. Periksa konfigurasi server dan driver PHP.'.PHP_EOL);
    exit(1);
}
