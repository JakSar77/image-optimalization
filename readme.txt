=== JakSar WebP & AVIF Converter ===
Contributors: jaksar77
Donate link: https://jakubsarm.eu/
Tags: webp, avif, webp-converter, image-converter, wp-cli
Requires at least: 5.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Convert JPG, PNG and GIF images to smaller WebP and AVIF copies on your own server. Originals are kept by default. No cloud, no API keys.

== Description ==

**JakSar WebP & AVIF Converter** converts the images in your WordPress uploads folder to **WebP** and **AVIF** and serves the best variant each visitor's browser supports — without ever changing your image URLs.

Everything runs on your server. No cloud processing, no API keys, no monthly fee, no "pro" tier.

The plugin works only inside the uploads folder of your site (`wp-content/uploads` by default, as WordPress reports it): it reads the images there. Converted files and the plugin's temporary files are written only inside the uploads folder. The Apache rules go into `.htaccess` through WordPress's own rewrite API. Images in themes, plugins or any other folder are not converted. Besides the Media Library, that covers any other image in the uploads folder, for example files put there by FTP or created by other plugins.

By default your originals stay where they are. The plugin only adds `.webp` and `.avif` copies next to them. The optional setting *Delete originals* is off until you turn it on; see "Delete originals" below before you do.

= How it is built =

Converting a whole library is heavy work for a web server. The plugin is built around these rules:

* **One image = one HTTP request.** Bulk conversion polls the server image by image. A crash on one file cannot poison the whole run.
* **Preflight memory check.** Before the image is loaded, the plugin estimates decoded memory size (`width × height × channels`) against the `memory_limit`. Oversized files are skipped with a clear reason instead of silently OOM-killing PHP.
* **Imagick streams to disk.** Uses `writeImage()` instead of `getImageBlob() + file_put_contents()`. No full in-memory copy of the output.
* **Memory cleanup everywhere.** GD and Imagick images are released inside `finally` blocks, even when exceptions fire.
* **No half-written files.** Every output is written to a temporary file and renamed only when it is complete.
* **The colours stay the same.** With Imagick a copy keeps the colour profile of its source (Display P3, Adobe RGB). An image whose colours a copy would change is skipped with the reason.
* **Animations keep moving.** Animated GIF and PNG images are left as they are, because a copy would stand still.
* **The last usable copy is never deleted.** The plugin never deletes an image of its own accord when that would leave no usable copy of it.
* **Persistent database-backed queue** with explicit states (pending / processing / done / skipped / failed), automatic retry, and recovery of the rows of workers that died. An image that brings the server down three times fails with the reason instead of being tried forever.

= Features =

* Convert JPG, JPEG, PNG (with transparency) and still GIF images to WebP and/or AVIF
* Works inside the uploads folder only: Media Library images and any other image below it, for example files uploaded by FTP or created by other plugins. Converted files and the plugin's temporary files are written only inside the uploads folder; the Apache rules go into `.htaccess` through WordPress's own rewrite API
* **Originals are kept by default.** *Delete originals* is an opt-in setting, off by default. If you turn it on, the converted files are all that is left of those images, and nothing serves them once the plugin is deactivated or the Nginx snippet is removed. Keep a backup
* On-upload conversion (enqueued, processed in background — does not slow the upload)
* Bulk convert the Media Library with live progress. Close the tab and WP-Cron carries on in the background; *Pause* stops it
* Uploads and single images go ahead of a running bulk conversion
* Folder picker — convert any folder inside the uploads folder, also images that are not in the Media Library
* Per-image preflight with configurable max source size (default 20 MB)
* Automatic Apache `.htaccess` rules; Nginx snippet provided for manual install
* AVIF preferred over WebP when the browser supports both
* Error log with rotation
* Queue tab (retry failed, clear done, reset all)
* **Serving check**: asks your site for one of its own converted images, the way a browser does, and tells you whether the server really hands out the copy, whether a cache or CDN in front of it respects the Accept header, and what to change if not. In the Tools tab, in WP-CLI and in Site Health
* Tools tab to delete the generated `.webp` / `.avif` files at once (uploaded WebP/AVIF images are kept)
* Media Library row action "Regenerate WebP/AVIF" per attachment
* Attachment edit screen shows a status table for every image size
* WP-CLI: `wp jaksar-converter stats|queue|check|enqueue_media|enqueue_folder|run|convert|retry_failed|clear_done|reset`
* Parallel-worker-safe queue (atomic claim with retry on race loss)
* Real capability probe (1×1 encode test, made in memory) — correctly disables AVIF on servers that claim support but lack a runtime AV1 codec
* GPLv2, no tracking, no telemetry, no API keys

= Technical notes =

The converted files are called `foo.jpg.webp` and `foo.jpg.avif` and are stored next to the original, inside the uploads folder. Temporary files of a conversion are written there as well, next to the source image. Nothing in your posts, theme or stylesheets is rewritten: the browser still asks for `foo.jpg`, and the web server answers with the best file the browser says it understands.

= Delete originals =

With the default settings the originals are never deleted. Deactivating the plugin removes the Apache rewrite rules, so visitors get the original JPG/PNG/GIF again. With Nginx the snippet keeps working until you remove it yourself. Generated `.webp`/`.avif` files are kept on disk (deactivation never deletes them).

If you turn on *Delete originals* (Settings tab, off by default), the plugin deletes an original once every enabled format has been made. From then on the converted files are all that is left of that image, and nothing serves them once the plugin is deactivated or the Nginx snippet is removed; a browser that supports neither WebP nor AVIF cannot show the image at all. Keep a backup of your originals before you use this option. Even then the plugin deletes an original only when a usable converted file stays behind.

= For developers =

Filters: `jaksar_converter_htaccess`, `jaksar_converter_quality`.

Actions: `jaksar_converter_before_convert`, `jaksar_converter_after_convert`.

Source code and documentation: https://github.com/JakSar77/webp-avif-converter

= Bundled library =

[jsTree](https://www.jstree.com/) 3.3.17, Copyright (c) 2014 Ivan Bozhanov, MIT License. The files in `assets/jstree/` are the unmodified minified release; its source code is at https://github.com/vakata/jstree/tree/3.3.17.

== Installation ==

1. Go to **Plugins → Add Plugin** in WordPress admin.
2. Either search for *JakSar WebP & AVIF Converter* and click *Install Now*, or click *Upload Plugin* and upload the `jaksar-webp-avif-converter.zip` file.
3. Click *Activate*.
4. Navigate to **Media → JakSar WebP & AVIF Converter**.
5. In **Settings** verify that WebP (and optionally AVIF) show up as supported in the *Server capabilities* card.
6. Open the **Bulk Convert** tab, click *Scan Media Library*, then *Start converting*. You can close the tab: WP-Cron carries on in the background, only more slowly.

For large libraries (thousands of images) using WP-CLI is dramatically faster — see the FAQ.

== Frequently Asked Questions ==

= What does the plugin need on the server? =

PHP 7.4 or higher, and either GD (compiled with WebP and/or AVIF support) or Imagick (with WebP/AVIF delegates). AVIF in GD requires PHP 8.1+ **and** a working AV1 encoder backend such as aom, rav1e or svt-av1 installed on the system. On activation the plugin does a real 1×1 encode test and disables formats that actually don't work, no matter what `gd_info()` claims. Activate it again after changing the PHP extensions.

On Apache the site needs pretty permalinks, because with plain ones WordPress writes no rules to `.htaccess`. The settings page warns about it. WP-CLI does not run as Apache, so `wp plugin activate` cannot write the Apache rules (they are written on the next visit to any wp-admin screen) and `wp plugin deactivate` cannot remove them: if the plugin's block is left in `.htaccess`, it keeps serving the copies until you deactivate the plugin once from the Plugins screen of the admin (activate it there first if it is already off).

= Will the plugin change my image URLs? =

No. `foo.jpg` stays `foo.jpg`. Converted files are stored as `foo.jpg.webp` and `foo.jpg.avif` alongside the original. The server's rewrite rules transparently serve the right variant based on the visitor's `Accept` header.

= Does the plugin delete my original images? =

Not unless you ask it to. *Delete originals* is a setting in the Settings tab and it is off by default; with it off, the originals are never touched and the plugin only adds `.webp`/`.avif` files next to them.

If you turn it on, the plugin deletes an original once every enabled format exists for it. The converted files are then all that is left of the image, and they are served only by the plugin's rewrite rules (or by your Nginx snippet). Deactivate the plugin or remove the snippet and nothing serves them any more. Keep a backup of the originals before you use this option.

= Does it save disk space? =

No, it uses more. The plugin adds `.webp` and `.avif` copies next to your originals, so the uploads folder grows. What gets smaller is what your visitors download: a browser that understands the new formats receives the lighter copy. Only the optional *Delete originals* setting frees disk space, and it comes with the cautions in "Does the plugin delete my original images?" above.

= Why was an image skipped? =

The Queue tab says why. The usual reasons: the image is animated, so a copy would stand still; a copy would change its colours (a CMYK JPEG, a colour profile that WebP and AVIF cannot hold, or any colour profile other than sRGB when GD does the work, because GD cannot keep one); it is larger than the *Max source size* or would not fit into the memory of PHP; or the copy was not smaller than the original. Visitors get the original of a skipped image.

= Do I have to keep the Bulk Convert tab open? =

No. A minute after you close it, WP-Cron takes over and converts in the background, only more slowly. WP-Cron runs when the site has visitors, so on a quiet site use a real cron job or WP-CLI. *Pause* stops a bulk conversion; new uploads are still converted.

= How do I get the original image for debugging? =

Add `?no_avif` or `?no_webp` to the address of the image to leave out that format, or both (`?no_avif&no_webp`) to see the original file. On Nginx, this needs the snippet from version 2.0.1 or later.

= Does it work with Nginx? =

Yes — choose *Serving method: None* in settings, then copy the ready-to-paste snippet from the **Tools** tab into your Nginx configuration (the `map` blocks into `http {}`, the `location` block into `server {}`).

= Will this break my site on deactivation? =

Not with the default settings: the originals are still in place and are simply served again. With Nginx the snippet keeps working until you remove it yourself. It is different if you turned on *Delete originals*, because then the converted files are all that is left and nothing leads to them once the plugin is off. Keep a backup of the originals before you use that option.

= How do I know that visitors get the converted images? =

Converting is only half of the work: the web server has to answer the address of an image with its copy, and nothing says so when it does not. Visitors simply keep getting the heavy original. Open the **Tools** tab and click *Run the check* (or run `wp jaksar-converter check`).

The plugin asks the site for one of its own converted images per format, the way a browser does, and shows what comes back: whether the copy is handed out, whether a browser that does not ask for it still gets the original, whether the answers carry `Vary: Accept`, and whether a cache or CDN in front of the site (Cloudflare, for example) keeps one answer for everybody. If something is wrong, it says what to change. It reads one image per format and changes nothing. The result of the last run also shows up on the Site Health screen of WordPress.

Some hosts do not let a site call itself. The check then says so, and says nothing about your visitors: open an image of your site in a browser and look at its type under Network in the developer tools. Under WP-CLI the Apache rules may not be in `.htaccess` yet (see above), so a failure right after `wp plugin activate` can be only that.

= Does it work with Cloudflare? =

Yes, but Cloudflare ignores the `Accept` header by default and would give everybody the variant the first visitor got. Create a Cache Rule for the paths of your images (`jpg`, `jpeg`, `png`, `gif`) and either use its *Vary* setting to vary by `Accept` for `image/avif` and `image/webp`, or bypass the cache for them. Both work on the free plan. Purge the cache afterwards.

= Can I convert images that are not in the Media Library? =

Yes, as long as they are inside the uploads folder, for example files uploaded by FTP or created by other plugins. In **Bulk Convert** the section *Or pick folders in the uploads folder* shows a tree of the folders inside the uploads folder. Tick any folders, click *Scan selected folders*, and every image inside (recursively) is enqueued. The picker cannot leave the uploads folder. It lists the sub-folders of the uploads folder, so images that lie directly in the uploads folder (not in any sub-folder) and top-level folders with unusual names (double spaces, `%` signs, angle brackets) cannot be ticked there: reach such images with `wp jaksar-converter enqueue_folder .` (the dot is the whole uploads folder).

With WP-CLI, `wp jaksar-converter enqueue_folder 2026/12 --only-missing` takes a path relative to the uploads folder (or an absolute path inside it). `wp jaksar-converter convert <path>` converts one file inside the uploads folder; the path is absolute or relative to the uploads folder (the current directory is tried first).

= Are images in my theme or plugin folders converted? =

No. Converted files and the plugin's temporary files are written only inside the uploads folder, so images in a theme, in a plugin or anywhere else on the site cannot be converted. The converted files are stored next to their source image, and nothing is written to theme or plugin folders: they are replaced when a theme or plugin is updated, and many hosts make them read-only. The Apache rules go into `.htaccess` through WordPress's own rewrite API.

= Does it support multisite? =

Not yet. Its settings would be shared by all sites of the network, so the administrator of one site could change them for the others. That is why the plugin cannot be activated on a multisite network.

= How fast is bulk conversion? =

Browser-based: ~1–2 images/second (single serial worker), limited by your PHP memory and the encoder.

With WP-CLI and parallel workers:

    nohup bash -c 'seq 6 | xargs -P 6 -I{} wp jaksar-converter run' > /tmp/jaksar-converter.log 2>&1 &
    disown

You can scale up to about one worker per CPU core. The queue's atomic `claim_next()` with race-retry ensures N parallel workers never claim the same row.

= I used Image Optimalization or Lighter Images from GitHub. How do I switch? =

JakSar WebP & AVIF Converter is the same project under a new name and a new slug. It replaces the earlier GitHub versions called Image Optimalization and Lighter Images 2.x. Deactivate the earlier plugin, then install and activate this one, and delete the earlier one afterwards. Never run them together: the two could delete each other's converted images. This plugin does nothing, and shows a notice, while Image Optimalization or Lighter Images 2.x is active, so deactivate the earlier plugin before you activate this one.

The converted files stay and are used again. The settings and the queue are not taken over, because the options and tables have new names: check the Settings tab once. Run Bulk Convert once with *Only images without an existing .webp/.avif sibling* unticked, so that the copies of animated images and of images with a colour profile are redone. Copies that an earlier version made in theme or plugin folders are no longer touched by the plugin, but they are still served by the rewrite rules, so delete leftover `image.ext.webp` / `image.ext.avif` files there by hand.

The WP-CLI command is `wp jaksar-converter` now (it was `wp image-optim` or `wp lighter-images`), and the hooks are named `jaksar_converter_*` instead of `image_optim_*` or `lighter_images_*`. Update your own code and scripts that use them. The filter that moved the root of the folder picker (`image_optim_abspath`, `lighter_images_abspath`) no longer exists: the plugin works only inside the uploads folder.

= Is there an uninstall cleanup? =

Deactivating: keeps your settings, the queue, the log and all generated files; it only removes the rewrite rules and stops the background job.
Deleting: `uninstall.php` drops the queue and log tables and deletes the plugin's options. Generated `.webp`/`.avif` files on disk are kept on purpose: if you used *Delete originals*, they are the only copies of those images. Use the **Tools** tab *before* deleting the plugin if you want them gone too.

= Does it track me or phone home? =

No. There is zero telemetry, no external API calls, no "ping the author" code. GPLv2, audit it yourself.

== Screenshots ==

1. Settings — output formats, quality, engine, serving method, server capabilities probe
2. Bulk Convert — Media Library scan, folder picker, live progress with running stats
3. Queue — filterable table of pending / processing / done / skipped / failed rows
4. Tools — delete generated files, copy Nginx snippet, error log
5. Attachment edit screen — per-size conversion status and savings

== Changelog ==

= 2.1.3 =
* Fix: the card under the tabs of the admin page touched them. A rule of WordPress itself (`.wrap h2.nav-tab-wrapper`) took the space below and inside the tabs away, on every tab. The tabs keep their space now.

= 2.1.2 =
* New: *Check that visitors get the converted images* in the Tools tab and `wp jaksar-converter check`. The plugin asks the site for one of its own converted images, as a browser does, and reports whether the server hands out the copy, whether the original still goes to a browser that does not ask for it, whether the answers say `Vary: Accept`, and whether a cache or CDN in front of the site ignores the Accept header. It gives advice for Apache, Nginx and caches, and changes nothing.
* New: the result of the last check is shown in Site Health. Saving the settings forgets it, because it was about the settings before.
* Readme: the tag `webp-converter` replaces `image-optimization`.

= 2.1.1 =
* New: Czech translation (cs_CZ), included with the plugin. The plugin now loads the translations in its `languages` folder; a translation from translate.wordpress.org still takes precedence.

= 2.1.0 =
* New name: JakSar WebP & AVIF Converter (was Lighter Images). New slug and text domain `jaksar-webp-avif-converter`, hooks `jaksar_converter_*`, WP-CLI command `wp jaksar-converter`, new option and table names. See the FAQ for switching over.
* Conversion and everything the plugin writes (converted files, temporary files) are limited to the uploads folder. The folder picker starts there, WP-CLI takes paths inside it, and rows of the queue that point outside it are skipped with the reason. Images in themes, plugins or elsewhere are not converted any more.
* The capability probe encodes its 1×1 test image in memory and writes no file. The only other file the plugin changes is `.htaccess`, through WordPress's own rewrite API.
* `wp jaksar-converter convert <path>` takes an absolute path or a path relative to the uploads folder (the current directory is tried first).
* WP-CLI cannot write or remove the Apache rules, because it does not run as Apache. After `wp plugin activate` they are written on the next visit to any wp-admin screen; after `wp plugin deactivate` a leftover block keeps serving the copies until you deactivate the plugin once from the admin.
* Copies that an earlier version made in theme or plugin folders are no longer touched by the plugin but are still served by the rewrite rules: delete leftover `image.ext.webp` / `image.ext.avif` files there by hand.
* The plugin also does nothing while Lighter Images 2.x is active.
* Removed the filter that moved the root of the folder picker (`lighter_images_abspath`, `jaksar_converter_abspath` after the rename). The root is always the uploads folder.
* Readme: says plainly that originals are kept unless *Delete originals* is turned on, and what that option means.
* Fix: the Media Library shows *Not converted: outside the uploads folder* instead of a Regenerate link for a file outside the uploads folder.
* Fix: an image is skipped, with the reason, instead of failing when an uploaded file already has the name of its converted copy (`photo.jpg.webp` next to `photo.jpg`).

= 2.0.1 =
* Security: on multisite, the administrator of one site could change the settings of the whole network and, through the folder picker, convert the images of other sites or delete their originals. The plugin cannot be activated on multisite any more, and does nothing there if it is active already.
* Fix: on Apache, an empty `.webp` or `.avif` file that some other tool left next to an image was sent instead of the original.
* Fix: on Apache, originals went out without `Vary: Accept`, so a cache in between could give everybody the original that a visitor without AVIF or WebP got, even once the converted file existed.
* Fix: after an update, the rules of the previous version stayed in `.htaccess` until the settings were saved. The plugin writes them again on the next visit to the admin now.
* Fix: the memory check ran before the plugin raised the memory limit for a conversion, so on hosts with a low limit images were skipped that would have fit.
* Fix: "Delete originals" only worked while the Bulk Convert tab was open. Images that WP-Cron or WP-CLI converted, among them new uploads and the rest of a bulk run after the tab was closed, kept their originals. Those are deleted now as well, with the same checks. The original of a new upload waits until WordPress has made all its sizes.
* Fix: the Saved counter added up the WebP and the AVIF copy of every image, although a visitor gets only one of them. Each image counts once now, with the copy that is served first: AVIF where there is one and the rules serve it, WebP otherwise.
* Fix: `wp lighter-images convert` also converted an image of the queue that it had not been given. `convert` and `run` ended with exit code 0 even when an image failed; it is 1 now, and the reason is shown.
* The Nginx snippet understands `?no_avif` and `?no_webp` as well, like the Apache rules. Copy it again from the Tools tab to use them.

= 2.0.0 =
* New name: Image Optimalization is now Lighter Images, ready for the WordPress.org plugin directory. The folder, the text domain, the WP-CLI command (`wp lighter-images`), the database tables, the options and the hooks (`lighter_images_*`) are renamed as well. See the FAQ for switching over.
* Animated GIF and PNG images are no longer turned into still copies. They are skipped with the reason, and still copies made by older versions are removed when the image is converted again.
* With Imagick, copies keep the colour profile of their source, so photos in Display P3 or Adobe RGB no longer come out paler. Images whose colours a copy would change are skipped with the reason: CMYK JPEGs, profiles that WebP and AVIF cannot hold, and any profile other than sRGB when GD does the work.
* Bulk conversion goes on in the background through WP-Cron when you close the tab. A new *Pause* button stops it.
* Uploads and single images go ahead of a running bulk conversion, also while it is paused.
* An image that brings the server down three times fails with the reason instead of being tried forever.
* Fix: on sites west of UTC, images still being converted were handed to a second worker, and on sites east of UTC stuck rows waited hours longer than ten minutes. The queue keeps its times in UTC now.
* The browser, WP-Cron and WP-CLI convert with the same code, so the `lighter_images_before_convert` and `lighter_images_after_convert` actions fire for all of them.
* Database queries, escaping and nonce checks follow the WordPress coding standards.
* Lighter Images does nothing while Image Optimalization is still active, so that the two cannot delete each other's converted files.
* The settings page warns when plain permalinks keep WordPress from writing the rules to `.htaccess`.
* Fix: on servers that cannot write AVIF, every image left a failed AVIF row behind. Only the formats the server can write are queued now.
* Fix: the saved space failed with a database error once a converted file came out larger than its original, with "Skip larger" turned off.
* Fix: the Regenerate links in the Media Library were shown to editors and authors, who were then turned away.
* Fix: Bulk Convert retried forever once the page had expired. It stops now and asks for a reload.
* Fix: pressing Start again right after stopping could run two conversions at a time.
* Fix: resetting the queue during a conversion could mark a new row as done.
* Fix: on MySQL before 5.7 and MariaDB before 10.2 the queue table was never created, and the plugin silently converted nothing. Activation now also fails with a message when the database does not create the table.
* Fix: images whose names differ only in upper and lower case or in accents, and images in deep folders, were queued only once.
* Fix: the Bulk Convert log showed skipped and failed images as OK. It shows them as such now, with the reason.
* Fix: the status column in the Media Library list had no styles.
* Fix: the buttons of the Queue tab did nothing when their request failed.
* Fix: conversions that the server killed left a hidden temporary file next to the image. Such files are removed about a day later.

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
* WP-CLI commands: `wp image-optim stats|queue|enqueue_media|enqueue_folder|run|convert|retry_failed|reset|clear_done` (now `wp jaksar-converter`).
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

= 2.1.0 =
Renamed to JakSar WebP & AVIF Converter, with a new slug, hooks and WP-CLI command. Only images inside the uploads folder are converted now. Coming from an earlier GitHub version? See the FAQ.
