# Changelog

All notable changes to this plugin are documented here. This file follows the
conventions of [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the
project adheres loosely to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The same changelog in WordPress.org readme format lives in `readme.txt`.

## [2.1.3] — 2026-12-15

### Fixed
- The first card of every tab of the admin page touched the tabs above it. The
  core rule `.wrap h2.nav-tab-wrapper` (`margin: 0`, `padding-bottom: 0`,
  specificity 0,2,1) beat the plain `.io-tabs` selector and removed the space
  below and inside the tabs. The rule in `assets/admin.css` now names
  `.jaksar-converter-wrap h2.io-tabs.nav-tab-wrapper` and wins.

## [2.1.2] — 2026-12-15

### Added
- **Serving check.** The Tools tab has a *Check that visitors get the converted
  images* card, and there is `wp jaksar-converter check` (exit code 1 when visitors
  do not get the copies). The plugin requests one converted image per format from
  its own site with the `Accept` header of a browser that knows the format, and
  then once with `*/*`. It reports whether the copy comes back, whether the
  original still goes to a browser that does not ask for it, whether the answers
  carry `Vary: Accept`, and whether a cache or CDN in front of the site keeps one
  answer for everybody (the second request gets the copy the first one left
  behind). The advice depends on what was found: Nginx without the snippet, plain
  permalinks, rules missing from `.htaccess`, a cache that ignores `Accept`. It
  reads, changes nothing, and says "cannot check" when the site cannot call
  itself.
- The result of the last check is a test in Site Health. The test makes no
  request of its own, it shows the stored result. Saving the settings forgets
  the result, because it was about the settings before.
- `includes/class-serving-check.php`; `uninstall.php` deletes the stored result.

### Changed
- Readme: the tag `webp-converter` replaces `image-optimization`.

## [2.1.1] — 2026-12-14

### Added
- Czech translation (`cs_CZ`) in `languages/`.
- The plugin loads the translations in its own `languages/` folder
  (`includes/class-i18n.php`). A language pack from translate.wordpress.org
  still takes precedence over the bundled files.

## [2.1.0] — 2026-12-11

### Changed
- **New name:** Lighter Images is now JakSar WebP & AVIF Converter. The slug and
  the text domain are `jaksar-webp-avif-converter`, the hooks are
  `jaksar_converter_*`, the WP-CLI command is `wp jaksar-converter`, and the
  options and database tables have new names. Settings and queue are not taken
  over, the converted files are.
- Conversion and everything the plugin writes (converted files, temporary files)
  are limited to the uploads folder that WordPress reports. The folder picker
  starts there, WP-CLI takes paths inside it, and rows of the queue that point
  outside it are skipped with the reason. Images in themes, plugins or
  elsewhere are not converted any more.
- The capability probe encodes its 1×1 test image in memory and writes no file.
  The only other file the plugin changes is `.htaccess`, through WordPress's own
  rewrite API.
- `wp jaksar-converter convert <path>` takes an absolute path or a path relative
  to the uploads folder (the current directory is tried first).
- WP-CLI cannot write or remove the Apache rules, because it does not run as
  Apache. After `wp plugin activate` they are written on the next visit to any
  wp-admin screen; after `wp plugin deactivate` a leftover block keeps serving
  the copies until you deactivate the plugin once from the admin.
- Copies that an earlier version made in theme or plugin folders are no longer
  touched by the plugin but are still served by the rewrite rules: delete
  leftover `image.ext.webp` / `image.ext.avif` files there by hand.
- The plugin also does nothing while Lighter Images 2.x is active.
- The readme says plainly that originals are kept unless *Delete originals* is
  turned on, and that the converted files are all that is left after that.

### Removed
- The filter that moved the root of the folder picker (`lighter_images_abspath`,
  `jaksar_converter_abspath` after the rename). The root is always the uploads
  folder.

### Fixed
- The Media Library shows *Not converted: outside the uploads folder* instead of
  a Regenerate link for a file outside the uploads folder.
- An image is skipped, with the reason, instead of failing when an uploaded file
  already has the name of its converted copy (`photo.jpg.webp` next to
  `photo.jpg`).

## [2.0.1] — 2026-12-02

### Security
- On multisite, the administrator of one site could change the settings of the
  whole network and, through the folder picker, convert the images of other
  sites or delete their originals. The plugin cannot be activated on multisite
  any more, and does nothing there if it is active already.

### Fixed
- On Apache, an empty `.webp` or `.avif` file that some other tool left next to
  an image was sent instead of the original.
- On Apache, originals went out without `Vary: Accept`, so a cache in between
  could give everybody the original that a visitor without AVIF or WebP got,
  even once the converted file existed.
- After an update, the rules of the previous version stayed in `.htaccess` until
  the settings were saved. The plugin writes them again on the next visit to the
  admin now.
- The memory check ran before the plugin raised the memory limit for a
  conversion, so on hosts with a low limit images were skipped that would have
  fit.
- "Delete originals" only worked while the Bulk Convert tab was open. Images
  that WP-Cron or WP-CLI converted, among them new uploads and the rest of a
  bulk run after the tab was closed, kept their originals. Those are deleted
  now as well, with the same checks. The original of a new upload waits until
  WordPress has made all its sizes.
- The Saved counter added up the WebP and the AVIF copy of every image,
  although a visitor gets only one of them. Each image counts once now, with
  the copy that is served first: AVIF where there is one and the rules serve
  it, WebP otherwise.
- `wp lighter-images convert` also converted an image of the queue that it had
  not been given. `convert` and `run` ended with exit code 0 even when an image
  failed; it is 1 now, and the reason is shown.

### Added
- The Nginx snippet understands `?no_avif` and `?no_webp` as well, like the
  Apache rules. Copy it again from the Tools tab to use them.

## [2.0.0] — 2026-12-01

### Changed
- **New name:** Image Optimalization is now Lighter Images, ready for the
  WordPress.org plugin directory. The folder, the text domain, the WP-CLI command
  (`wp lighter-images`), the database tables, the options and the hooks
  (`lighter_images_*`) are renamed as well. Settings are not taken over from
  Image Optimalization, the converted files are.
- Animated GIF and PNG images are skipped instead of being turned into still
  copies, and still copies made by older versions are removed when the image is
  converted again.
- With Imagick, copies keep the colour profile of their source, so photos in
  Display P3 or Adobe RGB no longer come out paler. Images whose colours a copy
  would change are skipped with the reason: CMYK JPEGs, profiles that WebP and
  AVIF cannot hold, and any profile other than sRGB when GD does the work.
- The browser, WP-Cron and WP-CLI convert with the same code, so the
  `lighter_images_before_convert` and `lighter_images_after_convert` actions
  fire for all of them.
- Database queries, escaping and nonce checks follow the WordPress coding
  standards; Plugin Check reports no errors and no warnings.
- Lighter Images does nothing while Image Optimalization is still active, so
  that the two cannot delete each other's converted files.

### Added
- Bulk conversion goes on in the background through WP-Cron when the tab is
  closed, and a *Pause* button stops it.
- Uploads and single images go ahead of a running bulk conversion, also while
  it is paused.
- The settings page warns when plain permalinks keep WordPress from writing the
  rules to `.htaccess`.

### Fixed
- On sites west of UTC, images still being converted were handed to a second
  worker, and on sites east of UTC stuck rows waited hours instead of ten
  minutes. The queue keeps its times in UTC now.
- An image that brings the server down three times fails with the reason
  instead of being tried forever.
- On servers that cannot write AVIF, every image left a failed AVIF row
  behind. Only the formats the server can write are queued now.
- The saved space failed with a database error once a converted file came out
  larger than its original, with "Skip larger" turned off.
- The Regenerate links in the Media Library were shown to editors and authors,
  who were then turned away.
- Bulk Convert retried forever once the page had expired. It stops now and asks
  for a reload.
- Pressing Start again right after stopping could run two conversions at a time.
- Resetting the queue during a conversion could mark a new row as done, because
  the numbering of the rows started again.
- On MySQL before 5.7 and MariaDB before 10.2 the queue table was never
  created, and the plugin silently converted nothing. Activation now also fails
  with a message when the database does not create the table.
- Images whose names differ only in upper and lower case or in accents, and
  images in deep folders, were queued only once.
- The Bulk Convert log showed skipped and failed images as OK. It shows them
  as such now, with the reason.
- The status column in the Media Library list had no styles.
- The buttons of the Queue tab did nothing when their request failed.
- Conversions that the server killed left a hidden temporary file next to the
  image. Such files are removed about a day later.

## [1.3.3] — 2026-12-01

### Fixed
- **Data loss:** with "Delete originals" turned on, the converted files were
  deleted together with the original and nothing was left of the image.
- **Data loss:** deleting the generated files in Tools also deleted images
  uploaded as WebP or AVIF, and converted files whose original no longer existed.
- **Data loss:** "Regenerate WebP/AVIF" deleted converted files that could not be
  created again because their original was gone.
- **Data loss:** an empty or incomplete converted file counted as finished, so the
  original could be deleted.
- **Data loss:** when an image had been replaced under the same name, "Delete
  originals" deleted the new original although a converted file still showed the
  old image.
- **Data loss:** after "Delete originals", WordPress gave the name of a deleted
  original to the next upload, and converting that one overwrote the converted
  files of the first image.
- **Data loss:** an image uploaded as `photo.jpg.webp` next to `photo.jpg` was
  overwritten by converting the latter. Such uploads get another name now.
- Deleting an attachment whose originals are gone deletes its converted files as
  well.
- With Imagick every conversion failed ("Call to undefined method
  Imagick::autoOrientImage()").
- The `.htaccess` rules were missing after activation until the settings were saved.
- File names with an upper-case extension (`.JPG`) are served converted as well.
- Nginx snippet: browsers that accept AVIF got the original if only the WebP file
  existed.
- GD ignored the EXIF orientation of photos.
- A folder PHP may not read ended the whole folder scan with a fatal error.
- Image sizes with a numeric name and plugins that return nothing from
  `mod_rewrite_rules` caused a fatal error.
- Activation over the REST API did not recognise GD and wrote no rules.
- `memory_limit` and the time limit are only ever raised, never lowered.
- No deprecation notices on PHP 8.5.

### Security
- Names of folders are shown as plain text in the folder picker. A folder with a
  crafted name could run a script in the browser of the administrator.

### Changed
- Converted files are written to a temporary file and renamed when complete.
- All deleting of originals and converted files is in one class. Its rule: the
  plugin never deletes the last usable copy of an image.

### Documentation
- Removed the description of four hooks the code never called
  (`image_optim_sizes`, `image_optim_should_process`, `image_optim_enqueued`,
  `image_optim_failed`).

## [1.3.2] — 2026-04-23

### Fixed
- Dashbar now fits all 6 stat tiles on one row at wide viewports (no more
  orphaned Failed cell).

### Changed
- Pill tabs are larger and use an accent gradient on the active tab for
  clearer visual focus.

## [1.3.1] — 2026-04-23

### Changed
- Admin UI polish: fullscreen layout (no longer clipped to 1180 px), gradient
  hero header with plugin logo + primary CTA, pill-style segmented tabs,
  larger stat tiles with gradient dashicons, shimmering progress bar,
  dark terminal-style log console.

## [1.3.0] — 2026-04-22

### Changed
- Admin UI redesign: card-based layout, always-visible dashboard bar, capability
  chips, help tooltips, chip-style queue filters, progress bar with live ETA.
- Log console restyled as a dark terminal with level prefixes (OK / SKIP / FAIL
  / INFO) and nicer typography.

### Added
- "Optimized" column on the Media Library list view, showing per-attachment
  WEBP/AVIF coverage ratio (e.g., "WEBP 12/12", "AVIF 0/12") with inline
  Regenerate link.
- Auto-refresh: dashboard + Bulk Convert stats update every 5 seconds while the
  page is in the foreground (pauses when tab is hidden).
- Live ETA in Bulk Convert based on 30-second rolling throughput window.
- "Now processing" line showing the currently converting file.

## [1.2.4] — 2026-04-22

### Fixed
- Capability probe now runs a real 1×1 encode test before reporting WebP/AVIF
  support. Previously some Linux PHP builds reported AVIF support via
  `gd_info()` when the runtime AV1 codec backend (aom / rav1e / svt-av1) was
  actually missing, causing every conversion to fail with `No codec available`.
  The General tab now correctly disables unsupported formats.

## [1.2.3] — 2026-04-22

### Fixed
- `Queue::enqueue()` re-queues existing done / skipped rows in addition to
  failed ones. Enqueuing a path explicitly (CLI or UI) always means "run this
  now". Enables recovery after manually deleting broken sibling files on disk.

## [1.2.2] — 2026-04-22

### Fixed
- GD and Imagick converters no longer leave zero-byte output files on encoder
  failure. A zero-byte sibling would cause Apache's `.htaccess` `-f` check to
  serve an empty response. Now treated as failure + partial file removed.

## [1.2.1] — 2026-04-22

### Fixed
- Race condition in `Queue::claim_next()` caused parallel workers to exit early
  (interpreting a lost race as "queue empty"), collapsing real parallelism to
  a single worker. The method now retries internally on race loss.

## [1.2.0] — 2026-04-22

### Added
- WP-CLI: `wp image-optim stats | queue | enqueue_media | enqueue_folder | run | convert | retry_failed | clear_done | reset`.
- Media Library row action "Regenerate WebP/AVIF".
- Attachment edit screen shows a status table per image size, with savings.
- Tools tab: copy-to-clipboard for the Nginx snippet.
- Starter `.pot` file for translators.

## [1.1.0] — 2026-04-22

### Added
- jsTree folder picker in Bulk Convert — scan any folder inside the WordPress
  root, not only the Media Library.
- Path traversal protection on folder scan endpoints.

## [1.0.0] — 2026-04-22

### Added
- Initial release.
- JPG / JPEG / PNG / GIF → WebP + AVIF conversion via GD or Imagick.
- DB-backed queue with `pending / processing / done / skipped / failed` states.
- One image per AJAX request; WP-Cron fallback; retries on failure.
- Preflight memory estimate to avoid OOM on large images.
- Automatic Apache `.htaccess` rewrite, Nginx snippet for manual install.
- Admin UI with General / Bulk Convert / Queue / Tools tabs.
- On-upload async enqueue.
- Multisite-safe (network-wide site options).
