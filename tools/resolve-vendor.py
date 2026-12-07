#!/usr/bin/env python3
"""
VIRA CRM — GitHub-only vendor resolver.

WHY THIS EXISTS
---------------
In this development environment `composer install` is impossible:
  * no native PHP / no composer binary
  * `repo.packagist.org` is blocked (only github.com / npm / pypi are reachable)

So we resolve the dependency graph ourselves straight from GitHub releases,
and generate a real PSR-4 autoloader. The result is a genuine vendor/ tree
that Laravel can actually boot against.

WHAT THIS IS NOT
----------------
This is a DEVELOPMENT-ONLY workaround. On the client host the project is
installed with real Composer against Packagist. `composer.json`/`composer.lock`
remain the source of truth for production.

Usage:
    python3 tools/resolve-vendor.py            # full resolve + download
    python3 tools/resolve-vendor.py --verify   # re-verify existing vendor tree
"""
from __future__ import annotations

import argparse
import io
import json
import os
import re
import sys
import tarfile
import urllib.error
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CACHE = os.path.join(ROOT, ".vendor-cache")
VENDOR = os.path.join(ROOT, "vendor")

# Packages whose GitHub repo name differs from their Composer name.
KNOWN_REPOS = {
    "egulias/email-validator": "egulias/EmailValidator",
    "guzzlehttp/guzzle": "guzzle/guzzle",
    "guzzlehttp/uri-template": "guzzle/uri-template",
    "guzzlehttp/promises": "guzzle/promises",
    "guzzlehttp/psr7": "guzzle/psr7",
    "league/commonmark": "thephpleague/commonmark",
    "league/flysystem": "thephpleague/flysystem",
    "league/flysystem-local": "thephpleague/flysystem-local",
    "league/uri": "thephpleague/uri",
    "league/uri-interfaces": "thephpleague/uri-interfaces",
    "league/mime-type-detection": "thephpleague/mime-type-detection",
    "league/config": "thephpleague/config",
    "monolog/monolog": "Seldaek/monolog",
    "myclabs/deep-copy": "myclabs/DeepCopy",
    "nesbot/carbon": "briannesbitt/Carbon",
    "psr/container": "php-fig/container",
    "psr/log": "php-fig/log",
    "psr/simple-cache": "php-fig/simple-cache",
    "psr/http-message": "php-fig/http-message",
    "psr/http-client": "php-fig/http-client",
    "psr/http-factory": "php-fig/http-factory",
    "psr/clock": "php-fig/clock",
    "psr/event-dispatcher": "php-fig/event-dispatcher",
    "tijsverkoyen/css-to-inline-styles": "tijsverkoyen/CssToInlineStyles",
    "graham-campbell/result-type": "GrahamCampbell/Result-Type",
    "phpoption/phpoption": "schmittjoh/php-option",
    "dflydev/dot-access-data": "dflydev/dflydev-dot-access-data",
    "ralouphie/getallheaders": "ralouphie/getallheaders",
    "phpunit/phpunit": "sebastianbergmann/phpunit",
    "sebastian/code-unit-reverse-lookup": "sebastianbergmann/code-unit-reverse-lookup",
    "sebastian/complexity": "sebastianbergmann/complexity",
    "sebastian/lines-of-code": "sebastianbergmann/lines-of-code",
    "phpunit/php-code-coverage": "sebastianbergmann/php-code-coverage",
    "phpunit/php-file-iterator": "sebastianbergmann/php-file-iterator",
    "phpunit/php-invoker": "sebastianbergmann/php-invoker",
    "phpunit/php-text-template": "sebastianbergmann/php-text-template",
    "phpunit/php-timer": "sebastianbergmann/php-timer",
    "sebastian/diff": "sebastianbergmann/diff",
    "sebastian/environment": "sebastianbergmann/environment",
    "sebastian/exporter": "sebastianbergmann/exporter",
    "sebastian/global-state": "sebastianbergmann/global-state",
    "sebastian/object-enumerator": "sebastianbergmann/object-enumerator",
    "sebastian/recursion-context": "sebastianbergmann/recursion-context",
    "sebastian/type": "sebastianbergmann/type",
    "sebastian/version": "sebastianbergmann/version",
    "sebastian/object-reflector": "sebastianbergmann/object-reflector",
    "sebastian/cli-parser": "sebastianbergmann/cli-parser",
    "sebastian/code-unit": "sebastianbergmann/code-unit",
    "sebastian/comparator": "sebastianbergmann/comparator",
}

# Extra packages the application needs that aren't transitive in Laravel core.
EXTRA_REQUIREMENTS = [
    # REQ-07.03 / REQ-04.05 — PDF output. mPDF is the engine the client
    # specification names, and it is the one that handles RTL Persian shaping
    # with its own bidi/OTL pipeline rather than needing a separate shaper.
    ("mpdf/mpdf", "^8.2"),
    # The test suite is a require-dev dependency, so a runtime-only resolve
    # leaves phpunit missing and every PHP test blocked for a reason that has
    # nothing to do with the product. Adding it here is what lets the suite run.
    ("phpunit/phpunit", "^11.5"),
    ("mockery/mockery", "^1.6"),
    ("fakerphp/faker", "^1.23"),
    ("nunomaduro/collision", "^8.6"),
]


def log(msg: str) -> None:
    print(msg, flush=True)


def gh_json(url: str):
    req = urllib.request.Request(
        url, headers={"User-Agent": "vira-crm-resolver", "Accept": "application/vnd.github+json"}
    )
    with urllib.request.urlopen(req, timeout=40) as r:
        return json.load(r)


def gh_bytes(url: str) -> bytes:
    req = urllib.request.Request(url, headers={"User-Agent": "vira-crm-resolver"})
    with urllib.request.urlopen(req, timeout=120) as r:
        return r.read()


def parse_version(tag: str):
    m = re.match(r"v?(\d+)(?:\.(\d+))?(?:\.(\d+))?", tag)
    if not m:
        return None
    return tuple(int(x) if x is not None else 0 for x in m.groups())


def satisfies(version, constraint: str) -> bool:
    """Deliberately small Composer constraint evaluator (>=, <, ^, ~, =, ||)."""
    if not constraint or constraint.strip() in ("*", "@dev"):
        return True
    for alternative in re.split(r"\s*\|\|?\s*", constraint.strip()):
        alternative = alternative.strip()
        if not alternative or alternative in ("*", "@dev"):
            return True
        m = re.match(r"^(>=|<=|!=|>|<|\^|~|=)?\s*v?([\d.]+)", alternative)
        if not m:
            continue
        op, base = m.group(1) or "=", m.group(2)
        bt = parse_version(base)
        if not bt:
            continue
        if op == "^":
            if version >= bt and version[0] == bt[0]:
                return True
        elif op == "~":
            if version >= bt and version[:2] == bt[:2]:
                return True
        elif op == ">=" and version >= bt:
            return True
        elif op == "<=" and version <= bt:
            return True
        elif op == ">" and version > bt:
            return True
        elif op == "<" and version < bt:
            return True
        elif op == "=" and version[: len(bt)] == bt:
            return True
    return False


def find_repo(name: str):
    candidates = []
    if name in KNOWN_REPOS:
        candidates.append(KNOWN_REPOS[name])
    candidates.append(name)
    candidates.append("thephpleague/" + name.split("/")[-1])
    candidates.append("guzzle/" + name.split("/")[-1])
    for cand in candidates:
        try:
            data = gh_json(f"https://api.github.com/repos/{cand}")
            if data.get("full_name"):
                return data["full_name"]
        except Exception:
            continue
    return None


def fetch_tags(repo: str, pages: int = 4):
    tags = []
    for page in range(1, pages + 1):
        try:
            batch = gh_json(f"https://api.github.com/repos/{repo}/tags?per_page=100&page={page}")
        except Exception:
            break
        if not batch:
            break
        tags.extend(batch)
    return tags


def safe_name(name: str) -> str:
    return name.replace("/", "--")


def ensure_package(name: str, constraint: str) -> dict:
    """Download one package into vendor/. Returns metadata dict."""
    key = safe_name(name)
    dest = os.path.join(VENDOR, key)
    meta_path = os.path.join(CACHE, key + ".json")

    if os.path.isdir(dest) and os.path.exists(meta_path):
        return json.load(open(meta_path))

    repo = find_repo(name)
    if not repo:
        return {"name": name, "error": "repository not found"}

    tags = fetch_tags(repo)
    candidates = []
    for t in tags:
        tag = t["name"]
        if any(x in tag.upper() for x in ("BETA", "RC", "ALPHA", "DEV")):
            continue
        v = parse_version(tag)
        if v and satisfies(v, constraint):
            candidates.append((v, tag))
    if not candidates:
        return {"name": name, "repo": repo, "error": f"no tag satisfies {constraint}"}

    candidates.sort(reverse=True)
    version, tag = candidates[0]

    try:
        raw = gh_bytes(f"https://codeload.github.com/{repo}/tar.gz/refs/tags/{tag}")
    except Exception as exc:
        return {"name": name, "repo": repo, "error": f"download failed: {exc}"}

    os.makedirs(dest, exist_ok=True)
    with tarfile.open(fileobj=io.BytesIO(raw), mode="r:gz") as tf:
        for member in tf.getmembers():
            if "/" not in member.name:
                continue
            member.name = member.name.split("/", 1)[1]
            if member.name:
                tf.extract(member, dest)

    composer_json = os.path.join(dest, "composer.json")
    deps, replaces = {}, {}
    if os.path.exists(composer_json):
        try:
            cj = json.load(open(composer_json))
        except Exception:
            cj = {}
        deps = cj.get("require", {}) or {}
        replaces = {k: "*" for k in (cj.get("replace") or {})}

    meta = {
        "name": name,
        "repo": repo,
        "tag": tag,
        "version": ".".join(map(str, version)),
        "deps": deps,
        "replaces": replaces,
    }
    os.makedirs(CACHE, exist_ok=True)
    json.dump(meta, open(meta_path, "w"))
    return meta


def rel(path: str) -> str:
    """Express an absolute path relative to the generated vendor/autoload.php.

    WHY THIS EXISTS
    ---------------
    The first version of this resolver wrote `os.path.join(VENDOR, ...)` —
    absolute paths like /home/user/VIRACRM/vendor/laravel--framework/src.
    That file worked on the machine that generated it and nowhere else: the
    release zip carried 1459 such paths, so extracting it on any other host
    (a cPanel account, a staging box) produced a white screen, because every
    vendor class resolved to a directory that does not exist.

    The emitted autoloader now computes `__DIR__` at run time and joins the
    relative fragments onto it, so the same file works at any install path.
    """
    return os.path.relpath(path, VENDOR)


def build_autoload() -> str:
    namespaces: dict[str, list[str]] = {}
    file_includes: list[str] = []
    # Packages that declare "classmap" rather than "psr-4" — PHPUnit is one —
    # expose their classes only through an explicit class-to-file table. Without
    # this, the runtime resolves fine and phpunit is silently unloadable.
    classmap: dict[str, str] = {}

    for entry in sorted(os.listdir(VENDOR)):
        pkg_dir = os.path.join(VENDOR, entry)
        if not os.path.isdir(pkg_dir):
            continue
        composer_json = os.path.join(pkg_dir, "composer.json")
        if not os.path.exists(composer_json):
            continue
        try:
            meta = json.load(open(composer_json))
        except Exception:
            continue
        autoload = meta.get("autoload") or {}

        psr4 = autoload.get("psr-4") or {}
        if isinstance(psr4, str):
            psr4 = {"": psr4}
        for ns, paths in psr4.items():
            if isinstance(paths, str):
                paths = [paths]
            for sub in paths:
                namespaces.setdefault(ns, []).append(os.path.normpath(os.path.join(pkg_dir, sub)))

        for cm in autoload.get("classmap") or []:
            cm_path = os.path.normpath(os.path.join(pkg_dir, cm))
            if os.path.isdir(cm_path):
                for dirpath, _dirnames, filenames in os.walk(cm_path):
                    for fn in filenames:
                        if not fn.endswith(".php"):
                            continue
                        full = os.path.join(dirpath, fn)
                        try:
                            # Read the WHOLE file, not a prefix. PHPUnit's
                            # TestCase declares its class on line 119, after a
                            # long list of imports — a fixed-size prefix finds
                            # the namespace and misses the class, so the class
                            # map is built without the base class every test
                            # extends, and the failure only shows up at run time.
                            head = open(full, encoding="utf-8", errors="ignore").read()
                        except Exception:
                            continue
                        m_ns = re.search(r"^namespace\s+([\w\\\\]+)\s*;", head, re.M)
                        m_cls = re.search(r"^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)", head, re.M)
                        if m_cls:
                            fqcn = (m_ns.group(1).strip("\\") + "\\" if m_ns else "") + m_cls.group(1)
                            classmap[fqcn] = full
            elif os.path.isfile(cm_path):
                classmap.setdefault("", cm_path)

        for f in autoload.get("files") or []:
            file_includes.append(os.path.normpath(os.path.join(pkg_dir, f)))

    lines = [
        "// VIRA CRM — generated PSR-4 autoloader (development fallback when Composer is unavailable).",
        "// Regenerate with: python3 tools/resolve-vendor.py",
        "",
        "// RELOCATABLE: every path below is relative to this file's directory, so the",
        "// tree can be extracted at any install path. Do not reintroduce absolute paths.",
        "$vendor = __DIR__;",
        "",
        "spl_autoload_register(function ($class) use ($vendor) {",
        "    static $map = array(",
    ]
    for ns, dirs in namespaces.items():
        joined = ", ".join(json.dumps(rel(d)) for d in dirs)
        lines.append(f"        {json.dumps(ns)} => array({joined}),")
    lines += [
        "    );",
        "    $prefixes = array_keys($map);",
        "    usort($prefixes, function ($a, $b) { return strlen($b) - strlen($a); });",
        "    $pos = strrpos($class, '\\\\');",
        "    $short = ($pos === false) ? $class : substr($class, $pos + 1);",
        "    foreach ($prefixes as $prefix) {",
        "        if ($prefix !== '' && strncmp($class, $prefix, strlen($prefix)) !== 0) continue;",
        "        $rel = str_replace('\\\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));",
        "        foreach ($map[$prefix] as $dir) {",
        "            $f = $vendor . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . $rel . '.php';",
        "            if (is_file($f)) { require_once $f; return true; }",
        "            // Laravel splits some traits into sibling dirs; fall back by basename.",
        "            $g = $vendor . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . $short . '.php';",
        "            if (is_file($g)) { require_once $g; return true; }",
        "        }",
        "    }",
        "    foreach ($map as $dirs) {",
        "        foreach ($dirs as $dir) {",
        "            $g = $vendor . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . $short . '.php';",
        "            if (is_file($g)) { require_once $g; return true; }",
        "        }",
        "    }",
        "    return false;",
        "});",
        "",
    ]
    lines += [
        "// ── Explicit class map (packages that declare classmap, not psr-4) ─────",
        "spl_autoload_register(function ($class) use ($vendor) {",
        "    static $classes = array(",
    ]
    for fqcn, path in sorted(classmap.items()):
        if fqcn == "":
            continue
        lines.append(f"        {json.dumps(fqcn)} => {json.dumps(rel(path))},")
    lines += [
        "    );",
        "    if (isset($classes[$class])) { require_once $vendor . DIRECTORY_SEPARATOR . $classes[$class]; return true; }",
        "    return false;",
        "});",
        "",
    ]

    for f in file_includes:
        r = json.dumps(rel(f))
        lines.append(
            f"if (is_file($vendor . DIRECTORY_SEPARATOR . {r})) {{ require_once $vendor . DIRECTORY_SEPARATOR . {r}; }}"
        )

    lines += [
        "",
        "// ── Application namespaces ──────────────────────────────────────────────",
        "spl_autoload_register(function ($class) {",
        "    $root = dirname(__DIR__);",
        "    $map = array(",
        '        "App\\\\" => $root . "/app",',
        '        "Database\\\\Seeders\\\\" => $root . "/database/seeders",',
        '        "Database\\\\Factories\\\\" => $root . "/database/factories",',
        '        "Tests\\\\" => $root . "/tests",',
        '        "Database\\\\" => $root . "/database",',
        "    );",
        "    $prefixes = array_keys($map);",
        "    usort($prefixes, function ($a, $b) { return strlen($b) - strlen($a); });",
        "    foreach ($prefixes as $prefix) {",
        "        if (strncmp($class, $prefix, strlen($prefix)) !== 0) continue;",
        "        $rel = str_replace('\\\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));",
        "        $f = $map[$prefix] . DIRECTORY_SEPARATOR . $rel . '.php';",
        "        if (is_file($f)) { require_once $f; return true; }",
        "        return false;",
        "    }",
        "    return false;",
        "});",
        "",
    ]

    # The framework reads Composer's ClassLoader in two places:
    # Application::getNamespace() uses getRegisteredLoaders() to find the
    # project's PSR-4 prefixes, and the exception renderer uses getClassMap()
    # to tell vendor frames from application frames. This resolver does not
    # use Composer, so without that class BOTH throw "Class not found" —
    # inside the error handler, which turns any exception into an unrelated
    # fatal and hides the original cause. A minimal stand-in keeps the
    # framework working and reports what is actually true: one loader, no
    # class map.
    lines[0:0] = [
        "<?php",
        'namespace Composer\\Autoload {',
        "    if (! class_exists(ClassLoader::class, false)) {",
        "        final class ClassLoader",
        "        {",
        "            /** @var array<int, self> */",
        "            private static array $loaders = [];",

        "            public static function getRegisteredLoaders(): array",
        "            {",
        "                return self::$loaders;",
        "            }",

        "            public function getClassMap(): array",
        "            {",
        "                return [];",
        "            }",

        "            public function getPrefixes(): array",
        "            {",
        "                return [];",
        "            }",

        "            public static function register(self $loader): self",
        "            {",
        "                self::$loaders[spl_object_id($loader)] = $loader;",

        "                return $loader;",
        "            }",
        "        }",
        "    }",
        "}",
        "",
        'namespace {',
        "Composer\\Autoload\\ClassLoader::register(new Composer\\Autoload\\ClassLoader());",
        "",
        # Everything after this point is global-scope code, and PHP requires
        # every statement to sit inside a namespace block once any named block
        # exists. This brace is closed at the end of the file.
    ]
    # lines already starts with "<?php", so the list above supplies only
    # what follows it. No deduplication is needed.
    # Close the global namespace block opened in the prelude.
    lines.append("}")

    out_path = os.path.join(VENDOR, "autoload.php")
    with open(out_path, "w", encoding="utf-8", newline="\n") as fh:
        fh.write("\n".join(lines))
    return out_path


def verify() -> int:
    problems = []
    if not os.path.isdir(VENDOR):
        print("FAIL: vendor/ does not exist")
        return 1
    autoload = os.path.join(VENDOR, "autoload.php")
    if not os.path.exists(autoload):
        problems.append("vendor/autoload.php missing")
    # Real Composer names, not the mangled directory keys this script writes.
    # There are two supported layouts in this repository and a package may sit
    # in either one:
    #
    #   vendor/psr/log          the nested layout Composer itself uses, and what
    #                           tools/dev/reconstruct-vendor.py copies into place
    #   vendor/psr--log         the flat layout ensure_package() writes when this
    #                           script builds vendor/ from scratch
    #
    # --verify used to accept only the flat one, so a tree built by the
    # reconstructor — a perfectly good tree — was reported as missing every
    # package. That is a false alarm about the vendor directory, and it sent the
    # last investigation looking for absent code that was present all along.
    # Accept either; report a package only when neither layout has it.
    needed = [
        "laravel/framework",
        "symfony/http-kernel",
        "symfony/routing",
        "nesbot/carbon",
        "brick/math",
        "psr/log",
    ]
    for pkg in needed:
        flat = os.path.join(VENDOR, safe_name(pkg))
        nested = os.path.join(VENDOR, *pkg.split("/"))
        if not (os.path.isdir(flat) or os.path.isdir(nested)):
            problems.append(f"missing package: {pkg}")

    if problems:
        for p in problems:
            print("FAIL:", p)
        return 1
    pkgs = [d for d in os.listdir(VENDOR) if os.path.isdir(os.path.join(VENDOR, d))]
    print(f"OK: vendor/ has {len(pkgs)} packages and an autoloader")
    return 0


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--verify", action="store_true")
    args = parser.parse_args()

    if args.verify:
        return verify()

    composer = json.load(open(os.path.join(ROOT, "composer.json")))
    requires = dict(composer.get("require") or {})
    for extra_name, extra_constraint in EXTRA_REQUIREMENTS:
        requires.setdefault(extra_name, extra_constraint)

    os.makedirs(VENDOR, exist_ok=True)
    os.makedirs(CACHE, exist_ok=True)

    resolved: dict[str, dict] = {}
    replaced_by: dict[str, str] = {}
    queue = [(n, c) for n, c in requires.items()]
    failures = []

    while queue:
        name, constraint = queue.pop(0)
        if name in resolved:
            continue
        if name in replaced_by:
            log(f"  skip  {name:45s} (replaced by {replaced_by[name]})")
            continue
        if name == "php" or name.startswith("ext-") or name in ("composer-runtime-api", "composer-plugin-api"):
            continue
        try:
            meta = ensure_package(name, constraint)
        except Exception as exc:  # pragma: no cover - defensive
            meta = {"name": name, "error": str(exc)}
        resolved[name] = meta
        if "error" in meta:
            failures.append(f"{name}: {meta['error']}")
            log(f"  FAIL  {name:45s} {meta['error']}")
            continue
        log(f"  ok    {name:45s} {meta['tag']}")
        # laravel/framework "replaces" every illuminate/* package; pulling the split
        # packages as well produces two copies of the same classes at different versions.
        for replaced in (meta.get("replaces") or {}):
            replaced_by.setdefault(replaced, name)
        for dep, dep_constraint in (meta.get("deps") or {}).items():
            if dep == "php" or dep.startswith("ext-") or dep in resolved:
                continue
            queue.append((dep, dep_constraint))

    autoload = build_autoload()
    ok_count = sum(1 for m in resolved.values() if "error" not in m)
    log("")
    log(f"resolved {ok_count}/{len(resolved)} packages")
    log(f"autoload written: {os.path.relpath(autoload, ROOT)}")

    if failures:
        log("")
        log("unresolved packages (investigate before trusting the vendor tree):")
        for f in failures:
            log("  - " + f)
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
