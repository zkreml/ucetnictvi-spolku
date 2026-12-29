#!/bin/sh
# Sestaví ZIP k nahrání na hosting, i s knihovnami:  sh sestav-zip.sh [verze]
set -eu
cd "$(dirname "$0")"
V="${1:-$(git describe --tags --always)}"
D=sestaveni/obsah; Z="sestaveni/ucetnictvi-spolku-$V.zip"
rm -rf sestaveni; mkdir -p "$D"
git archive HEAD .htaccess LICENSE README.md composer.json cron_daily.php moneta.sample.php smtp.sample.php public | tar x -C "$D"
echo "$V" > "$D/VERZE"
composer install --working-dir="$D" --no-dev --no-interaction --no-progress --optimize-autoloader --quiet
(cd "$D" && zip -qr "../../$Z" .)
rm -rf "$D"
echo "$Z"
