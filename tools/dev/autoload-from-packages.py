#!/usr/bin/env python3
"""
Generate a Composer-shaped autoloader over an installed package tree, then let the
caller boot the application from it.

WHY THIS IS THE PROOF THAT MATTERS
---------------------------------
`vendor/autoload.php` in this repository is hand-written by
tools/dev/reconstruct-vendor.py and says so in its first line. That means every test
result in this project has been produced by a custom loader over a hand-assembled
dependency tree — good enough to run the suite, and not evidence that the tree a
clean checkout would install can run anything.

This script removes the hand-assembly from the question:

  1. it reads each package's OWN composer.json `autoload` section — the same data
     Composer reads — and registers psr-4 / psr-0 / classmap / files entries;
  2. it writes `autoload.php` into the target directory;
  3. the caller boots Laravel against that directory.

If the application boots and migrates from these, then the packages the lock names
are sufficient to run the product. That is what PG-1 is about, and it is a stronger
statement than "the lock file parses".
"""
from __future__ import annotations

import json
import sys
import hashlib
from pathlib import Path

TARGET = Path(sys.argv[1] if len(sys.argv) > 1 else "/tmp/clean-vendor")
#
# The ROOT PROJECT is not a package: composer.json at the app root contributes
# `App\` -> app/, `Database\Seeders\` and the php85 polyfill. Deriving it from
# TARGET.parent only works while the vendor dir sits inside the project; a clean
# install under /tmp would silently drop every App\ class and the app would fail
# at the first provider with "Class App\Providers\AppServiceProvider not found".
APP_ROOT = Path(sys.argv[2] if len(sys.argv) > 2 else Path(__file__).resolve().parents[2])


def main() -> int:
    manifests = sorted(TARGET.glob("*/*/composer.json"))

    if not manifests:
        print(f"no packages under {TARGET}", file=sys.stderr)
        return 2

    psr4: dict[str, list[str]] = {}
    psr0: dict[str, list[str]] = {}
    classes: dict[str, str] = {}
    files: list[str] = []

    def norm(rel: str) -> str:
        return (rel or "").strip().strip("/")

    for manifest in manifests:
        data = json.loads(manifest.read_text(encoding="utf-8"))
        root = manifest.parent
        autoload = data.get("autoload") or {}

        for prefix, value in (autoload.get("psr-4") or {}).items():
            dirs = value if isinstance(value, list) else [value]
            for d in dirs:
                psr4.setdefault(prefix, []).append(str(root / norm(d)))

        for prefix, value in (autoload.get("psr-0") or {}).items():
            dirs = value if isinstance(value, list) else [value]
            for d in dirs:
                psr0.setdefault(prefix, []).append(str(root / norm(d)))

        for entry in (autoload.get("classmap") or []):
            path = root / norm(entry)
            if path.is_file():
                classes[path.stem] = str(path)
            elif path.is_dir():
                for php in path.rglob("*.php"):
                    classes[php.stem] = str(php)

        excludes = (autoload.get("exclude-from-classmap") or [])

        for entry in (autoload.get("files") or []):
            target = root / norm(entry)
            if target.is_file():
                files.append(str(target))

    # Root project's own autoload (app/, database/, tests/).
    root_manifest = APP_ROOT / "composer.json"
    if root_manifest.exists():
        rd = json.loads(root_manifest.read_text(encoding="utf-8"))
        root_autoload = rd.get("autoload") or {}
        for prefix, value in (root_autoload.get("psr-4") or {}).items():
            dirs = value if isinstance(value, list) else [value]
            for d in dirs:
                psr4.setdefault(prefix, []).append(str(APP_ROOT / norm(d)))
        for entry in root_autoload.get("files") or []:
            target = APP_ROOT / norm(entry)
            if target.exists():
                files.append(str(target))
        print(f"  root project: {root_manifest} ({len(root_autoload.get('psr-4') or {})} psr-4 prefixes)")

    def q(value: str) -> str:
        """A single-quoted PHP string literal.

        `str.replace("'", "\\'")` is NOT enough: a namespace prefix like `Brick\Math\`
        ends in a backslash, and escaping the closing quote yields `'Brick\Math\'`,
        which PHP reads as a string containing `Brick\Math'` — unterminated. Backslash
        must be escaped FIRST, then the quote.
        """
        return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"

    def php_array(mapping: dict[str, list[str]]) -> str:
        rows = []
        for k in sorted(mapping):
            v = ", ".join(q(p) for p in mapping[k])
            rows.append("        " + q(k) + " => [" + v + "],")
        return "\n".join(rows)

    class_rows = "\n".join(
        "        " + q(k) + " => " + q(v) + ","
        for k, v in sorted(classes.items())
    )
    file_rows = "\n".join(
        "    require_once " + q(f) + ";" for f in sorted(set(files))
    )

    loader = f"""<?php
/* Generated by tools/dev/autoload-from-packages.py over {TARGET}.
   Composer-shaped: psr-4, psr-0, classmap and files, read from each package's own
   composer.json. NOT composer's own generated file — but built from the same inputs. */

/*
 * ONE BRACKETED NAMESPACE PER BLOCK, AND NOTHING UNBRACKETED.
 *
 * PHP refuses a file that mixes `namespace Foo;` with `namespace Foo {{ }}`. The
 * first version of this generator declared `namespace Composer\Autoload;` unbracketed
 * and then used bracketed blocks for the globals, so the whole autoloader was a fatal
 * error — and the failure appeared as 'Cannot mix bracketed namespace declarations'
 * rather than anything mentioning autoloading.
 */
namespace Composer\\Autoload {{
class ClassLoader
{{
    public array $prefixesPsr4 = [];
    public array $prefixesPsr0 = [];
    public array $classMap = [];

    public function addPsr4(string $prefix, string $path): void
    {{
        $this->prefixesPsr4[$prefix][] = $path;
    }}

    public function addPsr0(string $prefix, string $path): void
    {{
        $this->prefixesPsr0[$prefix][] = $path;
    }}

    public function addClassMap(array $map): void
    {{
        $this->classMap += $map;
    }}

    public function findFile(string $class): string|false
    {{
        if (isset($this->classMap[$class])) {{
            return $this->classMap[$class];
        }}

        /*
         * LONGEST-PREFIX MATCH, WALKING BACK ONE SEPARATOR AT A TIME.
         *
         * The first version of this loop passed `substr($logical, 0, $offset ?: null)`
         * — and when $offset became 0 the ternary handed substr a NULL length, which
         * means "the whole string". So strrpos kept returning the SAME position, $pos
         * never advanced past the first separator, and the loop never terminated. A
         * class that no package provides (which polyfill bootstraps ask about
         * constantly) hung the runtime instead of returning false: no error, no
         * timeout message, just a php-wasm process that never finishes.
         *
         * Now the search bound is an explicit integer that only shrinks.
         */
        $logical = ltrim($class, '\\\\');
        $bound = strlen($logical);

        while ($bound > 0 && false !== $pos = strrpos(substr($logical, 0, $bound), '\\\\')) {{
            $prefix = substr($logical, 0, $pos + 1);

            if (isset($this->prefixesPsr4[$prefix])) {{
                $relative = str_replace('\\\\', '/', substr($logical, $pos + 1)) . '.php';

                foreach ($this->prefixesPsr4[$prefix] as $dir) {{
                    $path = $dir . '/' . $relative;
                    if (is_file($path)) {{
                        return $path;
                    }}
                }}
            }}

            if ($pos === 0) {{
                break;
            }}

            $bound = $pos;
        }}

        foreach ($this->prefixesPsr4 as $prefix => $dirs) {{
            if ($prefix !== '' && str_starts_with($logical, $prefix)) {{
                $relative = str_replace('\\\\', '/', substr($logical, strlen($prefix))) . '.php';

                foreach ($dirs as $dir) {{
                    $path = $dir . '/' . $relative;
                    if (is_file($path)) {{
                        return $path;
                    }}
                }}
            }}
        }}

        foreach ($this->prefixesPsr0 as $prefix => $dirs) {{
            if (str_starts_with($logical, $prefix)) {{
                $relative = str_replace(['\\\\', '_'], '/', $logical) . '.php';

                foreach ($dirs as $dir) {{
                    $path = $dir . '/' . $relative;
                    if (is_file($path)) {{
                        return $path;
                    }}
                }}
            }}
        }}

        return false;
    }}

    public function loadClass(string $class): bool
    {{
        $file = $this->findFile($class);

        if ($file !== false) {{
            includeFile($file);

            return true;
        }}

        return false;
    }}
}}  // end ClassLoader
}}  // end namespace Composer\Autoload

namespace {{
    function includeFile(string $file): void
    {{
        include $file;
    }}
}}

namespace Composer\\Autoload {{
    $loader = new ClassLoader();
}}

namespace {{
    /* psr-4 */
    $psr4 = [
{php_array(psr4)}
    ];

    foreach ($psr4 as $prefix => $dirs) {{
        foreach ($dirs as $dir) {{
            $loader->addPsr4($prefix, $dir);
        }}
    }}

    /* psr-0 */
    $psr0 = [
{php_array(psr0)}
    ];

    foreach ($psr0 as $prefix => $dirs) {{
        foreach ($dirs as $dir) {{
            $loader->addPsr0($prefix, $dir);
        }}
    }}

    /* classmap */
    $classMap = [
{class_rows}
    ];

    $loader->addClassMap($classMap);

    spl_autoload_register([$loader, 'loadClass']);

    /* files — these define functions and constants, so they must run now */
{file_rows}

    return $loader;
}}
"""

    out = TARGET / "autoload.php"
    out.write_text(loader, encoding="utf-8")

    print(f"wrote {out}")
    print(f"  packages    : {len(manifests)}")
    print(f"  psr-4 roots : {sum(len(v) for v in psr4.values())} across {len(psr4)} prefixes")
    print(f"  psr-0 roots : {sum(len(v) for v in psr0.values())}")
    print(f"  classmap    : {len(classes)}")
    print(f"  files       : {len(set(files))}")
    print(f"  sha256      : {hashlib.sha256(out.read_bytes()).hexdigest()[:16]}…")
    return 0


if __name__ == "__main__":
    sys.exit(main())
