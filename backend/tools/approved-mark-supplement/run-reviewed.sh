#!/usr/bin/env bash
set -euo pipefail
umask 077
MODE=${1:?Use preview, apply, status, verify, remaining, or explicit-replay}
BACKEND=$(cd -- "${2:?Pass the deployed backend directory}" && pwd -P)
PACKAGE=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
case "$MODE" in preview|apply|status|verify|remaining|explicit-replay) ;; *) echo 'Unknown action' >&2; exit 1 ;; esac
test -f "$BACKEND/artisan"
(cd -- "$PACKAGE" && sha256sum -c CODE_SHA256SUMS)
PHP_BIN=php
for candidate in /opt/plesk/php/8.4/bin/php /opt/plesk/php/8.3/bin/php; do
  if [ -x "$candidate" ]; then PHP_BIN="$candidate"; break; fi
done
mkdir -p -- "$PACKAGE/runs"
OUTPUT=$(mktemp -d "$PACKAGE/runs/$MODE.XXXXXXXX")
trap 'RUN_EXIT=$?; printf "%s\n" "$RUN_EXIT" > "$OUTPUT/exit-code.txt"' EXIT
printf 'PRIVATE_OUTPUT_DIRECTORY=%s\n' "$OUTPUT"
"$PHP_BIN" -d memory_limit=1536M "$PACKAGE/run-reviewed.php" "$BACKEND" "$MODE" "$PACKAGE" "$OUTPUT" "${3:-}"
