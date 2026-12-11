# WordPress.org assets

Source SVGs for the plugin icon and banner. WordPress.org expects PNGs at
specific sizes; exporting from these SVGs produces crisp output at any scale.

## What the WP.org repo wants

Upload these files to the `assets/` folder of your plugin's SVN repo (not the
`trunk/` folder) so they show up on the plugin page:

| File | Size | Purpose |
|---|---|---|
| `icon-128x128.png` | 128×128 | Small icon (plugin list, widget) |
| `icon-256x256.png` | 256×256 | Retina icon |
| `banner-772x250.png` | 772×250 | Header on plugin page |
| `banner-1544x500.png` | 1544×500 | Retina header |

`.jpg` instead of `.png` is also accepted. `icon.svg` alone is accepted too
(WordPress.org started supporting SVG icons in 2020), but banners must be raster.

## Exporting from SVG → PNG

### Option A: Inkscape (recommended)

```bash
# Icons
inkscape icon.svg --export-filename=icon-128x128.png --export-width=128 --export-height=128
inkscape icon.svg --export-filename=icon-256x256.png --export-width=256 --export-height=256

# Banners
inkscape banner.svg --export-filename=banner-772x250.png --export-width=772 --export-height=250
inkscape banner.svg --export-filename=banner-1544x500.png --export-width=1544 --export-height=500
```

Install: Windows `choco install inkscape`, macOS `brew install inkscape`,
Debian/Ubuntu `apt install inkscape`.

### Option B: rsvg-convert (small, fast, CLI-only)

```bash
rsvg-convert -w 128  -h 128  icon.svg   > icon-128x128.png
rsvg-convert -w 256  -h 256  icon.svg   > icon-256x256.png
rsvg-convert -w 772  -h 250  banner.svg > banner-772x250.png
rsvg-convert -w 1544 -h 500  banner.svg > banner-1544x500.png
```

Install: `apt install librsvg2-bin` (Debian/Ubuntu) or `brew install librsvg` (macOS).

### Option C: Browser + screenshot (no install needed)

1. Open `icon.svg` or `banner.svg` in Chrome / Firefox.
2. Right-click the SVG → **Inspect**.
3. In DevTools change the root `<svg>` attribute to set its rendered size
   (e.g., `width="128" height="128"` for the small icon).
4. Right-click the SVG element in the Elements panel → **Capture node screenshot**.
5. Save the PNG.

Quick but fiddly — fine for a one-time export.

### Option D: Figma / Affinity / Illustrator

Import the SVG, resize the artboard to the target size, export as PNG.

### Option E: Online converter

https://cloudconvert.com/svg-to-png — pick the target resolution explicitly;
defaults often output wrong size.

## Committing to WordPress.org SVN

Once your plugin submission is approved, WP.org gives you an SVN repo like
`https://plugins.svn.wordpress.org/jaksar-webp-avif-converter/`. Its layout:

```
trunk/                       ← the current plugin code
branches/
tags/
  1.2.4/                     ← a frozen release
assets/                      ← icon/banner (NOT inside trunk/)
  icon-128x128.png
  icon-256x256.png
  banner-772x250.png
  banner-1544x500.png
  screenshot-1.png
  screenshot-2.png
  ...
```

Commit PNGs into the top-level `assets/` folder. Screenshots referenced in
`readme.txt` also live here (`screenshot-1.png`, `screenshot-2.png`, …).

## Design notes

Both assets use a deep blue → WordPress blue gradient with white foreground,
following the pattern used by the core WordPress ecosystem plugins. The icon
composes a photo-frame glyph with a downward arrow underneath, reading as
"photo + compression". The banner repeats the same palette and illustrates a
JPG → WebP / AVIF before/after reduction with realistic byte counts.

Feel free to tweak colours or typography in the SVGs — they're plain XML and
editable in any text editor or vector tool.

## Credits

These source files are licensed GPL v2 or later together with the plugin. The
"Inter" font in `font-family` is a fallback reference only — the SVGs don't
embed fonts. Viewers will render system UI sans-serif (Segoe UI on Windows,
SF Pro on macOS, etc.). If you want perfect cross-platform typography, open
`banner.svg` in a design tool and convert the text to paths before exporting.

## GitHub social preview

The image GitHub shows when a link to the repository is shared is
`docs/social-preview.png` (1280×640 px, ratio 2:1, well under 1 MB). Its source
is `docs/social-preview.svg`, drawn in the same palette and typeface as the
banner. Keep important content at least 40 px inside the edges.

GitHub does **not** read the file from the repository. After every change,
upload the PNG by hand under **Settings → General → Social preview → Edit →
Upload an image** on the repository page.

Re-render the PNG from the SVG with headless Edge (PowerShell, run from the
repository root; the trailing `| Out-Null` makes PowerShell wait for Edge):

```powershell
& "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe" --headless --disable-gpu --no-sandbox --screenshot="$PWD\docs\social-preview.png" --window-size=1280,640 --force-device-scale-factor=1 --disable-lcd-text --hide-scrollbars "file:///$($PWD -replace '\\','/')/docs/social-preview.svg" 2>$null | Out-Null
```

The same flags work with Chrome. If a browser ever returns a shorter image than
1280×640, use the oversized-window-and-crop method from `build-pngs.ps1`.
