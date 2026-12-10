#!/usr/bin/env bash
# Read-only. Does not deploy, freeze, clear, import, approve, or execute SQL.
set -euo pipefail
umask 077
BACKEND=${1:-$PWD}
AUTHORITY=${2:?Pass the immutable private approved-authority JSON}
AUTHORITY_SHA=${3:?Pass its SHA-256}
ACTOR=${4:-1}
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
printf '%s  %s\n' "$SOURCE_SHA" "$SOURCE" "$WORKBOOK_SHA" "$WORKBOOK" "$AUTHORITY_SHA" "$AUTHORITY" | sha256sum -c -
"$PHP_BIN" -r '
require "vendor/autoload.php";
if (!class_exists(\App\Services\TranscriptReplacement\SharedMarkAuthority::class)
    || \App\Services\TranscriptReplacement\SharedMarkAuthority::PROFILE !== "shared-mark-approved-projection.2026-12-05.v1"
    || \App\Services\TranscriptReplacement\SharedMarkImport::APPROVED_REVIEW !== "shared-examination-results.review.v3") {
    fwrite(STDERR, "Required approved-decision implementation is missing. This launcher does not deploy it.\n");
    exit(1);
}'
BUNDLE_HASH=$("$PHP_BIN" -d memory_limit=2048M -r '
require "vendor/autoload.php";
echo \App\Services\StudentCompletion\CompletionData::hash(json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR));
' "$SOURCE")
OUTPUT=$(mktemp -d "$HOME/alrowad-private/alrowad-approved-marks-read-review.XXXXXXXX")
printf 'PRIVATE_REVIEW_DIRECTORY=%s\n' "$OUTPUT"
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:import-marks hold-preview \
  --actor="$ACTOR" --authority="$AUTHORITY" --authority-hash="$AUTHORITY_SHA" --output="$OUTPUT/student-hold-review.json"
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:marks reset-preview \
  --actor="$ACTOR" --bundle-hash="$BUNDLE_HASH" --output="$OUTPUT/reset-review.json"
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:import-marks preflight \
  --actor="$ACTOR" --source="$SOURCE" --source-hash="$SOURCE_SHA" --workbook="$WORKBOOK" \
  --authority="$AUTHORITY" --authority-hash="$AUTHORITY_SHA" --output="$OUTPUT/import-preflight.json"
printf '%s\n' 'READ-ONLY PREFLIGHT FINISHED. Review all counts, blockers and the current revision. No status, mark or approval was changed.'
