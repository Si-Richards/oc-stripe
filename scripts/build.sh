#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
command -v composer >/dev/null
command -v php >/dev/null
command -v zip >/dev/null
composer install --no-dev --prefer-dist --no-interaction --no-scripts
php -r 'require "build/vendor/autoload.php"; if (\Stripe\Stripe::VERSION !== "22.1.0") exit(1);'
find upload -type f -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/amount.php
php tests/reconciliation.php
composer audit --locked --no-dev
mkdir -p dist
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
cp -a upload "$stage/"
find "$stage" -name .DS_Store -delete
# The replacement SDK is private to this extension; never bundle the legacy SDK.
rm -rf "$stage/upload/system/library/stripe" "$stage/upload/system/library/stripe.php"
mkdir -p "$stage/upload/system/library/voicehost_stripe_sdk"
cp -a build/vendor "$stage/upload/system/library/voicehost_stripe_sdk/vendor"
output="$(pwd)/dist/stripe.ocmod.zip"
rm -f "$output"
(cd "$stage" && zip -q -r "$output" upload)
unzip -tq "$output"
echo "Built $output"
