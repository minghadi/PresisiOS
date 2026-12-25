# Import Customer dari Google Contacts

1. Di Google Contacts, ekspor kontak dengan format **Google CSV**. Ikuti [petunjuk ekspor Google Contacts](https://support.google.com/contacts/answer/7199294?hl=id).
2. Pilih cabang tujuan di aplikasi, buka **Customer → Import Google CSV**, lalu pilih file `.csv`.
3. Klik **Pratinjau file**. Periksa jumlah kontak baru, duplikat, dan baris tidak valid. Gunakan filter serta halaman tabel untuk melihat keterangan per baris.
4. Centang konfirmasi cabang tujuan, lalu klik **Impor … customer**. Hasil akhir menampilkan jumlah kontak yang berhasil ditambahkan.

File harus berupa UTF-8, dengan atau tanpa BOM, maksimal 2 MB dan 5.000 kontak. CSV berkoma, teks berpetik, koma di dalam catatan, dan catatan beberapa baris didukung. Format Outlook CSV dan vCard tidak didukung.

| Kolom Google CSV | Tujuan di Customer |
| --- | --- |
| `Name` pada format lama, atau gabungan `First Name`, `Middle Name`, `Last Name` | Nama customer, maksimal 160 karakter |
| `Given Name`, `Additional Name`, `Family Name` pada format lama | Dipakai jika `Name` kosong |
| `Phone 1 - Value`, `Phone 2 - Value`, dan seterusnya | Nomor valid pertama menjadi nomor utama; nomor valid berikutnya disimpan dalam catatan |
| `Notes` | Catatan profil customer, dicatat bersama nama staff, timestamp, dan revisi |
| Email, alamat, label, dan kolom lain | Diabaikan |

Header format modern mengikuti [referensi kolom Google Contacts](https://support.google.com/contacts/answer/15147365?hl=en). Nama dapat memakai prefix/suffix jika kolomnya tersedia. Label nomor seperti `Mobile` tidak dijadikan nomor. Nomor ganda dalam satu sel yang dipisahkan `:::` juga dapat dibaca.

`+62 812…` atau `62812…` menjadi `0812…`; format Indonesia yang tersimpan tetap diawali `08`. Nomor luar Indonesia harus memiliki kode negara dengan `+`. Awalan `00` dapat dinormalisasi ke `+`. Nomor yang berubah menjadi notasi ilmiah, nomor tidak valid, dan kontak tanpa nomor valid ditampilkan sebagai tidak valid. Bila nomor pertama tidak valid tetapi nomor lain valid, nomor valid pertama dipakai disertai keterangan. Nomor tambahan pada catatan tidak menjadi nomor utama untuk pencarian/pencocokan WhatsApp.

Duplikat memakai kombinasi nama dan nomor utama yang dinormalisasi, khusus pada cabang tujuan. Customer lama beserta catatannya tidak ditimpa. Orang berbeda yang memakai nomor telepon keluarga yang sama tidak digabungkan. Kontak duplikat dalam file maupun yang sudah tersimpan dilewati, sehingga impor ulang tidak menggandakan customer atau log catatan.

Catatan beserta nomor tambahan dibatasi 4.000 karakter. Baris yang melewati batas dilaporkan, bukan dipotong otomatis. Baris tidak valid dilewati saat impor; perbaiki CSV lalu lakukan pratinjau ulang bila ingin memasukkannya.

Upload dan konfirmasi memerlukan izin **Kelola Customer** dan mengikuti cabang pengguna. Pratinjau tidak menyimpan customer. Saat konfirmasi, server memeriksa ulang file, cabang, dan duplikat; semua penambahan serta log catatan berada dalam satu transaksi. Kegagalan penyimpanan membatalkan perubahan transaksi itu. Audit umum menyimpan nama file, hash, pelaku, cabang, dan jumlah hasil, tanpa isi kontak atau catatan. File CSV tidak disimpan sebagai berkas di server atau dikirim ke Google.
