<?php
require dirname(__DIR__).'/vendor/autoload.php';

$options = getopt('', ['env-file:', 'source:', 'check', 'migrate', 'activate', 'verify:']);
$backend = dirname(__DIR__);
$maintenance = $backend.'/var/maintenance.lock';
$ownsLock = false;
$target = null;
$exitCode = 0;
try {
    $envFile = $options['env-file'] ?? $backend.'/.env.postgresql.local';
    if (!is_file($envFile)) throw new RuntimeException('File konfigurasi tujuan tidak ditemukan. Gunakan --env-file=PATH.');
    (new Symfony\Component\Dotenv\Dotenv())->overload($envFile);
    if (isset($options['activate']) && ($_ENV['APP_ENV'] ?? getenv('APP_ENV')) === 'test') throw new RuntimeException('Aktivasi konfigurasi operasional dilarang dari test environment.');
    $url = $_ENV['DATABASE_URL'] ?? '';
    $target = new App\Database(false);
    if (!$target->isPostgres()) throw new RuntimeException('Konfigurasi tujuan harus memakai PostgreSQL.');
    $target->pdo->query('SELECT 1')->fetchColumn();
    if (isset($options['verify'])) {
        $report = App\PostgresTransfer::compare(App\PostgresTransfer::sqlite($options['verify']), $target->pdo);
        echo json_encode(['verified_tables' => count($report), 'tables' => $report], JSON_PRETTY_PRINT).PHP_EOL;
        exit;
    }
    App\PostgresTransfer::assertEmpty($target);
    if (!isset($options['migrate'])) {
        if (isset($options['activate'])) throw new RuntimeException('--activate memerlukan --migrate.');
        echo 'PostgreSQL terhubung dan tujuan kosong. Belum ada data atau konfigurasi aktif yang diubah.'.PHP_EOL;
        exit;
    }
    $source = $options['source'] ?? $backend.'/var/kamalaya.sqlite3';
    if (!is_dir($backend.'/var')) mkdir($backend.'/var', 0700, true);
    $lock = fopen($maintenance, 'x');
    if (!$lock) throw new RuntimeException('Aplikasi sudah dalam pemeliharaan. Periksa maintenance.lock sebelum melanjutkan.');
    $ownsLock = true;
    fwrite($lock, json_encode(['operation' => 'postgresql-migration', 'started_at' => App\Database::stamp(), 'pid' => getmypid()]));
    fclose($lock);
    $snapshot = $backend.'/var/pre-postgresql-'.date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.sqlite3';
    App\PostgresTransfer::snapshot($source, $snapshot);
    $report = App\PostgresTransfer::copy($target, $snapshot);
    $reportPath = substr($snapshot, 0, -8).'.verification.json';
    file_put_contents($reportPath, json_encode(['snapshot' => basename($snapshot), 'snapshot_sha256' => hash_file('sha256', $snapshot), 'tables' => $report], JSON_PRETTY_PRINT));
    if (isset($options['activate'])) {
        $active = $backend.'/.env.local';
        $previous = is_file($active) ? file_get_contents($active) : '';
        if ($previous !== '') file_put_contents($snapshot.'.env-backup', $previous);
        $line = "DATABASE_URL='".str_replace("'", '%27', $url)."'";
        $updated = preg_replace('/^DATABASE_URL=.*$/m', $line, $previous, -1, $replaced);
        if (!$replaced) $updated = rtrim($previous)."\n".$line."\n";
        $pending = $backend.'/var/database-activation-'.bin2hex(random_bytes(4)).'.env';
        if (file_put_contents($pending, $updated) === false || !rename($pending, $active)) throw new RuntimeException('Impor terverifikasi, tetapi aktivasi konfigurasi gagal. Pertahankan snapshot dan laporan verifikasi.');
    }
    echo json_encode(['migrated_tables' => count($report), 'verified' => true, 'activated' => isset($options['activate']), 'snapshot' => basename($snapshot), 'report' => basename($reportPath)], JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $error) {
    if ($target) $target->finish(false);
    $message = $error->getMessage();
    $password = $target?->connection['password'] ?? '';
    if ($password !== '') $message = str_replace([$password, rawurlencode($password)], '[redacted]', $message);
    // Connection errors can contain DSN metadata; never expose passwords or complete URLs.
    $message = preg_replace('~(?:postgresql|postgres|pgsql)://[^\s]+~', '[database URL]', $message);
    fwrite(STDERR, 'Migrasi belum selesai: '.$message.PHP_EOL);
    $exitCode = 1;
} finally {
    if ($ownsLock && is_file($maintenance)) unlink($maintenance);
}
exit($exitCode);
