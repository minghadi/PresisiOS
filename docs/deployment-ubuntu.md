# Deployment Kamalaya / PresisiOS di Ubuntu

Panduan ini mencakup rilis dengan kebijakan lampiran WhatsApp serta enkripsi Integrasi API melalui `IntegrationVault.php` dan `integration-key.php`. Contoh memakai Ubuntu Server 24.04 LTS amd64, domain `ops.example.com`, dan direktori aplikasi `/srv/presisios`. Ganti domain, password, nama pengguna SSH, serta versi rilis sebelum menjalankan perintah. Konfigurasi Ubuntu dalam panduan ini belum diuji langsung pada server; hasil pengujian aplikasi dijelaskan terpisah di bagian 12.

Untuk instalasi pertama, ikuti bagian 1–10. Untuk memperbarui server Ubuntu yang sudah berjalan, gunakan bagian 11. Semua perintah di bawah merupakan instruksi untuk server tujuan; pembaruan dokumen ini tidak menjalankan deployment atau mengubah database operasional.

## 1. Susunan layanan dan kesiapan rilis

```text
Browser -- HTTPS --> Nginx :443
                       |-- /api/* --> PHP-FPM --> Symfony --> MariaDB
                       |-- lainnya --> Next.js :4180 (loopback)

WhatsApp worker (systemd) --> Baileys / WhatsApp + MariaDB
```

Contoh ini meneruskan `/api/*` langsung dari Nginx ke PHP-FPM. Route Handler proxy Next.js tetap ada pada source, tetapi tidak dilewati oleh permintaan browser produksi. Symfony menerima HTTPS serta IP klien langsung dari Nginx; port backend 4182 tidak digunakan. Next.js tetap diperlukan sebagai server Node, karena aplikasi memiliki route dinamis.

Untuk kapasitas awal, 2 vCPU dan RAM 4 GB merupakan titik awal perencanaan, bukan hasil benchmark. Ukuran disk mengikuti pertumbuhan database dan media WhatsApp. Pantau penggunaan lalu sesuaikan kapasitas.

Periksa kondisi source berikut sebelum membuat rilis:

- Gunakan commit rilis yang memuat WhatsApp dua arah, pengecualian grup, tampilan balon Customer dengan pesan terbaru di atas, `whatsapp/src/media-policy.mjs`, `backend/src/IntegrationVault.php`, dan `backend/bin/integration-key.php`. File environment, dependency, build Windows, database, dan master key tetap di luar Git.
- `backend/src/Kernel.php` membatasi trusted hosts ke localhost. Tambahkan domain produksi seperti pada langkah 6.
- Penyimpanan API key **Firecrawl, Apify, dan Bright Data** mendukung Ubuntu melalui PHP OpenSSL AES-256-GCM dengan `INTEGRATION_ENCRYPTION_KEY`. Jalankan `backend/bin/integration-key.php --initialize` satu kali setelah dependency terpasang. Rilis harus memuat `backend/src/IntegrationVault.php`; versi sebelumnya masih memakai Windows DPAPI dan menghasilkan error enkripsi pada Linux. Chat AI/Content Studio memakai `OPENAI_API_KEY` dari environment.
- Worker WhatsApp sudah memiliki jalur Linux: master key `master-key.bin`, direktori privat, dan permission file terbatas. Key DPAPI Windows tidak bisa langsung dipakai sebagai file key Linux. Rencana paling sederhana adalah putuskan perangkat Windows sebelum backup final, kemudian scan ulang QR di Ubuntu. Pesan bisnis yang sudah tersimpan tetap ikut backup.

`start.ps1` dan `install.ps1` adalah launcher lokal Windows. Pada Ubuntu, gunakan instalasi berikut serta systemd; server Symfony dijalankan melalui PHP-FPM.

Perilaku WhatsApp yang harus tersedia setelah deployment:

| Bagian | Perilaku rilis ini |
| --- | --- |
| Koneksi | Satu nomor/koneksi per cabang; QR mengikuti izin koneksi |
| Arsip pesan | Pesan masuk dan keluar; pencocokan Customer memakai pengirim untuk pesan masuk dan penerima untuk pesan keluar |
| Grup | Diabaikan pada kedua arah, termasuk sinkronisasi history |
| Gambar/video | File tidak diunduh atau disimpan; thumbnail/preview dan data unduh media dibuang dari payload yang diarsipkan |
| Gambar/video sebagai dokumen | Ikut dikecualikan berdasarkan tipe, MIME, atau ekstensi; termasuk stiker gambar dan video note |
| Catatan pesan visual | Caption, timestamp, arah, nama/jenis/ukuran file, serta hubungan Customer tetap tersimpan; status `not_stored` |
| Audio dan dokumen lainnya | Tetap dapat disimpan; batas default 25 MiB per file |
| Riwayat Customer | Balon masuk di kiri, keluar di kanan; timestamp di atas isi; pesan terbaru di paling atas |
| File gambar/video lama | Tidak dihapus otomatis; tetap ikut backup apabila sudah tersimpan sebelum kebijakan baru |

Kebijakan pengecualian berlaku untuk pesan baru serta antrean yang belum diunduh. Aktifkan kode baru dengan restart worker setelah update; build frontend memperbarui tampilannya. `WHATSAPP_MAX_MEDIA_MB` mengatur ukuran maksimum audio/dokumen yang diizinkan. Riwayat lama tetap bergantung pada data yang diberikan WhatsApp.

## 2. Paket sistem dan Node.js

Jalankan sebagai pengguna SSH yang memiliki sudo. Pastikan DNS A/AAAA domain menunjuk ke server yang benar sebelum pengurusan sertifikat.

```bash
sudo apt update
sudo apt install -y nginx mariadb-server git curl ca-certificates unzip xz-utils composer \
  php8.3-cli php8.3-fpm php8.3-mysql php8.3-sqlite3 php8.3-pgsql \
  php8.3-mbstring php8.3-curl php8.3-xml php8.3-zip php8.3-gd
sudo timedatectl set-timezone Asia/Jakarta
```

`pdo_sqlite` dan `pdo_pgsql` tetap dipasang karena saat ini merupakan requirement Composer, meskipun database produksi memakai protokol MySQL. Contoh memakai MariaDB yang kompatibel dengan koneksi `mysql://` aplikasi.

Gunakan Node.js 24 LTS. Berikut contoh instalasi binary resmi untuk **amd64/x64**; pilih versi patch 24 LTS yang tersedia di situs Node.js ketika melakukan deployment. Versi contoh yang ditemukan saat penyusunan adalah `v24.24.0`.

```bash
KAMALAYA_NODE_VERSION=v24.24.0
mkdir -p /tmp/kamalaya-node-install
cd /tmp/kamalaya-node-install
curl -fSLO "https://nodejs.org/dist/${KAMALAYA_NODE_VERSION}/node-${KAMALAYA_NODE_VERSION}-linux-x64.tar.xz"
curl -fSLO "https://nodejs.org/dist/${KAMALAYA_NODE_VERSION}/SHASUMS256.txt"
sha256sum --check --ignore-missing SHASUMS256.txt
```

Lanjutkan hanya jika pemeriksaan checksum sukses:

```bash
sudo tar -xJf "node-${KAMALAYA_NODE_VERSION}-linux-x64.tar.xz" \
  -C /usr/local --strip-components=1 --no-same-owner
/usr/local/bin/node --version
/usr/local/bin/npm --version
php --version
```

Contoh systemd di bawah memakai `/usr/local/bin/node`. Sesuaikan path tersebut jika Node dipasang dengan metode lain. Jangan menyalin `node_modules` atau `.next` dari Windows; install dan build ulang di Linux.

## 3. Pengguna aplikasi dan source

```bash
sudo adduser --system --group --home /srv/kamalaya --shell /bin/bash kamalaya
sudo install -d -o kamalaya -g kamalaya -m 0755 /srv/presisios
sudo install -d -o root -g root -m 0755 /var/lib/kamalaya
sudo install -d -o kamalaya -g kamalaya -m 0700 /var/lib/kamalaya/whatsapp
sudo install -d -o kamalaya -g kamalaya -m 0700 /var/lib/kamalaya/sessions
sudo install -d -o kamalaya -g kamalaya -m 0700 /var/lib/kamalaya/backups
sudo install -d -o kamalaya -g kamalaya -m 0750 /var/log/kamalaya
sudo install -d -o root -g root -m 0700 /var/backups/kamalaya
sudo -u kamalaya git clone https://github.com/minghadi/PresisiOS.git /srv/presisios
```

Jika repository privat, gunakan deploy key dengan akses baca. Jangan memasukkan token ke URL Git. Setelah clone, checkout commit/tag rilis yang sudah memuat WhatsApp; jangan meneruskan panduan ini dengan source yang belum memuat folder `whatsapp/` dan opsi `database-info.php --initialize`.

```bash
sudo -u kamalaya git -C /srv/presisios rev-parse HEAD
sudo -u kamalaya git -C /srv/presisios merge-base --is-ancestor 6469de5584568f6b4e747701645b12522313dfb0 HEAD
test -f /srv/presisios/whatsapp/src/media-policy.mjs
test -f /srv/presisios/backend/src/IntegrationVault.php
test -f /srv/presisios/backend/bin/integration-key.php
```

Perintah `merge-base --is-ancestor` harus keluar dengan kode 0. Jika memakai rilis hasil cherry-pick dengan riwayat berbeda, tinjau kesetaraan perubahannya sebelum melanjutkan. Checkout rilis tertentu dengan `git checkout --detach <SHA_RILIS>` apabila diperlukan; jangan memilih SHA lebih lama dari fitur yang akan dipakai.

## 4. Database dan pemindahan data

Masuk ke SQL administrator:

```bash
sudo mariadb
```

Buat database serta akun khusus aplikasi. Ganti password contoh dengan password produksi baru; gunakan URL encoding saat memasukkannya ke `DATABASE_URL`.

```sql
CREATE DATABASE presisi CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE USER 'presisi'@'127.0.0.1' IDENTIFIED BY 'GANTI_PASSWORD_PRODUKSI';
GRANT ALL PRIVILEGES ON presisi.* TO 'presisi'@'127.0.0.1';
EXIT;
```

Hak diberikan hanya pada database aplikasi. Kode saat ini memeriksa/memperbarui skema secara otomatis, sehingga akun aplikasi memerlukan hak DDL dan TRIGGER pada database tersebut. Biarkan database hanya mendengarkan jaringan lokal; jangan membuka port 3306 ke internet.

Untuk membawa data operasional Windows:

1. Siapkan staging terlebih dahulu. Saat cutover final, hentikan pencatatan pada aplikasi Windows dan putuskan perangkat WhatsApp cabang jika sudah terhubung.
2. Unduh backup `.sql` terbaru melalui **Settings → Backup data**. Backup Git/source saja tidak memuat data.
3. Pindahkan SQL melalui SSH/SCP ke lokasi privat pada server. Simpan sebagai `/var/backups/kamalaya/predeploy.sql`, dimiliki root dengan mode `0600`.
4. Impor ke database `presisi` yang masih kosong, sebelum menjalankan inisialisasi aplikasi:

```bash
sudo sh -c 'mariadb presisi < /var/backups/kamalaya/predeploy.sql'
```

Jangan mengimpor backup penuh ke database yang sudah berisi data. Untuk instalasi baru tanpa data lama, lewati impor. Sesudah inisialisasi, aplikasi akan meminta setup Owner pertama.

Jika backup masih membawa auth WhatsApp terenkripsi dari Windows, gunakan **Putuskan perangkat** pada setiap koneksi yang diimpor sebelum mencoba menghubungkannya di Linux. Worker dapat membersihkan auth tanpa mendekripsinya; sesudah status terputus, pilih Hubungkan dan scan ulang. Jangan menjalankan koneksi Windows dan Ubuntu untuk nomor cabang yang sama pada saat cutover.

## 5. Environment, dependency, dan build

Buat file `/srv/presisios/backend/.env.local` sebagai berikut:

```dotenv
APP_ENV=prod
APP_DEBUG=0
APP_SECRET='GANTI_DENGAN_RANDOM_SECRET'
DATABASE_URL='mysql://presisi:PASSWORD_YANG_SUDAH_URL_ENCODED@127.0.0.1:3306/presisi'
FRONTEND_ORIGIN='https://ops.example.com'
WHATSAPP_DATA_DIR='/var/lib/kamalaya/whatsapp'
# Batas untuk audio/dokumen yang diizinkan; gambar/video tetap dikecualikan.
WHATSAPP_MAX_MEDIA_MB=25
# Opsional untuk Chat AI / Content Studio:
# OPENAI_API_KEY='ISI_API_KEY_SERVER'
# INTEGRATION_ENCRYPTION_KEY dibuat oleh perintah integration-key.php --initialize.
```

Gunakan hasil `openssl rand -hex 32` sebagai APP_SECRET. Domain pada FRONTEND_ORIGIN harus tepat, tanpa slash terakhir. Jangan menambahkan awalan `NEXT_PUBLIC_` pada credential database/API key.

```bash
sudo chown kamalaya:kamalaya /srv/presisios/backend/.env.local
sudo chmod 0600 /srv/presisios/backend/.env.local
sudo -u kamalaya mkdir -p /srv/presisios/backend/var
```

Pasang dependency sebagai user aplikasi:

```bash
sudo -u kamalaya bash -c 'cd /srv/presisios/backend && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction'
sudo -u kamalaya bash -c 'cd /srv/presisios/backend && composer check-platform-reqs --no-dev'
sudo -u kamalaya bash -c 'cd /srv/presisios/frontend && PATH=/usr/local/bin:/usr/bin:/bin npm ci --no-audit --no-fund'
sudo -u kamalaya bash -c 'cd /srv/presisios/frontend && PATH=/usr/local/bin:/usr/bin:/bin npm run build'
sudo -u kamalaya bash -c 'cd /srv/presisios/whatsapp && PATH=/usr/local/bin:/usr/bin:/bin npm ci --omit=dev --no-audit --no-fund'
sudo -u kamalaya php /srv/presisios/backend/bin/database-info.php --initialize
```

`--initialize` adalah mekanisme skema aplikasi ini. Repository tidak memakai Doctrine Migrations; jangan menggantinya dengan perintah Doctrine yang tidak tersedia. Backup database dahulu sebelum inisialisasi versi baru pada database yang telah dipakai.

Rilis Add On memerlukan inisialisasi ini untuk memperluas durasi jasa dan menambah snapshot Add On pada reservasi. Migrasi mempertahankan ID jasa, harga transaksi, serta jadwal lama; reservasi lama mendapat daftar Add On kosong. Pengujian migrasi mencakup SQLite dan MariaDB 10.11, termasuk perbedaan CHECK pada definisi kolom MariaDB. Build ulang Next.js diperlukan agar pilihan Add On tampil pada katalog, reservasi, dan pembayaran. Backup/restore dan transfer menyertakan rincian Add On.

Siapkan enkripsi untuk menu Integrasi API. Perintah ini menambahkan kunci acak ke `.env.local` dengan permission 0600, tanpa mencetak nilainya. Menjalankannya kembali mempertahankan kunci yang sudah valid:

```bash
sudo -u kamalaya php /srv/presisios/backend/bin/integration-key.php --initialize
sudo -u kamalaya php /srv/presisios/backend/bin/integration-key.php --check
```

Cadangkan `.env.local` bersama SQL database. Kunci ini berbeda dari master key WhatsApp. Kunci integrasi lama dari Windows tetap menggunakan DPAPI; masukkan kembali key provider tersebut melalui menu Integrasi API di Ubuntu agar tersimpan dengan format portabel. Menambahkan key hanya menyimpan konfigurasi; collector Firecrawl/Apify otomatis belum diimplementasikan.

## 6. Domain Symfony, cache, dan PHP-FPM

Pada `/srv/presisios/backend/src/Kernel.php`, tambahkan domain pada konfigurasi `trusted_hosts` dan pertahankan localhost untuk pemeriksaan internal:

```php
'trusted_hosts' => ['^localhost$', '^127\\.0\\.0\\.1$', '^ops\\.example\\.com$'],
```

Sesuaikan regex dengan domain sungguhan dan masukkan konfigurasi ini ke rilis. Selanjutnya bangun cache:

```bash
sudo -u kamalaya php /srv/presisios/backend/bin/console cache:clear --env=prod --no-debug
sudo -u kamalaya php /srv/presisios/backend/bin/console cache:warmup --env=prod --no-debug
```

Buat `/etc/php/8.3/fpm/pool.d/kamalaya.conf`:

```ini
[kamalaya]
user = kamalaya
group = kamalaya
listen = /run/php/kamalaya.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = 5
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
clear_env = yes
catch_workers_output = yes
request_terminate_timeout = 90s
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 90
php_admin_value[post_max_size] = 4M
php_admin_value[session.save_path] = /var/lib/kamalaya/sessions
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[error_log] = /var/log/kamalaya/php-error.log
```

```bash
sudo php-fpm8.3 -t
sudo systemctl enable --now mariadb php8.3-fpm nginx
sudo systemctl reload php8.3-fpm
```

## 7. systemd untuk Next.js dan WhatsApp

Buat `/etc/systemd/system/kamalaya-web.service`:

```ini
[Unit]
Description=Kamalaya Next.js
After=network.target

[Service]
Type=simple
User=kamalaya
Group=kamalaya
WorkingDirectory=/srv/presisios/frontend
Environment=NODE_ENV=production
ExecStart=/usr/local/bin/node node_modules/next/dist/bin/next start --hostname 127.0.0.1 --port 4180
Restart=always
RestartSec=5
TimeoutStopSec=30
UMask=0077
NoNewPrivileges=true

[Install]
WantedBy=multi-user.target
```

Buat `/etc/systemd/system/kamalaya-whatsapp.service`:

```ini
[Unit]
Description=Kamalaya WhatsApp Baileys
Wants=network-online.target
After=network-online.target mariadb.service

[Service]
Type=simple
User=kamalaya
Group=kamalaya
WorkingDirectory=/srv/presisios/whatsapp
Environment=NODE_ENV=production
ExecStart=/usr/local/bin/node src/worker.mjs
Restart=always
RestartSec=5
TimeoutStopSec=120
UMask=0077
NoNewPrivileges=true

[Install]
WantedBy=multi-user.target
```

Worker membaca `backend/.env.local` secara langsung. Symfony dan worker memakai lokasi WHATSAPP_DATA_DIR yang sama agar QR/status health dapat dibaca. Gunakan satu worker untuk database ini; MySQL advisory lock juga mencegah worker ganda.

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now kamalaya-web kamalaya-whatsapp
```

## 8. Nginx dan HTTPS

Buat `/etc/nginx/sites-available/kamalaya`:

```nginx
server {
    listen 80;
    server_name ops.example.com;
    client_max_body_size 4m;

    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    add_header Referrer-Policy same-origin always;

    location ^~ /api/ {
        if (-f /var/lib/kamalaya/maintenance.lock) { return 503; }
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /srv/presisios/backend/public/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_ROOT /srv/presisios/backend/public;
        fastcgi_read_timeout 90s;
        fastcgi_pass unix:/run/php/kamalaya.sock;
    }

    location / {
        if (-f /var/lib/kamalaya/maintenance.lock) { return 503; }
        proxy_pass http://127.0.0.1:4180;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_read_timeout 90s;
    }
}
```

Semua API diarahkan hanya ke front controller. Tidak ada root web yang mengekspos `.env.local`, `backend/var`, source, atau file SQL. Ukuran request mendukung upload logo JSON/base64; server aplikasi tetap memberlakukan batasnya sendiri. Flag `/var/lib/kamalaya/maintenance.lock` membuat Nginx mengembalikan 503 sebelum memuat PHP atau Next.js saat dependency/build sedang diperbarui. Direktori induknya dapat ditelusuri Nginx, sedangkan subdirektori auth, sesi, dan backup tetap privat.

```bash
sudo ln -s /etc/nginx/sites-available/kamalaya /etc/nginx/sites-enabled/kamalaya
sudo nginx -t
sudo systemctl reload nginx
```

Pasang Certbot sesuai [petunjuk resmi Nginx](https://certbot.eff.org/instructions?ws=nginx&os=snap). Untuk server baru yang belum memasang Certbot, contoh instalasi snap:

```bash
sudo apt install -y snapd
sudo snap install --classic certbot
sudo /snap/bin/certbot --nginx -d ops.example.com --redirect
sudo /snap/bin/certbot renew --dry-run
```

Pastikan DNS dan akses port 80/443 benar. Jika memakai UFW, izinkan akses SSH sesuai port yang digunakan dan profil Nginx Full sebelum mengaktifkan aturan firewall. Jangan membuka 4180 atau 3306 ke publik. Selesaikan HTTPS sebelum login/pencatatan operasional. Setelah Certbot mengubah server block ke TLS, `fastcgi_params` meneruskan status HTTPS; pengaturan session `cookie_secure=auto` aplikasi akan menghasilkan cookie Secure.

## 9. Pemeriksaan sebelum cutover

```bash
sudo nginx -t
sudo systemctl status kamalaya-web kamalaya-whatsapp php8.3-fpm mariadb --no-pager
curl -I https://ops.example.com/
curl -i https://ops.example.com/api/bootstrap
sudo journalctl -u kamalaya-web -u kamalaya-whatsapp -n 50 --no-pager
sudo stat /var/lib/kamalaya/whatsapp/worker-health.json
```

Pada database hasil restore, bootstrap harus `200` dengan `setup_required:false`. Jika meminta setup padahal database lama seharusnya telah dipindah, periksa DATABASE_URL/import sebelum membuat akun baru.

Uji login, cabang dan role, layanan/harga, reservasi, pembayaran, upload logo, unduhan voucher, serta backup pada staging. Periksa cookie session melalui browser: HttpOnly, SameSite=Strict, dan Secure. Setelah itu, pilih cabang → WhatsApp → Hubungkan → scan QR dari ponsel cabang. Pastikan pesan pribadi masuk dan keluar tersimpan dan tertaut ke Customer, sedangkan pesan grup diabaikan. QR serta log koneksi harus berfungsi setelah restart service.

Uji kebijakan lampiran menggunakan nomor dan Customer khusus staging. Pada pesan gambar/video baru, caption tetap muncul dan UI menampilkan **File gambar/video tidak disimpan**, tanpa tombol unduh file baru tersebut. Uji pula gambar/video yang dikirim sebagai dokumen. PDF/audio yang diizinkan tetap dapat diunduh jika tersedia dan memenuhi batas ukuran. Jangan memakai keberadaan file historis sebagai indikator kegagalan kebijakan baru.

Pemeriksaan SQL berikut hanya membaca metadata. Jalankan pada database staging setelah menerima pesan uji; `stored_file_chunks` harus 0 untuk pesan baru dengan status `not_stored`:

```sql
SELECT m.id, m.direction, m.message_type, m.media_status,
       COUNT(p.part) AS stored_file_chunks
FROM whatsapp_messages m
LEFT JOIN whatsapp_message_parts p
  ON p.message_id = m.id AND p.kind = 'media'
WHERE m.media_status = 'not_stored'
GROUP BY m.id, m.direction, m.message_type, m.media_status
ORDER BY m.id DESC
LIMIT 10;
```

Saat cutover, jadikan Ubuntu satu-satunya tempat pencatatan. Pisahkan data uji staging dari database produksi. Jangan menjalankan suite pengujian dengan DATABASE_URL operasional; test MySQL menggunakan database terpisah dengan nama yang diizinkan guard.

## 10. Backup dan pemulihan

Backup produksi mencakup SQL seluruh tabel (termasuk trigger dan binary), `backend/.env.local`, `/var/lib/kamalaya/whatsapp/master-key.bin`, dan antrean privat WhatsApp. Direktori key harus persisten saat mengganti source/rilis. Simpan backup secara privat di luar server dan uji restore ke database kosong.

Untuk backup manual ketika aplikasi aktif, gunakan **Settings → Backup data**. Export SQL aplikasi memecah auth terenkripsi yang besar menjadi perintah kecil agar representasi hex tidak melampaui batas paket MySQL. Untuk backup saat maintenance, jalankan exporter yang sama melalui CLI berikut sebagai user aplikasi:

```bash
sudo install -d -o kamalaya -g kamalaya -m 0700 /var/lib/kamalaya/backups
sudo -u kamalaya php <<'PHP'
<?php
umask(0077);
chdir('/srv/presisios/backend');
require 'vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->load('.env.local');
$db = new App\Database(false);
$path = '/var/lib/kamalaya/backups/presisi-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sql';
App\MySqlTransfer::backup($db, $path);
echo $path, PHP_EOL;
PHP
```

File memakai nama unik dan tidak menimpa file yang sudah ada. Catat path yang ditampilkan lalu salin backup ke penyimpanan privat di luar server. Untuk snapshot yang memuat antrean disk dan database pada satu titik, selesaikan transaksi aktif, aktifkan maintenance, dan hentikan worker sebelum export. Dengan worker berhenti, simpan pula file konfigurasi serta direktori auth/spool:

```bash
sudo sh -c 'umask 077
set -C
tar -czf "/var/backups/kamalaya/private-state-$(date -u +%Y%m%dT%H%M%SZ).tar.gz" \
  -C /srv/presisios backend/.env.local \
  -C /var/lib/kamalaya whatsapp'
```

Salinan SQL saja tidak memuat master key; tanpa key tersebut auth WhatsApp tidak dapat dipulihkan dan nomor perlu dipasangkan ulang. File lama yang dikecualikan dari penyimpanan baru masih ada dalam backup historis. Tidak ada langkah penghapusan lampiran lama dalam deployment ini.

Rollback source tidak otomatis mengembalikan perubahan skema/data. Jika restore diperlukan, hentikan penulisan, pulihkan SQL ke database kosong dan state privat yang sesuai, lalu arahkan environment ke hasil restore serta verifikasi sebelum membuka akses.

## 11. Update server Ubuntu yang sudah berjalan

Gunakan alur ini bila Nginx, PHP-FPM, systemd, dan environment sudah mengikuti panduan. Sebelum mulai, pastikan blok maintenance Nginx pada bagian 8 sudah terpasang. Pertahankan `backend/.env.local`, APP_SECRET, serta `/var/lib/kamalaya/whatsapp` yang sama pada update Linux ke Linux. Dengan auth dan master key tetap tersedia, koneksi dapat melanjutkan sesi tanpa mewajibkan scan QR baru; scan ulang diperlukan bila WhatsApp mengeluarkan sesi atau key hilang.

### Persiapkan rilis sebelum downtime

```bash
sudo -u kamalaya git -C /srv/presisios status --short
sudo -u kamalaya git -C /srv/presisios fetch origin
sudo -u kamalaya git -C /srv/presisios log --oneline HEAD..origin/main
sudo -u kamalaya git -C /srv/presisios merge-base --is-ancestor 6469de5584568f6b4e747701645b12522313dfb0 origin/main
sudo -u kamalaya git -C /srv/presisios rev-parse origin/main
```

Tinjau perubahan dan catat SHA target yang akan dipasang. Pastikan target memuat `backend/src/IntegrationVault.php` dan `backend/bin/integration-key.php` agar sesuai dengan langkah konfigurasi enkripsi di bawah. Tinjau pula modifikasi lokal, terutama trusted hosts pada Kernel. Fast-forward tidak memaksa penimpaan perubahan lokal; bila Git menolak update, gabungkan penyesuaian produksi dengan rilis baru sebelum meneruskan. Jangan memakai `git reset --hard` atau `git clean -fdx` untuk menghapus hambatan karena file konfigurasi/state perlu dipertahankan.

### Maintenance dan backup

Selesaikan transaksi aktif dan hentikan pencatatan staf terlebih dahulu. Kemudian aktifkan flag yang persisten, hentikan Next.js serta worker, dan ambil backup SQL/state sesuai bagian 10:

```bash
sudo touch /var/lib/kamalaya/maintenance.lock
sudo -u kamalaya touch /srv/presisios/backend/var/maintenance.lock
sudo systemctl stop kamalaya-web kamalaya-whatsapp
curl -s -o /dev/null -w '%{http_code}\n' https://ops.example.com/api/bootstrap
```

Respons publik harus 503. Flag backend juga melindungi front controller, sedangkan flag Nginx menahan request sebelum autoload PHP. Buat kedua backup sebelum melanjutkan; periksa bahwa file berhasil dibuat. Pertahankan maintenance bila backup atau langkah update gagal.

### Pasang rilis dan bangun ulang

Jalankan blok berikut menggunakan Bash. Ganti `KAMALAYA_RELEASE` dengan SHA target yang dicatat, dan hentikan proses bila suatu perintah gagal. Source rilis/penyesuaian lokal harus tetap mengizinkan domain produksi pada trusted hosts sesuai bagian 6.

```bash
set -euo pipefail
KAMALAYA_RELEASE=$(sudo -u kamalaya git -C /srv/presisios rev-parse origin/main)
sudo -u kamalaya git -C /srv/presisios merge --ff-only "$KAMALAYA_RELEASE"
test -f /srv/presisios/whatsapp/src/media-policy.mjs
test -f /srv/presisios/backend/src/IntegrationVault.php
test -f /srv/presisios/backend/bin/integration-key.php
sudo -u kamalaya bash -c 'cd /srv/presisios/backend && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction'
sudo -u kamalaya bash -c 'cd /srv/presisios/backend && composer check-platform-reqs --no-dev'
sudo -u kamalaya bash -c 'cd /srv/presisios/frontend && PATH=/usr/local/bin:/usr/bin:/bin npm ci --no-audit --no-fund'
sudo -u kamalaya bash -c 'cd /srv/presisios/whatsapp && PATH=/usr/local/bin:/usr/bin:/bin npm ci --omit=dev --no-audit --no-fund'
sudo -u kamalaya php /srv/presisios/backend/bin/database-info.php --initialize
sudo -u kamalaya php /srv/presisios/backend/bin/integration-key.php --initialize
sudo -u kamalaya php /srv/presisios/backend/bin/integration-key.php --check
sudo -u kamalaya php /srv/presisios/backend/bin/console cache:clear --env=prod --no-debug
sudo -u kamalaya php /srv/presisios/backend/bin/console cache:warmup --env=prod --no-debug
sudo -u kamalaya bash -c 'cd /srv/presisios/frontend && PATH=/usr/local/bin:/usr/bin:/bin npm run build'
sudo php-fpm8.3 -t
sudo nginx -t
sudo systemctl reload php8.3-fpm
sudo systemctl start kamalaya-web kamalaya-whatsapp
```

`kamalaya-web` tetap berhenti selama `.next` diubah. Worker yang dimulai kembali memuat kebijakan lampiran terbaru. Pembaruan ini tidak membutuhkan penghapusan tabel/data; inisialisasi mempertahankan pesan lama dan menambah skema yang belum ada. Jangan membuat ulang master key atau database pada update rutin.

### Verifikasi lalu buka akses

```bash
sudo systemctl is-active kamalaya-web kamalaya-whatsapp php8.3-fpm mariadb
curl -I http://127.0.0.1:4180/
sudo journalctl -u kamalaya-web -u kamalaya-whatsapp -n 50 --no-pager
sudo stat /var/lib/kamalaya/whatsapp/worker-health.json
```

Pastikan build berhasil, layanan aktif, frontend lokal merespons, dan health file worker terus diperbarui. Timestamp file harus segar; keberadaan file lama saja tidak membuktikan worker sehat. Bila ada kegagalan, biarkan flag maintenance tetap ada, periksa log, lalu perbaiki atau rollback sebelum membuka akses.

Hanya setelah pemeriksaan sukses, hapus kedua file flag yang disebut secara eksplisit:

```bash
sudo rm -f /srv/presisios/backend/var/maintenance.lock
sudo rm -f /var/lib/kamalaya/maintenance.lock
curl -i https://ops.example.com/api/bootstrap
sudo -u kamalaya git -C /srv/presisios rev-parse HEAD
```

API harus kembali 200. Lakukan login, buka profil Customer untuk melihat urutan terbaru di atas, lalu ulangi pemeriksaan pesan serta lampiran pada bagian 9. Bila domain/Origin/cookie belum benar, aktifkan maintenance kembali dan koreksi konfigurasi sebelum staf melanjutkan pencatatan.

## 12. Status validasi

Rilis aplikasi yang menjadi acuan telah lulus 24 tes Node untuk kebijakan media, termasuk pesan masuk/keluar, live/history, thumbnail kutipan, gambar/video sebagai dokumen, antrean lama, serta perlindungan PDF/audio. Implementasi sebelumnya juga telah diuji untuk akses role/cabang, arsip dua arah, backup auth berukuran besar, serta pemulihan 40 tabel. Rincian ada pada [panduan WhatsApp](whatsapp.md).

Pemeriksaan aplikasi dilakukan pada lingkungan Windows dan database uji yang terpisah. Contoh Ubuntu, Nginx, PHP-FPM, serta systemd di dokumen ini adalah konfigurasi deployment yang harus divalidasi pada staging Ubuntu; belum ada klaim deployment langsung atau pengujian end-to-end Ubuntu. Rujukan resmi di bawah mendukung alur build/cache serta penggunaan reverse proxy dan LTS.

## 13. Mengatasi “Enkripsi Windows tidak tersedia” pada Integrasi API

Error ini berasal dari versi lama yang memanggil `powershell.exe` saat menyimpan key Apify/Firecrawl/Bright Data. Pasang rilis yang memuat `backend/src/IntegrationVault.php` dan `backend/bin/integration-key.php`, lalu jalankan sebagai user aplikasi:

```bash
sudo -u kamalaya bash -c 'cd /srv/presisios/backend && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction'
sudo -u kamalaya bash -c 'cd /srv/presisios/backend && composer check-platform-reqs --no-dev'
sudo -u kamalaya php /srv/presisios/backend/bin/integration-key.php --initialize
sudo -u kamalaya php /srv/presisios/backend/bin/integration-key.php --check
sudo -u kamalaya php /srv/presisios/backend/bin/console cache:clear --env=prod --no-debug
sudo systemctl reload php8.3-fpm
```

Lakukan update source dalam maintenance seperti bagian 11 dan sesuaikan nama user/service jika server berbeda. Perbaikan ini hanya menyentuh backend; tidak memerlukan perubahan skema database atau build Next.js. Setelah pemeriksaan sukses dan maintenance dibuka, masuk sebagai Owner dan simpan ulang key pada **Integrasi API → Apify**. Hasil yang diharapkan adalah status tersimpan dan hanya empat karakter terakhir tampil pada dashboard.

Jika `--check` gagal, pesan menjelaskan apakah konfigurasi kunci belum ada, nilainya salah, atau PHP OpenSSL belum tersedia. Gunakan `php --ri openssl` untuk memeriksa extension CLI; PHP-FPM juga harus memuat extension yang sama. Nilai kunci tidak dicetak oleh perintah inisialisasi/check dan tidak dikembalikan oleh API. Pertahankan nilai `INTEGRATION_ENCRYPTION_KEY` yang sama ketika deploy/restart/restore; perubahan nilainya memerlukan pemasukan ulang credential provider. Rollback source ke versi yang hanya mendukung DPAPI tidak menambahkan dukungan membaca format portabel.

## Rujukan

- [Symfony 7.4: deployment](https://symfony.com/doc/7.4/deployment.html) dan [konfigurasi web server/PHP-FPM](https://symfony.com/doc/7.4/setup/web_server_configuration.html).
- [Next.js: self-hosting](https://nextjs.org/docs/app/guides/self-hosting).
- [Node.js: download resmi](https://nodejs.org/en/download) dan [status rilis LTS](https://nodejs.org/en/about/previous-releases).
- [Ubuntu: instalasi Nginx](https://ubuntu.com/server/docs/how-to/web-services/install-nginx/) dan [PHP](https://ubuntu.com/server/docs/how-to/web-services/install-php/).
- [Certbot: Nginx](https://certbot.eff.org/instructions?ws=nginx&os=snap).
