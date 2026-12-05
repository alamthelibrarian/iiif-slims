# IIIF SLiMS

A SLiMS 9 Bulian plugin that builds an **IIIF Presentation 3.0** manifest from a bibliographic record and displays it in **Mirador**. Images are served as static tiles (**Image API 3.0 level 0**), so no image server is needed and it can run on shared hosting.

Status: **0.1.0, early release**. Try it on a test server first.

## Installation

1. Copy the contents of this repository to `plugins/iiif-slims/` in your SLiMS installation.
2. Log in as an administrator, open **System → Plugins**, and enable **IIIF SLiMS**.
3. Optional: copy `config.sample.php` to `config.php` to set the base URL, rights statement, and attribution.

## Uploading page images from the admin

The Bibliography module has an **Upload IIIF pages** menu. No command line or hosting panel is needed:

1. Create the record as usual, then choose it in the menu.
2. Select the page images (JPG or PNG, one per page, ordered by file name) and choose **Upload**.
3. Under **Pages** each page shows a thumbnail with **Earlier**, **Later** and **Delete** buttons. Deleting or moving a page renumbers the pages after it, so there is never a gap. **Delete pages** below removes all of them.

The librarian's browser cuts the tiles and sends them one by one, so the server needs no image library and no large upload limit. Each tile travels as base64 text in an ordinary form field rather than as a file upload, so a web application firewall that scans file uploads for executable content does not see it as one. Keep the page open until it finishes. Pages are published only when the whole upload is complete, and later uploads are added after the existing pages. TIFF and PDF must be converted to JPG first. The folder `images/` must be writable by PHP. Interrupted uploads are cleared after a day. If the page still shows a firewall rejection with a support ID, the server administrator needs that ID to allow requests to `admin/plugin_container.php`.

## Preparing images on the command line

An alternative for large batches.

This is done on a local computer. It requires Python 3 and [libvips](https://www.libvips.org/install.html).

```bash
python3 tools/make_tiles.py scans-folder --biblio-id 7 \
  --base-url https://library.example.org/
```

Provide one image per page (JPG, PNG, or TIFF). Pages are ordered by file name. The `biblio_id` appears in the address of the OPAC detail page (`...show_detail&id=7`).

Upload the output:

- `iiif-out/7/` to `images/iiif/7/`
- `iiif-out/.htaccess` to `images/iiif/`

PDF files must be split into page images first, for example `pdftoppm -r 300 -jpeg newspaper.pdf scans-folder/page`.

`--base-url` is written into each `info.json`. If the site address changes, the tiles must be generated again.

## URLs

| Purpose | URL |
|---|---|
| Manifest | `index.php?p=iiif&id=7` |
| Viewer | `index.php?p=iiif&id=7&view=1` |

To show a button on the detail page, add a **URL attachment** to the record and enter the viewer URL.

## Showing manifests from other institutions

IIIF lets this viewer display collections that stay on their owner's server.

1. Copy `config.sample.php` to `config.php` and list the allowed hosts:
   `'external_hosts' => ['iiif.library.ucla.edu'],`
2. Add a **public URL attachment** to a bibliographic record, containing the manifest address (`https`, ending in `/manifest` or `.json`).
3. Open `index.php?p=iiif&id=ID&view=1`.

Local tiles take precedence: the attachment is used only when the record has none. For such records, `index.php?p=iiif&id=ID` redirects to the external manifest. The relaxed Content Security Policy applies to that viewer page only. If images are served from a different host than the manifest, list both.

Check the owner's rights statement before showing their material, and credit the source.

## Button on the detail page

Records that have image tiles or an allowed external manifest get a link to the viewer on their detail page. No template edit is needed. Set `button_label` in `config.php` to change its text.

## Importing a record from a manifest

With `external_hosts` set, the Bibliography module has an **Import IIIF manifest** menu:

1. Paste the manifest address and choose **Preview**.
2. Check and edit the suggested title, authors, publisher, year, language and notes. Only what the manifest states can be filled in.
3. **Save record**. The manifest address is attached as a public URL attachment, so the viewer button appears at once.

The server downloads the manifest (https, allowed hosts only, no redirects). If it cannot reach the other institution, paste the manifest JSON into the optional box. Users need write access to Bibliography.

## Limitations

- **All tiles are public.** Files under `images/` can be accessed directly. Do not use this for restricted collections or for works whose rights do not allow open access.
- Records hidden from the OPAC have no manifest, but their tiles are still accessible to anyone who knows the URL.
- Level 0 supports zooming and panning, but not arbitrary regions, rotation, or arbitrary sizes.
- There is no full-text search yet (OCR / Content Search API).
- Mirador 3.4.3 (Apache-2.0) is bundled in `assets/` because the default SLiMS Content Security Policy blocks CDNs. The plugin sends it gzip-compressed with a long browser cache (`index.php?p=iiif&asset=mirador`). The first visit still downloads several hundred kilobytes.
- Open the site with the same address as `--base-url` (scheme and host). Otherwise the Content Security Policy may block the images.
- Each page produces dozens of files. Check the inode limit and disk quota of your hosting account.
- If NGINX serves static files directly, `.htaccess` has no effect. Set the CORS header in the server configuration instead.

## Testing

```bash
php tests/manifest-test.php
php tests/external-test.php
php tests/button-test.php
php tests/importer-test.php
php tests/tilestore-test.php
```

## License

GPL-3.0, the same as SLiMS.
