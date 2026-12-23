<?php
namespace App;

/** Portable credential storage with compatibility for existing Windows DPAPI rows. */
final class IntegrationVault
{
    private const PREFIX = 'KIC1';
    private const CIPHER = 'aes-256-gcm';

    public function __construct(private string $osFamily = PHP_OS_FAMILY) {}

    private function masterKey(): ?string
    {
        $encoded = $_ENV['INTEGRATION_ENCRYPTION_KEY'] ?? getenv('INTEGRATION_ENCRYPTION_KEY');
        if ($encoded === false) $encoded = '';
        if ($encoded === '') return null;
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;
        Database::check($key !== false && strlen($key) === 32 && base64_encode($key) === $encoded,
            'INTEGRATION_ENCRYPTION_KEY harus berupa base64 dari 32 byte acak. Periksa konfigurasi server.', 503);
        return $key;
    }

    public function encrypt(string $provider, #[\SensitiveParameter] string $plaintext): string
    {
        $key = $this->masterKey();
        if ($key === null) {
            Database::check($this->osFamily === 'Windows',
                'Enkripsi integrasi belum dikonfigurasi. Jalankan php backend/bin/integration-key.php --initialize pada server.', 503);
            return $this->dpapi('protect', $plaintext);
        }
        Database::check(function_exists('openssl_encrypt') && in_array(self::CIPHER, openssl_get_cipher_methods(), true),
            'Ekstensi PHP OpenSSL dengan AES-256-GCM diperlukan untuk menyimpan API key.', 503);
        $iv = random_bytes(12);
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, self::PREFIX.'/'.$provider, 16);
        Database::check($ciphertext !== false && strlen($tag) === 16, 'Enkripsi API key gagal. Key tidak disimpan.', 503);
        return self::PREFIX.$iv.$tag.$ciphertext;
    }

    public function decrypt(string $provider, #[\SensitiveParameter] string $encrypted): string
    {
        if (!str_starts_with($encrypted, self::PREFIX)) {
            Database::check($this->osFamily === 'Windows',
                'API key lama memakai Windows DPAPI. Masukkan kembali key melalui Integrasi API pada server ini.', 503);
            return $this->dpapi('unprotect', $encrypted);
        }
        Database::check(strlen($encrypted) >= 32, 'Data API key tersimpan tidak valid.', 503);
        $key = $this->masterKey();
        Database::check($key !== null, 'INTEGRATION_ENCRYPTION_KEY diperlukan untuk membaca API key tersimpan.', 503);
        Database::check(function_exists('openssl_decrypt'), 'Ekstensi PHP OpenSSL diperlukan untuk membaca API key.', 503);
        $plaintext = openssl_decrypt(substr($encrypted, 32), self::CIPHER, $key, OPENSSL_RAW_DATA,
            substr($encrypted, 4, 12), substr($encrypted, 16, 16), self::PREFIX.'/'.$provider);
        Database::check($plaintext !== false, 'API key tidak dapat dibaca. Periksa kunci enkripsi dan backup konfigurasi server.', 503);
        return $plaintext;
    }

    private function dpapi(string $action, #[\SensitiveParameter] string $data): string
    {
        Database::check(function_exists('proc_open'), 'Enkripsi Windows tidak tersedia pada konfigurasi PHP ini.', 503);
        $process = @proc_open(['powershell.exe','-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',dirname(__DIR__).'/bin/whatsapp-vault.ps1'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true,'create_no_window'=>true]);
        Database::check(is_resource($process), 'Enkripsi Windows tidak tersedia.', 503);
        fwrite($pipes[0], json_encode(['action'=>$action,'data'=>base64_encode($data)], JSON_THROW_ON_ERROR));fclose($pipes[0]);
        $result = base64_decode(trim(stream_get_contents($pipes[1])), true);fclose($pipes[1]);
        stream_get_contents($pipes[2]);fclose($pipes[2]);
        Database::check(proc_close($process) === 0 && $result !== false && $result !== '', 'Proteksi API key Windows gagal.', 503);
        return $result;
    }
}
