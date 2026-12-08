#!/usr/bin/env python3
"""
Rebuild vendor/ from composer.lock without Composer.

WHY THIS EXISTS
---------------
Packagist is unreachable from here, and this workspace was re-cloned, which
deleted vendor/ (it is gitignored, so it is not in any commit either). Composer
is not installed, and there is no native PHP — only php-wasm.

But every dist URL in composer.lock points at codeload.github.com, which IS
reachable. So the exact pinned versions can be downloaded and unpacked, and an
autoloader can be generated from each package's own composer.json.

WHAT THIS IS NOT
----------------
This is not Composer. It does not resolve constraints (the lock is taken as
truth), does not run scripts, and does not verify content-hash. It exists to
restore a test environment that was destroyed, not to produce a release vendor/
— docs/CPANEL_INSTALLATION_GUIDE.md is explicit that the real vendor/ comes from
the release archive.
"""
import json
import os
import re
import subprocess
import sys
import zipfile
import io

ROOT = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(ROOT, '..', '..'))  # tools/dev/ -> repo root
VENDOR = os.path.join(ROOT, 'vendor')

lock = json.load(open(os.path.join(ROOT, 'composer.lock')))
packages = lock['packages']


def fetch(url, dest):
    """Download a zipball through curl (python's urllib is unreliable behind the proxy)."""
    tmp = dest + '.zip'
    subprocess.run(
        ['curl', '-sL', '--fail', '--max-time', '180', '-o', tmp, url],
        check=True,
    )
    return tmp


def install(pkg):
    name = pkg['name']
    version = pkg.get('version', '?')
    url = pkg.get('dist', {}).get('url', '')
    dest = os.path.join(VENDOR, name)

    if os.path.isdir(dest):
        return 'skip (already present)'

    if not url:
        return 'NO DIST URL'

    os.makedirs(dest, exist_ok=True)
    zpath = fetch(url, dest)
    try:
        with zipfile.ZipFile(zpath) as z:
            # GitHub zipballs have one wrapper directory; strip it so the package
            # root lands directly in vendor/<name>.
            names = z.namelist()
            prefix = names[0].split('/')[0] + '/'
            for info in z.infolist():
                if not info.filename.startswith(prefix):
                    continue
                rel = info.filename[len(prefix):]
                if not rel or rel.endswith('/'):
                    continue
                target = os.path.join(dest, rel)
                os.makedirs(os.path.dirname(target), exist_ok=True)
                with open(target, 'wb') as f:
                    f.write(z.read(info))
    finally:
        os.remove(zpath)
    return f'{version}'


def pasr_from(composer_json, pkgroot):
    """Collect (namespace, path-list) from one package composer.json."""
    out = []
    autoload = composer_json.get('autoload', {})
    for ns, paths in (autoload.get('psr-4') or {}).items():
        if isinstance(paths, str):
            paths = [paths]
        out.append(('psr-4', ns, [os.path.join(pkgroot, p) for p in paths]))
    for ns, paths in (autoload.get('psr-0') or {}).items():
        if isinstance(paths, str):
            paths = [paths]
        out.append(('psr-0', ns, [os.path.join(pkgroot, p) for p in paths]))
    return out


def main():
    os.makedirs(VENDOR, exist_ok=True)
    ok = fail = 0
    for pkg in packages:
        try:
            status = install(pkg)
            print(f'  {pkg["name"]:<46} {status}', flush=True)
            ok += 1
        except Exception as e:  # noqa: BLE001 — report and continue, never mask
            print(f'  {pkg["name"]:<46} FAILED: {e}', flush=True)
            fail += 1

    print(f'\npackages: {ok} installed/skipped, {fail} failed')
    if fail:
        sys.exit(1)

    # ── autoloader ──────────────────────────────────────────────────────────
    entries = []
    files = []
    for pkg in packages:
        proot = os.path.join(VENDOR, pkg['name'])
        cj = os.path.join(proot, 'composer.json')
        if not os.path.isfile(cj):
            continue
        try:
            data = json.load(open(cj))
        except Exception:
            continue
        entries.extend(pasr_from(data, proot))
        for f in (data.get('autoload', {}).get('files') or []):
            files.append(os.path.join(proot, f))

    root = json.load(open(os.path.join(ROOT, 'composer.json')))
    for ns, paths in (root.get('autoload', {}).get('psr-4') or {}).items():
        if isinstance(paths, str):
            paths = [paths]
        entries.append(('psr-4', ns, [os.path.join(ROOT, p) for p in paths]))
    for f in (root.get('autoload', {}).get('files') or []):
        files.append(os.path.join(ROOT, f))

    def export_array(items):
        lines = []
        for kind, ns, paths in items:
            p = ', '.join(repr(x) for x in paths)
            lines.append(f"    {ns!r} => array({p}),")
        return '\n'.join(lines)

    psr4 = [(k, n, p) for k, n, p in entries if k == 'psr-4']
    psr0 = [(k, n, p) for k, n, p in entries if k == 'psr-0']

    autoload_php = f'''<?php
// GENERATED by tools/dev/restore-vendor.py — a test-environment rebuild from
// composer.lock, not the release artifact. See that file's docblock.
spl_autoload_register(function ($class) {{
    static $psr4 = array(
{export_array(psr4)}
    );
    static $psr0 = array(
{export_array(psr0)}
    );

    foreach ($psr4 as $prefix => $dirs) {{
        $len = strlen($prefix);
        if (strncmp($prefix, $class, $len) !== 0) {{
            continue;
        }}
        $rel = substr($class, $len);
        $file = str_replace('\\\\', '/', $rel) . '.php';
        foreach ($dirs as $dir) {{
            $full = $dir . '/' . $file;
            if (is_file($full)) {{
                require $full;
                return;
            }}
        }}
    }}

    foreach ($psr0 as $prefix => $dirs) {{
        $pos = strrpos($class, '\\\\');
        $logical = $pos === false ? $class : substr($class, 0, $pos);
        $rel = str_replace('\\\\', '/', $logical)
            . ($pos === false ? '' : substr($class, $pos));
        foreach ($dirs as $dir) {{
            $full = $dir . '/' . $rel . '.php';
            if (is_file($full)) {{
                require $full;
                return;
            }}
        }}
    }}
}});

foreach (array(
{chr(10).join("    " + repr(f) + "," for f in files)}
) as $f) {{
    if (is_file($f)) {{
        require_once $f;
    }}
}}
'''

    os.makedirs(os.path.join(VENDOR, 'composer'), exist_ok=True)
    open(os.path.join(VENDOR, 'autoload.php'), 'w').write(
        "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\n"
    )
    open(os.path.join(VENDOR, 'composer', 'autoload_real.php'), 'w').write(autoload_php)
    print(f'autoloader: {len(psr4)} psr-4, {len(psr0)} psr-0, {len(files)} files')


if __name__ == '__main__':
    main()
