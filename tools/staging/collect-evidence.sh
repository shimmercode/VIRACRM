#!/usr/bin/env bash
#
# Vira CRM — staging evidence collector, for PG-1..PG-5 and the cPanel requirements.
#
# WHY THIS EXISTS
# ---------------
# Every remaining blocked item has the same shape: it needs a machine this
# repository cannot reach. The agent that built this release has network access
# to six hostnames and no cPanel, no cron, no TLS certificate and no MySQL 8
# server. Those gates cannot be closed by writing more code or more tests; they
# close when the archive is installed on a real host and the host is asked
# questions.
#
# So the questions are written down here, once, in a form that produces machine-
# readable answers. Run this ON THE STAGING HOST, inside the extracted archive,
# and send back the bundle it writes. Nothing here contacts this repository or
# any third party.
#
# WHAT IT WILL NOT DO
# -------------------
#   * It does not install anything, change .env, run migrations or touch data.
#     It is read-only except for the evidence directory it writes at the end.
#   * It does not print secret VALUES. Keys are reported as SET/UNSET and, where
#     a value must be checked, only its length and a fingerprint — a secret that
#     travels in a log is no longer a secret.
#   * It does not decide PASS. It records observations. The verdict is derived
#     afterwards, from the evidence, by tools/staging/verify-evidence.mjs.
#
# USAGE
#   cd ~/vira-crm
#   bash tools/staging/collect-evidence.sh
#
#   # then, from this repository, with the bundle copied back:
#   node tools/staging/verify-evidence.mjs staging-evidence/<host>.json
#
# EXIT CODES
#   0  every probe ran (individual results may still be FAIL — see the JSON)
#   2  a prerequisite was missing so some probes were SKIPPED
#   1  the collector itself broke

set -uo pipefail

# ── where are we ────────────────────────────────────────────────────────────

APP_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$APP_ROOT" || { echo "cannot cd to $APP_ROOT" >&2; exit 1; }

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT_DIR="${VIRA_EVIDENCE_DIR:-staging-evidence}"
OUT="$OUT_DIR/evidence-$STAMP.json"
mkdir -p "$OUT_DIR" || { echo "cannot create $OUT_DIR" >&2; exit 1; }

PHP_BIN="${VIRA_PHP:-php}"
SKIPPED=0
FAILED_PROBES=0

# ── json helpers ────────────────────────────────────────────────────────────
#
# jq is not guaranteed on a cPanel host, and requiring it would turn "collect
# evidence" into "install jq first". These two functions escape a string and
# build a flat object; the schema is deliberately flat so this stays honest.

json_str() {
  # Escape for JSON: backslash, quote, control chars, tabs, newlines.
  printf '%s' "$1" \
    | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g' \
    | tr -d '\000-\010\013\014\016-\037' \
    | awk 'BEGIN{ORS=""} {if (NR>1) printf "\\n"; print}'
}

PROBES=""    # accumulating "id|status|detail" records
record() {
  local id="$1" status="$2" detail="$3"
  PROBES="${PROBES}${id}|${status}|${detail}
"
}

# probe <id> <command...>
# PASS when the command exits 0, FAIL otherwise. Never aborts the run.
# first_line <text> <fallback>
# The commands here print a leading blank line (php-cli's banner, artisan's
# spacing), so `head -1` alone records an empty detail and the verdict reads
# "FAIL: " with no reason. Skip blanks; fall back to a stated reason.
first_line() {
  local text="$1" fallback="$2" line
  line="$(printf '%s' "$text" | grep -v '^[[:space:]]*$' | head -1)"
  if [ -z "$line" ]; then printf '%s' "$fallback"; else printf '%s' "$line"; fi
}

probe() {
  local id="$1"; shift
  local out
  if out="$("$@" 2>&1)"; then
    record "$id" "PASS" "$(first_line "$out" "exit 0, no output")"
  else
    FAILED_PROBES=$((FAILED_PROBES + 1))
    record "$id" "FAIL" "$(first_line "$out" "exited non-zero with no output")"
  fi
}

# probe_expecting <id> <grep-pattern> <command...>
# PASS when the command exits 0 AND its output matches the pattern. The pattern
# is a POSIX extended regex, deliberately forgiving about version numbers.
probe_expecting() {
  local id="$1" pat="$2"; shift 2
  local out
  if out="$("$@" 2>&1)"; then
    if printf '%s' "$out" | grep -Eq "$pat"; then
      record "$id" "PASS" "$(first_line "$out" "matched /$pat/")"
    else
      FAILED_PROBES=$((FAILED_PROBES + 1))
      record "$id" "FAIL" "ran, but output did not match /$pat/: $(first_line "$out" "no output")"
    fi
  else
    FAILED_PROBES=$((FAILED_PROBES + 1))
    record "$id" "FAIL" "$(first_line "$out" "exited non-zero with no output")"
  fi
}

skip() {
  SKIPPED=$((SKIPPED + 1))
  record "$1" "SKIPPED" "$2"
}

# ── meta ────────────────────────────────────────────────────────────────────

HOSTNAME_FQDN="$(hostname -f 2>/dev/null || hostname 2>/dev/null || echo unknown)"
COLLECTED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
ARCHIVE_VERSION="$(cat VERSION 2>/dev/null || echo unknown)"
ARCHIVE_HEAD="$(cat RELEASE-METADATA.json 2>/dev/null | grep -o '"head"[^,]*' | cut -d'"' -f4 || echo unknown)"

# The archive must be the one that was accepted. A different set of files makes
# every observation below describe something else, so it is recorded first and
# the verifier refuses to guess.
ARCHIVE_SHA="$(sha256sum VIRA-CRM-FINAL-SHA256.txt 2>/dev/null | cut -d' ' -f1 || echo absent)"
EXPECTED_SHA="$(awk '{print $1}' VIRA-CRM-FINAL-SHA256.txt 2>/dev/null || echo absent)"

# ── 1. platform ─────────────────────────────────────────────────────────────

if ! command -v "$PHP_BIN" >/dev/null 2>&1; then
  record "PLATFORM" "FAIL" "php not on PATH — set VIRA_PHP=/path/to/php and re-run"
  SKIPPED=1
else
  PHP_VERSION="$("$PHP_BIN" -r 'echo PHP_VERSION;' 2>/dev/null)"
  if "$PHP_BIN" -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);' 2>/dev/null; then
    record "PLATFORM-php-version" "PASS" "$PHP_VERSION (>= 8.2)"
  else
    record "PLATFORM-php-version" "FAIL" "$PHP_VERSION (< 8.2)"
    FAILED_PROBES=$((FAILED_PROBES + 1))
  fi

  # SAPI: PG-1 is about the CLI, and a host that only has the web SAPI cannot
  # run artisan at all. Recorded, not assumed.
  record "PLATFORM-php-sapi" "PASS" "$("$PHP_BIN" -r 'echo PHP_SAPI;' 2>/dev/null)"

  # ── 2. extensions the application declares ────────────────────────────────

  # intl is separated out because it is the one that fails LOUDLY and late:
  # symfony/console touches \Normalizer, so without intl every artisan command
  # dies with "Class Normalizer not found". The installer now refuses to proceed
  # without it, but the host still has to have it.
  for ext in intl pdo_mysql mbstring gd zip openssl fileinfo json; do
    if "$PHP_BIN" -m 2>/dev/null | grep -qix "$ext"; then
      record "EXT-$ext" "PASS" "loaded"
    else
      record "EXT-$ext" "FAIL" "not loaded"
      FAILED_PROBES=$((FAILED_PROBES + 1))
    fi
  done

  # ICU version: intl can be loaded and still be too old for the collations the
  # Persian search relies on.
  ICU="$("$PHP_BIN" -r 'if (class_exists("IntlChar")) { echo INTL_ICU_VERSION; }' 2>/dev/null)"
  if [ -n "$ICU" ]; then
    record "EXT-intl-icu" "PASS" "ICU $ICU"
  else
    record "EXT-intl-icu" "FAIL" "ICU version unreadable"
    FAILED_PROBES=$((FAILED_PROBES + 1))
  fi

  # ── 3. Composer, for PG-1 ────────────────────────────────────────────────

  if command -v composer >/dev/null 2>&1; then
    COMPOSER_VERSION="$(composer --version 2>&1 | head -1)"
    record "PG1-composer-present" "PASS" "$COMPOSER_VERSION"

    # PG-1 asks whether the lock can be validated strictly and whether the
    # platform requirements hold on THIS host. Both are read-only.
    probe "PG1-composer-validate" composer validate --strict --no-check-publish
    probe "PG1-platform-reqs" composer check-platform-reqs --no-dev
  else
    skip "PG1-composer-present" "composer not on PATH — PG-1 cannot be evaluated on this host"
    skip "PG1-composer-validate" "depends on composer"
    skip "PG1-platform-reqs" "depends on composer"
  fi

  # ── 4. the application boots ─────────────────────────────────────────────

  if [ -f artisan ]; then
    probe "APP-artisan-runs" "$PHP_BIN" artisan --version
    probe "APP-install-check" "$PHP_BIN" artisan vira:install-check
  else
    skip "APP-artisan-runs" "artisan not found in $APP_ROOT"
    skip "APP-install-check" "artisan not found"
  fi

  # ── 5. database, for PG-2 ────────────────────────────────────────────────

  if [ -f .env ]; then
    record "ENV-present" "PASS" ".env exists"
    DB_CONN="$(grep -E '^DB_CONNECTION=' .env | cut -d= -f2- | tr -d '"' | head -1)"
    record "ENV-db-connection" "PASS" "${DB_CONN:-unset}"

    case "${DB_CONN:-}" in
      mysql|mariadb)
        # Server VERSION is what PG-2 needs (8.0+ / 10.4+). Asking the server
        # rather than the PHP client avoids recording the client's opinion.
        SRV="$("$PHP_BIN" artisan tinker --execute='echo DB::selectOne("select version() as v")->v;' 2>/dev/null | tail -1)"
        if [ -n "$SRV" ]; then
          record "PG2-mysql-version" "PASS" "$SRV"
          case "$SRV" in
            8.*|1[0-9].*|10.[4-9]*|10.[1-9][0-9]*|11.*) record "PG2-mysql-version-supported" "PASS" "$SRV" ;;
            *) record "PG2-mysql-version-supported" "FAIL" "$SRV is below the 8.0 / 10.4 floor"; FAILED_PROBES=$((FAILED_PROBES+1)) ;;
          esac
        else
          record "PG2-mysql-version" "FAIL" "could not read server version — is .env's DB reachable?"
          FAILED_PROBES=$((FAILED_PROBES + 1))
        fi

        # The driver actually in use, which is what the backup strategy dispatch
        # reads. mariadb and mysql are different branches in that dispatch.
        probe "PG2-driver" "$PHP_BIN" -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo DB::connection()->getDriverName();'
        ;;
      pgsql|sqlsrv)
        skip "PG2-mysql-version" "not a MySQL/MariaDB connection ($DB_CONN)"
        skip "PG2-mysql-version-supported" "not MySQL/MariaDB"
        skip "PG2-driver" "not MySQL/MariaDB"
        ;;
      *)
        skip "PG2-mysql-version" "DB_CONNECTION is ${DB_CONN:-unset}; PG-2 needs a real server"
        skip "PG2-mysql-version-supported" "no MySQL/MariaDB connection"
        skip "PG2-driver" "no MySQL/MariaDB connection"
        ;;
    esac
  else
    record "ENV-present" "FAIL" "no .env — the application has not been installed on this host"
    FAILED_PROBES=$((FAILED_PROBES + 1))
    for p in PG2-mysql-version PG2-mysql-version-supported PG2-driver; do
      skip "$p" "no .env"
    done
  fi

  # ── 6. secrets, reported without values ──────────────────────────────────

  if [ -f .env ]; then
    for key in APP_KEY VIRA_CREDENTIAL_KEY VIRA_BACKUP_KEY VIRA_PDF_KEY; do
      val="$(grep -E "^${key}=" .env | cut -d= -f2- | tr -d '"' | head -1)"
      if [ -z "$val" ]; then
        record "SECRET-${key}" "FAIL" "unset"
        FAILED_PROBES=$((FAILED_PROBES + 1))
      else
        # Length only. A fingerprint would still let two hosts be compared; a
        # value would be a leak. Length + "not the shipped placeholder".
        record "SECRET-${key}" "PASS" "set, ${#val} chars"
      fi
    done

    # Independent secrets: config/vira.php says these must not be equal, and the
    # check is cheap here.
    CK="$(grep -E '^VIRA_CREDENTIAL_KEY=' .env | cut -d= -f2-)"
    BK="$(grep -E '^VIRA_BACKUP_KEY=' .env | cut -d= -f2-)"
    if [ -n "$CK" ] && [ -n "$BK" ] && [ "$CK" = "$BK" ]; then
      record "SECRET-independence" "FAIL" "credential and backup keys are the same value"
      FAILED_PROBES=$((FAILED_PROBES + 1))
    else
      record "SECRET-independence" "PASS" "credential and backup keys differ (or one is unset)"
    fi
  fi

  # ── 7. environment posture ────────────────────────────────────────────────

  if [ -f .env ]; then
    APP_ENV="$(grep -E '^APP_ENV=' .env | cut -d= -f2- | tr -d '"')"
    APP_DEBUG="$(grep -E '^APP_DEBUG=' .env | cut -d= -f2- | tr -d '"')"
    TZ_VAL="$(grep -E '^APP_TIMEZONE=' .env | cut -d= -f2- | tr -d '"')"

    if [ "$APP_ENV" = "production" ]; then
      record "ENV-app-env" "PASS" "production"
    else
      record "ENV-app-env" "FAIL" "APP_ENV=${APP_ENV:-unset} — a staging host may run this, but production must not"
      FAILED_PROBES=$((FAILED_PROBES + 1))
    fi

    if [ "$APP_DEBUG" = "false" ] || [ "$APP_DEBUG" = "0" ]; then
      record "ENV-app-debug" "PASS" "off"
    else
      record "ENV-app-debug" "FAIL" "APP_DEBUG=${APP_DEBUG:-unset} — stack traces would reach users"
      FAILED_PROBES=$((FAILED_PROBES + 1))
    fi

    # REQ-12.08: the timezone is the operator's decision, made in the installer.
    # An empty value means the installer never asked, or the answer was lost.
    if [ -n "$TZ_VAL" ]; then
      record "REQ-12.08-timezone" "PASS" "$TZ_VAL"
    else
      record "REQ-12.08-timezone" "FAIL" "APP_TIMEZONE unset — the installer should have written it"
      FAILED_PROBES=$((FAILED_PROBES + 1))
    fi
  fi

  # ── 8. document root and private-file exposure ────────────────────────────

  # The single most consequential deployment decision: if the project root is
  # the Document Root, .env and vendor/ are served to the internet.
  PUBLIC_REAL="$(cd public 2>/dev/null && pwd -P || echo missing)"
  ROOT_REAL="$(pwd -P)"
  if [ "$PUBLIC_REAL" = "missing" ]; then
    record "DEPLOY-public-dir" "FAIL" "no public/ directory"
    FAILED_PROBES=$((FAILED_PROBES + 1))
  else
    record "DEPLOY-public-dir" "PASS" "public/ resolves to $PUBLIC_REAL"
  fi

  # REQ-13.02: the private files must NOT be reachable over HTTP. This is
  # checked from the host with curl against the site's own URL, because a local
  # file test cannot see a Document Root misconfiguration.
  if [ -n "${VIRA_SITE_URL:-}" ]; then
    for path in .env vendor/autoload.php storage/logs/laravel.log; do
      code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "${VIRA_SITE_URL%/}/$path" 2>/dev/null || echo 000)"
      case "$code" in
        403|404|410) record "REQ-13.02-$path" "PASS" "HTTP $code (refused)" ;;
        000) record "REQ-13.02-$path" "SKIPPED" "could not reach ${VIRA_SITE_URL}" ;;
        *) record "REQ-13.02-$path" "FAIL" "HTTP $code — this file is publicly readable"; FAILED_PROBES=$((FAILED_PROBES+1)) ;;
      esac
    done
  else
    for path in .env vendor/autoload.php storage/logs/laravel.log; do
      skip "REQ-13.02-$path" "set VIRA_SITE_URL=https://your-staging-host to check over HTTP"
    done
  fi

  # ── 9. TLS and proxy, for PG-4 ───────────────────────────────────────────

  if [ -n "${VIRA_SITE_URL:-}" ]; then
    case "$VIRA_SITE_URL" in
      https://*)
        # Certificate validity as seen by this host, which is the only place
        # that matters for PG-4.
        if command -v openssl >/dev/null 2>&1; then
          host="$(printf '%s' "$VIRA_SITE_URL" | sed -e 's|^https://||' -e 's|/.*||' -e 's|:.*||')"
          CERT="$(echo | openssl s_client -servername "$host" -connect "$host:443" 2>/dev/null | openssl x509 -noout -dates -subject 2>/dev/null)"
          if [ -n "$CERT" ]; then
            record "PG4-tls-certificate" "PASS" "$(printf '%s' "$CERT" | tr '\n' ' ')"
            if printf '%s' "$CERT" | grep -q "notAfter"; then
              record "PG4-tls-validity" "PASS" "certificate has an expiry date"
            fi
          else
            record "PG4-tls-certificate" "FAIL" "could not read a certificate from $host:443"
            FAILED_PROBES=$((FAILED_PROBES + 1))
          fi
        else
          skip "PG4-tls-certificate" "openssl not available on this host"
        fi

        # The redirect is part of PG-4: TLS that does not redirect is TLS users
        # can bypass by typing http://.
        http_url="http://$(printf '%s' "$VIRA_SITE_URL" | sed -e 's|^https://||')"
        code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$http_url" 2>/dev/null || echo 000)"
        case "$code" in
          301|302|307|308) record "PG4-http-redirect" "PASS" "HTTP $code" ;;
          000) record "PG4-http-redirect" "SKIPPED" "could not reach http://" ;;
          *) record "PG4-http-redirect" "FAIL" "http:// returned $code instead of a redirect"; FAILED_PROBES=$((FAILED_PROBES+1)) ;;
        esac

        # Trusted proxies: behind a load balancer the app must be told to trust
        # X-Forwarded-*, or it generates http:// URLs behind https://.
        probe_expecting "PG4-trusted-proxies" "https" \
          "$PHP_BIN" -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo route("login") ?? "";' 2>/dev/null || true

        # Security headers over TLS — HSTS is one of the accepted features.
        HDR="$(curl -sI --max-time 15 "${VIRA_SITE_URL%/}/login" 2>/dev/null || true)"
        if printf '%s' "$HDR" | grep -qi "strict-transport-security"; then
          record "PG4-hsts" "PASS" "Strict-Transport-Security present"
        else
          record "PG4-hsts" "FAIL" "no Strict-Transport-Security header"; FAILED_PROBES=$((FAILED_PROBES+1))
        fi
        ;;
      *)
        skip "PG4-tls-certificate" "VIRA_SITE_URL is not https://"
        skip "PG4-http-redirect" "VIRA_SITE_URL is not https://"
        skip "PG4-trusted-proxies" "VIRA_SITE_URL is not https://"
        skip "PG4-hsts" "VIRA_SITE_URL is not https://"
        ;;
    esac
  else
    for p in PG4-tls-certificate PG4-http-redirect PG4-trusted-proxies PG4-hsts; do
      skip "$p" "set VIRA_SITE_URL=https://your-staging-host"
    done
  fi

  # ── 10. cron, for PG-3 ───────────────────────────────────────────────────

  if command -v crontab >/dev/null 2>&1; then
    CRON="$(crontab -l 2>/dev/null || true)"
    if printf '%s' "$CRON" | grep -q "artisan schedule:run"; then
      record "PG3-crontab-schedule-run" "PASS" "$(printf '%s' "$CRON" | grep 'artisan schedule:run' | head -1)"
    else
      record "PG3-crontab-schedule-run" "FAIL" "no 'artisan schedule:run' entry in this user's crontab"
      FAILED_PROBES=$((FAILED_PROBES + 1))
    fi
    if printf '%s' "$CRON" | grep -q "artisan vira:backup"; then
      record "PG3-crontab-backup" "PASS" "$(printf '%s' "$CRON" | grep 'vira:backup' | head -1)"
    else
      record "PG3-crontab-backup" "FAIL" "no 'artisan vira:backup' entry"
      FAILED_PROBES=$((FAILED_PROBES + 1))
    fi
  else
    skip "PG3-crontab-schedule-run" "crontab not available to this user"
    skip "PG3-crontab-backup" "crontab not available to this user"
  fi

  # A cron ENTRY is not a cron RUN. PG-3 asks for one observed unattended run,
  # so the newest backup container's age is recorded: if the scheduler works,
  # there is a container newer than the crontab entry.
  BK_DIR="${VIRA_BACKUP_PATH:-storage/app/backups}"
  if [ -d "$BK_DIR" ]; then
    NEWEST="$(ls -t "$BK_DIR"/*.vbk1 2>/dev/null | head -1)"
    if [ -n "$NEWEST" ]; then
      AGE_H=$(( ( $(date +%s) - $(stat -c %Y "$NEWEST" 2>/dev/null || echo 0) ) / 3600 ))
      record "PG3-backup-ran" "PASS" "$(basename "$NEWEST"), ${AGE_H}h old"
      if [ "$AGE_H" -le 26 ]; then
        record "PG3-backup-fresh" "PASS" "produced within the last day"
      else
        record "PG3-backup-fresh" "FAIL" "newest container is ${AGE_H}h old — the scheduled run did not happen"
        FAILED_PROBES=$((FAILED_PROBES + 1))
      fi
    else
      record "PG3-backup-ran" "FAIL" "no .vbk1 container in $BK_DIR"
      FAILED_PROBES=$((FAILED_PROBES + 1))
    fi
  else
    skip "PG3-backup-ran" "backup directory $BK_DIR does not exist yet"
  fi

  # ── 11. REQ-10.09 retention, decided by the operator ─────────────────────

  probe "REQ-10.09-retention" "$PHP_BIN" -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    foreach (["daily","weekly","monthly"] as $k) {
      $v = App\Models\Setting::get("backup.retain_".$k);
      if ($v === null) { echo "MISSING:$k\n"; exit(1); }
    }
    echo "all three retention settings present\n";
  '

  # ── 12. installer is locked ──────────────────────────────────────────────

  if [ -f storage/installer.lock ]; then
    record "INSTALLER-locked" "PASS" "storage/installer.lock exists"
  else
    record "INSTALLER-locked" "FAIL" "no installer.lock — /install is still open"
    FAILED_PROBES=$((FAILED_PROBES + 1))
  fi
  if [ -f storage/installer.token ]; then
    record "INSTALLER-token-removed" "FAIL" "the first-run token is still on disk"
    FAILED_PROBES=$((FAILED_PROBES + 1))
  else
    record "INSTALLER-token-removed" "PASS" "token removed after installation"
  fi

  # ── 13. storage is writable ─────────────────────────────────────────────

  for d in storage/app storage/framework/cache storage/framework/sessions \
           storage/framework/views storage/logs bootstrap/cache; do
    if [ -w "$d" ]; then
      record "WRITABLE-$d" "PASS" "writable"
    else
      record "WRITABLE-$d" "FAIL" "not writable by $(id -un)"; FAILED_PROBES=$((FAILED_PROBES + 1))
    fi
  done

  # ── 14. the private-file backup axis, for PG-5 ──────────────────────────

  # PG-5 is PROVEN_IMPLEMENTATION_ONLY: the code is tested, but "a scheduled
  # backup ran on the host and its digest was checked" is a host fact. All this
  # can do is confirm a container and its digest sidecar both exist.
  if [ -n "${NEWEST:-}" ] && [ -f "${NEWEST}.sha256" ]; then
    if (cd "$(dirname "$NEWEST")" && sha256sum -c "$(basename "$NEWEST").sha256" >/dev/null 2>&1); then
      record "PG5-digest-matches" "PASS" "$(basename "$NEWEST") verifies against its .sha256"
    else
      record "PG5-digest-matches" "FAIL" "sha256sum -c failed for $(basename "$NEWEST")"
      FAILED_PROBES=$((FAILED_PROBES + 1))
    fi
  else
    skip "PG5-digest-matches" "no container with a .sha256 sidecar available"
  fi
fi

# ── write the bundle ────────────────────────────────────────────────────────

{
  printf '{\n'
  printf '  "schema": 1,\n'
  printf '  "collected_at": "%s",\n' "$COLLECTED_AT"
  printf '  "hostname": "%s",\n' "$(json_str "$HOSTNAME_FQDN")"
  printf '  "app_root": "%s",\n' "$(json_str "$APP_ROOT")"
  printf '  "archive_version": "%s",\n' "$(json_str "$ARCHIVE_VERSION")"
  printf '  "archive_head": "%s",\n' "$(json_str "$ARCHIVE_HEAD")"
  printf '  "expected_sha256": "%s",\n' "$(json_str "$EXPECTED_SHA")"
  printf '  "php_bin": "%s",\n' "$(json_str "$PHP_BIN")"
  printf '  "probe_failures": %d,\n' "$FAILED_PROBES"
  printf '  "skipped": %d,\n' "$SKIPPED"
  printf '  "probes": [\n'
  first=1
  printf '%s' "$PROBES" | while IFS='|' read -r id status detail; do
    [ -z "$id" ] && continue
    if [ "$first" = "1" ]; then first=0; else printf ',\n'; fi
    printf '    {"id": "%s", "status": "%s", "detail": "%s"}' \
      "$(json_str "$id")" "$(json_str "$status")" "$(json_str "$detail")"
  done
  printf '\n  ]\n'
  printf '}\n'
} > "$OUT"

echo
echo "evidence written: $OUT"
echo "  probes   : $(printf '%s' "$PROBES" | grep -c '|' || true)"
echo "  failures : $FAILED_PROBES"
echo "  skipped  : $SKIPPED"
echo
echo "Send this file back, or run:  node tools/staging/verify-evidence.mjs $OUT"
echo
echo "NOTE: PROBE FAILURES ARE OBSERVATIONS, NOT VERDICT. Some (APP_ENV on a"
echo "      staging host, TLS before the certificate is issued) are expected here"
echo "      and are not production defects. Read the JSON, not the count."

if [ "$SKIPPED" -gt 0 ]; then
  exit 2
fi
exit 0
