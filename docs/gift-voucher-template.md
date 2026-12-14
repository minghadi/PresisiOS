# Gift Voucher - template biru batu spa

Desain mengikuti referensi pengguna `245338-100rb.png`: latar bokeh biru dan batu spa, logo bulat, nominal besar, panel syarat dan ketentuan, kotak kode serta tanggal berlaku. Area kertas putih di bawah referensi tidak termasuk gambar voucher yang diunduh.

Nominal, kode, masa berlaku, dan cabang digambar sebagai teks dinamis oleh `backend/src/GiftVoucher.php`. Nama pembeli dan label Dibeli oleh tidak masuk ke dalam gambar. Identitas pembeli tetap ada pada transaksi dan struk kasir. Ketentuan pada gambar disalin dari referensi; perubahan ini tidak menambahkan mekanisme penukaran voucher.

Kontak Jl. Raya Jemursari 327 dan 0813 2834 1934 berasal dari referensi dan ditampilkan untuk cabang Surabaya/Jemursari. Cabang lain memakai nama cabang tanpa menyalin alamat Surabaya.

## Aset

- `frontend/public/voucher-spa-background.png`: latar foto dari built-in imagegen, dibuat melalui edit referensi, tanpa teks atau logo.
- `frontend/public/voucher-logo-gold.jpg`: salinan aset logo emas Kamalaya yang sudah tersedia, dengan rasio asli.
- SVG 1600 x 1160 bersifat mandiri dengan kedua gambar di-embed. PNG unduhan berukuran 3200 x 2320, mengikuti rasio SVG.

## Prompt imagegen

Mode: built-in tool; referensi dipakai sebagai edit target. Tidak memakai CLI.

```text
Edit the attached Kamalaya voucher image to create ONLY a reusable photographic background asset for the existing voucher application.

Edit target: the supplied voucher image. Preserve the serene light cyan / turquoise blue bokeh and the vertical stack of smooth natural tan and gray spa stones on the RIGHT, maintaining the reference's composition and realistic lighting.

Remove ALL text, numbers, logos, circular logo badge, icons, phone/address, white voucher-number box, rounded brown translucent terms panel, and the dotted cutting line. Reconstruct the clean photographic scene behind them so no ghost letters remain. Crop out the entire blank white print-paper area below the voucher: output a landscape image, approximately 1600 by 1160, showing only the blue photo area with the stones on the right and ample calm blue space on the left and top. The stone stack should occupy approximately the right 38% and lower 70% of the image, like the reference. No new objects, no text, no logos, no border, no graphic panels, no watermark. This clean background will receive crisp dynamic text in code later.
```
