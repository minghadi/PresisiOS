# PresisiOS

Kamalaya Operations — Symfony + React / Next.js.

[Panduan deployment Ubuntu](docs/deployment-ubuntu.md) mencakup instalasi pertama, update server, maintenance, backup/pemulihan, kebijakan lampiran WhatsApp, dan enkripsi Integrasi API di Ubuntu.

ER diagram sebelum penambahan WhatsApp tersedia dalam [file JPG](docs/er-diagram/Kamalaya-ER-Diagram-2026-12-15.jpg), mencakup 35 tabel, 246 kolom, 54 foreign key, dan satu relasi aplikasi. [Metadata struktur](docs/er-diagram/Kamalaya-ER-Schema-2026-12-15.json) menyertakan tipe, nullability, indeks, serta relasi tanpa isi record atau kredensial koneksi. Skema saat ini memiliki 40 tabel setelah lima tabel WhatsApp ditambahkan.

## WhatsApp per cabang — 15 Desember 2026

Menu **WhatsApp** menyediakan satu koneksi Baileys untuk setiap cabang. Owner/Manager dapat menampilkan QR dan menghubungkan nomor melalui **Perangkat tertaut** di ponsel; Kasir dapat membaca inbox sesuai akses cabang. Pesan masuk, pesan keluar, serta lampiran non-gambar/video yang tersedia disimpan ke MySQL, dicari berdasarkan nama/nomor/isi, serta ditautkan ke profil Customer dengan nomor yang sama dalam cabang tersebut. Profil Customer juga menampilkan riwayat WhatsApp dua arah; pesan keluar dicocokkan melalui nomor penerima dan tersedia filter Masuk/Keluar. Riwayat awal mengikuti data yang disediakan WhatsApp, dan lampiran dibatasi 25 MiB secara default.

`install.ps1` memasang dependency dan `start.ps1` menjalankan worker bersama aplikasi. Auth keys dan antrean disk dienkripsi; backup SQL mencakup pesan, media, dan ciphertext sesi. Cadangkan master key DPAPI privat bersama database. [Petunjuk koneksi, izin, backup, batas history, API, dan hasil pengujian](docs/whatsapp.md).

Pesan grup WhatsApp diabaikan, termasuk riwayat, edit, reaksi, dan lampirannya. Pesan grup juga tidak ditampilkan dalam inbox atau profil Customer. File gambar/video dari pesan baru tidak diunduh atau disimpan, termasuk thumbnail; caption dan metadata pesannya tetap tercatat.

## Tambah dan hapus cabang permanen — 15 Desember 2026

**Settings → Cabang** menyediakan **Tambah cabang** untuk Owner, dengan nama unik dan logo opsional. Cabang baru langsung tersedia pada pemilih cabang, menggunakan zona WIB serta harga awal katalog bersama; harga penawaran cabang dapat disesuaikan melalui Produk / Jasa.

**Hapus cabang** membuka dialog yang menyebut nama cabang dan mewajibkan ketikan persis **HAPUS** (huruf kapital, tanpa spasi tambahan). Tombol tetap nonaktif sebelum cocok, dan server memeriksa konfirmasi, izin Kelola Cabang, batas cabang akun, serta versi data sebelum menyimpan. Cabang aktif terakhir, cabang dengan staf non-Owner aktif, reservasi menunggu/berlangsung, atau kas terbuka tidak dapat dihapus. Pindahkan/nonaktifkan staf dan selesaikan operasional tersebut terlebih dahulu.

Dialog menegaskan bahwa penghapusan tidak dapat dibatalkan. Permintaan baru menyertakan `permanent: true`; permintaan dari tab versi lama yang masih menjanjikan arsip ditolak dengan pesan untuk memuat ulang. Revisi cabang baru menggunakan generasi baru agar formulir lama tidak dapat menghapus cabang pengganti bila SQLite menggunakan ulang ID.

Penghapusan bersifat **permanen**: baris cabang, tarif cabang, logo, customer, catatan profil/kunjungan beserta log, reservasi, pembayaran, voucher, diskon lama, kas dan mutasinya, Inventory, StaffComm, giliran, serta staf non-Owner yang masih ditempatkan pada cabang ikut dihapus. Data staf mencakup akun, kompetensi, kehadiran, pengecualian jadwal, komisi personal, dan percobaan login. Tidak ada daftar arsip atau pemulihan; endpoint pemulihan lama mengembalikan 410. Nama cabang yang telah dihapus boleh digunakan kembali. Bila cabang terpilih dihapus, dashboard berpindah ke cabang aktif lain dan login ulang memakai cabang aktif yang tersedia.

Katalog bersama, akun Owner, pengaturan akses, dan data cabang lain dipertahankan. Jika staf yang akan dihapus masih menjadi referensi data cabang lain atau konten bersama, penghapusan ditolak; pindahkan staf tersebut ke cabang lain terlebih dahulu. Audit umum hanya menyimpan pelaku, waktu, dan ID cabang yang dihapus, tanpa isi data cabang. Seluruh penghapusan berada dalam satu transaksi dengan foreign key tetap aktif; kegagalan apa pun membatalkan seluruh perubahan. Trigger catatan hanya mengizinkan penghapusan log milik cabang yang sedang dihapus dalam transaksi tersebut; catatan cabang lain tetap dilindungi. `branches.deleted_at` dipakai sebagai penanda sementara `purging:` dalam transaksi, bukan arsip.

Migrasi trigger tidak menghapus data operasional. Backup privat dan perbandingan seluruh 35 tabel membuktikan 554 baris operasional tetap sama; tidak ada arsip cabang di database operasional saat perubahan ini. Pengujian permanen mencakup 80 pemeriksaan SQLite, 79 MySQL, 55 pemeriksaan transfer/backup/pemulihan MySQL, 27 pemeriksaan impor price list, 21 assertion migrasi SQLite lama, lint PHP, dan build produksi. Fixture memuat histori transaksi, catatan, kas, staf, Inventory, komisi, dan logo; kegagalan pada langkah terakhir serta referensi lintas cabang diuji agar seluruh data kembali utuh. Penghapusan biasa terhadap log catatan tetap ditolak database.

Suite API MySQL lulus 977 pemeriksaan, atau 982 termasuk proxy Next.js. Browser pada database terpisah memeriksa peringatan permanen, tombol nonaktif untuk `hapus`, tombol aktif untuk `HAPUS`, tidak adanya fitur pemulihan, serta pembatalan yang mempertahankan cabang. Tombol hapus permanen tidak dieksekusi melalui browser; eksekusi beserta penghapusan semua dependensi diuji melalui unit/API pada database terpisah. Tidak ada error console dan database uji dibersihkan setelah selesai.

## Harga dan logo per cabang — 15 Desember 2026

Pilih cabang pada pemilih di bagian atas, lalu buka **Produk / Jasa** untuk mengatur harga dan status penawaran cabang tersebut. Harga produk dan jasa, status aktif, serta penghapusan penawaran berlaku hanya pada cabang yang dipilih. Nama dan durasi tetap merupakan identitas bersama agar assignment terapis tidak berubah; hanya Owner yang dapat mengubah identitas bersama tersebut. Item baru awalnya aktif hanya di cabang pembuatnya; cabang lain dapat mengaktifkan dan menetapkan harganya sendiri. Reservasi baru mengambil harga cabang dari server, sedangkan harga transaksi yang sudah tercatat tetap dipertahankan.

**Settings → Cabang → Edit cabang** menyediakan nama, upload, pratinjau, penggantian, dan pengembalian logo default. Logo di kiri atas otomatis mengikuti cabang aktif. Format PNG/JPG/WebP, maksimal 2 MB, 4096 piksel per sisi, dan 8 megapiksel. Pengubahan nama/logo memerlukan izin Kelola Cabang, mengikuti batas cabang akun, menggunakan revisi untuk mencegah penimpaan perubahan, dan dicatat dalam audit. Gambar disimpan bersama database serta ikut dalam backup; isi gambar tidak dimasukkan ke respons state atau audit.

Migrasi otomatis menambah `branches.logo_data`, `branches.version`, `branch_service_prices`, `branch_product_prices`, dan `branch_logo_chunks` (total 35 tabel). Harga sebelumnya menjadi harga awal setiap cabang sampai cabang menetapkan harga sendiri. Backup privat dibuat sebelum migrasi; perbandingan membuktikan 32 tabel lama dan seluruh 552 barisnya tetap sama, termasuk 51 varian jasa per cabang. Logo lama menjadi default sampai logo cabang diunggah.

Validasi: 41 pemeriksaan harga/logo pada SQLite dan MySQL, 54 pemeriksaan transfer serta backup/pemulihan MySQL, 27 pemeriksaan impor price list, 929 pemeriksaan HTTP MySQL (934 termasuk proxy Next.js), lint PHP, dan build produksi lulus. Browser pada database terpisah memverifikasi jasa yang sama berharga Rp133.000 dan Rp145.000 di dua cabang, upload PNG 1,8 MB/JPG, dan pergantian dua logo berbeda di sidebar tanpa error console. PostgreSQL memiliki skema dan fixture yang disesuaikan, namun server PostgreSQL tidak diuji pada perubahan ini.

## Diskon pembayaran dan Gift Voucher

Menu, pengajuan, dan keputusan Persetujuan Diskon dihapus. Pada POS kasir → Catat pembayaran, kasir memasukkan nominal Diskon (Rp) secara langsung. Harga layanan, total setelah diskon, dan kembalian ditampilkan sebelum penyimpanan. Diskon dibatasi dari nol sampai harga transaksi, disimpan dalam transaksi database yang sama dengan pembayaran, dan dicatat bersama pelaku serta nilai sebelum/sesudah. Pembayaran gagal tidak mengubah diskon. Pembayaran yang sudah lunas tidak dapat diberi diskon baru. Data persetujuan lama tetap dipertahankan sebagai arsip dan tidak menghalangi pembayaran.

Gift Voucher baru memiliki `expires_on`, dengan default tanggal terakhir pada bulan keenam setelah pembelian dalam WIB. Contoh: 13 Desember 2026 → 30 Juni 2027, sampai pukul 23.59 WIB. Kasir dapat menyesuaikan tanggal saat pembelian; tanggal sebelum pembelian ditolak. Voucher lama yang belum memiliki atribut ini menampilkan tanggal default berdasarkan tanggal penerbitan aslinya, tanpa menimpa data lama. Masa berlaku tampil pada form, daftar POS, profil customer, struk, dan desain voucher.

Tautan Unduh Gift Voucher tersedia pada daftar POS serta dialog Gift Voucher & struk. File PNG 3200 × 2320 mengikuti template pengguna: latar bokeh biru dengan batu spa, logo emas bulat Kamalaya, nominal besar, syarat dan ketentuan, kode voucher, cabang, serta masa berlaku. Nama pembeli dan keterangan Dibeli oleh dihilangkan dari gambar, sementara data pembelian tetap tersedia pada transaksi dan struk kasir. Sumber SVG dari server hanya tersedia untuk pengguna dengan akses Gift Voucher di cabang yang diizinkan. Teks dinamis di-escape, dan unduhan tidak memakai tautan publik. [Rincian aset serta prompt imagegen](docs/gift-voucher-template.md).

Validasi template 14 Desember 2026: 18 pemeriksaan kalender/desain, sembilan pemeriksaan HTTP dan proxy untuk SVG lengkap, batas akses cabang, dan penghilangan identitas pembeli; build produksi lulus. Unduhan PNG 3200 × 2320 diuji melalui browser kasir dan hasil gambarnya diperiksa langsung, memakai database terpisah.

Validasi perubahan ini: 882 pemeriksaan HTTP SQLite/MySQL, 887 termasuk proxy Next.js dan unduhan SVG, 49 pemeriksaan transfer MySQL/backup/pemulihan, 19 pemeriksaan batas nominal dan rollback diskon, 16 pemeriksaan kalender/desain voucher, sembilan tes timeline, lint PHP, serta build produksi lulus. Browser kasir pada database terpisah menguji diskon Rp25.000 pada harga Rp130.000 menghasilkan pembayaran Rp105.000 dan kembalian Rp45.000 dari Rp150.000; penerbitan voucher dengan tanggal default; serta unduhan PNG dan pratinjau desain. Semua 32 tabel lama beserta 538 barisnya dibandingkan dengan backup dan tetap utuh, dengan 51 varian jasa aktif dipertahankan.

## Price list jasa Kamalaya

Daftar harga sumber tersedia di [`docs/Kamalaya_Price_List.md`](docs/Kamalaya_Price_List.md): 27 treatment dengan 51 pilihan durasi/harga. Durasi Ratus dikonfirmasi pengguna menjadi 30 menit, dengan harga Rp90.000. Tanda — pada tabel tidak dibuat menjadi pilihan jasa. Sumber asli dipertahankan; durasi Ratus diberikan secara eksplisit melalui parameter import.

Untuk memeriksa atau memasukkan price list ke database MySQL yang telah dikonfigurasi, jalankan dari direktori aplikasi:

```powershell
php backend/bin/import-price-list.php --source=docs/Kamalaya_Price_List.md --ratus-duration=30
php backend/bin/import-price-list.php --source=docs/Kamalaya_Price_List.md --ratus-duration=30 --apply
```

Perintah tanpa `--apply` hanya menampilkan pratinjau. Import membuat backup SQL terlebih dahulu dan mengganti seluruh katalog jasa aktif dalam satu transaksi. Jasa sebelumnya diarsipkan agar reservasi dan harga transaksi lama tetap utuh. Produk dan Inventory tidak diganti. Assignment layanan yang setara disalin; treatment baru lainnya diatur melalui Jadwal & tim. Pengujian parser, rollback, referensi transaksi, dan assignment: `php backend/tests/price-list-import.php docs/Kamalaya_Price_List.md`.

Backend memakai Symfony 7.4 LTS dan PHP 8.2+, frontend memakai React 19 dan Next.js 16 App Router. Data operasional memakai MySQL/MariaDB melalui PDO dengan konfigurasi server lokal. SQLite tetap didukung sebagai sumber migrasi dan PostgreSQL tetap tersedia melalui konfigurasi koneksi. PHP memerlukan extension `pdo_mysql`, `pdo_sqlite`, `pdo_pgsql`, `mbstring`, `openssl`, dan `curl`. Aplikasi dan worker WhatsApp memerlukan Node.js 20.12+ dan npm. Composer memasang dependency backend.

Jalankan dari folder ini pada PowerShell.

```powershell
.\install.ps1
.\start.ps1
```

Buka [Kamalaya](http://127.0.0.1:4180). Next.js menerima permintaan browser dan meneruskan `/api/*` melalui Route Handler ke Symfony di port 4182. Kedua server mendengarkan loopback. Pada MySQL, worker WhatsApp ikut dijalankan. `Ctrl+C` pada terminal launcher menghentikan ketiga layanan. Log ada di `backend/var/`.

Jika Node bawaan komputer masih versi 16, gunakan `install.ps1 -NodePath 'C:\path\node.exe'`. Path yang sudah diperiksa disimpan dalam `frontend/.node-path.local`, sehingga `start.ps1` dapat memakainya kembali. Komputer ini telah dikonfigurasi menggunakan runtime Node 24 yang tersedia di aplikasi Codex.

## Struktur aplikasi

| Folder | Fungsi |
| --- | --- |
| `backend/src/Kernel.php` | Symfony FrameworkBundle, container dependency injection, dan routing |
| `backend/src/ApiController.php` | JSON API, session, CSRF, origin, dan transaksi database |
| `backend/src/Operations.php` | Akses cabang, katalog, pegawai, reservasi, POS, kas, laporan, audit, dan backup |
| `backend/src/AiService.php` | Chat, pengetahuan, Content Studio, dan kredensial integrasi |
| `backend/src/CustomerService.php` | Profil customer, pencarian nama/telepon, riwayat kunjungan, dan log perubahan catatan |
| `backend/src/DatabaseConnection.php` | Konfigurasi koneksi SQLite, MySQL/MariaDB, dan PostgreSQL dari environment server |
| `backend/src/MySqlTransfer.php` | Migrasi SQLite ke MySQL, verifikasi seluruh kolom, dan backup SQL konsisten |
| `backend/schema.mysql.sql` | Struktur MySQL/MariaDB, foreign key, indeks unik bersyarat, dan trigger log catatan |
| `backend/schema.sql` | Struktur 40 tabel SQLite, termasuk WhatsApp, harga/logo cabang, riwayat komisi per terapis, Gift Voucher, Customer, catatan, dan StaffComm |
| `whatsapp/` | Worker Baileys, normalisasi pesan, sesi terenkripsi, spool, lampiran, dan pengujian Node |
| `frontend/app/` | Komponen React, halaman Next.js, Route Handler API, dan tema Kamalaya |

## Migrasi data dan akun

`install.ps1` menyalin database lama ketika `data/kamalaya.sqlite3` tersedia dan database tujuan belum ada. `VACUUM INTO` menghasilkan snapshot SQLite konsisten, termasuk data WAL yang sudah committed. Akun lama dengan hash Werkzeug PBKDF2 tetap dapat login. Akun baru memakai bcrypt dengan prehash SHA-256. Sesi Symfony baru dibuat saat login.

Untuk sumber atau tujuan lain, jalankan perintah berikut. Tujuan harus berupa file baru.

```powershell
php backend/bin/import-legacy.php 'C:\backup\kamalaya.sqlite3' 'C:\tujuan\kamalaya.sqlite3'
```

Koneksi runtime ditentukan oleh `DATABASE_URL` di environment server atau `backend/.env.local`. Contoh tanpa kredensial nyata tersedia di `backend/.env.example`. Karakter khusus pada username/password harus di-URL-encode, misalnya `@` menjadi `%40`. Bila URL kosong, aplikasi menggunakan SQLite dari `DATABASE_PATH` atau `backend/var/kamalaya.sqlite3`. `FRONTEND_ORIGIN` default `http://127.0.0.1:4180` dan `KAMALAYA_API_URL` pada server Next.js default `http://127.0.0.1:4182`. Semua `.env.*.local`, database, dependency, dan hasil build diabaikan Git.

### MySQL / MariaDB

Konfigurasi lokal menggunakan host `localhost`, port `3306`, database `presisi`, dan user `presisi`. Password hanya disimpan dalam file environment lokal. Kebutuhan server: MySQL 8.0.16+ atau MariaDB 10.6+, dengan InnoDB, utf8mb4, dan izin membuat tabel, indeks, serta trigger dalam database tujuan. MySQL dan PostgreSQL menggunakan timestamp WIB dalam bentuk teks yang sama dengan data lama; nominal tetap rupiah bulat.

Untuk migrasi SQLite ke database MySQL yang kosong, buat `backend/.env.mysql.local` berdasarkan contoh konfigurasi, lalu jalankan dari direktori aplikasi:

```powershell
php backend/bin/migrate-mysql.php --check
php backend/bin/migrate-mysql.php --migrate --activate
php backend/bin/database-info.php
.\start.ps1
```

Migrasi menolak database tujuan yang sudah berisi data. Snapshot `pre-mysql-*.sqlite3` dan laporan verifikasi per tabel disimpan dalam `backend/var/`. Seluruh isi tabel dibandingkan memakai jumlah baris dan SHA-256 atas setiap kolom, termasuk hash password, ID, timestamp, dan data biner. Konfigurasi aktif baru diganti setelah impor lolos verifikasi. Sumber SQLite dipertahankan. DDL MySQL tidak transaksional; bila impor gagal, baris data di-rollback dan skema kosong yang telah diinisialisasi dapat tersisa untuk percobaan berikutnya. Jangan mengganti konfigurasi ke sumber SQLite lama setelah pencatatan baru masuk ke MySQL tanpa migrasi balik yang terencana.

`access_revision` menjadi pengunci transaksi InnoDB untuk mempertahankan pemeriksaan kapasitas dan penulisan yang terserialisasi. Indeks unik berbasis kolom generated mempertahankan satu kas terbuka per cabang, satu diskon tertunda per reservasi, serta nomor revisi catatan yang unik. Trigger database menolak pengubahan/penghapusan log catatan.

Implementasi Flask terdahulu tersedia melalui `start-legacy.ps1` dan memakai database `data/kamalaya.sqlite3`. Pilih satu versi sebagai tempat pencatatan operasional, karena database hasil salinan berkembang secara independen.

## Setup

Isi nama/email/password owner dan dua nama cabang. Tidak ada akun default. Setelah masuk, tambahkan pengguna dan kompetensi terapis, atur libur/shift, isi harga layanan, catat kehadiran, lalu buka sesi kas. Tarif Rp130.000 tidak otomatis menjadi harga final. Alokasi bilik tidak digunakan.

## Tersedia

Login dengan hash password, sesi dan CSRF; owner setara; akses per cabang; katalog Produk / Jasa; pegawai dan assignment jasa; jadwal tetap serta pengecualian; kehadiran; reservasi dengan pemeriksaan kapasitas; giliran otomatis saat mulai; POS; pembayaran satu metode; persetujuan diskon; pembatalan berbayar hangus; sesi kas bersama; rekap pembayaran; audit; CSV; backup database; struk melalui dialog cetak browser.

Form **Tambah pengguna** menempatkan Peran setelah Nama, dengan Terapis pada pilihan kedua. Untuk Terapis, email/password tidak ditampilkan dan tidak wajib di API. Terapis baru tanpa kredensial dicatat sebagai pegawai tanpa akses login; kredensial akun lama dipertahankan saat profil diedit tanpa email/password. Peran lain memerlukan email dan password saat membuat akun atau mengaktifkan akses login.

**POS kasir** menampilkan tabel **Agenda reservasi**, diperbarui setiap lima detik, dengan tombol **Payment** pada layanan yang belum lunas dan tidak dibatalkan. Agenda mencakup tanggal terpilih serta tagihan tanggal sebelumnya. Reservasi baru dibuat melalui tabel alokasi terapis pada menu Reservasi.

**POS kasir** dan **Kas & Pembayaran** merupakan dua item menu utama yang terpisah. POS kasir berisi Agenda reservasi dan pembelian Gift Voucher; Kas & Pembayaran membuka pengelolaan sesi kas, saldo, dan mutasi. Masing-masing menu mengikuti izin aksesnya sendiri di Settings → Alokasi akses.

Detail reservasi menyediakan Jam Pelayanan dengan empat input **Datang, Cuci, Mulai, Selesai** dalam HH:MM (24 jam, WIB). Kolom yang belum dicatat disiapkan ke jam saat ini. Keempat atribut dapat disimpan langsung atau dikosongkan; tidak ada batas masa lalu/masa depan, urutan antarjam, jam operasional, atau bentrok pada pengubahan atribut jam. Tanggal mengikuti timestamp yang sudah ada atau tanggal reservasi. Simpan jam tidak mengubah status reservasi maupun slot alokasi. Setiap perubahan mencatat pelaku, waktu server yang sebenarnya, nilai sebelum/sesudah, dan daftar atribut yang berubah di Riwayat aktivitas. Tiga tahap operasional Datang/Mulai/Selesai tetap memiliki aturan status, kompetensi, kapasitas, serta durasi; Catat Cuci hanya merekam jam cuci. Empat timestamp terlihat pada detail, agenda, Customer, struk, CSV, dan backup.

Tombol **Beli Gift Voucher** membuka pembelian tersendiri: customer tersimpan atau baru, harga/nilai voucher yang dimasukkan manual dalam rupiah bulat positif, serta metode pembayaran. Nominal pembelian sama dengan nilai voucher. Sesi kas hari ini wajib terbuka; tunai memerlukan uang diserahkan yang cukup, sementara non-tunai memerlukan referensi dan konfirmasi bukti. Pembayaran dan kode unik `KGV-…` disimpan bersamaan, dengan request key untuk mencegah penerbitan ganda saat pengulangan permintaan. Struk voucher bisa dibuka kembali dari POS. Penjualan tercatat dalam profil Customer, penerimaan harian, laporan, CSV (kolom `type`/`voucher_code`), audit dan backup; pembayaran tunai menambah saldo kas yang diharapkan. Voucher tidak dihitung sebagai treatment atau komisi terapis. Kode voucher dan data pembelinya tidak ditambahkan ke snapshot Chat AI. Penukaran voucher, saldo parsial, kedaluwarsa, dan refund belum termasuk fitur pembelian ini.

## Kebijakan implementasi awal untuk ditinjau

Pada menu **Reservasi**, tarik slot kosong ke atas atau ke bawah dalam satu kolom terapis untuk membuka form reservasi. Pilihan 30/60/90/120 menit mengisi tanggal, jam mulai, terapis, jenis `reservasi`, dan durasi treatment. Klik satu slot atau fokuskan lalu tekan Enter untuk memilih 30 menit. Tombol **Reservasi baru** mengarahkan ke tabel. Jam yang sudah lewat pada hari ini (WIB) boleh dipilih dan disimpan; tanggal sebelum hari ini ditolak. Reservasi tanggal mendatang tetap tersedia. Pilihan ditolak jika melewati jadwal terisi, terapis nonaktif/libur, batas shift, atau jam tutup; pengecekan mencakup buffer kedatangan 15 menit. Lepas di luar kolom atau tekan Escape untuk membatalkan. Form memakai pemilih customer dan layanan yang sama dengan POS; penyimpanan memeriksa ulang kapasitas, kompetensi, dan alokasi terapis di dalam transaksi database.

- Tanpa pilihan terapis, reservasi menahan kapasitas kompeten dan penugasan dilakukan saat mulai pelayanan. Hari pembanding adalah hari terakhir hadir sebelum tanggal pelayanan, sesuai persetujuan pengguna.
- Giliran dipakai saat mulai. Urutan dapat disesuaikan melalui Operasional → Giliran terapis; setelah treatment dimulai, terapis terpilih berpindah ke urutan terakhir bila urutan manual dipakai. Tanpa urutan manual, aturan giliran sebelumnya tetap berlaku.
- Satu transaksi satu treatment, pelunasan penuh satu metode. Rombongan dan pembayaran sebagian belum tersedia.
- Catat Kehadiran hanya menampilkan terapis aktif. Akses pencatatan dan pengelolaan jadwal mengikuti tabel alokasi akses; waktu hadir memakai jam server. Pengecualian mengubah jam/hari masa depan; penugasan aktif perlu diselesaikan dahulu.
- Reservasi lewat toleransi tidak bisa langsung dimulai. Kebijakan no-show/reschedule/koreksi keuangan belum diotomatisasi.
- Non-tunai diperiksa manual oleh kasir dengan referensi bukti. Tidak terhubung bank/payment gateway.
- Owner dapat mencatat treatment selesai lebih awal dengan alasan.
- Kasir penutup dipilih saat buka kas. Sesi dapat ditutup meskipun masih ada treatment aktif atau tagihan belum dibayar, setelah pengguna mengonfirmasi penutupan; jumlah yang tersisa dan konfirmasi dicatat pada audit. Pembukaan sesi berikutnya tidak mensyaratkan penyelesaian treatment/tagihan lama. POS tetap menampilkan tagihan reservasi hari sebelumnya; pembayaran masuk ke tanggal pembayaran dan, untuk tunai, sesi kas hari ini. Alasan selisih uang fisik tetap wajib. Mutasi kas mengikuti akses Kelola pada Kas & pembayaran dan Penyesuaian kas.

## Add On jasa

Pada **Produk / Jasa**, pilih jenis **Jasa** lalu **Durasi jasa → Add On — tanpa durasi**. Tarif dan status aktif mengikuti cabang yang dipilih. Add On ditambahkan pada treatment utama saat membuat reservasi atau melalui **Catat pembayaran**, dengan jumlah masing-masing 1–99. Add On mengikuti terapis reservasi dan tidak menambah durasi treatment, buffer, atau alokasi jadwal; Add On tidak dapat dibuat sebagai reservasi tersendiri.

Harga/nama Add On disimpan sebagai rincian transaksi. Perubahan harga katalog berikutnya mempertahankan harga yang sudah tersimpan pada reservasi; item baru memakai tarif cabang saat ditambahkan. Add On dapat ditambah, diubah jumlahnya, atau dilepas sebelum pembayaran. Transaksi lunas tidak dapat diubah. Total pembayaran adalah harga treatment utama + total Add On − diskon. Dasar komisi terapis mencakup pembayaran bersih beserta Add On, tanpa menambah jumlah treatment. Rincian tersedia pada detail reservasi, struk, riwayat Customer, StaffComm, serta CSV. Perubahan Add On tercatat dalam Riwayat aktivitas.

Migrasi otomatis memperluas durasi jasa agar menerima `0` untuk Add On dan menambah `bookings.base_price`, `bookings.addons` (snapshot JSON), serta `bookings.addons_version`. `bookings.price` tetap menjadi subtotal keseluruhan sebelum diskon, sehingga laporan dan kas memakai total yang sama. Reservasi lama mendapat rincian Add On kosong tanpa perubahan nilai atau jadwal. Jalankan `backend/bin/database-info.php --initialize` dalam maintenance setelah backup saat update production.

## Data dan backup

Menu **Customer** tersedia untuk Owner, Manager, dan Kasir, mengikuti akses cabang. Pencarian mendukung nama dan nomor telepon, termasuk format `08…`/`+62…`. Profil menampilkan seluruh treatment/reservasi, harga, diskon, tagihan, pembayaran, dan terapis. Catatan khusus profil dan catatan per kunjungan memiliki log permanen: isi sebelum/sesudah, ID dan nama staff saat mengubah, waktu WIB, serta nomor revisi. Edit dari tab lama ditolak bila revisinya sudah berubah; catatan kosong dapat disimpan untuk menghapus isi dengan tetap menyimpan jejaknya. Isi catatan tidak dimasukkan ke audit umum atau snapshot Chat AI.

POS menyediakan pemilih customer tersimpan. Transaksi tanpa pilihan profil akan mencocokkan **nama dan nomor telepon yang sama dalam cabang yang sama**. Nama yang sama dengan nomor berbeda tidak digabung. Tanpa nomor telepon, pilih profil tersimpan secara eksplisit pada kunjungan berikutnya. Migrasi menautkan transaksi lama dengan aturan yang sama, mempertahankan snapshot nama/telepon transaksi, dan membuat backup `pre-customer-*.sqlite3` sebelum mengubah transaksi yang sudah ada. Profil lintas cabang tetap terpisah.

Nomor telepon yang diisi pada Customer, reservasi, dan pembelian Gift Voucher harus berformat `08…` untuk Indonesia atau `+kode negara…` untuk luar Indonesia. Format `+628…`/`628…` otomatis diubah menjadi `08…`; spasi dan pemisah nomor dirapikan. Nomor luar negeri tanpa `+` ditolak oleh form dan API. Nomor tetap opsional; identitas pencarian serta pemadanan WhatsApp memakai `phone_key` yang sama setelah perapian.

Database aktif mengikuti `DATABASE_URL`; pada konfigurasi MySQL lokal, data berada di database `presisi` pada server `localhost:3306`. File `backend/var/kamalaya.sqlite3` adalah sumber SQLite yang dipertahankan setelah migrasi. Backup dapat diunduh Owner dari Settings → Backup data. MySQL menghasilkan backup `.sql` dari snapshot InnoDB konsisten, mencakup skema, seluruh data, indeks, trigger, dan kredensial biner. Backup mengandung informasi bisnis, hash password, dan ciphertext kredensial integrasi. Simpan secara privat.

Untuk pemulihan MySQL, hentikan kedua server, simpan backup database aktif, impor file SQL ke database baru yang kosong, lalu arahkan `DATABASE_URL` ke database tersebut. Jalankan aplikasi kembali dan periksa login serta transaksi. Untuk SQLite, tempatkan backup pada lokasi file baru dan arahkan `DATABASE_PATH` ke sana dengan URL kosong. Kredensial DPAPI memerlukan akun Windows yang sama. Pemulihan pada mesin cabang lain belum diuji.

## Pengujian

```powershell
node backend/tests/integration.mjs
php backend/bin/console about
cd frontend
npm run build
```

Gunakan runtime Node 20.12+ yang sama dengan launcher. Tes integrasi memulai server Symfony pada port 14182, menggunakan database sementara, dan menghentikannya setelah selesai. Versi komisi personal dan lifecycle reservasi lolos 655 pemeriksaan HTTP, tujuh tes timeline/pemilihan waktu, pemeriksaan sintaks PHP, dan build produksi Next.js. Cakupan baru meliputi komisi per terapis, isolasi antar terapis, riwayat tanggal berlaku, penolakan perubahan komisi lewat master/Settings, migrasi tarif lama, kedatangan idempotent, penolakan timestamp dari client, urutan datang/mulai/selesai, akses role/cabang, serta seluruh pemeriksaan akun, voucher, kas, Customer, dan CSV sebelumnya.

Pengujian MySQL menggunakan `KAMALAYA_TEST_DATABASE_URL` yang menunjuk database kosong tersendiri di loopback. Mode HTTP: `node backend/tests/integration.mjs --mysql`. Pengujian migrasi: `php backend/tests/mysql.php`, dengan nama database berawalan `test_presisios_`. Suite migrasi membuat database sementara dengan akhiran `_restore` dan `_rollback`, sehingga akun uji memerlukan izin membuat/menghapus database uji tersebut. Mode HTTP juga mengizinkan awalan `presisios_test_` atau `kamalaya_test_`. Jangan menggunakan database `presisi` untuk pengujian: koneksi operasional ditolak oleh guard test, dan proses HTTP test tidak memuat `.env.local` produksi. Password database uji tetap ditempatkan dalam environment lokal.

Validasi migrasi MySQL pada 13 Desember 2026: 655 pemeriksaan HTTP pada MySQL dan 655 pada SQLite, 40 pemeriksaan migrasi/backup-restore/constraint/konkurensi/rollback, tujuh tes timeline, lint PHP, pemeriksaan kebutuhan platform Composer, serta build produksi Next.js lulus. Data operasional pada 30 tabel dibandingkan dengan snapshot sebelum aktivasi koneksi MySQL. Frontend dan bootstrap API melalui proxy Next.js juga diperiksa setelah aplikasi dijalankan kembali.

Mode `node backend/tests/integration.mjs --ui` mempertahankan database sementara setelah tes dan menjalankan frontend terpisah pada `http://localhost:14180`; Ctrl+C menghentikan server dan menghapus data uji. Browser diuji pada pembuatan terapis tanpa email/password, pergantian Peran yang menampilkan field kredensial, pembelian voucher manual Rp175.000/tunai Rp200.000 dengan kembalian Rp25.000 dan struk, serta Payment Rp130.000 pada reservasi berlangsung. Saldo kas hasil gabungan Rp305.000 dikonfirmasi melalui UI. Form voucher juga diperiksa pada lebar ponsel 390 px. Seluruh mutasi browser tersebut memakai database sementara, terpisah dari database operasional.

Pengujian browser memastikan halaman Kas & Pembayaran, perubahan komisi personal 40% ke 35% melalui StaffComm, tidak adanya field komisi di Edit pengguna, dan alur lengkap Datang → Mulai → Selesai hingga ketiga timestamp ditampilkan. Penyelesaian lebih awal memakai alasan pengecualian Owner pada fixture. Migrasi database operasional juga dibandingkan dengan snapshot dan seluruh nilai booking yang sudah ada tetap sama.

Pemeriksaan mencakup setup, login baru dan PBKDF2 lama, CSRF/origin, akses peran/cabang, kapasitas/kompetensi, reservasi tanpa bilik, pembayaran idempotent, diskon, selesai treatment, tutup kas, pembatalan, backup, CSV, pembatasan login, pembatalan sesi akun nonaktif, serta penyimpanan kredensial DPAPI. Browser diuji memakai database uji pada login, POS, perubahan durasi, simpan pengetahuan, menu owner, serta lebar desktop 1440 px dan ponsel 390 px. Seluruh 17 tabel hasil impor dibandingkan dengan sumber dan lolos integrity check.

## Batas versi ini

Ini versi lokal untuk uji operasional, belum semua keputusan terbuka FRD diselesaikan. Belum ada edit/reschedule booking, koreksi/refund, pemulihan akun lewat email, integrasi printer langsung, deployment internet, multi-cabang melalui jaringan, offline sync, marketing, pembukuan penuh, OKR, atau AI agent. Dashboard berisi data aktual yang dimasukkan, bukan demo. Penilaian visual browser, printer fisik, dan uji pengguna cabang masih diperlukan sebelum produksi.


## Chat AI dan Pengetahuan AI

Chat berada di kanan bawah setelah login. Owner mengelola konteks melalui menu Pengetahuan AI: judul, isi, akses owner/seluruh tim, serta aktif/nonaktif. Catatan disimpan di SQLite dan termasuk backup. Catatan tidak aktif tidak dikirim ke model.

Jalankan `powershell -ExecutionPolicy Bypass -File setup-ai.ps1` lalu masukkan API key pada prompt tersembunyi. Key disimpan pada environment user Windows, bukan browser/database. Buka terminal baru dan restart server. Model default `gpt-4.1-mini`, dapat diubah dengan environment `OPENAI_MODEL`. Status “dikonfigurasi” hanya menunjukkan key tersedia, bukan bukti koneksi berhasil.

Setiap chat mengirim snapshot yang diizinkan serta catatan aktif ke OpenAI Responses API, dengan `store=false`. Tetap berlaku kebijakan pemrosesan data penyedia; ini bukan model offline. Riwayat chat hanya berada di memori tab, dibersihkan pada logout/pergantian akun atau Chat baru. API berbayar terpisah. Password/hash dan kunci sesi tidak dikirim.

Owner mendapat snapshot cabang terpilih ditambah ringkasan seluruh waktu per cabang, 200 treatment terbaru, data tim, dan 100 sesi kas terbaru. Pegawai hanya mendapat snapshot sesuai aksesnya; catatan owner tidak dikirim. Snapshot bukan seluruh histori tanpa batas. Belum ada pencarian semantik dokumen, upload PDF, atau akses Obsidian otomatis; masukkan konteks lewat editor. AI baca saja, tanpa alat perubahan transaksi. Jawaban perlu diperiksa terhadap sumber sebelum menjadi keputusan bisnis.

Versi Symfony sudah diuji untuk penolakan akses menu privat, kondisi tanpa API key, dan aturan gate QC/PM. Panggilan model nyata dan layanan eksternal belum diuji pada migrasi ini.


## Content Studio — tambahan 1 November 2026

Menu khusus owner mengintegrasikan kebutuhan RANGKUMAN-PROYEK-KAMALAYA.md ke dashboard: brief Instagram Reels/TikTok, durasi 20/30/40 detik, gaya, tujuan, bukti riset, draft database, editor/revisi, unduhan teks, dan hasil lima tahap. Empat peran AI dijalankan sebagai panggilan model berurutan dengan konteks bersama, bukan empat proses agen otonom. Klik Jalankan tahap berikut untuk setiap tahap.

Urutan: Research → QC Research → Script Writer → QC Script → Project Manager. Menggunakan koneksi OpenAI yang sama dengan chat dan pengetahuan aktif. Tidak melakukan pencarian internet otomatis: owner memasukkan sumber, tanggal observasi dan bukti. Tidak ada publikasi, DM, atau iklan otomatis. Tidak menggunakan riwayat localStorage dari prototipe port 4173.

Kelulusan dihitung server dari nilai terendah QC Script dan PM per dimensi: total tertimbang minimal 9 sebelum pembulatan, tiap dimensi minimal 8, merek/akurasi minimal 9, lima gate harus true, bukti/alasan evaluasi terisi, dan evaluasi pass. Ini evaluasi AI atas bukti yang diberikan, bukan verifikasi kebenaran sumber independen. Owner menyetujui hanya versi berstatus ready. Edit membatalkan evaluasi sebelumnya dan mengulang dari riset, maksimal tiga revisi. Draft HOLD perlu direvisi. Tahap terputus karena restart menjadi HOLD.

Batas: belum ada collector tren, loop revisi otomatis, performance analytics, knowledge graph, animasi karakter dari prototipe, atau penilaian manusia per dimensi. Koneksi model langsung belum diuji tanpa API key; uji integrasi memakai jawaban stub. Dokumen sumber asli dan aplikasi prototipe tidak diubah.


## Integrasi API: Firecrawl, Apify, Bright Data

Owner dapat membuka menu Integrasi API untuk menambah, mengganti, atau menghapus key. Di Ubuntu/Linux, key dienkripsi melalui PHP OpenSSL AES-256-GCM sebelum disimpan pada kolom biner database. Siapkan `INTEGRATION_ENCRYPTION_KEY` satu kali memakai `php backend/bin/integration-key.php --initialize`; perintah `--check` memeriksa enkripsi tanpa menghubungi provider atau mencetak rahasia. Inisialisasi berulang mempertahankan kunci yang sudah valid. Cadangkan environment bersama database. Windows tetap mendukung credential DPAPI lama; bila kunci portabel dikonfigurasi, penyimpanan baru memakai format portabel. API hanya mengembalikan empat karakter terakhir dan status tersimpan; log audit hanya mencatat penyedia/aksi. Key tidak dimasukkan ke konteks AI dan database tetap diabaikan Git.

Fitur ini menyimpan kredensial saja: belum ada uji koneksi provider, collector scraping, atau pemakaian otomatis dalam Content Studio. Menghapus key lokal tidak mencabut key di provider. Backup memuat ciphertext terikat akun Windows; pada komputer/akun Windows lain key perlu dimasukkan ulang. Server harus tetap lokal; HTTPS dan peninjauan keamanan diperlukan sebelum deployment jaringan.

## Tema Warm Future — 13 November 2026

Dashboard mengikuti output/pdf/Kamalaya-Design-Guidelines-v1.0.md: krem, Heritage Brown, Deep Ink, copper, dan emas; Georgia untuk judul dan Arial untuk informasi. Logo PNG asli dipertahankan. Tema versi Next.js berada di `frontend/app/globals.css`, dan komponen dashboard berada di `frontend/app/dashboard.js`.

Ringkasan menampilkan persentase terapis melayani berdasarkan status aktual, terpisah dari filter tanggal pembayaran. Menu operasional diprioritaskan sebelum fitur AI. Tampilan mendukung ponsel, navigasi keyboard, dan reduced motion. 

Pengujian tema pada versi Next.js mencakup desktop/390 px, navigasi POS, pergantian durasi, serta menu owner Integrasi API dan Pengetahuan AI. Formulir simpan pengetahuan diuji menggunakan database terpisah.

## StaffComm — 27 November 2026

Secara default, menu StaffComm dan API `/api/hrd*` tersedia untuk Owner dan Manager. Owner dapat menyesuaikan akses role dari Settings → Alokasi akses. Owner dapat mengakses semua cabang, sedangkan Manager mengikuti cabang penugasannya. Owner membuat akun Manager dari Settings → Pengguna. Settings → Uang harian tersedia untuk kedua peran tersebut pada cabang yang diizinkan.

Perhitungan Komisi menyediakan periode tanggal dengan default bulan berjalan dalam WIB, selector terapis, ringkasan dan rincian treatment, kehadiran, serta denda. Dasar komisi adalah pembayaran setelah diskon untuk treatment selesai dan lunas, dikelompokkan menurut tanggal selesai. Tarif awal 25%, dengan pembulatan ke rupiah per treatment. Uang harian awal Rp25.000 dihitung sekali per tanggal hadir. Estimasi penerimaan adalah komisi ditambah uang harian dikurangi denda pada periode itu. Terapis dan kehadiran mengikuti penempatan cabang pegawai saat ini.

Komisi menjadi atribut personal terapis, dengan riwayat bertanggal pada `hrd_therapist_commissions` dan default 25%. StaffComm → Perhitungan Komisi → Komisi per terapis menyediakan Edit komisi dan riwayat masing-masing terapis. Hanya endpoint POST `/api/hrd/commissions` dengan akses Kelola komisi StaffComm yang dapat mengubahnya; form Tambah/Edit pengguna tidak menampilkan komisi dan endpoint master pengguna menolak atribut komisi. Tarif pada tanggal treatment selesai dipakai untuk perhitungan. Uang harian tetap per cabang dan mengikuti tanggal hadir. Pengaturan tanggal berlaku yang sama diperbarui saat disimpan kembali; tanggal lampau menghitung ulang estimasi sejak tanggal tersebut.

Migrasi membuat snapshot `pre-arrival-commission-*.sqlite3`, menambahkan timestamp kedatangan tanpa mengarang waktu untuk data lama, dan menyalin seluruh tarif komisi cabang yang sudah ada ke riwayat personal terapis yang bersangkutan. ID pengguna, kredensial, booking, dan transaksi keuangan tetap dipertahankan.

Pelanggaran & Denda mencatat pegawai cabang, tanggal kejadian, deskripsi, nominal termasuk nol, pembuat catatan, dan waktu pencatatan. Pengulangan permintaan simpan dengan request key yang sama menghasilkan satu catatan. Catatan denda memakai periode tanggal kejadian, terpisah dari tanggal pencatatan. Audit StaffComm disembunyikan dari kasir dan data StaffComm tidak dimasukkan ke snapshot AI.

Database lama dimigrasikan otomatis untuk menerima role manager. Sebelum perubahan constraint users, aplikasi membuat snapshot pre-hrd-*.sqlite3 di direktori database. Migrasi mempertahankan ID, hash password, dan foreign key. Tes integrasi mencakup migrasi database lama, isolasi role/cabang, batas periode, pembulatan uang, komisi personal menurut tanggal, serta pencegahan catatan denda ganda. Hasil terbaru lolos 655 pemeriksaan HTTP dan build Next.js.

## Alokasi akses dan penghapusan bilik

Settings → Alokasi akses menampilkan seluruh fitur × Owner/Manager/Kasir/Terapis/OB. Owner memilih Tanpa akses, Lihat, atau Kelola, lalu menyimpan satu tabel. Server memeriksa akses pada setiap permintaan; sesi yang sudah aktif ikut berubah tanpa login ulang. Navigasi dan tombol mengikuti izin terbaru melalui polling 5 detik. Tabel memakai revisi untuk menolak penyimpanan dari tab lama dan menyimpan jejak perubahan ke audit.

Akses Owner dan backup seluruh database tetap dilindungi agar administrasi tidak terkunci dan data lintas cabang tidak terbuka. Pengguna selain Owner tetap terbatas pada cabang penugasan; administrator pengguna tidak dapat mengubah Owner/akun sendiri atau membuat peran dengan akses lebih tinggi. Pengaturan komisi serta denda memerlukan akses StaffComm; penyesuaian kas memerlukan akses Kelola kas. Pilihan Lihat pada fitur yang hanya memiliki tampilan memberi fungsi yang sama dengan Kelola.

Pemilih, kolom, KPI, menu, pembersihan, dan pemeriksaan bentrok bilik dihapus. Reservasi baru memakai kapasitas serta jadwal terapis tanpa memerlukan bilik. Tabel dan atribut bilik lama hanya dipertahankan sebagai arsip historis, bukan alokasi aktif. Migrasi membuat snapshot pre-no-room-*.sqlite3 sebelum melonggarkan constraint room_id dan mempertahankan ID, pembayaran, catatan, indeks serta relasi booking lama. Endpoint kesiapan bilik mengembalikan 410; pengaturan bilik tidak tersedia.

Catat Kehadiran hanya memuat terapis aktif dan API juga menolak role lain. Pengujian terbaru mencakup grant/revoke pada sesi aktif, akses lihat yang menolak mutasi, konflik revisi tabel akses, proteksi Owner, cabang, serta dua terapis yang dipesan bersamaan tanpa bilik.

## Produk / Jasa, kompetensi, dan giliran manual

Menu Jadwal Saya beserta izin dan data pribadinya telah dihapus. Pengaturan jadwal tim tetap melalui Jadwal & tim.

Produk / Jasa menjadi menu utama pengganti pengaturan tarif. Mendukung tambah, edit, hapus, pencarian nama, filter jenis, harga, status aktif, dan durasi jasa 30/60/90/120 menit. Produk tidak memerlukan durasi atau terapis. Identitas item digunakan bersama, sedangkan harga dan penawarannya diatur per cabang melalui pemilih cabang di bagian atas. Hak akses menggunakan izin catalog yang sudah ada, sehingga pengaturan role sebelumnya tetap berlaku. Penjualan produk fisik dan stok tidak ditambahkan dalam perubahan katalog ini.

Penghapusan mengarsipkan penawaran pada cabang terpilih agar tidak dapat dipakai untuk reservasi baru di cabang tersebut. Booking lama menyimpan nama, durasi, dan harga saat dibuat. Assignment memakai ID jasa yang stabil, sehingga penggantian nama tidak menghilangkan kompetensi. Nama dan durasi yang sudah tercatat pada arsip tetap dilindungi dari duplikasi.

Jadwal & tim → Assignment jasa terapis menampilkan setiap terapis aktif dan daftar jasa per durasi. Tombol Atur jasa mengubah kompetensi tanpa membuka profil pengguna atau komisi. Form pengguna juga memakai daftar jasa dinamis. Reservasi menyaring pilihan terapis berdasarkan jasa/durasi; server memeriksa kembali kompetensi, shift, kapasitas, dan bentrok. Penghapusan assignment ditolak bila akan membuat reservasi aktif kehilangan kapasitas kompeten. Perubahan menggunakan revisi dan audit.

Operasional → Giliran terapis mendukung drag and drop melalui pegangan, tombol naik/turun, dan tombol panah keyboard pada pegangan. Urutan tersimpan otomatis per cabang dan tanggal, dipakai untuk penugasan otomatis, dan memindahkan terapis ke akhir setelah Mulai. Terapis yang tidak hadir, libur, beristirahat, sibuk, atau tidak memiliki kompetensi tetap dilewati. Tanggal lampau tidak dapat diubah. Pembaruan dari tab lama ditolak berdasarkan revisi dan kelengkapan daftar terapis aktif.

Settings → Alokasi akses mencakup Urutan giliran terapis dan Assignment jasa terapis. Default Kelola giliran untuk Owner/Kasir; default Kelola assignment jasa untuk Owner/Manager/Kasir. Batas cabang dan validasi API tetap berlaku. Sebelum migrasi katalog, aplikasi membuat snapshot pre-catalog-queue-*.sqlite3, menyalin kompetensi nama lama ke ID setiap varian jasa, dan mempertahankan transaksi serta relasi historis.

Validasi katalog/giliran: 655 pemeriksaan HTTP Symfony dan empat pemeriksaan melalui proxy Next.js (total 659), tujuh tes timeline, lint PHP, dan build produksi. Respons JSON di atas 64 KiB diuji melalui proxy; respons backend dibaca lengkap sebelum dikirim agar tidak tersendat pada streaming. Browser pada database terpisah menguji drag and drop beserta persistensi setelah reload, tambah/edit produk, tambah jasa, assignment kompetensi, penyaringan terapis dan penyimpanan reservasi jasa baru. Tidak ada data contoh yang ditambahkan ke database operasional.




## Inventory supplies cabang dan edit jam reservasi

Nama maupun baris supply dapat diklik untuk membuka modal Pergerakan stok dengan grafik saldo akhir harian selama 30 tanggal terakhir, termasuk hari ini dalam WIB. Ringkasan menampilkan saldo awal, total masuk/keluar 30 hari, dan saldo saat ini. Penunjuk tanggal mendukung mouse, sentuhan, dan keyboard; rincian tanggal terpilih menampilkan masuk, keluar, serta saldo akhir. Tabel 30 tanggal tersedia sebagai alternatif pembacaan grafik. Grafik diperbarui setiap lima detik dan memakai periode tetap 30 hari terlepas dari filter riwayat.

Endpoint GET `/api/inventory/items/{id}/trend?branch={id}` mengikuti akses Lihat Inventory dan batas cabang yang sama. Saldo awal mencakup seluruh transaksi sebelum jendela grafik; hari tanpa pergerakan membawa saldo sebelumnya. Agregasi menggunakan satu query dan tidak dibatasi pagination ledger. Tidak ada perubahan skema atau data operasional. Validasi grafik: 21 pemeriksaan perhitungan, presisi quantity, tanggal, dan akses; 10 pemeriksaan HTTP MySQL/proxy; lint PHP dan build produksi lulus. Browser kasir pada database terpisah memverifikasi pembukaan modal, tombol Edit yang tetap terpisah, grafik saldo, penelusuran tanggal dengan keyboard, 30 baris data harian, dan item tanpa transaksi.

Inventory menampilkan supplies, satuan, saldo saat ini, quantity masuk/keluar pada periode terpilih, serta riwayat bertanggal dengan PIC kasir. Setiap supply terikat pada satu cabang. Quantity mendukung tiga angka desimal dengan penyimpanan bilangan bulat seperseribu satuan. PIC wajib merupakan kasir aktif dari cabang tersebut; nama PIC, nama supply, dan satuan disimpan sebagai snapshot riwayat. Satuan tidak dapat diganti setelah ada pergerakan stok. Saldo negatif, termasuk akibat pengeluaran bertanggal mundur yang mengurangi saldo hari berikutnya, ditolak. Request key mencegah pencatatan ganda. Pencatatan stok merupakan ledger tambah-saja melalui API; koreksi dicatat sebagai pergerakan baru dengan catatan.

Default akses Inventory adalah Kelola bagi Owner, Manager, dan Kasir. Akses dapat disesuaikan dari Settings → Alokasi akses. Data cabang lain tetap ditolak oleh API bagi non-Owner. Periode riwayat default bulan berjalan, saldo mencakup seluruh riwayat, dan data halaman dimuat ulang setiap lima detik. Supplies ini dikelola tersendiri dari penjualan produk di POS; tidak ada pengurangan stok otomatis dari reservasi.

Detail transaksi menyediakan input Datang, Cuci, Mulai, Selesai dalam HH:MM (24 jam, WIB), serta selector Alokasi terapis pada form yang sama. Empat digit otomatis diberi titik dua. Tombol Simpan perubahan menyimpan jam dan perubahan terapis secara atomik bila keduanya diedit; jika hanya terapis yang berubah, jam tidak ikut dicatat atau ditimpa. Jam baru dapat dicatat sebelum tahapan operasional dijalankan dan tetap tidak mengubah status atau slot reservasi. Izin edit jam mengikuti Edit jam transaksi reservasi; perubahan terapis mengikuti Kelola reservasi. Konflik detail lama ditolak agar perubahan staff lain tidak tertimpa. Setiap perubahan dicatat di audit.

Pilihan terapis mengikuti kompetensi jasa, status aktif, dan cabang reservasi. Reservasi menunggu/berlangsung memeriksa jadwal kerja dan bentrok alokasi; penggantian saat berlangsung memerlukan kehadiran serta ketersediaan terapis pengganti. Giliran terapis mengikuti penggantian yang sedang berlangsung. Reservasi menunggu dapat kembali ke Giliran otomatis. Penggantian pada transaksi selesai memperbaiki pencatatan terapis dan dasar perhitungan komisi, dengan log sebelum/sesudah. Data status, harga, pembayaran, dan empat jam tidak diubah oleh penggantian terapis saja.

Kolom nullable `bookings.wash_at` ditambahkan otomatis tanpa mengisi waktu fiktif pada reservasi lama. Impor database lama tanpa kolom ini tetap didukung dengan nilai NULL. Backup sebelum perubahan Cuci/alokasi tersedia di `backend/var/pre-wash-therapist-*.sql`.

Validasi Cuci/alokasi: 844 pemeriksaan HTTP pada SQLite dan MySQL, 848 termasuk proxy Next.js, 46 pemeriksaan migrasi/backup-restore, 24 pemeriksaan impor price list, sembilan tes timeline, lint PHP, dan build produksi lulus. Browser kasir pada database uji memverifikasi format 2359 menjadi 23:59, penyimpanan bersama jam masa depan dan terapis pengganti, serta nilai yang tetap tersimpan setelah detail dibuka kembali. Audit mencatat dua perubahan dengan pelaku kasir, waktu pencatatan aktual, dan nilai sebelum/sesudah. Perbandingan backup membuktikan seluruh 32 tabel lama beserta 538 barisnya tetap utuh; 51 varian jasa aktif dipertahankan. Semua mutasi pengujian memakai database terpisah yang dibersihkan setelah pengujian.

Skema runtime ditambah `inventory_items` dan `inventory_movements` (total 32 tabel), dengan inisialisasi tambahan yang aman untuk database MySQL yang sudah ada. Backup SQL dan transfer antar database mencakup kedua tabel; sumber SQLite lama dengan 30 tabel tetap dapat diimpor bila inventory tujuan masih kosong. Snapshot MySQL sebelum perubahan tersedia di `backend/var/pre-inventory-times-*.sql`.

Validasi Inventory/jam: 776 pemeriksaan HTTP pada SQLite dan MySQL, 780 termasuk proxy Next.js, 42 pemeriksaan migrasi/backup-restore, tujuh tes timeline, lint PHP, dan build produksi lulus. UI kasir diuji pada tambah supply, masuk 5 botol dan keluar 1 botol dengan saldo 4, PIC kasir, input empat digit menjadi HH:MM, koreksi jam tersimpan setelah detail dibuka kembali, serta default jam pada atribut yang belum tercatat. Seluruh mutasi uji memakai database tersendiri. Perbandingan terhadap backup MySQL sebelum perubahan membuktikan seluruh 30 tabel lama beserta 346 barisnya tetap sama; kedua tabel Inventory operasional mulai dalam keadaan kosong.
