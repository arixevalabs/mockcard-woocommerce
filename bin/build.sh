#!/usr/bin/env bash
# Builds the plugin for WordPress.org.
#  1. Bundles mockcard-php's Probe class (pure logic, no network) into lib/ under a prefixed namespace,
#     so this plugin never clashes with another plugin shipping a different mockcard-php version.
#     The SDK's Client and ChaosRunner use ext-curl, which WordPress.org plugins may not; the plugin's
#     own includes/class-api.php does that work over the WordPress HTTP API instead.
#  2. Writes dist/mockcard-payment-health.zip: the folder WordPress.org and "Upload Plugin" expect,
#     without development files.
# Author: Arixeva Labs <hello@arixevalabs.com>
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
slug="mockcard-payment-health"

rm -rf "$here/lib/mockcard-php" && mkdir -p "$here/lib/mockcard-php"
cp "$here/../mockcard-php/src/Probe.php" "$here/lib/mockcard-php/"
sed -i.bak 's/^namespace MockCard;$/namespace MockCardWoo\\Vendor\\MockCard;\
\
defined('"'"'ABSPATH'"'"') || exit;/' "$here/lib/mockcard-php/Probe.php"
rm -f "$here/lib/mockcard-php/"*.bak
echo "bundled mockcard-php Probe into lib/mockcard-php"

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
mkdir -p "$stage/$slug" "$here/dist"
cp -R "$here/mockcard-woocommerce.php" "$here/uninstall.php" "$here/readme.txt" "$here/LICENSE" "$here/includes" "$here/lib" "$stage/$slug/"
rm -f "$here/dist/$slug.zip"
(cd "$stage" && zip -qr "$here/dist/$slug.zip" "$slug")
echo "wrote dist/$slug.zip"
