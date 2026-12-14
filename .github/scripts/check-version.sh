#!/usr/bin/env bash
# Makes sure the plugin has one version everywhere before a release goes to WordPress.org.
# Prints "version=X.Y.Z" to $GITHUB_OUTPUT (or to the terminal when run by hand).
#
# Optional environment variable:
#   RELEASE_TAG  the Git tag of the release (v2.1.1). When set, it must be exactly "v" + the plugin version.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."

fail() { echo "::error::$1"; exit 1; }
trim() { sed -E 's/\r$//; s/^[[:space:]]+//; s/[[:space:]]+$//'; }

header=$(grep -m1 -E '^Version:' jaksar-webp-avif-converter.php | sed -E 's/^Version:[[:space:]]*//' | trim || true)
constant=$(grep -m1 "define( 'JAKSAR_CONVERTER_VERSION'" jaksar-webp-avif-converter.php | sed -E "s/.*'JAKSAR_CONVERTER_VERSION',[[:space:]]*'([^']*)'.*/\1/" | trim || true)
stable=$(grep -m1 -E '^Stable tag:' readme.txt | sed -E 's/^Stable tag:[[:space:]]*//' | trim || true)

[[ "$header" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "Version in the plugin header is '${header}', it must look like 2.1.1"
[[ "$constant" == "$header" ]] || fail "JAKSAR_CONVERTER_VERSION is '${constant}' but the plugin header says '${header}'"
[[ "$stable" == "$header" ]] || fail "Stable tag in readme.txt is '${stable}' but the plugin header says '${header}'"

escaped="${header//./\\.}"
# The entry has to be under "== Changelog ==": the same heading also exists under "== Upgrade Notice ==".
changelog=$(awk '/^== Changelog ==/ { in_log = 1; next } /^== / { in_log = 0 } in_log' readme.txt)
grep -qE "^= ${escaped} =[[:space:]]*$" <<< "$changelog" || fail "readme.txt has no '= ${header} =' entry under == Changelog =="

if [[ -n "${RELEASE_TAG:-}" && "$RELEASE_TAG" != "v${header}" ]]; then
  fail "The release tag is '${RELEASE_TAG}' but the plugin version is ${header}. The tag must be v${header}"
fi

echo "version=${header}" >> "${GITHUB_OUTPUT:-/dev/stdout}"
echo "Version ${header} is the same in the plugin header, JAKSAR_CONVERTER_VERSION and Stable tag, and readme.txt has its changelog entry."
