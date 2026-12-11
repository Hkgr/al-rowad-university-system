#!/usr/bin/env bash
# Fresh READ ONLY append review. No reset, import, approval, origin creation or deployment.
set -euo pipefail
umask 077
BACKEND=${1:-$PWD}
AUTHORITY=${2:?Pass the new immutable private authority}
AUTHORITY_SHA=${3:?Pass its SHA-256}
PARENT=${4:?Pass the existing verified import operation UUID}
ACTOR=${5:-1}
PACKAGE="$HOME/alrowad-private/alrowad-catalogue-preview-20261204-r1"
SOURCE="$PACKAGE/shared-source-v3.json"
WORKBOOK="$PACKAGE/approved-shared.xlsm"
PHP_BIN=${PHP_BIN:-}
if [ -z "$PHP_BIN" ]; then
  PHP_BIN=php
  for candidate in /opt/plesk/php/8.4/bin/php /opt/plesk/php/8.3/bin/php; do
    if [ -x "$candidate" ]; then PHP_BIN=$candidate; break; fi
  done
fi
cd "$BACKEND"
test -f artisan && test -f vendor/autoload.php
printf '%s  %s\n' \
  4dacbc901b670137fe589334953516d470aabb56d70f43c6842d6645c9d551ec "$SOURCE" \
  921fbce7dc423cf66706bc261885f9082308b62a5d845fc15ae30559e38a613b "$WORKBOOK" \
  "$AUTHORITY_SHA" "$AUTHORITY" | sha256sum -c -
"$PHP_BIN" -d memory_limit=2048M -r '
require "vendor/autoload.php";
$profile="shared-mark-course-bindings.2026-12-11.v1";
if (!class_exists(\App\Services\TranscriptReplacement\SharedMarkCourseBindings::class)
    || \App\Services\TranscriptReplacement\SharedMarkCourseBindings::PROFILE!==$profile
    || \App\Services\TranscriptReplacement\SharedMarkImport::APPEND_REVIEW!=="shared-examination-results.append-review.v1") {
    fwrite(STDERR,"Required binding implementation is unavailable; this launcher never deploys code.\n"); exit(1);
}
$a=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
if (($a["contract"]??null)!=="shared-mark-approved-authority.v2" || ($a["binding_profile"]??null)!==$profile || !\Illuminate\Support\Str::isUuid($argv[2])) {
    fwrite(STDERR,"Unexpected authority profile or parent UUID.\n"); exit(1);
}' "$AUTHORITY" "$PARENT"
OUTPUT=$(mktemp -d "$HOME/alrowad-private/alrowad-subject-append-preview.XXXXXXXX")
printf 'PRIVATE_REVIEW_DIRECTORY=%s\n' "$OUTPUT"
"$PHP_BIN" -d memory_limit=2048M artisan transcript-replacement:import-marks append-preview \
  --actor="$ACTOR" --source="$SOURCE" --source-hash=4dacbc901b670137fe589334953516d470aabb56d70f43c6842d6645c9d551ec \
  --workbook="$WORKBOOK" --authority="$AUTHORITY" --authority-hash="$AUTHORITY_SHA" \
  --previous-import-operation-id="$PARENT" --output="$OUTPUT/append-review.json"
printf '%s\n' 'READ-ONLY APPEND REVIEW FINISHED. Send its actual counts/blockers for review. No UUID was created and no data was applied.'
