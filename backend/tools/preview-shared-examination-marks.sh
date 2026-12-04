#!/usr/bin/env bash
# Read-only handoff. No deploy, SQL, reset, import, approval, or delete is performed.
set -euo pipefail
umask 077
BACKEND=${1:-$PWD}
PACKAGE="$HOME/alrowad-private/alrowad-catalogue-preview-20261204-r1"
SOURCE="$PACKAGE/shared-source-v3.json"
WORKBOOK="$PACKAGE/approved-shared.xlsm"
SOURCE_SHA=4dacbc901b670137fe589334953516d470aabb56d70f43c6842d6645c9d551ec
WORKBOOK_SHA=921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b
PHP_BIN=${PHP_BIN:-php}
for candidate in /opt/plesk/php/8.4/bin/php /opt/plesk/php/8.3/bin/php; do
  if [ -x "$candidate" ]; then PHP_BIN=$candidate; break; fi
done
cd "$BACKEND"
test -f artisan && test -f vendor/autoload.php
printf '%s  %s\n' "$SOURCE_SHA" "$SOURCE" "$WORKBOOK_SHA" "$WORKBOOK" | sha256sum -c -
"$PHP_BIN" -r '
require "vendor/autoload.php";
if (!class_exists(\App\Services\TranscriptReplacement\SharedMarkImport::class)
    || \App\Services\TranscriptReplacement\SharedMarkImport::REVIEW !== "shared-examination-results.review.v2") {
    fwrite(STDERR, "PREVIEW_STOPPED: required reviewed mark-replacement implementation is not present. No deployment is performed.\n");
    exit(1);
}'
BUNDLE_HASH=$("$PHP_BIN" -d memory_limit=2048M -r '
require "vendor/autoload.php";
$b=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
echo \App\Services\StudentCompletion\CompletionData::hash($b);
' "$SOURCE")
OUTPUT=$(mktemp -d "$HOME/alrowad-private/alrowad-marks-read-review.XXXXXXXX")
printf 'PRIVATE_REVIEW_DIRECTORY=%s\n' "$OUTPUT"
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:review-marks live \
  --actor=1 --source="$SOURCE" --source-hash="$SOURCE_SHA" --workbook="$WORKBOOK" \
  --output="$OUTPUT/marks-read-review.json"
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:marks reset-preview \
  --actor=1 --bundle-hash="$BUNDLE_HASH" --output="$OUTPUT/reset-review.json"
printf '%s\n' 'READ-ONLY REVIEWS FINISHED. Send both console summaries for review. No marks were cleared, imported or approved.'
