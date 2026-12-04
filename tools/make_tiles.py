#!/usr/bin/env python3
"""Buat ubin IIIF level 0 dari folder gambar halaman. Butuh libvips (perintah `vips`)."""
import argparse
import re
import shutil
import subprocess
import sys
from pathlib import Path

EXTENSIONS = {".jpg", ".jpeg", ".png", ".tif", ".tiff"}
HTACCESS = """<IfModule mod_headers.c>
    Header set Access-Control-Allow-Origin "*"
</IfModule>
Options -Indexes
"""


def natural_key(path):
    return [int(part) if part.isdigit() else part.lower() for part in re.split(r"(\d+)", path.name)]


def run(*args):
    subprocess.run([str(a) for a in args], check=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("input", type=Path, help="folder berisi satu gambar per halaman")
    parser.add_argument("--biblio-id", type=int, required=True, help="biblio_id cantuman di SLiMS")
    parser.add_argument("--base-url", required=True, help="alamat SLiMS, mis. https://perpus.example.go.id/")
    parser.add_argument("--out", type=Path, default=Path("iiif-out"))
    args = parser.parse_args()

    if not shutil.which("vips"):
        sys.exit("Perintah 'vips' tidak ditemukan. Pasang libvips dulu.")
    if args.biblio_id < 1 or not re.match(r"https?://", args.base_url):
        sys.exit("biblio-id harus positif dan base-url diawali http(s)://")
    if not args.input.is_dir():
        sys.exit(f"Folder tidak ditemukan: {args.input}")
    images = sorted((p for p in args.input.iterdir() if p.suffix.lower() in EXTENSIONS), key=natural_key)
    if not images:
        sys.exit("Tidak ada gambar JPG/PNG/TIFF di folder masukan.")

    target = args.out / str(args.biblio_id)
    if target.exists():
        sys.exit(f"{target} sudah ada. Hapus atau pindahkan dulu.")
    target.mkdir(parents=True)

    service_base = f"{args.base_url.rstrip('/')}/images/iiif/{args.biblio_id}"
    for number, image in enumerate(images, 1):
        page = target / f"p{number:04d}"
        run("vips", "dzsave", image.resolve(), page, "--layout", "iiif3", "--id", service_base,
            "--tile-size", 512, "--suffix", ".jpg[Q=85]")
        run("vips", "thumbnail", image.resolve(), f"{page / 'preview.jpg'}[Q=82]", 1600,
            "--height", 1600, "--size", "down")
        run("vips", "thumbnail", image.resolve(), f"{page / 'thumb.jpg'}[Q=75]", 200,
            "--height", 200, "--size", "down")
        print(f"[{number}/{len(images)}] {image.name}")

    (args.out / ".htaccess").write_text(HTACCESS)
    files = sum(1 for p in target.rglob("*") if p.is_file())
    size = sum(p.stat().st_size for p in target.rglob("*") if p.is_file()) / 1048576
    print(f"Selesai: {files} berkas, {size:.1f} MB.")
    print(f"Unggah {target} ke images/iiif/{args.biblio_id}/ dan {args.out / '.htaccess'} ke images/iiif/")


if __name__ == "__main__":
    main()
