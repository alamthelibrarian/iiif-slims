# IIIF SLiMS

Plugin SLiMS 9 Bulian yang membuat manifest **IIIF Presentation 3.0** dari cantuman bibliografi dan menampilkannya dengan **Mirador**. Gambar dilayani sebagai ubin statis (**Image API 3.0 level 0**), jadi tidak perlu *image server* dan bisa dipakai di *shared hosting*.

Status: **0.1.0, versi awal**. Uji di server percobaan dulu.

## Pemasangan

1. Salin folder repo ini ke `plugins/iiif-slims/` pada instalasi SLiMS.
2. Masuk sebagai admin, buka **Sistem → Plugin**, lalu aktifkan **IIIF SLiMS**.
3. Opsional: salin `config.sample.php` menjadi `config.php` (alamat dasar, hak, atribusi).

## Menyiapkan gambar

Dikerjakan di komputer lokal. Butuh Python 3 dan [libvips](https://www.libvips.org/install.html).

```bash
python3 tools/make_tiles.py folder-pindaian --biblio-id 7 \
  --base-url https://perpus.example.go.id/
```

Satu gambar per halaman (JPG, PNG, atau TIFF), diurutkan menurut nama berkas. `biblio_id` terlihat di alamat halaman detail OPAC (`...show_detail&id=7`).

Unggah hasilnya:

- `iiif-out/7/` ke `images/iiif/7/`
- `iiif-out/.htaccess` ke `images/iiif/`

PDF harus dipecah dulu, misalnya `pdftoppm -r 300 -jpeg koran.pdf folder-pindaian/hal`.

`--base-url` tertanam di `info.json`. Jika alamat situs berubah, ubin harus dibuat ulang.

## Alamat

| Keperluan | Alamat |
|---|---|
| Manifest | `index.php?p=iiif&id=7` |
| Penampil | `index.php?p=iiif&id=7&view=1` |

Agar tombolnya muncul di halaman detail, tambahkan **lampiran berupa URL** pada cantuman tersebut dan isi dengan alamat penampil.

## Batasan

- **Semua ubin bersifat publik.** Berkas di `images/` bisa diakses langsung. Jangan dipakai untuk koleksi terbatas atau yang haknya tidak mengizinkan.
- Cantuman yang disembunyikan dari OPAC tidak punya manifest, tetapi ubinnya tetap bisa diakses jika alamatnya diketahui.
- Level 0: perbesar dan geser bisa; potongan bebas, rotasi, dan ukuran sembarang tidak.
- Belum ada pencarian dalam teks (OCR / Content Search API).
- Mirador 3.4.3 (Apache-2.0) disertakan di `assets/`, karena CSP bawaan SLiMS memblokir CDN. Folder plugin harus berada tepat di bawah `plugins/` dan berkasnya bisa diakses web.
- Buka situs memakai alamat yang sama dengan `--base-url` (skema dan host). Jika berbeda, gambar bisa diblokir CSP.
- Satu halaman menghasilkan puluhan berkas. Periksa batas inode dan kuota disk hosting.
- Jika NGINX menyajikan berkas statis langsung, `.htaccess` tidak berlaku; atur header CORS di server.

## Pengujian

```bash
php tests/manifest-test.php
```

## Lisensi

GPL-3.0, sama dengan SLiMS.
