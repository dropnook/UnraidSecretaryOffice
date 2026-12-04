#!/bin/bash
# Builds the Unraid plugin: dist/unraid-secretary-office-<version>.txz and
# dist/unraid-secretary-office.plg (with that version and the package's SHA256).
#
#   bash plugin/build.sh <office-version> [plugin-version] [changes-file]
#
#   office-version   the release, e.g. 1.14.0 (tag v1.14.0) - must match
#                    OFFICE_VERSION and AGENT_VERSION in the code
#   plugin-version   what Unraid compares (strcmp!): YYYY.MM.DD, a letter
#                    added for a second one that day (default: today, UTC)
#   changes-file     text for <CHANGES> (default: "Office <version>")
#
# The GitHub Action (.github/workflows/plugin.yml) runs this when a release
# is published and attaches both files to it. The package holds the web files
# (public/) at the top of the plugin folder with src/, agent/, backup/,
# mediacache/ and gather/ next to them, plus plugin/scripts, plugin/event and
# the menu entry.

set -euo pipefail
cd "$(dirname "$0")/.."

name=unraid-secretary-office
office=${1:?office version, e.g. 1.14.0}
office=${office#v}
version=${2:-$(date -u +%Y.%m.%d)}
changes_file=${3:-}
support=${SUPPORT_URL:-https://forums.unraid.net/topic/201085-plugin-unraid-secretary-office-uso-backups-restore-snapshots-media-cache-for-embyjellyfinplex-smart-mover-security-watch-and-more/}

[[ "$version" =~ ^[0-9]{4}\.[0-9]{2}\.[0-9]{2}[a-z]?$ ]] || { echo "plugin version must look like 2026.10.05 (or 2026.10.05a)"; exit 1; }
for f in src/bootstrap.php:OFFICE_VERSION agent/agent.php:AGENT_VERSION; do
    have=$(sed -n "s/^const ${f#*:} *= *'\([^']*\)';.*/\1/p" "${f%%:*}")
    [[ "$have" == "$office" ]] || { echo "${f#*:} in ${f%%:*} is '$have', not '$office'"; exit 1; }
done
# the .plg's max agrees with the Unraid the office was tested on (OFFICE_UNRAID_TESTED in src/place.php, major.minor):
# <major>.99.99 — Unraid switches off a plugin whose max it exceeds; raise both together, only once tested
tested=$(sed -n "s/^const OFFICE_UNRAID_TESTED *= *'\([0-9]*\.[0-9]*\)';.*/\1/p" src/place.php)
[[ -n "$tested" ]] || { echo "OFFICE_UNRAID_TESTED (major.minor) not found in src/place.php"; exit 1; }
max=$(sed -n 's/.*[[:space:]]max="\([^"]*\)".*/\1/p' "plugin/$name.plg" | head -n 1)
[[ "$max" == "${tested%%.*}.99.99" ]] || { echo "the .plg's max is '$max', not '${tested%%.*}.99.99' (OFFICE_UNRAID_TESTED $tested in src/place.php)"; exit 1; }

stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
pkg="$stage/$name"
mkdir -p "$pkg" dist

cp -R public/. "$pkg/"
cp -R src agent backup mediacache gather smartmover monitoring "$pkg/"
cp -R plugin/scripts plugin/event plugin/images "$pkg/"
# the licence, the notices the vulnerability lists' terms ask for (the Night Watchman, THIRD-PARTY-DATA.md) and gdb's (THIRD-PARTY.md)
cp plugin/*.page LICENSE THIRD-PARTY-DATA.md THIRD-PARTY.md "$pkg/"
# Unraid shows the plugin's README.md in its list under Plugins: a short one of its own
cp plugin/README.md "$pkg/README.md"
find "$pkg" \( -name '.DS_Store' -o -name '._*' -o -name '.smbdelete*' -o -name '.gitkeep' -o -name '__pycache__' \) -exec rm -rf {} +

find "$pkg" -type d -exec chmod 755 {} +
find "$pkg" -type f -exec chmod 644 {} +
chmod 755 "$pkg"/scripts/* "$pkg"/event/* "$pkg"/backup/*.sh "$pkg"/gather/*.sh "$pkg"/smartmover/*.sh "$pkg"/agent/agent.php

txz="dist/$name-$version.txz"
if tar --version 2>/dev/null | grep -q GNU; then
    tar --owner=0 --group=0 --sort=name -cJf "$txz" -C "$stage" "$name"
else
    # bsdtar (macOS): without Apple's metadata, which GNU tar on Unraid warns about
    COPYFILE_DISABLE=1 tar --uid 0 --gid 0 --no-xattrs --no-mac-metadata -cJf "$txz" -C "$stage" "$name"
fi
sha256=$( (sha256sum "$txz" 2>/dev/null || shasum -a 256 "$txz") | cut -d' ' -f1)

if [[ -n "$changes_file" && -s "$changes_file" ]]; then
    changes=$(cat "$changes_file")
else
    changes="Office $office"
fi
# <CHANGES> is XML text: escape it, then hand it to awk (no sed delimiters to trip over)
changes=$(printf '%s\n' "### $office ($version)" "" "$changes" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g')

CHANGES="$changes" awk -v v="$version" -v o="$office" -v s="$sha256" -v u="$support" '
    /@CHANGES@/ { print ENVIRON["CHANGES"]; next }
    { gsub(/@VERSION@/, v); gsub(/@OFFICE_VERSION@/, o); gsub(/@SHA256@/, s); gsub(/@SUPPORT@/, u); print }
' plugin/$name.plg > "dist/$name.plg"

if grep -q '@[A-Z_]*@' "dist/$name.plg"; then
    echo "placeholders left in dist/$name.plg"; exit 1
fi
echo "dist/$name.plg  version $version (office $office)"
echo "$txz  sha256 $sha256"
