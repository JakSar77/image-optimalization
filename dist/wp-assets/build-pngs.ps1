# Render icon.svg and banner.svg to the WordPress.org PNG sizes.
#
# Priority order of rendering tools (first one found wins):
#   1. Inkscape                 (highest fidelity)
#   2. rsvg-convert             (from librsvg)
#   3. Microsoft Edge headless  (fallback, pre-installed on Windows 10/11)
#
# If none is found the script prints install hints and exits.

$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot

$targets = @(
    @{ Src = 'icon.svg';   Out = 'icon-128x128.png';   W =  128; H =  128 },
    @{ Src = 'icon.svg';   Out = 'icon-256x256.png';   W =  256; H =  256 },
    @{ Src = 'banner.svg'; Out = 'banner-772x250.png'; W =  772; H =  250 },
    @{ Src = 'banner.svg'; Out = 'banner-1544x500.png';W = 1544; H =  500 }
)

function Find-Tool {
    param([string]$Name)
    $cmd = Get-Command $Name -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    return $null
}

function Find-EdgeOrChrome {
    $candidates = @(
        "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe",
        "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe",
        "$env:LOCALAPPDATA\Microsoft\Edge\Application\msedge.exe",
        "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
        "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
        "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe"
    )
    foreach ($p in $candidates) {
        if (Test-Path $p) { return $p }
    }
    return $null
}

$inkscape     = Find-Tool 'inkscape'
$rsvgConvert  = Find-Tool 'rsvg-convert'
$edge         = if (-not $inkscape -and -not $rsvgConvert) { Find-EdgeOrChrome } else { $null }

if (-not $inkscape -and -not $rsvgConvert -and -not $edge) {
    Write-Host "No SVG renderer found. Install one of:" -ForegroundColor Yellow
    Write-Host "  - Inkscape:    choco install inkscape   (or https://inkscape.org/release/)"
    Write-Host "  - rsvg-convert: choco install librsvg"
    Write-Host "  - Microsoft Edge should ship with Windows 10/11; check it's really installed."
    exit 1
}

foreach ($t in $targets) {
    $src = Join-Path $here $t.Src
    $out = Join-Path $here $t.Out
    if (-not (Test-Path $src)) {
        Write-Warning "missing source: $src"; continue
    }

    Write-Host "-> $($t.Out)  $($t.W)x$($t.H)"
    if ($inkscape) {
        & $inkscape --export-type=png --export-filename=$out --export-width=$($t.W) --export-height=$($t.H) $src | Out-Null
    }
    elseif ($rsvgConvert) {
        & $rsvgConvert -w $t.W -h $t.H -o $out $src | Out-Null
    }
    else {
        # Edge / Chrome headless: wrap the SVG in a minimal HTML page sized exactly to the target,
        # then screenshot that page. --window-size + --force-device-scale-factor keeps the output lossless.
        # Force the HTML/body box to exactly match the target, so the SVG has a
        # concrete parent height and the screenshot viewport doesn't collapse.
        $svgBody = Get-Content $src -Raw -Encoding UTF8
        $html = @"
<!DOCTYPE html>
<html style="width:$($t.W)px;height:$($t.H)px;margin:0;padding:0;background:transparent;">
<body style="width:$($t.W)px;height:$($t.H)px;margin:0;padding:0;background:transparent;overflow:hidden;">
<div style="width:$($t.W)px;height:$($t.H)px;">
$svgBody
</div>
</body>
</html>
"@
        $tmpHtml = [IO.Path]::GetTempFileName() + '.html'
        $html | Set-Content -Path $tmpHtml -Encoding UTF8

        # Edge/Chrome headless clips screenshots around 70% of the configured height
        # (independently of --headless flavour). Workaround: render with ample extra
        # room, use CSS to pin the SVG to the top-left at its real pixel size, then
        # crop the screenshot to the exact target via System.Drawing.
        $winW = [Math]::Max($t.W + 32, 1280)
        $winH = [Math]::Max([int]($t.H * 2), 1024)

        # Rewrite HTML so the SVG sits at top-left and the rest of the body is empty.
        $html = @"
<!DOCTYPE html>
<html style="margin:0;padding:0;background:transparent;">
<body style="margin:0;padding:0;background:transparent;overflow:hidden;">
<style>svg{display:block;width:100%;height:100%}</style>
<div style="position:absolute;top:0;left:0;width:$($t.W)px;height:$($t.H)px;">
$svgBody
</div>
</body>
</html>
"@
        Set-Content -Path $tmpHtml -Value $html -Encoding UTF8

        $bigScreenshot = [IO.Path]::GetTempFileName() + '.png'

        $args = @(
            '--headless',
            '--disable-gpu',
            '--no-sandbox',
            "--screenshot=$bigScreenshot",
            "--window-size=$winW,$winH",
            '--force-device-scale-factor=1',
            '--disable-lcd-text',
            '--default-background-color=00000000',
            '--hide-scrollbars',
            "file:///$($tmpHtml.Replace('\','/'))"
        )
        # Edge writes harmless diagnostics to stderr; with $ErrorActionPreference = 'Stop'
        # Windows PowerShell 5.1 would turn them into terminating errors, so relax it here.
        $prevEap = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        & $edge @args 2>$null | Out-Null
        $ErrorActionPreference = $prevEap

        if (Test-Path $bigScreenshot) {
            Add-Type -AssemblyName System.Drawing
            $srcImg = [System.Drawing.Image]::FromFile($bigScreenshot)
            try {
                $dstBmp = New-Object System.Drawing.Bitmap($t.W, $t.H, [System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
                $g = [System.Drawing.Graphics]::FromImage($dstBmp)
                $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
                $g.SmoothingMode     = [System.Drawing.Drawing2D.SmoothingMode]::HighQuality
                $g.PixelOffsetMode   = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
                $g.CompositingQuality= [System.Drawing.Drawing2D.CompositingQuality]::HighQuality
                $g.Clear([System.Drawing.Color]::Transparent)
                # Copy top-left $W × $H region verbatim — since SVG is pinned top-left we already
                # rendered it at native size and just need to crop, no scaling.
                $srcRect = New-Object System.Drawing.Rectangle 0, 0, $t.W, $t.H
                $dstRect = New-Object System.Drawing.Rectangle 0, 0, $t.W, $t.H
                $g.DrawImage($srcImg, $dstRect, $srcRect, [System.Drawing.GraphicsUnit]::Pixel)
                $g.Dispose()
                $dstBmp.Save($out, [System.Drawing.Imaging.ImageFormat]::Png)
                $dstBmp.Dispose()
            } finally {
                $srcImg.Dispose()
                Remove-Item $bigScreenshot -ErrorAction SilentlyContinue
            }
        }
        Remove-Item $tmpHtml -ErrorAction SilentlyContinue
    }
}

Write-Host ""
Write-Host "Done. Output files:" -ForegroundColor Green
Get-ChildItem $here -Filter '*.png' | ForEach-Object {
    $kb = [math]::Round($_.Length / 1KB, 1)
    Write-Host ("  {0,-28} {1,8} KB" -f $_.Name, $kb)
}
