# Build WordPress plugin ZIP with forward-slash entry paths.
# Windows PowerShell's Compress-Archive and .NET Framework's ZipFile.CreateFromDirectory
# both write Windows-style backslash entry names, which some Linux unzip stacks
# (incl. WordPress's PclZip/ZipArchive combo on certain hosts) refuse to treat as
# directories, causing "Plugin neexistuje" / "No valid plugin" errors on activation.
# This script builds entries manually and forces forward slashes.

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$root    = Split-Path -Parent $PSScriptRoot
$version = '2.1.0'
$zipPath = Join-Path $PSScriptRoot "jaksar-webp-avif-converter-$version.zip"
$pluginFolder = 'jaksar-webp-avif-converter'

$include = @(
    'jaksar-webp-avif-converter.php',
    'uninstall.php',
    'readme.txt',
    'LICENSE',
    'NOTICE.txt',
    'assets',
    'includes',
    'languages'
)

if (Test-Path $zipPath) { Remove-Item $zipPath -Force }

$fs  = [System.IO.File]::Open($zipPath, [System.IO.FileMode]::Create)
$zip = New-Object System.IO.Compression.ZipArchive($fs, [System.IO.Compression.ZipArchiveMode]::Create)

try {
    foreach ($item in $include) {
        $src = Join-Path $root $item
        if (-not (Test-Path $src)) { continue }

        $srcItem = Get-Item $src

        if ($srcItem.PSIsContainer) {
            # Recursively include all files. Directories are added only via trailing-slash
            # entries when empty, so WordPress's unzipper creates them.
            $baseLen = $root.Length + 1
            $children = Get-ChildItem $src -Recurse
            foreach ($child in $children) {
                $rel = $child.FullName.Substring($baseLen).Replace('\', '/')
                $entryName = "$pluginFolder/$rel"
                if ($child.PSIsContainer) {
                    # Only emit empty-dir marker; non-empty dirs are implied by their files.
                    $hasChildren = @(Get-ChildItem $child.FullName -Force).Count -gt 0
                    if (-not $hasChildren) {
                        [void]$zip.CreateEntry("$entryName/")
                    }
                } else {
                    $entry = $zip.CreateEntry($entryName, [System.IO.Compression.CompressionLevel]::Optimal)
                    $entryStream  = $entry.Open()
                    $sourceStream = [System.IO.File]::OpenRead($child.FullName)
                    try { $sourceStream.CopyTo($entryStream) }
                    finally { $sourceStream.Dispose(); $entryStream.Dispose() }
                }
            }
        } else {
            $entryName = "$pluginFolder/$item"
            $entry = $zip.CreateEntry($entryName, [System.IO.Compression.CompressionLevel]::Optimal)
            $entryStream  = $entry.Open()
            $sourceStream = [System.IO.File]::OpenRead($src)
            try { $sourceStream.CopyTo($entryStream) }
            finally { $sourceStream.Dispose(); $entryStream.Dispose() }
        }
    }
} finally {
    $zip.Dispose()
    $fs.Dispose()
}

$size = [math]::Round((Get-Item $zipPath).Length / 1KB, 1)
Write-Host "ZIP: $zipPath ($size KB)"

# Verify: print entry names as stored (must be forward-slash).
$verify = [System.IO.Compression.ZipFile]::OpenRead($zipPath)
Write-Host "--- Entries ---"
$verify.Entries | ForEach-Object { Write-Host $_.FullName }
$verify.Dispose()
