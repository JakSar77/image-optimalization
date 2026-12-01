=== Image Optimalization ===
Contributors: jakubsarm
Donate link: https://jakubsarm.eu/
Tags: webp, avif, images, optimize, convert
Requires at least: 5.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Convert JPG, PNG and GIF to WebP and AVIF. Image-per-request queue, stable on large files, no cloud, no API keys.

== Description ==

**Image Optimalization** converts your WordPress images to **WebP** and **AVIF** and serves the best variant each visitor's browser supports — without ever changing your image URLs.

Everything runs on your server. No cloud processing, no API keys, no monthly fee, no "pro" tier.

= Why another one? =

Free image conversion plugins have a reputation for crashing on big images and leaking memory during bulk conversions. This plugin was written to not do that:

* **One image = one HTTP request.** Bulk conversion polls the server image by image. A crash on one file cannot poison the whole run.
* **Preflight memory check.** Before the image is loaded, the plugin estimates decoded memory size (`width × height × channels`) against the `memory_limit`. Oversized files are skipped with a clear reason instead of silently OOM-killing PHP.
* **Imagick streams to disk.** Uses `writeImage()` instead of `getImageBlob() + file_put_contents()`. No full in-memory copy of the output.
* **Memory cleanup everywhere.** GD and Imagick images are released inside `finally` blocks, even when exceptions fire.
* **No half-written files.** Every output is written to a temporary file and renamed only when it is complete.
* **Your images are safe.** The plugin never deletes the last usable copy of an image.
* **Persistent database-backed queue** with explicit states (pending / processing / done / skipped / failed), automatic retry, and stuck-row recovery (zombie workers older than 10 minutes are reset to pending on the next claim).

= Features =

* Convert JPG, JPEG, PNG (with transparency) and GIF (first frame) to WebP and/or AVIF
* On-upload conversion (enqueued, processed in background — does not slow the upload)
* Bulk convert Media Library with live progress
* Folder picker — convert any folder under the WordPress root, not only `/uploads/`
* Per-image preflight with configurable max source size (default 20 MB)
* Automatic Apache `.htaccess` rules; Nginx snippet provided for manual install
* AVIF preferred over WebP when the browser supports both
* Error log with rotation
* Queue tab (retry failed, clear done, reset all)
* Tools tab to delete the generated `.webp` / `.avif` files at once (uploaded WebP/AVIF images are kept)
* Media Library row action "Regenerate WebP/AVIF" per attachment
* Attachment edit screen shows a status table for every image size
* WP-CLI: `wp image-optim stats|queue|enqueue_media|enqueue_folder|run|convert|retry_failed|clear_done|reset`
* Parallel-worker-safe queue (atomic claim with retry on race loss)
* Real capability probe (1×1 encode test) — correctly disables AVIF on servers that claim support but lack a runtime AV1 codec
* GPLv2, no tracking, no telemetry, no API keys

= Technical notes =

The converted files are called `foo.jpg.webp` and `foo.jpg.avif` and are stored next to the original. Nothing in your posts, theme or stylesheets is rewritten: the browser still asks for `foo.jpg`, and the web server answers with the best file the browser says it understands.

Deactivating the plugin removes the rewrite rules, so visitors fall back to the original JPG/PNG/GIF. Generated `.webp`/`.avif` files are kept on disk (deactivation never deletes them).

= For developers =

Filters: `image_optim_abspath`, `image_optim_htaccess`, `image_optim_quality`.

Actions: `image_optim_before_convert`, `image_optim_after_convert`.

Source: https://github.com/JakSar77/image-optimalization

= Credits =

This plugin was inspired by four other plugins:

* [Images to WebP](https://wordpress.org/plugins/images-to-webp/) by KubiQ
* [Images to AVIF](https://wordpress.org/plugins/images-to-avif/) by KubiQ
* [Image Converter for WebP](https://wordpress.org/plugins/image-converter-webp/) by badasswp
* [Imagify](https://wordpress.org/plugins/imagify/) by WP Media

Image Optimalization is an independent project by Jakub Šarm. It is not affiliated with or endorsed by the authors of these plugins.

Bundled library: [jsTree](https://www.jstree.com/) 3.3.17, Copyright (c) 2014 Ivan Bozhanov, MIT License.

== Installation ==

1. Go to **Plugins → Add New** in WordPress admin.
2. Either search for *Image Optimalization* and click *Install Now*, or click *Upload Plugin* and upload the `image-optimalization.zip` file.
3. Click *Activate*.
4. Navigate to **Media → Image Optimalization**.
5. In **Settings** verify that WebP (and optionally AVIF) show up as supported in the *Server capabilities* card.
6. Open the **Bulk Convert** tab, click *Scan Media Library*, then *Start converting*.

For large libraries (thousands of images) using WP-CLI is dramatically faster — see the FAQ.

== Frequently Asked Questions ==

= What does the plugin need on the server? =

PHP 7.4 or higher, and either GD (compiled with WebP and/or AVIF support) or Imagick (with WebP/AVIF delegates). AVIF in GD requires PHP 8.1+ **and** a working AV1 encoder backend such as aom, rav1e or svt-av1 installed on the system. On activation the plugin does a real 1×1 encode test and disables formats that actually don't work, no matter what `gd_info()` claims. Activate it again after changing the PHP extensions.

= Will the plugin change my image URLs? =

No. `foo.jpg` stays `foo.jpg`. Converted files are stored as `foo.jpg.webp` and `foo.jpg.avif` alongside the original. The server's rewrite rules transparently serve the right variant based on the visitor's `Accept` header.

= How do I get the original image for debugging? =

On Apache, add `?no_avif` or `?no_webp` to the address of the image to leave out that format, or both (`?no_avif&no_webp`) to see the original file.

= Does it work with Nginx? =

Yes — choose *Serving method: None* in settings, then copy the ready-to-paste snippet from the **Tools** tab into your Nginx configuration (the `map` blocks into `http {}`, the `location` block into `server {}`).

= Will this break my site on deactivation? =

Not with the default settings: the originals are still in place and are simply served again. It is different if you turned on "Delete originals", because then the converted files are all that is left and nothing leads to them once the plugin is off. Keep a backup of the originals before you use that option.

= Does it work with Cloudflare? =

Yes, but Cloudflare's free plan doesn't vary the cache by `Accept` header out of the box. Either (1) add a Cloudflare *Cache Rule* that includes `Accept` in the cache key for paths matching `\.(jpe?g|png|gif)$`, or (2) bypass cache entirely for those paths. Otherwise Cloudflare will cache whichever variant the first visitor requested and serve it to everyone.

= Can I convert images outside the Media Library? =

Yes. In **Bulk Convert** the section *Or pick custom folders* shows a tree of folders under your WordPress root. Tick any folders, click *Scan selected folders*, and every image inside (recursively) is enqueued. The picker cannot leave the WordPress root.

= Does it support multisite? =

Not yet. The queue exists only for the main site of a network, so please use the plugin on single sites only.

= How fast is bulk conversion? =

Browser-based: ~1–2 images/second (single serial worker), limited by your PHP memory and the encoder.

With WP-CLI and parallel workers:

    nohup bash -c 'seq 6 | xargs -P 6 -I{} wp image-optim run' > /tmp/image-optim.log 2>&1 &
    disown

You can scale up to about one worker per CPU core. The queue's atomic `claim_next()` with race-retry ensures N parallel workers never claim the same row.

= Is there an uninstall cleanup? =

Deactivating: keeps everything on disk and in the DB; just removes rewrite rules.
Deleting: `uninstall.php` drops the queue and log tables and deletes the plugin's options. Generated `.webp`/`.avif` files on disk are kept (deleting them automatically would break your site while the plugin's options are already gone). Use the **Tools** tab *before* deleting the plugin if you want to get rid of output files too.

= Does it track me or phone home? =

No. There is zero telemetry, no external API calls, no "ping the author" code. GPLv2, audit it yourself.

== Screenshots ==

1. Settings — output formats, quality, engine, serving method, server capabilities probe
2. Bulk Convert — Media Library scan, folder picker, live progress with running stats
3. Queue — filterable table of pending / processing / done / skipped / failed rows
4. Tools — delete generated files, copy Nginx snippet, error log
5. Attachment edit screen — per-size conversion status and savings

== Changelog ==

= 1.3.3 =
* Fix (data loss): with "Delete originals" turned on, the converted files were deleted together with the original and nothing was left of the image.
* Fix (data loss): deleting the generated files in Tools also deleted images uploaded as WebP or AVIF, and converted files whose original no longer existed.
* Fix (data loss): "Regenerate WebP/AVIF" deleted converted files that could not be created again because their original was gone.
* Fix (data loss): an empty or incomplete converted file counted as finished, so the original could be deleted.
* Fix (data loss): when an image had been replaced under the same name, "Delete originals" deleted the new original although a converted file still showed the old image.
* Fix (data loss): after "Delete originals", another upload of the same name overwrote the converted files of the first image.
* Fix (data loss): an image uploaded as `photo.jpg.webp` next to `photo.jpg` was overwritten by converting the latter. Such uploads get another name now.
* Fix: deleting an attachment whose originals are gone deletes its converted files as well.
* Fix: with Imagick every conversion failed ("undefined method autoOrientImage").
* Fix: the `.htaccess` rules were missing after activation until the settings were saved.
* Fix: file names with an upper-case extension (`.JPG`) are served converted as well.
* Fix: with the Nginx snippet, browsers that accept AVIF got the original if only the WebP file existed.
* Fix: GD ignored the EXIF orientation of photos.
* Fix: a folder PHP may not read ended the whole folder scan with a fatal error.
* Security: names of folders are shown as plain text in the folder picker.
* Fix: image sizes with a numeric name and plugins that return nothing from `mod_rewrite_rules` caused a fatal error.
* Fix: activation over the REST API did not recognise GD and wrote no rules.
* Fix: `memory_limit` and the time limit are only ever raised, never lowered.
* Fix: no deprecation notices on PHP 8.5.
* Converted files are written to a temporary file first, so an interrupted conversion never leaves half a file behind.

= 1.3.2 =
* Admin UI: dashbar now fits all 6 stat tiles on one row at wide viewports (no more orphaned Failed cell). Pill tabs are larger and use an accent gradient on the active tab for clearer focus.

= 1.3.1 =
* Admin UI polish — fullscreen layout, gradient hero header with plugin logo and primary CTA, pill-style segmented tabs, larger stat tiles with gradient dashicons, shimmering progress bar, dark terminal-style log console.

= 1.3.0 =
* Admin UI redesign — card-based layout, always-visible dashboard bar with live stats, capability chips, help tooltips, chip-style queue filters, progress bar with ETA, animated "now processing" line.
* Media Library list view: new "Optimized" column showing per-attachment WEBP/AVIF coverage (X / total sizes) + inline Regenerate link.
* Auto-refresh: dashboard and Bulk Convert stats update every 5 seconds while the page is open (pauses when tab is hidden).
* Log console styled as terminal output with level prefixes.

= 1.2.4 =
* Fix: capability probe now runs a real 1×1 encode test before reporting WebP/AVIF support. Previously some Linux PHP builds reported AVIF support when the runtime AV1 codec backend (aom/rav1e/svt-av1) was actually missing, causing every conversion to fail with "No codec available". The General tab now correctly disables unsupported formats.

= 1.2.3 =
* Fix: Queue::enqueue() now re-queues existing done/skipped rows too, not just failed. Enqueuing a path explicitly (CLI or UI) always means "run this now". Enables recovery after manually deleting broken sibling files on disk.

= 1.2.2 =
* Fix: GD and Imagick converters no longer leave zero-byte output files on encoder failure. A zero-byte sibling would cause Apache's `.htaccess` `-f` check to serve an empty response. Now treated as failure + partial file removed.

= 1.2.1 =
* Fix: race condition in Queue::claim_next() caused parallel workers to exit early (interpreting a lost race as "queue empty"), collapsing real parallelism to ~1 worker. Now retries on race loss.

= 1.2.0 =
* WP-CLI commands: `wp image-optim stats|queue|enqueue_media|enqueue_folder|run|convert|retry_failed|reset|clear_done`.
* Media Library row action "Regenerate WebP/AVIF".
* Attachment edit screen: status table showing which sizes have siblings and how much each saved.
* Tools: copy-to-clipboard for the Nginx snippet.
* .pot starter file for translators.

= 1.1.0 =
* Add folder picker (jsTree) — scan any folder inside the WordPress root for images, not only the Media Library.
* Path traversal protection on folder scan endpoints.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.3.3 =
Fixes several ways in which images could be lost and makes conversion with Imagick work. Please update, and do not use "Delete originals" with an older version. If you use the Nginx snippet, copy it again from the Tools tab.

= 1.2.4 =
Important capability-probe fix. If you were seeing a lot of AVIF conversion failures, this release lets the plugin correctly detect that your server's AV1 encoder backend is missing and disable AVIF in the UI.

= 1.2.2 =
Strongly recommended — earlier versions could leave zero-byte `.webp`/`.avif` files on encoder failure, which Apache would then happily serve as empty content.

= 1.2.1 =
Required for parallel bulk conversion. Earlier versions had a race condition that silently collapsed parallel workers back to a single worker.
