<div align="center">

<img src="dist/wp-assets/banner-1544x500.png" alt="Lighter Images: JPG, PNG and GIF converted to WebP and AVIF" width="820">

# Lighter Images

**WebP and AVIF for WordPress, made on your own server.**<br>
No cloud, no account, no image limit, no Pro version.

![WordPress 5.5 to 7.1](https://img.shields.io/badge/WordPress-5.5%20%E2%80%93%207.1-21759B?logo=wordpress&logoColor=white)
![PHP 7.4 or newer](https://img.shields.io/badge/PHP-7.4%2B-777BB4?logo=php&logoColor=white)
[![License: GPL v2 or later](https://img.shields.io/badge/license-GPL%20v2%20or%20later-1F2C5C)](LICENSE)

[**Download**](https://github.com/JakSar77/image-optimalization/releases/latest) ·
[Quick start](#quick-start) ·
[How it works](#how-it-works) ·
[Nginx and Cloudflare](#serving-the-files) ·
[WP-CLI](#wp-cli) ·
[FAQ](#faq)

</div>

The plugin makes a WebP and an AVIF copy of your JPG, PNG and GIF images and lets Apache or Nginx send each visitor the best one their browser understands. Addresses do not change: `/photo.jpg` stays `/photo.jpg`, and nothing in your posts or theme is rewritten.

![The same photo as JPG (295 kB), WebP (179 kB) and AVIF (96 kB)](docs/comparison.jpg)

<sub>A 1024×683 photo converted with the default settings, cropped for the comparison. The sizes are those of the whole photo. Photo: NASA.</sub>

## Why you might like it

- **Your pictures stay at home.** GD or Imagick does the work on your server. The plugin makes no outgoing requests: no cloud, no API key, no telemetry.
- **It handles the library you already have.** One click queues the whole Media Library with all generated sizes. A folder picker covers the rest of the site, and WP-CLI the really large libraries.
- **You can stop and come back.** The queue lives in the database and knows the state of every file: pending, processing, done, skipped or failed.
- **It looks before it leaps.** The plugin estimates how much memory an image needs before opening it. If it would not fit, the image is skipped and the queue says why.
- **No half-written files.** Every copy is written to a temporary file and gets its name only when it is complete.
- **No pointless copies.** A copy that is not smaller than the original is thrown away.
- **Your originals are safe.** They are never modified. They are deleted only if you turn that on, and never when it would remove the last usable copy of an image.

## What it saves

Eighteen photos from the [NASA image library](https://images.nasa.gov/), uploaded to WordPress 7.1 and converted with the default settings (WebP 82, AVIF 60, Imagick). Average size of one photo:

| Size in WordPress | JPG | WebP | AVIF |
|---|--:|--:|--:|
| `medium_large`, 768 px | 104 kB | 52 kB (−50 %) | **27 kB (−74 %)** |
| `large`, 1024 px | 142 kB | 74 kB (−48 %) | **37 kB (−74 %)** |
| `1536x1536` | 261 kB | 140 kB (−46 %) | **66 kB (−75 %)** |
| `2048x2048` | 414 kB | 219 kB (−47 %) | **98 kB (−76 %)** |
| `full`, 2560 px | 600 kB | 308 kB (−49 %) | **131 kB (−78 %)** |

Your pictures will differ. Among these, WebP at 1024 px saved from 27 to 90 % and AVIF from 59 to 97 %. Part of it is metadata, which WordPress keeps in its JPGs and the copies leave out: without it the averages at 1024 px would be 38 and 69 %. Converting the whole set, 252 copies, took about two minutes in the Bulk Convert tab on a desktop PC.

## Is it for you?

| A good fit | Not a good fit |
|---|---|
| A library of JPGs and PNGs that is already on the server | Multisite networks, which are not supported yet |
| Hosting where you can edit `.htaccess` or the Nginx configuration | Images served from another domain or from object storage, where your rules do not run |
| Pictures that must not leave the server | Plans with very little CPU time: encoding AVIF is hard work, and here your server does it |
| People who like WP-CLI | Shrinking or resizing the originals: this plugin only adds copies next to them |

## Quick start

1. Download the ZIP from the [latest release](https://github.com/JakSar77/image-optimalization/releases/latest), upload it in **Plugins → Add Plugin → Upload Plugin** and activate it.
2. Open **Media → Lighter Images**. The *Server capabilities* card shows which formats your server can really encode.
3. In **Bulk Convert**, press **Scan Media Library**, then **Start converting**. You can close the tab: WP-Cron carries on in the background, only more slowly.
4. On Nginx there is one more step: [paste the snippet](#nginx).

From then on, new uploads are converted in the background. To check that it works, ask for an image the way a browser does:

```bash
curl -sI -H "Accept: image/avif,image/webp" https://example.com/wp-content/uploads/photo.jpg | grep -i content-type
# content-type: image/avif
```

<details>
<summary><b>Requirements</b></summary>

- WordPress 5.5 or newer, a single site
- PHP 7.4 or newer
- Imagick with WebP and AVIF, or GD with WebP (AVIF in GD needs PHP 8.1 and a working AV1 encoder)
- Apache 2.4 or OpenLiteSpeed with `.htaccess` enabled, or Nginx with access to its configuration

The plugin tests the server when you activate it. After changing PHP extensions, deactivate it and activate it again.

</details>

## How it works

### Converting

```mermaid
flowchart LR
    U["Upload"] --> Q
    M["Media Library scan"] --> Q
    F["Folder picker"] --> Q
    C["WP-CLI"] --> Q
    Q[("Queue in the<br>database")] --> K{"Still image that keeps<br>its colours and fits<br>into memory?"}
    K -- no --> S["skipped,<br>with the reason"]
    K -- yes --> E["Imagick or GD"]
    E -- smaller --> D["done"]
    E -- not smaller --> S
    E -- error --> T["failed<br>after 3 attempts"]
```

The browser, WP-Cron and WP-CLI all work through the same queue. The browser converts one image per request, so there is no long request to time out.

The copies are stored next to the image and their extension is appended to its name, so `photo.jpg` and `photo.png` never fight over one file:

```text
wp-content/uploads/2026/12/
├── anhinga-1024x683.jpg          295 kB
├── anhinga-1024x683.jpg.webp     179 kB
└── anhinga-1024x683.jpg.avif      96 kB
```

### Serving

```mermaid
flowchart LR
    B["Browser asks for<br>/photo.jpg"] --> A{"Accepts AVIF and<br>photo.jpg.avif exists?"}
    A -- yes --> X["photo.jpg.avif"]
    A -- no --> W{"Accepts WebP and<br>photo.jpg.webp exists?"}
    W -- yes --> Y["photo.jpg.webp"]
    W -- no --> Z["photo.jpg"]
```

The web server decides by the `Accept` header of the request. It works for background images in stylesheets too, and PHP is not involved at all.

## Serving the files

### Apache and LiteSpeed

Nothing to do. On activation the plugin adds its rules to the part of `.htaccess` that WordPress manages. It updates them when you save the settings and removes them on deactivation. The site needs pretty permalinks and `AllowOverride All` (or at least `FileInfo`).

OpenLiteSpeed reads the same rules. There, files with `%`, `?` or `#` in their names are served as the original.

### Nginx

Set **Settings → Serving → Method** to *None* and copy the snippet from the **Tools** tab. It has two parts: the `map` blocks belong in `http {}`, the `location` block in the `server {}` of your site. The list of extensions follows your settings, so copy it again after changing them.

### Cloudflare and other caches

One address now has three possible answers, and any cache in front of the site has to know that. Cloudflare ignores `Accept` by default and would give everybody whatever the first visitor got. There are two ways out, both available on the free plan:

1. **Let it vary.** Cache Rules have a [Vary setting](https://developers.cloudflare.com/cache/how-to/cache-rules/settings/#vary). Match the images with `http.request.uri.path.extension in {"jpg" "jpeg" "png" "gif"}` and use this (shown as JSON for the API):

   ```json
   "vary": {
     "default": { "action": "bypass" },
     "headers": {
       "accept": { "action": "normalize", "media_types": ["image/avif", "image/webp"] }
     }
   }
   ```

2. **Do not cache images there.** A cache rule with the same expression and *Bypass cache*.

Purge the cache once afterwards. On Apache, the rules send `Vary: Accept` with the originals as well as with the converted files, since version 2.0.1. The `Header merge Vary Accept` lines that version 2.0.0 needed for the originals can go.

## WP-CLI

```bash
wp lighter-images enqueue_media --only-missing                         # the whole Media Library
wp lighter-images enqueue_folder wp-content/uploads --only-missing     # any folder of the site
wp lighter-images run                                                  # work until the queue is empty
wp lighter-images stats
```

Several workers can share the queue. Six of them in the background, independent of your SSH session:

```bash
nohup bash -c 'seq 6 | xargs -P 6 -I{} wp lighter-images run' > /tmp/lighter-images.log 2>&1 &
watch -n 10 wp lighter-images stats
```

One worker per processor core is plenty.

<details>
<summary><b>All commands</b></summary>

| Command | What it does |
|---|---|
| `stats` | Counts by state and the bytes saved |
| `queue [--status=<status>] [--limit=<n>]` | Lists the latest rows of the queue |
| `enqueue_media [--only-missing]` | Queues the Media Library with all generated sizes |
| `enqueue_folder <path> [--only-missing]` | Queues a folder including its subfolders |
| `run [--limit=<n>] [--stop-on-fail]` | Converts until the queue is empty; exit code 1 if an image failed |
| `convert <path> [--format=webp\|avif\|both]` | Converts one file right away and nothing else of the queue; exit code 1 if it failed |
| `retry_failed` | Puts failed rows back into the queue |
| `clear_done` | Removes finished and skipped rows |
| `reset` | Empties the queue |

</details>

## A look inside

<table>
<tr>
<td width="50%" valign="top">
<img src="dist/wp-assets/screenshot-2.png" alt="Bulk Convert tab with a running conversion">
<p><b>Bulk Convert.</b> Scan, pick folders, watch it work.</p>
</td>
<td width="50%" valign="top">
<img src="dist/wp-assets/screenshot-3.png" alt="Queue tab with converted files">
<p><b>Queue.</b> Every file with its state, sizes and the reason if it was skipped.</p>
</td>
</tr>
<tr>
<td width="50%" valign="top">
<img src="dist/wp-assets/screenshot-1.png" alt="Settings tab">
<p><b>Settings.</b> Formats, quality, engine, limits and what the server can do.</p>
</td>
<td width="50%" valign="top">
<img src="dist/wp-assets/screenshot-4.png" alt="Tools tab with the Nginx snippet">
<p><b>Tools.</b> Nginx snippet, clean-up of generated files, error log.</p>
</td>
</tr>
</table>

The edit screen of every image in the Media Library also shows its copies size by size, with a button to make them again.

<details>
<summary><b>Settings and their defaults</b></summary>

| Setting | Default | Meaning |
|---|---|---|
| Generate | WebP and AVIF | Formats to create |
| WebP quality | 82 | 1 to 100 |
| AVIF quality | 60 | 1 to 100, on a different scale than WebP |
| Convert extensions | JPG, JPEG, PNG, GIF | What to convert and serve |
| Engine | Auto | Imagick if it can write the format, otherwise GD |
| Convert on upload | on | Queues new uploads and converts them in the background |
| Skip if output is larger | on | Throws away copies that save nothing |
| Max source size | 20 MB | Larger files are skipped |
| Force convert anyway | off | Ignores the size limit and the memory check |
| Serving method | Apache rewrite | *None* for Nginx |
| Error log | on, 1000 rows | Errors and skipped files |
| Delete originals | off | See [Good to know](#good-to-know) |

</details>

## Good to know

- **Single sites only.** Multisite is not supported yet, please do not use the plugin there.
- **Animated GIF and PNG images are left alone.** A copy would stand still, so they are skipped and visitors get the original.
- **Colour profiles are kept with Imagick.** Photos in Display P3 (most iPhones) or Adobe RGB keep their colours in the copies. GD cannot keep a profile, so it skips such photos, and CMYK JPEGs are always skipped. An sRGB profile is left out, because browsers assume sRGB anyway.
- **You can close the Bulk Convert tab.** A minute later WP-Cron takes over, only more slowly. WP-Cron runs when the site has visitors, so on a quiet site use a real cron job or WP-CLI. *Pause* stops a bulk run, uploads are still converted.
- **Copies need space.** In the measurement above, WebP and AVIF together took another 74 % of the space of the JPGs they belong to.
- **Very large uploads.** When WordPress scales an upload down to 2560 px, the plugin converts the scaled image and its sizes. The untouched upload stays as it is.
- **Delete originals** applies to every conversion: the Bulk Convert tab, WP-Cron (new uploads among them) and WP-CLI. The original of a new upload waits until WordPress has made all its sizes. Make a backup before you turn it on.
- **Reserved names.** A `photo.jpg.webp` next to a `photo.jpg` is taken for its copy, so an upload with such a name gets a different one.

## For developers

| Hook | Arguments | Purpose |
|---|---|---|
| `lighter_images_quality` (filter) | `int $quality, string $format, string $path` | Quality of a single conversion |
| `lighter_images_htaccess` (filter) | `string $block` | The Apache rules before they are written |
| `lighter_images_abspath` (filter) | `string $path` | The directory the folder picker may not leave, by default the WordPress root |
| `lighter_images_before_convert` (action) | `string $path, string $format` | Before every conversion: in the browser, by WP-Cron and by WP-CLI |
| `lighter_images_after_convert` (action) | `Lighter_Images_Converter_Result $result, string $path, string $format` | After it, successful or not |

```php
// Compress big photos a little harder than the rest.
add_filter( 'lighter_images_quality', function ( int $quality, string $format, string $path ): int {
    return filesize( $path ) > 2 * MB_IN_BYTES ? $quality - 10 : $quality;
}, 10, 3 );
```

<details>
<summary><b>Files of the plugin</b></summary>

```text
lighter-images/
├── lighter-images.php                    bootstrap
├── uninstall.php                         drops the tables and options
├── includes/
│   ├── class-plugin.php                  activation, deactivation, hooks
│   ├── class-settings.php                options and their validation
│   ├── class-queue.php                   the queue in the database
│   ├── class-preflight.php               what the server can do, memory estimate
│   ├── class-animation.php               tells animated GIF and PNG images from still ones
│   ├── class-color-profile.php           reads and judges colour profiles
│   ├── class-conversion.php              one conversion, the same for all workers
│   ├── class-variants.php                the only place that deletes originals and copies
│   ├── class-variant-file.php            tells complete files from truncated ones
│   ├── class-server-config.php           .htaccess rules and the Nginx snippet
│   ├── class-folders.php                 read-only view of the folders for the picker
│   ├── class-logger.php                  error log
│   ├── converters/                       Imagick, GD and the temporary file
│   ├── workers/                          one image per request, and the same in the background
│   ├── integrations/                     uploads, Media Library, guard of names
│   ├── cli/class-cli.php                 wp lighter-images
│   └── admin/                            the four tabs
├── assets/                               admin.css, admin.js, jsTree
└── languages/                            .pot file for translators
```

Plain `require_once`, no Composer, no build step, no framework.

</details>

## FAQ

<details>
<summary><b>Does WordPress not do this by itself now?</b></summary>

Not this job. WordPress accepts WebP and AVIF uploads, and since 7.1 it can create the image sizes in the browser. A JPEG still stays a JPEG unless a filter says otherwise, and pictures uploaded earlier are left as they are.

</details>

<details>
<summary><b>What happens when I switch the plugin off?</b></summary>

The rules disappear and visitors get the originals again. The copies stay on the disk. To get rid of them, use **Tools → Delete output files** before you delete the plugin.

It is different if you have turned on *Delete originals*: the copies are then all that is left, and without the plugin nothing leads to them.

</details>

<details>
<summary><b>Why <code>photo.jpg.webp</code> and not <code>photo.webp</code>?</b></summary>

Because `photo.jpg` and `photo.png` can live in one folder. It also means that a `photo.webp` you uploaded yourself is never mistaken for a copy.

</details>

<details>
<summary><b>Why rewrite rules and not the <code>&lt;picture&gt;</code> element?</b></summary>

Rules leave the HTML alone, so there is nothing for a theme, a page builder or a cache plugin to break, and images in stylesheets are covered too.

</details>

<details>
<summary><b>How do I get the original for comparison?</b></summary>

Add `?no_avif` or `?no_webp` to the address of the image to leave out that format, or both to get the original: `photo.jpg?no_avif&no_webp`. On Nginx, this needs the snippet from version 2.0.1 or later.

</details>

<details>
<summary><b>I used Image Optimalization. How do I switch?</b></summary>

Lighter Images is the same plugin under a new name, chosen for the WordPress.org directory. Deactivate Image Optimalization, then install and activate Lighter Images, and delete Image Optimalization afterwards. As long as both are active, Lighter Images does nothing, because the two together could delete converted images. The copies stay and are used again, the settings are not taken over. Run Bulk Convert once with *Only images without an existing .webp/.avif sibling* unticked, so that the copies of animated images and of photos with a colour profile are redone.

</details>

<details>
<summary><b>Is my data sent anywhere?</b></summary>

No. There is no telemetry and no external call in the code. It is open source, have a look.

</details>

## Troubleshooting

<details>
<summary><b>AVIF shows as not supported</b></summary>

PHP can claim AVIF and still have no AV1 encoder behind it, so the plugin encodes a real 1×1 image and believes the result. Install an encoder for libavif (aom, rav1e or SVT-AV1) or Imagick with AVIF (`convert -list format | grep AVIF`), then deactivate and activate the plugin. Until then it makes WebP alone, which works without any of that.

</details>

<details>
<summary><b>The copies exist but the server still sends the JPG</b></summary>

1. Is `mod_rewrite` loaded (`apache2ctl -M | grep rewrite`) and `AllowOverride` set to `All` or `FileInfo`?
2. Are pretty permalinks on? WordPress does not write `.htaccess` without them.
3. Is there a cache in front of the site? See [Cloudflare and other caches](#cloudflare-and-other-caches).
4. On Nginx, is the `location` block above other blocks for images?

</details>

<details>
<summary><b>"Plugin file does not exist" after the upload</b></summary>

A previous upload left files behind. Delete the `lighter-images*` folders in `wp-content/plugins/` and upload the ZIP again.

</details>

Something else? [Open an issue](https://github.com/JakSar77/image-optimalization/issues) with the versions of WordPress and PHP and the row from the Queue tab.

## Contributing

Bug reports, ideas and pull requests are welcome. [CONTRIBUTING.md](CONTRIBUTING.md) says what helps and how to build the ZIP, [CHANGELOG.md](CHANGELOG.md) lists what has changed. Translations start from [`languages/lighter-images.pot`](languages/lighter-images.pot).

If the plugin saved your visitors some data, a star helps others find it.

## Inspiration

This plugin was inspired by four WordPress plugins: [Images to WebP](https://wordpress.org/plugins/images-to-webp/) and [Images to AVIF](https://wordpress.org/plugins/images-to-avif/) by KubiQ, [Image Converter for WebP](https://wordpress.org/plugins/image-converter-webp/) by badasswp and [Imagify](https://wordpress.org/plugins/imagify/) by WP Media. It is an independent project, not affiliated with or endorsed by their authors.

## License

Copyright (C) 2026 [Jakub Šarm](https://jakubsarm.eu/). [GPL v2 or later](LICENSE), see also [NOTICE.txt](NOTICE.txt). Bundled: [jsTree 3.3.17](https://github.com/vakata/jstree), Copyright (c) 2014 Ivan Bozhanov, [MIT License](assets/jstree/LICENSE-MIT), unmodified.
