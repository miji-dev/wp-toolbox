#!/usr/bin/env bash
# Downloads a fixed WP-CLI version and checks it, for CI: WP-CLI builds the release zip, so an altered
# download would end up on websites. To update: change the version and the checksum of the .phar.
#
#   bin/get-wp-cli.sh <target file>
set -euo pipefail

version=3.0.1
sha256=9fa301a5a49818abc77f5a0c70656978487cefc53150c1abc3ac2562d733a161
target=${1:?usage: bin/get-wp-cli.sh <target file>}

curl -fsSL --retry 3 --max-time 120 -o "$target" \
	"https://github.com/wp-cli/wp-cli/releases/download/v$version/wp-cli-$version.phar"
actual=$(php -r 'echo hash_file("sha256", $argv[1]);' "$target")
if [[ "$actual" != "$sha256" ]]; then
	rm -f "$target"
	echo "wp-cli $version: wrong checksum $actual" >&2
	exit 1
fi
