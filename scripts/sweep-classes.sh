#!/usr/bin/env bash
#
# Run every PHP test class, one class per process, and summarise.
#
# WHY THIS SCRIPT EXISTS
# ----------------------
# `tools/checks/php-suite.php` runs a whole suite in one php-wasm process. Feature
# (49 classes) traps the runtime part-way through: no summary line, no assertion
# count, nothing. A trap is not a failed assertion — it leaves no record — so a
# caller that only reads an exit status cannot tell "all passed" from "died in the
# middle".
#
# This script does the iterating outside PHP, because spawning a child PHP from
# inside php-wasm hangs: PHP_BINARY is a shim, not a real interpreter.
#
# USAGE
#   bash scripts/sweep-classes.sh              # all 54
#   bash scripts/sweep-classes.sh --suite=Unit # the 5 unit classes
#   bash scripts/sweep-classes.sh --json=/tmp/sweep   # keep per-class JSON reports
#
# EXIT: 0 if every class passed, 1 otherwise.

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

SUITE=""
JSON_DIR=""

for arg in "$@"; do
  case "$arg" in
    --suite=*) SUITE="${arg#--suite=}" ;;
    --json=*)  JSON_DIR="${arg#--json=}" ;;
    *) echo "unknown argument: $arg" >&2; exit 2 ;;
  esac
done

# A private database copy: a test must never write into the shared one.
DB="$(mktemp /tmp/vira-sweep-XXXXXX.sqlite)"
cp /tmp/vira-regression.sqlite "$DB" 2>/dev/null || : > "$DB"

export APP_ENV=testing
export DB_CONNECTION=sqlite
export DB_DATABASE="$DB"
# The grant ledger refuses to issue an unsigned grant, so a missing APP_KEY turns
# four classes into confusing APP_KEY failures. 32 bytes, base64 — a real key, not
# a placeholder.
export APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='

if [ -n "$SUITE" ]; then
  GLOB="tests/$SUITE/*Test.php"
else
  GLOB="tests/*/*Test.php"
fi

CLASSES=$(ls $GLOB 2>/dev/null | sed 's|.*/||; s|\.php$||' | sort)

if [ -z "$CLASSES" ]; then
  echo "no test classes matched $GLOB" >&2
  exit 2
fi

[ -n "$JSON_DIR" ] && mkdir -p "$JSON_DIR"

total=0 passed=0 failed=0 noresult=0 assertions=0
failed_names=""
noresult_names=""

for c in $CLASSES; do
  json_arg=""
  [ -n "$JSON_DIR" ] && json_arg="--json=$JSON_DIR/$c.json"

  out=$(node docs/tools/php-cli.mjs tests/run.php "--class=$c" $json_arg 2>&1 \
        | grep -oE "tests: [0-9]+ \| passed: [0-9]+ \| failed: [0-9]+ \| assertions: [0-9]+")

  if [ -z "$out" ]; then
    # No summary line at all: the runtime trapped. Counted separately and never
    # folded into "passed" — an unrun assertion is not a passing one.
    printf '%-30s %s\n' "$c" "NO RESULT (runtime trapped)"
    noresult=$((noresult + 1))
    noresult_names="$noresult_names $c"
    continue
  fi

  p=$(echo "$out" | grep -oE 'passed: [0-9]+' | grep -oE '[0-9]+')
  a=$(echo "$out" | grep -oE 'assertions: [0-9]+' | grep -oE '[0-9]+')

  total=$((total + 1))
  assertions=$((assertions + a))

  if [ "$p" = "1" ]; then
    passed=$((passed + 1))
    printf '%-30s %6s assertions\n' "$c" "$a"
  else
    failed=$((failed + 1))
    failed_names="$failed_names $c"
    printf '%-30s FAIL\n' "$c"
  fi
done

rm -f "$DB" "$DB"-wal "$DB"-shm

echo
echo "──────────────────────────────────────────────────────────────"
echo "classes=$total passed=$passed failed=$failed no-result=$noresult assertions=$assertions"
[ -n "$failed_names" ]   && echo "failed:$failed_names"
[ -n "$noresult_names" ] && echo "no-result:$noresult_names"

if [ "$failed" -ne 0 ] || [ "$noresult" -ne 0 ]; then
  exit 1
fi

exit 0
