# WhatsApp per cabang

Setiap cabang memiliki satu koneksi Baileys, status, sesi login, dan arsip pesan tersendiri. Pesan masuk dicocokkan berdasarkan nomor pengirim; pesan keluar berdasarkan nomor penerima, pada cabang yang sama. Fitur menyimpan pesan yang dikirim dari ponsel/perangkat tertaut nomor cabang dan diterima melalui Baileys. Pengiriman tetap dilakukan melalui WhatsApp; dashboard menyediakan arsip serta pelacakan.

## Menghubungkan nomor

1. Jalankan aplikasi dengan `start.ps1`, kemudian masuk sebagai Owner atau Manager.
2. Pilih cabang, buka **WhatsApp**, lalu klik **Hubungkan WhatsApp**.
3. Pada ponsel nomor cabang tersebut, buka **WhatsApp → Perangkat tertaut → Tautkan perangkat**, lalu scan QR yang muncul pada dashboard.
4. Tunggu status **Terhubung**. Ulangi untuk cabang lain menggunakan nomor cabang tersebut.

QR diperbarui otomatis dan hanya diberikan kepada pengguna dengan izin **Kelola koneksi WhatsApp**. Nomor, nama akun, waktu koneksi, dan waktu pesan terakhir tersedia pada kartu koneksi. **Jeda koneksi** menghentikan pembacaan tanpa menghapus sesi; **Hubungkan WhatsApp** dapat melanjutkannya. **Putuskan perangkat** mengeluarkan sesi, lalu menghapus kredensial sesi lokal. Kedua tindakan tersebut mempertahankan pesan yang sudah tersimpan. Perintah diproses worker; ketika layanan belum aktif, dashboard menampilkan petunjuk untuk menjalankan ulang aplikasi.

**Hapus riwayat chat** hanya tersedia untuk **Owner**, pada cabang yang sedang dipilih. Ketik `HAPUS` lalu klik **Hapus permanen** untuk menghapus seluruh pesan masuk/keluar beserta payload dan lampiran tersimpan di cabang tersebut. Data Customer, pemetaan kontak, koneksi, dan kredensial tetap tersimpan. Tindakan dicatat di Riwayat aktivitas dengan Owner, cabang, jumlah pesan, dan waktu penghapusan. Batas waktu arsip mencegah history/antrean lama dimasukkan kembali; pesan baru setelah penghapusan tetap dicatat. Akses ini tidak dapat dialihkan kepada role lain melalui izin WhatsApp biasa.

Setiap pesan di halaman WhatsApp memiliki tombol **Remove** untuk **Owner**. Klik Remove, lalu **Hapus pesan ini** untuk menghapus isi, payload mentah, dan lampiran pesan tersebut dari arsip Kamalaya. Pesan hilang dari inbox, pencarian, percakapan Customer, cursor, dan unduhan. Identitas teknis minimal dengan `deleted_at` dipertahankan agar pesan yang sama tidak masuk kembali melalui history, alias PN/LID, atau antrean lama; isinya tidak dapat dipulihkan melalui aplikasi. Penghapusan tidak menghapus pesan pada ponsel/WhatsApp dan tidak memengaruhi pesan lain, data Customer, atau koneksi. Audit hanya mencatat ID pesan, jenis, arah, Owner, cabang, dan waktu. Manager maupun role lain tetap ditolak oleh API meskipun diberi akses Kelola WhatsApp.

## Pesan dan Customer

Arsip menyimpan pesan masuk dan keluar: pesan pribadi, broadcast/status, dan channel yang tersedia melalui WhatsApp. **Pesan grup WhatsApp diabaikan pada kedua arah**, termasuk teks, lampiran, edit, reaksi, serta sinkronisasi riwayat grup. Baileys dikonfigurasi untuk mengabaikan JID grup; pemeriksaan yang sama berlaku sebelum pencarian pengirim/penerima, antrean disk, dan penyimpanan database. Antrean grup dari versi sebelumnya dibuang saat diproses ulang. Pesan grup lama dikecualikan dari inbox, pencarian, riwayat Customer, unduhan, dan antrean lampiran; perubahan ini tidak menghapus record lama secara permanen.

Pesan keluar ditandai **Keluar**, dengan nomor pengirim cabang dan nomor penerima. Riwayat Customer memuat pesan masuk serta balasannya. Nomor cabang tidak dipakai sebagai nomor Customer untuk pesan keluar. Identitas LID penerima yang belum diketahui menunggu pemetaan nomor resmi WhatsApp. Riwayat awal kedua arah diimpor sejauh disediakan WhatsApp; fitur ini tidak menjamin seluruh pesan lama atau pesan yang sudah hilang dapat dipulihkan.

Pesan bertipe **`protocolMessage` dan `stub` diabaikan**, baik masuk maupun keluar, live maupun history, termasuk pesan yang dibungkus ephemeral. Filter berlaku sebelum antrean disk dan penyimpanan SQL; antrean lama dengan tipe tersebut dibuang saat diproses. Record historis bertipe tersebut juga dikecualikan dari API dan unduhan. Bila placeholder kemudian diterima sebagai pesan lengkap, isi pesan lengkap tetap dapat disimpan.

Pesan ditampilkan berdasarkan waktu kirim WIB, dengan pencarian nama/nomor Customer/isi, filter jenis percakapan, filter **Arah pesan: Masuk & keluar / Masuk / Keluar**, dan halaman **Pesan lebih lama**. Pesan terbaru diperbarui setiap lima detik; status dan QR setiap tiga detik ketika halaman terlihat. Teks, caption, kontak, lokasi, reaksi, polling, jenis pesan, identitas pengirim, nomor penerima, waktu kirim/terima, serta payload yang telah disaring sesuai kebijakan lampiran disimpan dalam database. Jenis yang belum didukung tetap memiliki data pesan dan penanda pada inbox. Pembaruan isi pesan dicatat sebagai entri tersendiri.

Nomor `08…` dan `+62…` dipadankan dengan format normalisasi Customer. Identitas LID dipadankan hanya setelah WhatsApp menyediakan hubungan LID dengan nomor telepon; angka dalam LID tidak dianggap sebagai nomor customer. Pemadanan mengikuti nomor customer saat ini, sehingga pesan lama juga tersambung ketika profil customer baru ditambahkan. Jika satu nomor digunakan beberapa profil dalam cabang yang sama, semua tautan ditampilkan tanpa menggabungkan profil.

Klik nama customer pada pesan untuk membuka profil dengan URL `?branch=<id>&customer=<id>`. Profil juga menampilkan **Pesan WhatsApp customer**, terpisah dari riwayat kunjungan. Tautan dan pencarian nama customer memerlukan izin Customer; izin WhatsApp saja tidak memberikan akses profil Customer.

Pada profil Customer, percakapan memakai balon ringkas: pesan masuk di kiri dan pesan keluar di kanan, dengan timestamp langsung diikuti isi pesan dalam balon yang sama. Nama/nomor berulang, badge jenis/arah, dan tautan profil tidak ditampilkan pada setiap balon. Lampiran tetap tersedia di balonnya. Pesan diurutkan berdasarkan timestamp dari terbaru ke terlama, dengan pesan terbaru di bagian paling atas. Percakapan dibuka dari bagian atas. Build produksi dan pemeriksaan browser pada database terpisah memverifikasi kedua alignment, urutan timestamp, teks multiline, serta pembungkusan teks panjang tanpa scroll horizontal.

**File gambar dan video tidak diunduh atau disimpan ke database.** Aturan ini berlaku pada pesan masuk/keluar, history, video note, stiker gambar, serta gambar/video yang dikirim sebagai dokumen berdasarkan tipe pesan, MIME, atau ekstensi file. Caption, timestamp, arah pesan, jenis, nama file, ukuran, dan hubungan Customer tetap dicatat; `media_status=not_stored` menampilkan keterangan **File gambar/video tidak disimpan.** Thumbnail/preview juga dihilangkan sebelum antrean disk dan penyimpanan payload mentah. Envelope gambar/video hanya memuat metadata, tanpa isi file, thumbnail, media key, maupun URL unduhnya.

Audio dan dokumen lain seperti PDF tetap diunduh ke database jika tersedia dari WhatsApp. Batas default setiap file yang diizinkan adalah **25 MiB**; `WHATSAPP_MAX_MEDIA_MB` pada environment worker dapat mengatur 1–100 MiB. Lampiran yang terlalu besar atau gagal diunduh tetap meninggalkan isi serta metadata pesan. Unduhan tersedia melalui endpoint berautentikasi dengan pemeriksaan cabang. File disimpan dalam potongan biner agar tetap bekerja pada konfigurasi `max_allowed_packet` MySQL yang kecil. Kebijakan berlaku untuk penerimaan baru dan antrean yang belum diunduh; file lama yang sudah tersimpan tidak dihapus otomatis.

## Izin akses

| Fitur pada Settings → Alokasi akses | Default |
| --- | --- |
| WhatsApp | Owner, Manager, dan Kasir dapat membaca pesan cabang yang diizinkan |
| Kelola koneksi WhatsApp | Owner dan Manager dapat menghubungkan, melihat QR, menjeda, dan memutuskan perangkat |

Owner dapat berpindah cabang; Manager/Kasir mengikuti cabang akunnya. Role Terapis tidak mendapat akses default. Kedua izin dapat disesuaikan melalui tabel akses. Akses ke pesan mentah maupun kredensial sesi tidak disediakan oleh API. Isi pesan tidak dimasukkan ke snapshot Chat AI atau audit umum; audit mencatat perintah koneksi beserta pelakunya.

## Menjalankan dan memulihkan

- Gunakan MySQL/MariaDB dan Node.js **20.12+**; runtime Node 24 pada komputer ini sudah sesuai. `install.ps1` menjalankan instalasi dependency worker, sedangkan `start.ps1` menjalankan Symfony, Next.js, dan worker `whatsapp/src/worker.mjs`. Menutup launcher menghentikan layanan tersebut.
- Worker memakai `DATABASE_URL` yang sama dengan backend, membaca `backend/.env.local`, serta tidak membuka koneksi WhatsApp sebelum diminta melalui dashboard. Database SQLite/PostgreSQL dapat menyimpan skema dan membaca hasil transfer, tetapi koneksi Baileys pada implementasi ini memerlukan MySQL/MariaDB.
- Hanya satu worker diizinkan untuk setiap database melalui MySQL advisory lock. Koneksi terputus sementara dicoba kembali secara otomatis. Session dan Signal keys tersimpan terenkripsi di database; tidak ada folder auth berisi JSON plaintext.
- Direktori privat default adalah `backend/var/whatsapp/`, dapat diganti dengan `WHATSAPP_DATA_DIR`. Pada Windows, master key dilindungi DPAPI untuk akun Windows yang menjalankan aplikasi. Cadangkan direktori ini bersama backup SQL, khususnya `master-key.dpapi`. Pemulihan master key memerlukan akun Windows yang sesuai. Jika key tidak dapat dipulihkan pada mesin/akun lain, putuskan perangkat lalu hubungkan dan scan ulang; pesan bisnis yang sudah tersimpan tetap dapat dibaca.
- Payload yang sudah diterima ditulis ke antrean disk terenkripsi sebelum masuk database. Worker melanjutkan antrean setelah gangguan database/restart. ID pesan dan alias nomor mencegah duplikasi history/live; placeholder yang kemudian berhasil didekripsi ditingkatkan menjadi isi pesan lengkap. Pesan yang belum pernah diterima layanan tetap mengikuti mekanisme history WhatsApp.
- Log proses ada di `backend/var/whatsapp.log` dan `whatsapp-error.log`. Log aplikasi worker tidak mencetak isi pesan, QR, nomor customer, password database, atau auth keys. Health file digunakan dashboard untuk mendeteksi worker yang berhenti.

Migrasi otomatis menambah lima tabel: `whatsapp_accounts`, `whatsapp_auth`, `whatsapp_contacts`, `whatsapp_messages`, dan `whatsapp_message_parts`, sehingga total skema menjadi 40 tabel. Backup SQL dan transfer database menyertakan kelimanya, termasuk data biner auth/media. Penghapusan cabang permanen ikut menghapus seluruh data WhatsApp cabang tersebut dan menutup koneksinya. Event terlambat atau antrean dari sesi yang sudah dihapus tidak dapat membuat data cabang kembali.

## API

| Metode dan rute | Fungsi |
| --- | --- |
| `GET /api/whatsapp?branch=<id>` | Status koneksi dan QR untuk pengguna yang berhak |
| `POST /api/whatsapp` | `{branch_id, action: connect/pause/logout, version}` dengan session dan CSRF |
| `POST /api/whatsapp/clear-history` | Owner saja: `{branch_id, version, confirmation: "HAPUS"}` menghapus arsip cabang tanpa memutuskan sesi |
| `POST /api/whatsapp/messages/<id>/remove` | Owner saja: `{branch_id, confirmation: "HAPUS"}` menghapus isi/lampiran satu pesan dan mencegah replay |
| `GET /api/whatsapp/messages?branch=<id>&q=…&kind=…&direction=…&customer=…&before=…` | Arsip 50 pesan, filter arah incoming/outgoing, pemadanan customer, dan cursor |
| `GET /api/whatsapp/messages/<id>/media` | Unduhan lampiran dengan autentikasi dan pemeriksaan cabang |

Setiap perintah koneksi memakai revisi optimistis; epoch melindungi auth/status dari event sesi lama. Instance key acak melindungi data apabila ID akun/cabang digunakan ulang setelah penghapusan. Penulisan database memakai pengunci transaksi yang sama dengan operasi cabang agar penghapusan dan event worker tidak beradu.

Migrasi 16 Desember menambah `whatsapp_messages.direction` dengan default `incoming`, sehingga pesan lama tetap terbaca sebagai pesan masuk. Pesan baru memakai `incoming` atau `outgoing`; API mengembalikan `contact_phone` sebagai nomor Customer yang sesuai arah. Untuk pesan keluar, `sender_jid` menggunakan penanda stabil `self` pada akun tersebut; nomor/nama pengirim disimpan terpisah dan envelope asli dipertahankan. Penanda ini menjaga ID pesan masuk dan keluar tetap terpisah serta konsisten pada berbagai perangkat dan alias PN/LID. Backup dan transfer menyertakan arah pesan; sumber lama tanpa kolom tersebut diimpor sebagai incoming, dengan pemeriksaan agar data keluar tidak hilang saat dibandingkan.

Pengosongan arsip oleh administrator dapat mencatat batas waktu pada `whatsapp_accounts.messages_cleared_at`. Pesan dengan waktu kirim sampai batas tersebut diabaikan, termasuk history dan antrean lama, agar arsip yang sudah dibersihkan tidak terisi kembali saat tersambung ulang. Pesan baru setelah batas waktu tetap disimpan pada kedua arah. Kolom ini ditambahkan otomatis dengan nilai awal kosong dan disertakan dalam backup/transfer database. Pengosongan arsip mempertahankan Customer, akun cabang, pemetaan kontak, dan kredensial koneksi.

Auth terenkripsi yang besar diekspor melalui beberapa perintah SQL kecil dan variabel sesi, agar representasi hex tidak melampaui `max_allowed_packet` MySQL. Pemulihan diuji memakai auth lebih dari 600 KiB, media lebih dari 1 MiB, serta salinan data operasional pada database terpisah. Tidak perlu menaikkan batas paket server untuk backup tersebut.

Validasi implementasi awal 15 Desember 2026: 37 pemeriksaan SQLite dan 43 MySQL untuk layanan WhatsApp; 16 tes Node untuk normalisasi, enkripsi, spool, Signal keys, alias, event, lampiran, serta isolasi sesi; 57 pemeriksaan transfer/backup/pemulihan MySQL; 29 pemeriksaan impor price list; 1.010 pemeriksaan HTTP Symfony dan 1.015 termasuk proxy Next.js. Build produksi lulus. Perbandingan seluruh kolom memastikan 35 tabel lama dengan 700 baris tetap utuh setelah migrasi operasional. Browser pada database terpisah memeriksa pencarian nomor, dua tautan customer yang memakai nomor sama, profil beserta riwayat, dan QR PNG 360 × 360 dari koneksi Baileys asli. Tidak ada ponsel atau akun WhatsApp operasional yang dipasangkan dalam pengujian. PostgreSQL server tidak diuji pada perubahan ini.

Validasi pengecualian grup: 18 tes Node, 39 pemeriksaan layanan SQLite, 45 pemeriksaan MySQL, lint PHP, dan build produksi lulus. Cakupan meliputi pesan live/history, edit, reaksi, lampiran, antrean grup lama, serta pengecualian pesan grup pada inbox, pencarian, profil Customer, cursor, dan unduhan. Pesan pribadi dan pemadanan Customer tetap diuji.

Implementasi menggunakan [`@whiskeysockets/baileys` 7.2.2](https://github.com/WhiskeySockets/Baileys). [Dokumentasi Baileys](https://baileys.wiki/) menjelaskan event koneksi, auth, pesan, dan history yang mendasarinya.

Validasi penyimpanan pesan keluar 16 Desember 2026: 21 tes Node, 53 pemeriksaan layanan SQLite, 59 MySQL, 61 pemeriksaan transfer/backup/pemulihan MySQL, 1.017 pemeriksaan HTTP Symfony dan 1.022 termasuk proxy Next.js; build produksi lulus. Browser pada database terpisah memeriksa label arah, filter Keluar, identitas penerima, tautan profil, serta riwayat Customer berisi pesan masuk dan balasan. Tidak ada pesan yang dikirim ke kontak nyata untuk pengujian. Semua kolom pada backup 40 tabel dengan 35.591 baris dipulihkan dan dibandingkan secara identik pada database uji. Data pesan/bisnis lama dipertahankan saat menambah kolom arah; heartbeat dan kredensial sesi sempat diperbarui oleh worker lama sebelum dihentikan.

Validasi kebijakan lampiran: 24 tes Node lulus. Cakupan memeriksa kedua arah serta live/history, thumbnail di kutipan pesan, file visual yang dikirim sebagai dokumen, antrean lama, penolakan penyimpanan biner langsung, dan larangan pemanggilan downloader untuk gambar/video. Timestamp Protobuf dipertahankan, pesan sumber tidak dimutasi, serta kunci/file PDF dan audio tetap dapat diproses.
