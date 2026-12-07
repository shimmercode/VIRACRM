#!/usr/bin/env bash
# Run a command with the browser environment the suites expect.
#
#   tools/dev/browser-env.sh node tools/checks/ui-shots.mjs
#   tools/dev/browser-env.sh node tools/checks/run-all.mjs
#
# The variables are the contract `tools/checks/lib/browser-flow.mjs` already
# reads — nothing here is new plumbing, it was built to accept an externally
# provisioned browser and could never be given one on this image until now.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

export VIRA_PLAYWRIGHT="${VIRA_PLAYWRIGHT:-/tmp/browser/node_modules}"
export VIRA_CHROMIUM="${VIRA_CHROMIUM:-/tmp/chromium}"
export VIRA_CHROMIUM_LIBS="${VIRA_CHROMIUM_LIBS:-/tmp/nsslib}"

if [ ! -x "$VIRA_CHROMIUM" ]; then
    echo "no Chromium at $VIRA_CHROMIUM — run tools/dev/provision-chromium.sh first" >&2
    exit 2
fi

if [ ! -d "$VIRA_CHROMIUM_LIBS" ]; then
    echo "no library directory at $VIRA_CHROMIUM_LIBS — run tools/dev/provision-chromium.sh first" >&2
    exit 2
fi

export LD_LIBRARY_PATH="$VIRA_CHROMIUM_LIBS${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"

cd "$ROOT"
exec "$@"
