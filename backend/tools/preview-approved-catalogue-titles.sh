#!/usr/bin/env bash
# Read-only follow-up: reuse the immutable R1 payload, but require the approved-title implementation.
set -euo pipefail
BACKEND_DIR="${1:-$PWD}"
PRIVATE_PACKAGE="${2:-$HOME/alrowad-private/alrowad-catalogue-preview-20261204-r1}"
if [[ ! -f "$BACKEND_DIR/artisan" || ! -f "$BACKEND_DIR/vendor/autoload.php" || ! -f "$PRIVATE_PACKAGE/run-preview.sh" ]]; then
  printf '%s\n' 'Existing backend and private R1 preview package are required.' >&2
  exit 1
fi
SELECTED_PHP="${PHP_BIN:-}"
if [[ -z "$SELECTED_PHP" ]]; then
  for candidate in /opt/plesk/php/8.4/bin/php /opt/plesk/php/8.3/bin/php php; do
    if command -v "$candidate" >/dev/null 2>&1 && "$candidate" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' 2>/dev/null; then
      SELECTED_PHP="$candidate"
      break
    fi
  done
fi
if [[ -z "$SELECTED_PHP" ]]; then
  printf '%s\n' 'Set PHP_BIN to the existing PHP 8.3+ CLI executable.' >&2
  exit 1
fi
"$SELECTED_PHP" -r '
require $argv[1]."/vendor/autoload.php";
$class = "App\\Services\\TranscriptReplacement\\SharedCatalogueTitleDecisions";
if (!class_exists($class) || $class::PROFILE !== "shared-plan-approved-titles.2026-12-04.v1") {
    fwrite(STDERR, "Approved-title code is not available. Preserve review 6753; this launcher does not deploy or apply.\n");
    exit(1);
}
echo "Approved-title profile verified; starting a fresh read-only preview.\n";
' "$BACKEND_DIR"
exec env PHP_BIN="$SELECTED_PHP" bash "$PRIVATE_PACKAGE/run-preview.sh" "$BACKEND_DIR"
