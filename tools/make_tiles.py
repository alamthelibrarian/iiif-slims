#!/usr/bin/env python3
"""Create IIIF level 0 tiles from a folder of page images. Requires libvips (the `vips` command)."""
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
    parser.add_argument("input", type=Path, help="folder with one image per page")
    parser.add_argument("--biblio-id", type=int, required=True, help="biblio_id of the SLiMS record")
    parser.add_argument("--base-url", required=True, help="SLiMS base URL, e.g. https://library.example.org/")
    parser.add_argument("--out", type=Path, default=Path("iiif-out"))
    args = parser.parse_args()

    if not shutil.which("vips"):
        sys.exit("The 'vips' command was not found. Install libvips first.")
    if args.biblio_id < 1 or not re.match(r"https?://", args.base_url):
        sys.exit("biblio-id must be positive and base-url must start with http(s)://")
    if not args.input.is_dir():
        sys.exit(f"Folder not found: {args.input}")
    images = sorted((p for p in args.input.iterdir() if p.suffix.lower() in EXTENSIONS), key=natural_key)
    if not images:
        sys.exit("No JPG/PNG/TIFF images in the input folder.")

    target = args.out / str(args.biblio_id)
    if target.exists():
        sys.exit(f"{target} already exists. Delete or move it first.")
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
    print(f"Done: {files} files, {size:.1f} MB.")
    print(f"Upload {target} to images/iiif/{args.biblio_id}/ and {args.out / '.htaccess'} to images/iiif/")


if __name__ == "__main__":
    main()
