#!/usr/bin/env php
<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';

use App\{Database,IntegrationVault};
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$options=getopt('', ['initialize','check','env-file:']);
$envPath=$options['env-file'] ?? dirname(__DIR__).'/.env.local';
$file=null;
try {
    Database::check(is_string($envPath) && is_file($envPath), 'File environment belum tersedia. Siapkan backend/.env.local terlebih dahulu.', 503);
    if (isset($options['initialize'])) {
        umask(0077);
        $file=@fopen($envPath,'r+b');
        Database::check(is_resource($file) && flock($file,LOCK_EX), 'File environment tidak dapat dikunci atau ditulis oleh user aplikasi.', 503);
        $contents=stream_get_contents($file);
        Database::check($contents!==false,'File environment tidak dapat dibaca.',503);
        $values=(new Dotenv())->parse($contents,$envPath);
        $inherited=getenv('INTEGRATION_ENCRYPTION_KEY');
        $existing=$_ENV['INTEGRATION_ENCRYPTION_KEY'] ?? ($inherited===false ? ($values['INTEGRATION_ENCRYPTION_KEY'] ?? '') : $inherited);
        if ($existing === '') {
            $generated=base64_encode(random_bytes(32));
            $_ENV['INTEGRATION_ENCRYPTION_KEY']=$generated;
            $vault=new IntegrationVault();
            $probe=$vault->encrypt('apify','integration-storage-self-check');
            Database::check($vault->decrypt('apify',$probe)==='integration-storage-self-check','Pemeriksaan enkripsi gagal.',503);
            $append="\nINTEGRATION_ENCRYPTION_KEY='".$generated."'\n";
            fseek($file,0,SEEK_END);
            Database::check(fwrite($file,$append)===strlen($append) && fflush($file),'Kunci enkripsi belum dapat ditulis lengkap.',503);
        }
        if (PHP_OS_FAMILY!=='Windows') Database::check(chmod($envPath,0600),'Permission file environment belum dapat dibatasi ke 0600.',503);
        flock($file,LOCK_UN);fclose($file);$file=null;
    }
    (new Dotenv())->load($envPath);
    $vault=new IntegrationVault();$probe=$vault->encrypt('apify','integration-storage-self-check');
    Database::check($vault->decrypt('apify',$probe)==='integration-storage-self-check','Pemeriksaan enkripsi gagal.',503);
    echo "Enkripsi integrasi siap. Nilai kunci tidak ditampilkan.\n";
} catch (Throwable $error) {
    if (is_resource($file)) { flock($file,LOCK_UN);fclose($file); }
    fwrite(STDERR,($error instanceof HttpExceptionInterface ? $error->getMessage() : 'Pengaturan enkripsi gagal. Periksa format environment, izin file, dan ekstensi PHP OpenSSL.').PHP_EOL);
    exit(1);
}
