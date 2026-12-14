# Contributing

Thanks for your interest in improving JakSar WebP & AVIF Converter.

## Reporting bugs

File an issue at https://github.com/JakSar77/webp-avif-converter/issues and include:

- WordPress version (`wp core version`)
- PHP version and SAPI (FPM / Apache module / CLI)
- Content of the Server capabilities card (Settings tab)
- What you did, what you expected, what happened
- Relevant rows from the plugin's Queue tab (if a conversion failed)
- Relevant error log entries from the Tools tab

Screenshots or `curl -I` output are often the fastest way to communicate a serving issue.

## Suggesting features

Open an issue describing the use case first — it's faster to agree on scope before code gets written. Features I've intentionally kept out so far:

- Cloud / API-based conversion
- Telemetry or analytics
- A `<picture>` tag output buffer (fragile; rewrite does the same job more cheaply)
- Third-party plugin integrations — happy to accept PRs but won't write them myself
- Converting images outside the uploads folder (themes, plugins, the site root) — the plugin must not write there

## Pull requests

1. Fork the repo and create a branch off `main`.
2. Match the existing code style — `declare(strict_types=1)`, class-per-file, `require_once` (no Composer), typed parameters and return types.
3. Sanitize every input, escape every output, nonce every admin action. Capability checks: `manage_options` on admin.
4. Read sources from and write converted files and temporary files to the uploads folder only, resolved at runtime with `wp_get_upload_dir()` (never `ABSPATH`, `WP_CONTENT_DIR` or a hard-coded path).
5. Don't introduce new DB columns without a migration path in `Plugin::activate()` and `dbDelta()`.
6. If you touch the queue, think about concurrency — `claim_next()` must stay atomic under N parallel workers.
7. Update `CHANGELOG.md` and the corresponding `readme.txt` section.
8. If you're shipping a release, raise the version in all four places (`Version:` and `JAKSAR_CONVERTER_VERSION` in `jaksar-webp-avif-converter.php`, `Stable tag` in `readme.txt`, `$version` in `dist/build-zip.ps1`). See "Releasing to WordPress.org" below.

## Local development

- Clone into `wp-content/plugins/jaksar-webp-avif-converter/` of a local WordPress install.
- Activate and run `wp jaksar-converter stats` to confirm WP-CLI integration works.
- For bulk testing: put ~50 varied images (different sizes, transparency, large 10–20 MB originals) into a folder inside `wp-content/uploads/` and pick it in Bulk Convert, or use `wp jaksar-converter enqueue_folder <folder>`. Only the uploads folder is ever converted.

### Building a release ZIP

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File dist\build-zip.ps1
```

The script uses `.NET ZipArchive` directly (not `Compress-Archive`) because Windows PowerShell's default ZIP writer uses backslashes in entry paths, which some Linux unzip stacks refuse to treat as directory separators. Output goes to `dist/jaksar-webp-avif-converter-<version>.zip`.

### Releasing to WordPress.org

New versions reach WordPress.org through GitHub Actions (`.github/workflows/deploy-wordpress-org.yml`). The workflow commits to the plugin's SVN repository for you, so nobody has to run `svn` by hand.

One-time setup, in the browser on GitHub. Do it before the first release that should deploy: a run that names an environment that does not exist creates it without rules and without secrets.

1. Settings → Environments → New environment, named `wordpress-org`.
2. Tick *Required reviewers* and add only yourself. Leave *Prevent self-review* off (you are the only reviewer, so with it on nobody could approve). Save the protection rules. The deployment then waits for your click.
3. *Deployment branches and tags* → *Selected branches and tags* → *Add deployment branch or tag rule* → *Ref type* **Tag**, name pattern `v*`. It has to be a Tag rule, because a release run has the ref `refs/tags/vX.Y.Z`.
4. Under *Environment secrets* add `SVN_USERNAME` (your WordPress.org user name; it is case-sensitive) and `SVN_PASSWORD` (the SVN password from your WordPress.org profile, *Account & Security*; it is not your login password). Never create these two as *Repository secrets*: everyone with write access can read those. Generate the SVN password after your last manual `svn commit`, because a new password can replace the old one, and paste it only into the secret.

For every release:

1. Raise the version in the four places named in the pull request checklist above, and add the `= x.y.z =` entry to the changelog in `readme.txt` and `CHANGELOG.md` (plus an *Upgrade Notice* if users need one).
2. Commit and push to `main`.
3. On GitHub: Releases → Draft a new release → create the tag `vX.Y.Z` (the letter `v` plus the version) on `main` → Publish release.
4. The workflow checks that the versions agree, checks the PHP syntax on the oldest and the newest PHP and runs Plugin Check. Then it asks you to approve the deployment. After your approval it commits `trunk/`, `tags/X.Y.Z/` and the images in `assets/` to WordPress.org in one commit.
   Before you click *Approve*, check that you started the run yourself, that the event is *release* and that the tag and the commit are the ones you just published. An approval request you did not cause is an incident: click *Reject*, then generate a new SVN password and update the secret.

To try it without publishing, run *Deploy to WordPress.org* from the Actions tab: a manual run is always a dry run. It shows what would be committed only for a version that is not on WordPress.org yet (raise the version first); for a published version it prints "already published" and stops.

Optional extra locks, worth setting up before the first automated release:

- **Release Confirmation on WordPress.org** (opt-in for each plugin, so it is a decision for the maintainer). When a new tag appears in SVN, WordPress.org e-mails every committer a link and the version goes live only after the link is confirmed. It is the only lock that works even if the SVN password or the GitHub account is stolen. The price: a released tag can no longer be changed (not even its `readme.txt`), so every fix needs a new version, and every release needs one more click. Do not turn it on while a readme-only update of `tags/X.Y.Z/` is still planned.
- **GitHub rules**: a tag ruleset for `v*` (restrict creations, updates and deletions; put *Repository admin* on its bypass list, otherwise publishing a release is blocked), a branch ruleset for the default branch (restrict deletions, block force pushes), *Enable release immutability* (Settings → General → Releases), Dependabot alerts and security updates, and *Require actions to be pinned to a full-length commit SHA* (Settings → Actions → General).
- **Two-factor authentication** on both the GitHub and the WordPress.org account (WordPress.org requires it for plugin authors).

The plugin files that are deployed are listed in `.github/scripts/assemble-plugin.sh` and must stay the same as in `dist/build-zip.ps1`. The icon, banners and screenshots of the plugin page come from `dist/wp-assets/` (`icon-*.png`, `banner-*.png`, `screenshot-*.*` and, if there is one, the `blueprints/` folder). Every release makes `assets/` on WordPress.org an exact copy of that, so a file that exists only in SVN is deleted by the next release: keep every asset in `dist/wp-assets/`. Name screenshots `.png` or `.jpg`, never `.jpeg` (the upload sets the image type only for `.png`, `.jpg`, `.gif` and `.svg`).

The workflow publishes new versions only: it stops when `tags/X.Y.Z/` already exists. A change that is not a new version (a corrected `readme.txt` of a released version, a new screenshot, the live preview blueprint) is committed to SVN by hand: `readme.txt` in `trunk/` **and** in `tags/X.Y.Z/`, images and the blueprint in `assets/`. Make the same change in this repository first or right after, because the next release makes `trunk/` and `assets/` on WordPress.org an exact copy of the repository, and a change that exists only in SVN would be overwritten or deleted.

The **Live Preview** button on the plugin page is built from `dist/wp-assets/blueprints/blueprint.json` (WordPress Playground; see `dist/wp-assets/README.md`). It installs the latest stable version from WordPress.org by its slug, so every release is previewed without extra work. After a release that changes the admin page slug `jaksar-webp-avif-converter`, the `bulk` tab, the upload hook or the cron hook `jaksar_converter_cron_tick`, run *Test Preview* again (committers see that button on the plugin page): the blueprint opens the Bulk tab, and it clears that cron hook because WP-Cron never runs in Playground.

### Regenerating the POT file

```bash
wp i18n make-pot . languages/jaksar-webp-avif-converter.pot --slug=jaksar-webp-avif-converter
```

### Czech translation

`languages/` also holds the Czech translation, `jaksar-webp-avif-converter-cs_CZ.po` with its compiled `.mo`. The plugin loads it (`includes/class-i18n.php`), so Czech sites have it without waiting for a language pack. A translation from translate.wordpress.org still takes precedence: WordPress looks in `wp-content/languages/plugins/` first.

After you have regenerated the POT file, bring the Czech file up to date, translate what is new and compile it again. Commit the `.po` and the `.mo` together:

```bash
msgmerge --update --backup=none languages/jaksar-webp-avif-converter-cs_CZ.po languages/jaksar-webp-avif-converter.pot
msgfmt -c --check-format --check-header -o languages/jaksar-webp-avif-converter-cs_CZ.mo languages/jaksar-webp-avif-converter-cs_CZ.po
```

`msgmerge` marks changed strings as fuzzy and `msgfmt` leaves fuzzy entries out of the `.mo`, so resolve them first. Both tools come with GNU gettext.

## Commit messages

One-line summary, prefix with the affected area, e.g.:

- `queue: retry on race loss`
- `gd: remove zero-byte outputs on encoder failure`
- `admin/tab-general: probe AVIF capability at runtime`
- `readme: document Cloudflare cache interaction`

No conventional-commits enforcement, just be descriptive.

## License

By contributing you agree that your contributions are licensed under GPL v2 or later, same as the plugin itself.
