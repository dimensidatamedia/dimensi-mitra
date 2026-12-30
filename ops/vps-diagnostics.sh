#!/usr/bin/env bash
set -Eeuo pipefail

# Read-only diagnostics for DIMENSI MITRA. No credentials, env files, or log contents are printed.
section() { printf '\n===== %s =====\n' "$1"; }
run_check() {
  local label="$1"; shift
  printf '%-28s' "$label"
  if "$@" >/tmp/dimensi-check.out 2>/dev/null; then
    tr '\n' ' ' </tmp/dimensi-check.out
    printf '\n'
  else
    printf 'UNAVAILABLE\n'
  fi
}
trap 'rm -f /tmp/dimensi-check.out' EXIT

section "HOST"
printf 'hostname: '; hostname 2>/dev/null || true
printf 'date: '; date -Is 2>/dev/null || true
printf 'kernel: '; uname -sr 2>/dev/null || true
printf 'uptime: '; uptime -p 2>/dev/null || true

section "RESOURCES"
printf 'memory: '; free -h 2>/dev/null | awk '/^Mem:/ {print "total="$2", used="$3", available="$7}' || true
printf 'root disk: '; df -hP / 2>/dev/null | awk 'NR==2 {print "size="$2", used="$3", avail="$4", use="$5}' || true
printf 'root inodes: '; df -iP / 2>/dev/null | awk 'NR==2 {print "used="$3", avail="$4", use="$5}' || true

section "SERVICES"
for service in nginx mariadb cron; do
  printf '%-28s' "$service"
  systemctl is-active "$service" 2>/dev/null || true
done

section "RUNTIMES"
if [ -x /www/server/php/84/bin/php ]; then
  printf 'aaPanel PHP: '
  /www/server/php/84/bin/php -r 'echo PHP_VERSION, " (", PHP_SAPI, ")";' 2>/dev/null || echo "UNAVAILABLE"
else
  printf 'aaPanel PHP: NOT FOUND\n'
fi
printf 'system PHP: '
php -r 'echo PHP_VERSION, " (", PHP_SAPI, ")";' 2>/dev/null || echo "UNAVAILABLE"

section "NGINX CONFIG"
if command -v nginx >/dev/null 2>&1; then
  nginx -t 2>&1 | tail -n 2
else
  echo "nginx binary not found"
fi

section "APPLICATION"
APP_ROOT="/www/sites/dimensi.net/host/mitra.dimensi.net/public_html"
if [ -d "$APP_ROOT" ]; then
  echo "document root: PRESENT"
  [ -f "$APP_ROOT/index.php" ] && echo "public index.php: PRESENT" || echo "public index.php: MISSING"
  if [ -f "$APP_ROOT/assets/app.css" ]; then
    echo "app.css: PRESENT"
  else
    echo "app.css: MISSING"
  fi
else
  echo "document root: NOT FOUND"
fi

section "END"
echo "Result: read-only diagnostics completed."
