# Contributing

Thanks for your interest in improving Image Optimalization.

## Reporting bugs

File an issue at https://github.com/JakSar77/image-optimalization/issues and include:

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

## Pull requests

1. Fork the repo and create a branch off `main`.
2. Match the existing code style — `declare(strict_types=1)`, class-per-file, `require_once` (no Composer), typed parameters and return types.
3. Sanitize every input, escape every output, nonce every admin action. Capability checks: `manage_options` on admin.
4. Don't introduce new DB columns without a migration path in `Plugin::activate()` and `dbDelta()`.
5. If you touch the queue, think about concurrency — `claim_next()` must stay atomic under N parallel workers.
6. Update `CHANGELOG.md` and the corresponding `readme.txt` section.
7. Bump the version in `image-optimalization.php`, `readme.txt` (`Stable tag`) and `dist/build-zip.ps1` if you're shipping a release.

## Local development

- Clone into `wp-content/plugins/image-optimalization/` of a local WordPress install.
- Activate and run `wp image-optim stats` to confirm WP-CLI integration works.
- For bulk testing: point the plugin at a folder of ~50 varied images (different sizes, transparency, large 10–20 MB originals).

### Building a release ZIP

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File dist\build-zip.ps1
```

The script uses `.NET ZipArchive` directly (not `Compress-Archive`) because Windows PowerShell's default ZIP writer uses backslashes in entry paths, which some Linux unzip stacks refuse to treat as directory separators. Output goes to `dist/image-optimalization-<version>.zip`.

### Regenerating the POT file

```bash
wp i18n make-pot . languages/image-optimalization.pot --slug=image-optimalization
```

## Commit messages

One-line summary, prefix with the affected area, e.g.:

- `queue: retry on race loss`
- `gd: remove zero-byte outputs on encoder failure`
- `admin/tab-general: probe AVIF capability at runtime`
- `readme: document Cloudflare cache interaction`

No conventional-commits enforcement, just be descriptive.

## License

By contributing you agree that your contributions are licensed under GPL v2 or later, same as the plugin itself.
