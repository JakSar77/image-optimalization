# Image Optimalization

[![License: GPL v2](https://img.shields.io/badge/License-GPLv2-blue.svg)](https://www.gnu.org/licenses/gpl-2.0)
![WordPress Tested](https://img.shields.io/badge/WordPress-5.5%2B-informational)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4)

Free WordPress plugin that converts JPG, PNG and GIF images to **WebP** and **AVIF**, and serves the best variant to each visitor based on their browser's `Accept` header. Designed to be stable on big images, resumable under load, and safe in production.

- **No cloud, no API keys, no paid tier.**
- **One image = one HTTP request** — bulk conversion is a polling loop, a crash on one file can't poison the rest.
- **DB-backed queue** with explicit states (`pending` / `processing` / `done` / `skipped` / `failed`) and automatic retry.
- **Preflight memory check** — a 16 MB PNG that would crash PHP is skipped with a clear reason, not silently OOM-killed.
- **Original URLs never change.** `/foo.jpg` stays `/foo.jpg`; the server decides whether to serve the JPG, the `.webp` sibling or the `.avif` sibling.

> Author: [Jakub Šarm](https://jakubsarm.eu/)
> License: GPL v2 or later

---

## Table of contents

- [Features](#features)
- [How it works](#how-it-works)
- [Installation](#installation)
- [Quick start](#quick-start)
- [WP-CLI](#wp-cli)
- [Serving method — Apache / Nginx / Cloudflare](#serving-method--apache--nginx--cloudflare)
- [Architecture](#architecture)
- [Hooks for developers](#hooks-for-developers)
- [Troubleshooting](#troubleshooting)
- [Development](#development)
- [Inspiration](#inspiration)
- [License](#license)

---

## Features

**Conversion**
- JPG, JPEG, PNG (with transparency), GIF (first frame) → WebP and / or AVIF
- GD and Imagick converters (auto-selected; Imagick preferred when available)
- Zero-byte output detection — encoder failures never leave broken siblings on disk
- Quality configurable per format (default WebP 82, AVIF 60)
- Skip rule: if the converted file isn't smaller than the original, discard it

**Queue**
- Custom DB table (`{prefix}_image_optim_queue`)
- Atomic `claim_next()` with retry on race loss — supports true parallel workers
- Stuck `processing` rows older than 10 minutes auto-reset (crashed-worker recovery)
- 3 retry attempts before a row is marked `failed`
- Explicit `enqueue()` re-queues existing done / skipped / failed rows

**Triggers**
- On upload (new attachment → enqueued, processed in background)
- Bulk Media Library scan (every attachment + all generated sizes)
- Folder picker (jsTree) — convert any folder under the WordPress root
- WP-CLI commands

**Admin UI**
- **Settings** — format selection, quality, engine, serving method, memory limits
- **Bulk Convert** — Media Library + jsTree folder picker + live progress
- **Queue** — filtered table of pending / processing / done / skipped / failed; retry, clear, reset
- **Tools** — delete all generated `.webp`/`.avif`, copy Nginx snippet, error log

**Serving**
- Apache rewrite: automatic `.htaccess` management, AVIF preferred over WebP
- Nginx: copy-paste snippet with the right `map` + `location` blocks
- Debugging on Apache: `?no_avif` or `?no_webp` in the image URL skips that format, both together return the original

**Security & robustness**
- `manage_options` capability + nonces on every admin endpoint
- The folder picker walks a path name by name and never leaves the WordPress root
- Converted files are written to a temporary file first; a full disk or a killed request never leaves half a file
- The plugin never deletes the last usable copy of an image
- Memory cleanup in `finally` (GD and Imagick)
- Imagick streams to disk (`writeImage`), doesn't load the full blob into a PHP string
- Single sites only, multisite networks are not supported yet

---

## How it works

1. Something enqueues a row: `(source_path, target_format)`. Sources: upload hook, Media Library scan, folder scan, CLI.
2. A worker (AJAX or CLI or cron) atomically claims the next pending row (by priority, then by age).
3. Preflight estimates memory cost (`width × height × channels × bit_depth / 8 × 1.8`). If the estimate exceeds the remaining memory limit the row is skipped with a reason, not processed.
4. The selected converter (GD or Imagick) encodes the source to `<path>.<format>` next to the original.
5. If the output is not smaller than the source, it's removed and the row is skipped (can be turned off). An output of zero bytes is a failure.
6. Row status flips to `done` (with before/after sizes) or `failed` (up to 3 attempts).
7. On the web, Apache/Nginx rewrite intercepts requests for `.jpg`, checks the visitor's `Accept` header, and serves the `.avif` sibling (preferred), the `.webp` sibling (fallback), or the original.

The converted files are called `foo.jpg.webp` and `foo.jpg.avif` and live next to the original. Because the extension is appended, `foo.jpg` and `foo.png` never compete for the same name, and nothing in posts, themes or stylesheets has to be rewritten. These names are reserved: a `foo.jpg.webp` next to a `foo.jpg` is taken for its converted file, so uploads called like that get another name.

---

## Installation

### Option 1 — WordPress admin

1. Download the latest `image-optimalization-X.Y.Z.zip` from [Releases](../../releases) (or build one with `dist/build-zip.ps1`).
2. **Plugins → Add New → Upload Plugin** → pick the ZIP → **Install Now** → **Activate**.

### Option 2 — FTP / SSH

```bash
cd wp-content/plugins
git clone https://github.com/JakSar77/image-optimalization.git
# or upload the folder contents
```

Then activate via the Plugins screen.

### Requirements

- WordPress **5.5+**
- PHP **7.4+**
- **GD** compiled with WebP (AVIF needs PHP 8.1+ with a working AOM/rav1e backend) **or** Imagick with WebP/AVIF delegates
- Apache 2.4 with `mod_rewrite` (for automatic serving) — or Nginx with the provided snippet

Check your server capabilities anytime in **Media → Image Optimalization → Settings** (the "Server capabilities" card). The list comes from a real encode probe that runs when the plugin is activated, so activate it again after changing the PHP extensions.

---

## Quick start

1. Activate the plugin.
2. **Media → Image Optimalization → Settings** — check that WebP (and optionally AVIF) show as supported. Save any setting change.
3. **Bulk Convert** tab:
   - Click **Scan Media Library** to enqueue every image attachment + generated sizes.
   - Optionally tick folders under **Or pick custom folders** and click **Scan selected folders**.
   - Click **Start converting** and leave the tab open until it's done.

For large libraries (thousands of images) use [WP-CLI](#wp-cli) instead — it's dramatically faster.

---

## WP-CLI

```bash
wp image-optim stats
wp image-optim queue [--status=<s>] [--limit=<n>]
wp image-optim enqueue_media [--only-missing]
wp image-optim enqueue_folder <path> [--only-missing]
wp image-optim run [--limit=<n>] [--stop-on-fail]
wp image-optim convert <path> [--format=webp|avif|both]
wp image-optim retry_failed
wp image-optim clear_done
wp image-optim reset
```

**Drain the queue with parallel workers** (fastest):

```bash
# Enqueue everything in uploads/ that's missing a sibling
wp image-optim enqueue_folder wp-content/uploads --only-missing

# Run 6 parallel workers in the background; survives SSH disconnect
nohup bash -c 'seq 6 | xargs -P 6 -I{} wp image-optim run' > /tmp/image-optim.log 2>&1 &
disown

# Watch progress
watch -n 10 wp image-optim stats
```

The queue's `claim_next()` is atomic under concurrent access — N parallel workers never claim the same row.

---

## Serving method — Apache / Nginx / Cloudflare

### Apache

On activation the plugin adds a block to the part of `.htaccess` that WordPress manages. For every request for a JPG, PNG or GIF it:

1. checks whether the browser accepts AVIF and `<file>.avif` exists, and if so answers with that file,
2. otherwise does the same with WebP and `<file>.webp`,
3. otherwise leaves the request alone.

The address never changes, it is an internal rewrite with the right `Content-Type`. The block is rewritten whenever the settings are saved and removed on deactivation. Developers can change it with the `image_optim_htaccess` filter. WordPress writes `.htaccess` only when pretty permalinks are enabled.

Needs `AllowOverride All` (or at least `FileInfo`) on the site's directory.

### Nginx

Change **Serving method → None** in the Settings tab, then copy the snippet from **Tools** into your Nginx config. It has two parts: the `map` blocks belong into `http {}`, the `location` block into the `server {}` of the site. The list of extensions follows your settings, so copy it again after changing them.

### Cloudflare (and other CDNs)

Cloudflare's free plan caches images by URL only — it doesn't vary on `Accept` by default. So once CF has cached the JPG variant, it'll serve that to all browsers regardless of what Apache's rewrite would do.

Two options:

1. **Cache Rule with Accept in cache key** (cleanest): Dashboard → Caching → Cache Rules → Create rule.
   - When: URI Path matches regex `\.(jpe?g|png|gif)$`
   - Then: Cache Eligibility: Eligible; Cache Key: Custom; add `Accept` to request headers.

2. **Bypass cache for images** (simpler, slightly slower): same rule, Cache Eligibility: Bypass cache.

After enabling either, purge everything once so old JPG-only cache entries disappear.

---

## Architecture

```
image-optimalization/
├── image-optimalization.php        # bootstrap, hook registration, require_once chain
├── uninstall.php                   # drops tables, deletes options
├── readme.txt                      # WordPress.org readme
├── includes/
│   ├── class-plugin.php            # singleton orchestrator (activate/deactivate/boot)
│   ├── class-settings.php          # get/set/sanitize with network-wide site_option
│   ├── class-queue.php             # DB queue, atomic claim_next() with retry
│   ├── class-logger.php            # rotating log table
│   ├── class-preflight.php         # server caps probe + per-image memory estimate
│   ├── class-server-config.php     # .htaccess rules + Nginx snippet generator
│   ├── class-variants.php          # the one place that deletes originals and converted files
│   ├── class-variant-file.php      # tells complete files from truncated ones
│   ├── class-folders.php           # read-only view of the folders for the picker
│   ├── class-conversion.php        # limits and size check shared by all workers
│   ├── converters/
│   │   ├── interface-converter.php
│   │   ├── class-converter-result.php
│   │   ├── class-temp-file.php            # write first, rename when complete
│   │   ├── class-gd-converter.php
│   │   └── class-imagick-converter.php    # writeImage (stream to disk), clear/destroy in finally
│   ├── workers/
│   │   └── class-ajax-worker.php          # one image per AJAX request
│   ├── integrations/
│   │   ├── class-upload-hook.php          # async enqueue on wp_update_attachment_metadata
│   │   ├── class-attachment-guard.php     # attachments whose originals were deleted on purpose
│   │   └── class-media-library.php        # row action + attachment edit field
│   ├── cli/
│   │   └── class-cli.php                  # wp image-optim *
│   └── admin/
│       ├── class-admin.php                # menu under Media + asset enqueue
│       ├── class-tab-general.php
│       ├── class-tab-bulk.php
│       ├── class-tab-queue.php
│       └── class-tab-tools.php
├── assets/
│   ├── admin.css
│   ├── admin.js                    # bulk loop, folder picker, clipboard, etc.
│   └── jstree/                     # jsTree 3.3.17 (MIT), unmodified
└── languages/
    └── image-optimalization.pot    # starter POT for translators
```

Design principles:

- **Plain `require_once`**, no Composer, no autoloader, no DI container — keeps the plugin lightweight and easy to audit.
- **Short-lived PHP processes** for bulk work — an AJAX request processes one image and a cron tick ends after about 25 seconds, so crashes don't accumulate. Only `wp image-optim run` works until the queue is empty, unless `--limit` is given.
- **DB, not filesystem, for queue state** — survives worker death, supports concurrency.

---

## Hooks for developers

### Filters

| Filter | Signature | Purpose |
|---|---|---|
| `image_optim_abspath` | `(string $path)` | Directory the folder picker and the scan started from it may not leave (WordPress root by default). |
| `image_optim_htaccess` | `(string $block)` | The Apache block before it is written to `.htaccess`. |
| `image_optim_quality` | `(int $quality, string $format, string $path)` | Quality of a single conversion. |

### Actions

| Action | Signature | When |
|---|---|---|
| `image_optim_before_convert` | `(string $path, string $format)` | Before a conversion started from the Bulk Convert tab. |
| `image_optim_after_convert` | `(Image_Optim_Converter_Result $result, string $path, string $format)` | After it, successful or not. |

Example — compress big photos a little harder than the rest:

```php
add_filter( 'image_optim_quality', function ( int $quality, string $format, string $path ): int {
    return filesize( $path ) > 2 * MB_IN_BYTES ? $quality - 10 : $quality;
}, 10, 3 );
```

Example — offer only the content directory in the folder picker:

```php
add_filter( 'image_optim_abspath', function (): string {
    return WP_CONTENT_DIR;
} );
```

---

## Troubleshooting

### "Plugin file does not exist" after upload

Usually caused by a previous broken upload leaving files in `wp-content/plugins/`. Delete any `image-optimalization*` folder manually via FTP, then re-upload the ZIP.

### AVIF conversions all fail with "No codec available"

Your Linux PHP build says it supports AVIF but the runtime AV1 encoder backend (aom, rav1e, svt-av1) isn't installed. Options:

- Install the codec (`apt install libaom-dev`, rebuild libavif from source, or upgrade to Debian 12+ / Ubuntu 22.04+).
- Install Imagick with AVIF delegate (`apt install php-imagick imagemagick` + verify `convert -list format | grep AVIF`).
- Disable AVIF in plugin settings — WebP alone still saves ~40 %.

Since v1.2.4 the capability probe runs a real 1×1 encode test, so the Settings tab correctly marks AVIF as unsupported when the backend is missing.

### Cloudflare serves the original JPG even though siblings exist

Cloudflare's free plan doesn't vary the cache by `Accept` header. Set up a Cache Rule with `Accept` added to the cache key, or bypass cache for `\.(jpe?g|png|gif)$`. See [Serving method](#serving-method--apache--nginx--cloudflare).

### Siblings exist on disk but Apache still serves the original

1. Verify `mod_rewrite` is loaded: `apache2ctl -M | grep rewrite`.
2. Verify `AllowOverride` is `All` or at least `FileInfo` for the site directory.
3. Test with `curl -I -H "Accept: image/webp" https://yoursite/foo.jpg` — `content-type: image/webp` = working.

### Bulk parallel workers don't actually parallel

Upgrade to ≥ 1.2.1 — earlier versions had a race condition in `Queue::claim_next()` that collapsed N workers to 1.

### Zero-byte `.webp` / `.avif` files in uploads

Upgrade to ≥ 1.2.2 (failing encoders now clean up partial output). To clear existing zero-byte orphans:

```bash
find wp-content/uploads/ -type f \( -name "*.webp" -o -name "*.avif" \) -size 0 -delete
```

Then re-run `wp image-optim enqueue_folder wp-content/uploads --only-missing` and drain.

---

## Development

### Requirements

- Windows or WSL with bash
- PowerShell 5.1+ (for the build script)
- PHP 7.4+ locally if you want to test
- A local WordPress for testing (WP-CLI or Local by Flywheel both fine)

### Building a release ZIP

```powershell
# Windows PowerShell
powershell -NoProfile -ExecutionPolicy Bypass -File dist\build-zip.ps1
```

The script:
- packs only the files WordPress needs
- writes the ZIP with forward-slash entry paths (Windows `Compress-Archive` produces `\` which breaks extraction on some Linux hosts — the script uses `.NET ZipArchive` manually to avoid that)
- leaves out everything else (`README.md`, `SPECIFICATION.md`, `dist/` and the like)

Output: `dist/image-optimalization-<version>.zip`.

Bump the version in these places when releasing:

- `image-optimalization.php` header `Version:`
- `image-optimalization.php` `IMAGE_OPTIM_VERSION` constant
- `readme.txt` `Stable tag:` and the top of the Changelog
- `CHANGELOG.md` with a new entry
- `dist/build-zip.ps1` `$version` variable

### Regenerating the .pot file

```bash
wp i18n make-pot . languages/image-optimalization.pot --slug=image-optimalization
```

### Submitting to WordPress.org

1. Submit the plugin at https://wordpress.org/plugins/developers/add/ with the slug `image-optimalization` (folder and text domain already use it; the spelling `image-optimization` belongs to another plugin).
2. Add screenshots named `screenshot-1.png`, `screenshot-2.png`, ... at the plugin root — WordPress.org picks them up automatically for the plugin page.
3. Tag a version via SVN `tags/<version>/` once the submission is approved.

---

## Inspiration

This plugin was inspired by four WordPress plugins:

- [Images to WebP](https://wordpress.org/plugins/images-to-webp/) by KubiQ
- [Images to AVIF](https://wordpress.org/plugins/images-to-avif/) by KubiQ
- [Image Converter for WebP](https://wordpress.org/plugins/image-converter-webp/) by badasswp
- [Imagify](https://wordpress.org/plugins/imagify/) by WP Media

Image Optimalization is an independent project by [Jakub Šarm](https://jakubsarm.eu/). It is not affiliated with or endorsed by the authors of these plugins.

---

## License

Copyright (C) 2026 Jakub Šarm. [GPL v2 or later](./LICENSE), see also [NOTICE.md](./NOTICE.md).

Bundled third-party code:

- [jsTree 3.3.17](https://github.com/vakata/jstree) — Copyright (c) 2014 Ivan Bozhanov, [MIT License](./assets/jstree/LICENSE-MIT). Unmodified, in `assets/jstree/`.
