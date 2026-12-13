<?php
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/vendor/autoload.php';
if (is_file(dirname(__DIR__).'/var/maintenance.lock')) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Retry-After: 30');
    echo json_encode(['error' => 'Pemeliharaan database sedang berlangsung. Coba kembali setelah selesai.']);
    exit;
}
// Test processes must never load the operational connection, even when Windows omits empty env vars.
if (getenv('APP_ENV') !== 'test' && is_file(dirname(__DIR__).'/.env.local')) {
    (new Dotenv())->load(dirname(__DIR__).'/.env.local');
}
$kernel = new Kernel($_ENV['APP_ENV'] ?? 'prod', false);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
