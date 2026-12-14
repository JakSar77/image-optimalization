#!/usr/bin/env bash
# Collects what WordPress.org needs into two folders in the repository root:
#
#   build/           the plugin itself (becomes trunk/ and tags/<version>/ in SVN)
#   .wordpress-org/  icons, banners and screenshots (become the top-level assets/ folder in SVN)
#
# The list of plugin files must stay the same as in dist/build-zip.ps1.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."

rm -rf build .wordpress-org
mkdir build .wordpress-org

cp -R jaksar-webp-avif-converter.php uninstall.php readme.txt LICENSE NOTICE.txt assets includes languages build/

# Only the finished raster images. The SVG sources, the PowerShell script and the README next to them stay out.
cp dist/wp-assets/icon-*.png dist/wp-assets/banner-*.png dist/wp-assets/screenshot-*.* .wordpress-org/

# The Playground blueprint (assets/blueprints/blueprint.json on WordPress.org). Every release makes assets/ on
# WordPress.org an exact copy of .wordpress-org/, so a blueprint that is live there but missing here would be deleted by
# the release without a word. It is live, so stop instead. (To retire the live preview on purpose, remove this check.)
if [ ! -f dist/wp-assets/blueprints/blueprint.json ]; then
	echo "::error::dist/wp-assets/blueprints/blueprint.json is missing. This release would delete the live preview from WordPress.org."
	exit 1
fi
cp -R dist/wp-assets/blueprints .wordpress-org/

echo "build/:          $(find build -type f | wc -l) files"
echo ".wordpress-org/: $(find .wordpress-org -type f | wc -l) files"
