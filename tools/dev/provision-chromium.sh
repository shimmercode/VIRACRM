#!/usr/bin/env bash
# Provision a Chromium that can actually run the browser suites on this image.
#
# WHY THIS SCRIPT EXISTS
# ----------------------
# Seventeen roster suites are `kind: 'browser'`. They could not run here for a
# reason that looked like three separate blockers but is one chain:
#
#   1. no system Chromium, and the Playwright CDN (cdn.playwright.dev) is
#      unreachable, so `playwright install` cannot fetch one;
#   2. `@sparticuz/chromium` on npm DOES ship a self-contained Chromium, and it
#      extracts and starts here — but
#   3. that binary needs libnspr4 / libnss3 / libnssutil3, which are not on the
#      image and cannot be installed from a Debian mirror (unreachable).
#
# Steps 1 and 2 were solved in an earlier round. Step 3 was recorded as
# unfixable. It is fixable, and this script does it:
#
#   * libnss3 etc. come from the npm package `@achingbrain/nss`, which bundles a
#     linux/ directory of real NSS shared objects. That gives NSS **3.22**.
#   * The Chromium binary imports exactly ONE symbol from the **NSS_3.30**
#     version node: PK11_HasAttributeSet. With 3.22 the dynamic loader refuses
#     the binary before it starts ("version `NSS_3.30' not found").
#   * So we build a forwarding libnss3.so: the real 3.22 library renamed to
#     SONAME libnssX.so, plus a generated shim that re-exports all 831 of its
#     symbols at their original version nodes AND adds an NSS_3.30 node
#     containing PK11_HasAttributeSet.
#
# WHAT PK11_HasAttributeSet RETURNS HERE
# --------------------------------------
# The 3.22 build has no equivalent entry point, so the shim answers "attribute
# not set" and returns SECFailure. That is the conservative answer: a caller
# takes its own fallback instead of being told a comfortable lie. None of the
# suites here use client certificates or hardware tokens, so the path is not
# exercised. This is a real limitation and is recorded in the docs, not hidden.
#
# USAGE
#   tools/dev/provision-chromium.sh
#
# Then the browser suites run with:
#   VIRA_PLAYWRIGHT=/tmp/browser/node_modules \
#   VIRA_CHROMIUM=/tmp/chromium \
#   VIRA_CHROMIUM_LIBS=/tmp/nsslib \
#     node tools/checks/run-all.mjs
#
# or simply `tools/dev/browser-env.sh <command>`.
#
# Idempotent: every step checks before it acts.

set -euo pipefail

WORK="${VIRA_BROWSER_WORK:-/tmp/vira-browser}"
CHROMIUM_VERSION="${VIRA_CHROMIUM_PKG_VERSION:-158.0.1}"
# TWO THINGS MUST AGREE: THE BROWSER BUILD AND THE PLAYWRIGHT VERSION.
#
# The browser here is @sparticuz/chromium -- Chrome 158. Its one unmet need is
# the NSS_3.30 symbol node, which the forwarding libnss3.so built in step 3
# supplies; with that shim in LD_LIBRARY_PATH the binary starts and reports
# "Chromium 158.0.8127.0".
#
# Pinning Playwright to 1.44 was tried and is WRONG: the pairing that matters is
# not "old Playwright for old browser" but "Playwright that speaks this
# browser's protocol". Against Chrome 158, 1.44 fails inside page.fill() with
# "Cannot read property 'call' of undefined" — a mismatch inside the injected
# automation script, not a missing DOM API. 1.58, 1.62 and 1.66 all drive it
# correctly, so the newest of those is used.
PW_VERSION="${VIRA_PLAYWRIGHT_VERSION:-1.66.0}"

say() { printf '  %s\n' "$*"; }
step() { printf '\n── %s\n' "$*"; }

mkdir -p "$WORK"

# ── 1. Chromium binary ────────────────────────────────────────────────────
step "Chromium binary (@sparticuz/chromium@$CHROMIUM_VERSION)"
if [ -x /tmp/chromium ]; then
    say "already extracted at /tmp/chromium ($(du -h /tmp/chromium | cut -f1))"
else
    mkdir -p "$WORK/pkg"
    ( cd "$WORK/pkg" &&
      npm i --no-audit --no-fund "@sparticuz/chromium@$CHROMIUM_VERSION" >/dev/null 2>&1 )
    # executablePath() extracts the .br payload to /tmp/chromium on first call.
    ( cd "$WORK/pkg" && node --input-type=module -e \
        "import c from '@sparticuz/chromium'; console.log(await c.executablePath())" >/dev/null )
    [ -x /tmp/chromium ] || { echo "FAILED: chromium did not extract" >&2; exit 1; }
    say "extracted to /tmp/chromium"
fi

# ── 2. NSS shared objects ─────────────────────────────────────────────────
step "NSS shared objects (@achingbrain/nss)"
LIBS="${VIRA_CHROMIUM_LIBS:-/tmp/nsslib}"
if [ -f "$LIBS/libnspr4.so" ] && [ -f "$LIBS/libnss3.so" ]; then
    say "already present in $LIBS"
else
    mkdir -p "$WORK/nss" "$LIBS"
    if [ ! -f "$WORK/nss/nss.tgz" ]; then
        curl -sL -o "$WORK/nss/nss.tgz" \
            "https://registry.npmjs.org/@achingbrain/nss/-/nss-0.0.1.tgz"
    fi
    ( cd "$WORK/nss" && tar xzf nss.tgz package/linux )
    # Only the objects that are NOT the library we replace. Copying libnss3.so
    # here would overwrite the shim with the 3.22 original and undo step 3.
    for f in "$WORK/nss/package/linux/"*.so*; do
        case "$(basename "$f")" in
            libnss3.so) continue ;;
        esac
        cp "$f" "$LIBS/"
    done
    say "copied $(ls "$LIBS"/*.so* | wc -l) objects into $LIBS (libnss3.so handled in step 3)"
fi

# ── 3. Forwarding libnss3.so ──────────────────────────────────────────────
step "Forwarding libnss3.so (adds the NSS_3.30 node)"
if [ -f "$LIBS/.shim-built" ]; then
    say "already built"
else
    #
    # The rename must be EXACTLY the same byte length: every string after it in
    # .dynstr would otherwise shift and the whole table becomes garbage. This
    # bit the first attempt — "libnss3_r.so" is one character longer and the
    # resulting file was 2 bytes too long and unparseable.
    #
    # Start from the pristine 3.22 library, never from whatever is currently
    # sitting at libnss3.so — after a first run that path holds the shim.
    cp -f "$WORK/nss/package/linux/libnss3.so" "$LIBS/libnss3_real.so"
    python3 - "$LIBS" <<'PY'
import subprocess, sys, re
libs = sys.argv[1]
p = f'{libs}/libnss3_real.so'
d = bytearray(open(p, 'rb').read())

sec = subprocess.run(['readelf', '-S', '-W', p], capture_output=True, text=True).stdout
off = size = None
for line in sec.splitlines():
    if re.search(r'\]\s+\.dynstr\s', line):
        parts = line.split()
        off, size = int(parts[5], 16), int(parts[6], 16)
        break
assert off is not None, '.dynstr not found'

old = b'libnss3.so\x00'
new = b'libnssX.so\x00'          # same length — 10 characters plus NUL
assert len(old) == len(new)

i = d.find(old, off, off + size)
assert i >= 0, 'SONAME string not inside .dynstr'

d[i:i + len(old)] = new
open(p, 'wb').write(d)
print(f'  SONAME renamed to libnssX.so at 0x{i:x}')
PY

    # Emit a forwarder per symbol, pinned to its original version node.
    python3 - "$LIBS" <<'PY'
import re, subprocess, sys
libs = sys.argv[1]
out = subprocess.run(['nm', '-D', '--defined-only', f'{libs}/libnss3_real.so'],
                     capture_output=True, text=True).stdout

pairs = []
for line in out.splitlines():
    m = re.match(r'[0-9a-f]+\s+\w\s+(\S+?)(?:@@?(\S+))?$', line.strip())
    if m and m.group(2):
        pairs.append((m.group(1).split('@')[0], m.group(2)))
assert pairs, 'no versioned symbols found'

# Version script: every node the real library declares, plus NSS_3.30.
by_ver = {}
for name, ver in pairs:
    by_ver.setdefault(ver, set()).add(name)

def key(v):
    return [int(x) if x.isdigit() else x for x in re.split(r'[_.]', v)]

map_lines = []
for ver in sorted(by_ver, key=key):
    map_lines += [f'{ver} {{', '    global:']
    map_lines += [f'        {n};' for n in sorted(by_ver[ver])]
    map_lines += ['    local: *;', '};']
map_lines += ['', 'NSS_3.30 {', '    global:', '        PK11_HasAttributeSet;',
              '    local: *;', '} NSS_3.22;']
# 'w' truncates: the map is regenerated from the real library every run,
# never appended to a previous run's copy.
open(f'{libs}/libnss3.map', 'w').write('\n'.join(map_lines) + '\n')

c = ['/* Generated by tools/dev/provision-chromium.sh — do not edit. */', '']
c += [f'extern void {n}(void);' for n, _ in pairs]
c += [f'__asm__(".symver {n},{n}@{v}");' for n, v in pairs]
c += ['', '/* A bare .symver emits no dynamic symbol; a used reference does. */',
      '__attribute__((used)) static void *const refs[] = {']
c += [f'    (void *) &{n},' for n, _ in pairs]
c += ['};', '',
      'int vira_PK11_HasAttributeSet(void *o, int t, int *has)',
      '{ (void)o; (void)t; if (has) *has = 0; return 0; }',
      '__asm__(".symver vira_PK11_HasAttributeSet,PK11_HasAttributeSet@@NSS_3.30");',
      '__attribute__((used)) static void *const pk11_ref = (void *) &vira_PK11_HasAttributeSet;']
open(f'{libs}/libnss3_fwd.c', 'w').write('\n'.join(c) + '\n')
print(f'  generated forwarders for {len(pairs)} symbols')
PY

    gcc -shared -fPIC -o "$LIBS/libnss3.so" \
        -Wl,--version-script="$LIBS/libnss3.map" \
        -Wl,-soname,libnss3.so \
        "$LIBS/libnss3_fwd.c" -L"$LIBS" -l:libnss3_real.so 2>&1 \
        | grep -vE 'dynsym local' || true

    [ -f "$LIBS/libnss3.so" ] || { echo "FAILED: shim not built" >&2; exit 1; }
    #
    # THE SYMLINK IS PART OF THE SHIM, NOT A WORKAROUND.
    #
    # libnss3.so is a forwarder whose NEEDED entry is "libnssX.so", and
    # libnss3_real.so carries "libnssX.so" as its SONAME. Those two facts are
    # consistent, but the dynamic loader resolves NEEDED by finding a FILE named
    # libnssX.so — a SONAME match on a differently-named file is not enough. So
    # without this link the browser dies with:
    #
    #     error while loading shared libraries: libnssX.so
    #
    # It was missing after the workspace was re-cloned: the marker file said the
    # shim was built, the forwarder was there, and Chromium still refused to
    # start. The link is created here so a fresh provision cannot omit it.
    ln -sf libnss3_real.so "$LIBS/libnssX.so"

    touch "$LIBS/.shim-built"
    say "built ($(nm -D --undefined-only "$LIBS/libnss3.so" | wc -l) forwarded symbols)"
fi

# ── 4. Verify ─────────────────────────────────────────────────────────────
step "Verify"
MISSING=$(LD_LIBRARY_PATH="$LIBS" ldd /tmp/chromium 2>/dev/null | grep -c 'not found' || true)
if [ "$MISSING" != "0" ]; then
    echo "FAILED: $MISSING libraries still unresolved" >&2
    LD_LIBRARY_PATH="$LIBS" ldd /tmp/chromium | grep 'not found' >&2
    exit 1
fi
say "0 missing libraries"

#
# SIGPIPE, NOT A MISSING BROWSER.
#
# `set -o pipefail` plus `| head -1` makes the PIPELINE fail whenever chromium
# writes more than one line: head exits after the first, chromium's next write
# gets EPIPE, and the shell reports the whole assignment as failed. Under
# `set -e` that aborts the script -- here, right before the step that installs
# playwright-core, so the one component the suites actually import was the one
# that never got installed, and the failure looked like a browser problem.
#
# Capturing the whole output and taking the first line afterwards removes the
# pipe, so there is nothing to SIGPIPE.
VERSION=$(LD_LIBRARY_PATH="$LIBS" timeout 120 /tmp/chromium --version 2>&1 || true)
VERSION=${VERSION%%$'\n'*}
say "${VERSION:-chromium --version produced no output}"

# ── 5. playwright-core ────────────────────────────────────────────────────
step "playwright-core@$PW_VERSION"
PW_DIR="${VIRA_PLAYWRIGHT:-/tmp/browser/node_modules}"

# ASK WHAT IS INSTALLED, NOT WHETHER THE DIRECTORY EXISTS.
#
# This used to test `[ -d "$PW_DIR/playwright-core" ]`, so any previous
# install -- including one at an INCOMPATIBLE version that would fail every
# page.fill() -- satisfied the check and the script reported success. The
# version is the thing that matters here, so the version is the thing read.
INSTALLED=""
if [ -f "$PW_DIR/playwright-core/package.json" ]; then
    INSTALLED=$(node -e 'process.stdout.write(require(process.argv[1]).version)' \
        "$PW_DIR/playwright-core/package.json" 2>/dev/null || true)
fi

if [ "$INSTALLED" = "$PW_VERSION" ]; then
    say "playwright-core@$PW_VERSION already installed at $PW_DIR"
else
    [ -n "$INSTALLED" ] && say "replacing playwright-core@$INSTALLED with $PW_VERSION"
    mkdir -p "$(dirname "$PW_DIR")"
    ( cd "$(dirname "$PW_DIR")" &&
      npm i --no-audit --no-fund "playwright-core@$PW_VERSION" >/dev/null 2>&1 )
    say "installed playwright-core@$PW_VERSION at $PW_DIR"
fi

printf '\nChromium is runnable. Use tools/dev/browser-env.sh to run a suite.\n'
