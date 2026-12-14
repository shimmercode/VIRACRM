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
import shutil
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

    # "Present" means a package, not an empty directory. A download that failed
    # after mkdir left vendor/<name>/ with nothing in it, and the next run then
    # skipped it forever — the package reported NOT installed while the script
    # cheerfully said "skip (already present)".
    if os.path.isfile(os.path.join(dest, 'composer.json')):
        return 'skip (already present)'
    if os.path.isdir(dest):
        shutil.rmtree(dest, ignore_errors=True)

    if not url:
        return 'NO DIST URL'

    os.makedirs(dest, exist_ok=True)
    zpath = fetch(url, dest)
    try:
        with zipfile.ZipFile(zpath) as z:
            # GitHub zipballs have one wrapper directory; strip it so the package
            # root lands directly in vendor/<name>.
            # Most zipballs wrap in "<user>-<repo>-<sha>/". Some wrap in the repo
            # name itself; combined with our vendor/<name> destination that left
            # vendor/mpdf/mpdf/mpdf, and the check then reported the package as
            # "NOT installed" while its files sat right there.
            #
            # Strip the wrapper, and then strip again if what is left is a single
            # directory that merely repeats the package's own name.
            all_names = z.namelist()
            root = all_names[0].split('/')[0]
            names = [n for n in all_names if n.startswith(root + '/')]
            prefix = root + '/'
            tops = {n[len(prefix):].split('/')[0] for n in names
                    if len(n) > len(prefix) and n[len(prefix):].split('/')[0]}
            bare = name.split('/')[-1].lower()
            if len(tops) == 1:
                only = next(iter(tops))
                if only.lower() == bare:
                    prefix = prefix + only + '/'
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

/*
 * ext-intl is absent from this php-wasm build, and symfony/string declares
 * `const NFC = \\Normalizer::NFC` as a CLASS CONSTANT — so touching Str at all
 * fatals. The polyfill cannot help: its own constants defer to the global class.
 * The stub supplies the UAX #15 constants and delegates to the polyfill.
 *
 * It is required HERE, before the autoloader, because the failure happens during
 * class-constant evaluation and every separate PHP process (migrations, artisan
 * probes, suites) loads this file first. Generating it into the file is what
 * makes it survive a rebuild of vendor/.
 */
/*
 * is_file(), not a bare require: this autoloader is generated into vendor/, and a
 * --vendor release archive ships vendor/ while tools/ may be absent. An
 * unconditional require would then be a fatal error on the host — a test-only
 * convenience taking down a production install.
 */
if (! class_exists('Normalizer', false)) {{
    $__viraIntlStub = __DIR__ . '/../../tools/dev/intl-stub.php';
    if (is_file($__viraIntlStub)) {{
        require_once $__viraIntlStub;
    }} else {{
        /*
         * No tools/ (a --vendor archive does not ship it). symfony/polyfill's
         * stub declares the same global class against the polyfill's pure-PHP
         * implementation, so the constants resolve and the application boots.
         *
         * Without this branch the archive fatals on the FIRST Str call on a
         * host whose CLI has no ext-intl:
         *   PHP Fatal error: Uncaught Error: Class "Normalizer" not found
         * which is read as "the installer is broken", not "install intl".
         * Measured by extracting the built archive and running artisan.
         */
        $__viraPolyfillDir = __DIR__ . '/../symfony/polyfill-intl-normalizer';
        if (is_file($__viraPolyfillDir . '/Resources/stubs/Normalizer.php')) {{
            require_once $__viraPolyfillDir . '/Normalizer.php';
            require_once $__viraPolyfillDir . '/Resources/stubs/Normalizer.php';
        }}
    }}
}}

foreach (array(
    __DIR__ . '/../../symfony/polyfill-intl-normalizer/bootstrap.php',
    __DIR__ . '/../../symfony/polyfill-intl-grapheme/bootstrap.php',
    __DIR__ . '/../../symfony/polyfill-intl-icu/bootstrap.php',
    __DIR__ . '/../../symfony/polyfill-mbstring/bootstrap.php',
) as $polyfill) {{
    if (is_file($polyfill)) {{
        require_once $polyfill;
    }}
}}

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

    # ── .vendor-cache ───────────────────────────────────────────────────────
    #
    # Composer writes vendor/composer/installed.json; this project's checks read
    # a per-package mirror of it at .vendor-cache/<name with / -> -->.json, which
    # is what T-CMP-02 consults to answer "is this package installed". Without
    # these files every direct dependency is reported NOT installed even when its
    # code is present — the check was measuring the cache, not the tree.
    #
    # `version` is absent from many packages' own composer.json (it is normally
    # supplied by the VCS tag), so the pinned version is taken from composer.lock.
    cache = os.path.join(ROOT, '.vendor-cache')
    os.makedirs(cache, exist_ok=True)
    written = 0
    for pkg in packages:
        cj = os.path.join(VENDOR, pkg['name'], 'composer.json')
        if not os.path.isfile(cj):
            continue
        meta = dict(pkg)
        try:
            own = json.load(open(cj))
            meta['name'] = own.get('name', pkg['name'])
            meta.update({k: v for k, v in own.items()
                         if k in ('autoload', 'require', 'license', 'provide')})
        except Exception:
            pass
        meta['version'] = pkg.get('version', '?')
        meta['tag'] = pkg.get('version', '?')
        target = os.path.join(cache, pkg['name'].replace('/', '--') + '.json')
        json.dump(meta, open(target, 'w'), ensure_ascii=False, indent=1)
        written += 1
    print(f'.vendor-cache: {written} package records')

    os.makedirs(os.path.join(VENDOR, 'composer'), exist_ok=True)
    open(os.path.join(VENDOR, 'autoload.php'), 'w').write(
        "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\n"
    )
    open(os.path.join(VENDOR, 'composer', 'autoload_real.php'), 'w').write(autoload_php)
    print(f'autoloader: {len(psr4)} psr-4, {len(psr0)} psr-0, {len(files)} files')


if __name__ == '__main__':
    main()
