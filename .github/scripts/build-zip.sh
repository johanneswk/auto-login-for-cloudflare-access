#!/usr/bin/env bash
# Build the installable plugin zip and print its path: dist/<slug>-<version>.zip
# Run after `composer install --no-dev` so only production dependencies are packaged.
# Everything listed in .distignore is left out.
set -euo pipefail

slug=auto-login-for-cloudflare-access
version=$(sed -n 's/^ \* Version: *//p' "$slug.php" | head -1 | tr -d '\r ')
[ -n "$version" ] || { echo "No Version header in $slug.php" >&2; exit 1; }

rm -rf dist
mkdir -p "dist/$slug"
rsync -a --exclude-from=.distignore ./ "dist/$slug/"
(cd dist && zip -qr "$slug-$version.zip" "$slug")
echo "dist/$slug-$version.zip"
