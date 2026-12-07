#!/usr/bin/env python3
"""
Assemble vendor/ from GitHub source archives, without Composer or Packagist.

WHY THIS EXISTS
---------------
repo.packagist.org and every mirror are unreachable from this sandbox, and the
sandbox reset removed vendor/. The PHP suites cannot start without it, so the
test results recorded before the reset cannot be re-verified — which is the one
thing this project does not accept quietly.

This script fetches each dependency's SOURCE ARCHIVE from GitHub at an exact tag
and writes a classmap autoloader. It is deliberately crude and deliberately
explicit: every package and every version is listed below, so what gets installed
is knowable by reading this file.

WHAT IT IS NOT
--------------
It is NOT composer install, and vendor/ produced by it must not ship in a
release ZIP. The archive released to a customer carries a vendor/ built by
Composer against composer.lock, which pins transitive versions and verified
dist checksums. This reconstruction exists so the test suite can RUN here; it
does not satisfy the "no Composer on the host" contract by itself, and
tools/release/build-package.mjs should be run only after a real composer install.

VERSIONS
--------
Laravel 12.40.0 is pinned exactly by composer.json. The rest are the newest
releases that satisfy Laravel's own constraints, chosen by reading them:
  brick/math            ^0.11|^0.12|^0.13|^0.14  -> 0.14.0
  doctrine/inflector    ^2.0.5                  -> v2.0.10
  dragonmantank/cron-expression ^3.4            -> v3.6.1
  nesbot/carbon         ^3.8.4                  -> 3.10.3
  monolog/monolog       ^3.0                    -> 3.9.0
  ramsey/uuid           ^4.7                    -> 4.7.6
  vlucas/phpdotenv       ^5.6.1                  -> v5.6.1
  symfony/*             ^7.2.0                  -> v7.3.x
  league/flysystem      ^3.25.1                 -> 3.30.1
  league/flysystem-local ^3.25.1                -> 3.30.0
  league/uri            ^7.5.1                  -> 7.5.1
  league/commonmark     ^2.7                    -> 2.7.1
  egulias/email-validator ^4.0                  -> 4.0.4
  fruitcake/php-cors    ^1.3                    -> v1.3.0
  guzzlehttp/guzzle     ^7.8.2                  -> 7.9.3
  guzzlehttp/uri-template ^1.0                  -> v1.0.4
  psr/*                                         -> 1.x/2.x/3.x
  voku/portable-ascii   ^2.0.2                  -> 2.0.3
  tijsverkoyen/css-to-inline-styles ^2.2.5      -> v2.3.0
  nunomaduro/termwind   ^2.0                    -> v2.3.1
  laravel/prompts       ^0.3.0                  -> v0.3.6
  laravel/serializable-closure ^2.0             -> v2.0.4
  symfony/polyfill-*    ^1.33                   -> v1.33.0
  mpdf/mpdf             ^8.2                    -> v8.2.5
"""
import io
import json
import os
import shutil
import subprocess
import sys
import tarfile
import urllib.request
from pathlib import Path

ROOT = Path('/home/user/VIRACRM')
VENDOR = ROOT / 'vendor'
CACHE = Path('/tmp/vendor-cache')

# (install-name, github repo, tag) — every entry explicit on purpose.
PACKAGES = [
    ('laravel/framework',            'laravel/framework',              'v12.40.0'),
    ('nesbot/carbon',                'briannesbitt/Carbon',            '3.10.3'),
    ('monolog/monolog',              'Seldaek/monolog',                '3.9.0'),
    ('vlucas/phpdotenv',             'vlucas/phpdotenv',               'v5.6.1'),
    ('brick/math',                   'brick/math',                     '0.14.0'),
    ('doctrine/inflector',           'doctrine/inflector',             '2.0.10'),
    ('dragonmantank/cron-expression','dragonmantank/cron-expression',  'v3.6.1'),
    ('ramsey/uuid',                  'ramsey/uuid',                    '4.7.6'),
    ('ramsey/collection',            'ramsey/collection',              '2.1.0'),
    ('league/flysystem',             'thephpleague/flysystem',         '3.30.1'),
    ('league/flysystem-local',       'thephpleague/flysystem-local',   '3.30.0'),
    ('league/mime-type-detection',   'thephpleague/mime-type-detection','1.16.0'),
    ('league/uri',                   'thephpleague/uri',               '7.5.1'),
    ('league/uri-interfaces',        'thephpleague/uri-interfaces',    '7.5.0'),
    ('league/commonmark',            'thephpleague/commonmark',        '2.7.1'),
    ('league/config',                'thephpleague/config',            'v1.2.0'),
    ('egulias/email-validator',      'egulias/EmailValidator',         '4.0.4'),
    ('fruitcake/php-cors',           'fruitcake/php-cors',             'v1.3.0'),
    ('guzzlehttp/guzzle',            'guzzle/guzzle',                  '7.9.3'),
    ('guzzlehttp/psr7',              'guzzle/psr7',                    '2.7.1'),
    ('guzzlehttp/promises',          'guzzle/promises',                '2.3.0'),
    ('guzzlehttp/uri-template',      'guzzle/uri-template',            'v1.0.4'),
    ('voku/portable-ascii',          'voku/portable-ascii',            '2.0.3'),
    ('tijsverkoyen/css-to-inline-styles', 'tijsverkoyen/CssToInlineStyles', 'v2.3.0'),
    ('nunomaduro/termwind',          'nunomaduro/termwind',            'v2.3.1'),
    ('laravel/prompts',              'laravel/prompts',                'v0.3.6'),
    ('laravel/serializable-closure', 'laravel/serializable-closure',   'v2.0.4'),
    ('psr/container',                'php-fig/container',              '2.0.2'),
    ('psr/simple-cache',             'php-fig/simple-cache',           '3.0.0'),
    ('psr/http-client',              'php-fig/http-client',            '1.0.3'),
    ('psr/http-factory',             'php-fig/http-factory',           '1.1.0'),
    ('psr/clock',                    'php-fig/clock',                  '1.0.0'),
    ('symfony/http-foundation',      'symfony/http-foundation',        'v7.3.0'),
    ('symfony/http-kernel',          'symfony/http-kernel',            'v7.3.0'),
    ('symfony/routing',              'symfony/routing',                'v7.3.0'),
    ('symfony/finder',               'symfony/finder',                 'v7.3.0'),
    ('symfony/error-handler',        'symfony/error-handler',          'v7.3.0'),
    ('symfony/mime',                 'symfony/mime',                   'v7.3.0'),
    ('symfony/mailer',               'symfony/mailer',                 'v7.3.0'),
    ('symfony/polyfill-mbstring',    'symfony/polyfill-mbstring',      'v1.33.0'),
    ('symfony/polyfill-ctype',       'symfony/polyfill-ctype',         'v1.33.0'),
    ('symfony/polyfill-intl-normalizer', 'symfony/polyfill-intl-normalizer', 'v1.33.0'),
    ('symfony/polyfill-intl-idn',    'symfony/polyfill-intl-idn',      'v1.33.0'),
    ('symfony/polyfill-intl-grapheme', 'symfony/polyfill-intl-grapheme', 'v1.33.0'),
    ('symfony/polyfill-uuid',        'symfony/polyfill-uuid',          'v1.33.0'),
    ('symfony/polyfill-php83',       'symfony/polyfill-php83',         'v1.33.0'),
    ('symfony/polyfill-php84',       'symfony/polyfill-php84',         'v1.33.0'),
    ('symfony/polyfill-php80',       'symfony/polyfill-php80',         'v1.33.0'),
    ('symfony/deprecation-contracts','symfony/deprecation-contracts',  'v3.6.0'),
    ('symfony/service-contracts',    'symfony/service-contracts',      'v3.6.0'),
    ('symfony/event-dispatcher-contracts', 'symfony/event-dispatcher-contracts', 'v3.6.0'),
    ('symfony/translation-contracts','symfony/translation-contracts',  'v3.6.0'),
    ('symfony/http-client-contracts','symfony/http-client-contracts',  'v3.6.0'),
    ('symfony/polyfill-intl-icu',    'symfony/polyfill-intl-icu',      'v1.33.0'),
    ('mpdf/mpdf',                    'mpdf/mpdf',                      'v8.2.5'),
    ('myclabs/deep-copy',            'myclabs/DeepCopy',               '1.13.1'),
    ('setasign/fpdi',                'Setasign/FPDI',                  'v2.6.4'),
    ('paragonie/random_compat',      'paragonie/random_compat',        'v9.99.100'),
    ('phpoption/phpoption',          'schmittjoh/php-option',          '1.9.3'),
    ('graham-campbell/result-type',  'GrahamCampbell/Result-Type',     'v1.1.3'),
    ('symfony/event-dispatcher',     'symfony/event-dispatcher',       'v7.4.17'),
    ('symfony/console',              'symfony/console',                'v7.3.10'),
    ('symfony/string',               'symfony/string',                 'v7.3.8'),
    ('symfony/process',              'symfony/process',                'v7.4.24'),
    ('symfony/var-dumper',           'symfony/var-dumper',             'v7.4.24'),
    ('symfony/uid',                  'symfony/uid',                    'v7.4.21'),
    ('symfony/clock',                'symfony/clock',                  'v7.4.21'),
    ('psr/event-dispatcher',         'php-fig/event-dispatcher',       '1.0.0'),
    ('psr/log',                     'php-fig/log',                    '3.0.2'),
    ('mpdf/psr-http-message-shim',   'mpdf/psr-http-message-shim',     '2.0.0'),
    ('psr/http-message',            'php-fig/http-message',           '2.0'),
    # Earlier this entry said 'HEAD', with a note claiming no semver tags exist
    # upstream. That was wrong, and a placeholder in a version field is a lie that
    # propagates: it reached composer.lock as literal "HEAD", which no resolver can
    # install. The repo has v2.0.0 and v3.0.0; mpdf 8.2.5 requires psr/log ^3.0, so
    # v3.0.0 is the release this tree has been building against.
    ('mpdf/psr-log-aware-trait',     'mpdf/psr-log-aware-trait',       'v3.0.0'),
    ('doctrine/lexer',               'doctrine/lexer',                 '3.0.3'),
    # ABOVE THIS LINE, ONE ENTRY PER PACKAGE. This list had SEVEN packages listed
    # twice — symfony/console, process, var-dumper, uid, clock, psr/log and
    # psr/http-message — because a repair pass appended newer versions instead of
    # replacing the older line. reconstruct-vendor.py writes the files twice and the
    # LAST one wins, so vendor/ was correct and the duplication was invisible; but
    # make-composer-lock.py reads this list, so composer.lock advertised symfony/console
    # twice, at v7.3.0 and v7.3.10. A lock with duplicate names is not a lock.
    # The superseded first-block entries are removed; the later ones below are the
    # effective versions and are the only entry now.
    #
    # Found by auditing every installed package's composer.json 'require' against
    # what is actually present, instead of waiting for a suite to fail. Composer
    # resolves these automatically; this list has to be maintained by hand, so the
    # audit (tools/dev/audit-vendor.php) is the thing that keeps it honest.
    ('carbonphp/carbon-doctrine-types', 'CarbonPHP/carbon-doctrine-types', '3.2.1'),
    ('dflydev/dot-access-data',      'dflydev/dflydev-dot-access-data', 'v3.0.3'),
    ('nette/schema',                 'nette/schema',                   'v1.4.0'),
    ('ralouphie/getallheaders',      'ralouphie/getallheaders',        '3.0.3'),
    ('symfony/css-selector',         'symfony/css-selector',           'v7.4.22'),
    ('symfony/polyfill-php85',       'symfony/polyfill-php85',         'v1.44.0'),
    ('symfony/translation',          'symfony/translation',            'v7.4.24'),
    ('nette/utils',                  'nette/utils',                    'v4.1.6'),
]

# Packages that ship as part of laravel/framework and must NOT be fetched.
PROVIDED_BY_FRAMEWORK = {
    'illuminate/auth', 'illuminate/broadcasting', 'illuminate/bus', 'illuminate/cache',
    'illuminate/collections', 'illuminate/concurrency', 'illuminate/conditionable',
    'illuminate/config', 'illuminate/console', 'illuminate/container',
    'illuminate/contracts', 'illuminate/cookie', 'illuminate/database',
    'illuminate/encryption', 'illuminate/events', 'illuminate/filesystem',
    'illuminate/hashing', 'illuminate/http', 'illuminate/json-schema', 'illuminate/log',
    'illuminate/macroable', 'illuminate/mail', 'illuminate/notifications',
    'illuminate/pagination', 'illuminate/pipeline', 'illuminate/process',
    'illuminate/queue', 'illuminate/redis', 'illuminate/routing', 'illuminate/session',
    'illuminate/support', 'illuminate/testing', 'illuminate/translation',
    'illuminate/validation', 'illuminate/view', 'spatie/once',
}


def fetch(repo, tag):
    """Download and extract one repository tag; return the extracted root."""
    dest = CACHE / f'{repo.replace("/", "__")}@{tag}'
    marker = dest / '.ok'
    if marker.exists():
        roots = [p for p in dest.iterdir() if p.is_dir()]
        if len(roots) == 1:
            return dest, roots[0]
        # Cache is malformed; fall through and re-download.
        shutil.rmtree(dest, ignore_errors=True)

    # 'HEAD' means the repository publishes no semver tags; codeload serves the
    # default branch under refs/heads/. Only used for mpdf/psr-log-aware-trait.
    if tag == 'HEAD':
        url = f'https://codeload.github.com/{repo}/tar.gz/HEAD'
    else:
        url = f'https://codeload.github.com/{repo}/tar.gz/refs/tags/{tag}'
    print(f'  fetching {repo}@{tag}', flush=True)
    with urllib.request.urlopen(url, timeout=180) as r:
        blob = r.read()

    dest.mkdir(parents=True, exist_ok=True)
    with tarfile.open(fileobj=io.BytesIO(blob), mode='r:gz') as tf:
        tf.extractall(dest)

    roots = [p for p in dest.iterdir() if p.is_dir()]
    if len(roots) != 1:
        raise SystemExit(f'{repo}@{tag}: expected one root dir, got {[p.name for p in roots]}')

    marker.write_text('ok')
    return dest, roots[0]


def main():
    CACHE.mkdir(parents=True, exist_ok=True)
    if VENDOR.exists():
        print(f'removing existing {VENDOR}')
        shutil.rmtree(VENDOR)
    VENDOR.mkdir()

    installed, failed = [], []

    for name, repo, tag in PACKAGES:
        if name in PROVIDED_BY_FRAMEWORK:
            continue
        try:
            _dest, src_root = fetch(repo, tag)
            target = VENDOR / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copytree(src_root, target, dirs_exist_ok=True)
            installed.append((name, tag))
        except Exception as e:  # noqa: BLE001 — reported, not swallowed
            failed.append((name, tag, str(e)[:120]))

    print(f'\ninstalled {len(installed)} packages')
    for name, tag in installed:
        print(f'  ok  {name:44} {tag}')
    if failed:
        print(f'\nFAILED {len(failed)}:')
        for name, tag, err in failed:
            print(f'  FAIL {name:42} {tag}  {err}')
        return 1

    write_autoloader(installed)
    return 0



# The Composer\Autoload\ClassLoader shim, emitted verbatim into autoload.php.
#
# Kept as a string rather than generated line by line because it is PHP, and
# building PHP with f-strings produced three separate syntax incidents in this
# file already. It is indented for its position inside `namespace { ... }`.
CLASSLOADER_SOURCE = """
        /** Behaviour-compatible with Composer's loader for the calls that occur. */
        class ClassLoader
        {
            /** @var array<string, list<string>> */
            public array $prefixes = [];

            /** @var array<string, string> */
            public array $classMap = [];

            /** @var array<string, true> */
            private array $missing = [];

            public function add(string $prefix, array $paths = [], bool $prepend = false): void
            {
                $paths = array_values(array_filter($paths, static fn ($p) => $p !== null && $p !== ''));

                if (isset($this->prefixes[$prefix])) {
                    $this->prefixes[$prefix] = $prepend
                        ? array_merge($paths, $this->prefixes[$prefix])
                        : array_merge($this->prefixes[$prefix], $paths);

                    return;
                }

                $this->prefixes[$prefix] = $paths;
            }

            public function addClassMap(array $map): void
            {
                $this->classMap = array_merge($this->classMap, $map);
            }

            public function setClassMapAuthoritative(bool $authoritative): void
            {
                /* Accepted and ignored: this loader is already a classmap for the
                 * stubs. Kept so callers do not fatal on a missing method. */
            }

            public function getPrefixes(): array
            {
                return $this->prefixes;
            }

            /** @return array<string, string> */
            public function getClassMap(): array
            {
                return $this->classMap;
            }

            /**
             * Every loader currently registered with SPL, keyed by vendor dir.
             *
             * Laravel's exception renderer calls this to work out which package
             * threw, so a missing version of it turns a 500 into a second 500.
             * Real Composer populates a private static registry; this builds the
             * same map on demand from spl_autoload_functions(), which is what the
             * caller actually wants and cannot go stale.
             *
             * @return array<string, ClassLoader>
             */
            public static function getRegisteredLoaders(): array
            {
                $out = [];

                foreach (spl_autoload_functions() ?: [] as $fn) {
                    $candidate = null;

                    if (is_array($fn) && ($fn[0] ?? null) instanceof self) {
                        $candidate = $fn[0];
                    } elseif ($fn instanceof \Closure) {
                        /* A closure that captured the loader: inspect its bound
                         * variables rather than guessing, because assuming would
                         * report a loader that is not the one doing the work. */
                        $bound = (new \ReflectionFunction($fn))->getStaticVariables();
                        foreach ($bound as $value) {
                            if ($value instanceof self) {
                                $candidate = $value;
                                break;
                            }
                        }
                    }

                    if ($candidate instanceof self) {
                        $out[dirname(__DIR__, 1)] = $candidate;
                    }
                }

                return $out;
            }

            public function findFile(string $class): string|false
            {
                if (isset($this->classMap[$class])) {
                    return $this->classMap[$class];
                }

                if (isset($this->missing[$class])) {
                    return false;
                }

                $logical = strtr($class, '\\\\', '/') . '.php';

                foreach ($this->prefixes as $prefix => $dirs) {
                    if ($prefix !== '' && ! str_starts_with($class, $prefix)) {
                        continue;
                    }

                    $relative = $prefix === ''
                        ? $logical
                        : substr($logical, strlen(strtr($prefix, '\\\\', '/')));

                    foreach ($dirs as $dir) {
                        $file = $dir . '/' . $relative;

                        if (is_file($file)) {
                            return $file;
                        }
                    }
                }

                $this->missing[$class] = true;

                return false;
            }

            public function loadClass(string $class): bool
            {
                $file = $this->findFile($class);

                if ($file !== false) {
                    include $file;

                    return true;
                }

                return false;
            }
        }
"""


def write_autoloader(installed):
    """A relocatable, Composer-compatible classloader over every installed package.

    TWO DEFECTS THIS FIXES, BOTH FOUND BY RUNNING THE APP RATHER THAN THE TESTS
    --------------------------------------------------------------------------
    1. ABSOLUTE PATHS. The first version wrote /home/user/VIRACRM/... into the
       generated file. That works exactly once, on the machine that built it: an
       archive extracted anywhere else -- the whole point of a release -- loads
       nothing and reports "class not found" for every class. Every path below is
       now __DIR__- or dirname(__DIR__)-relative, so vendor/ is relocatable.

    2. NO Composer\Autoload\ClassLoader. The first version registered a bare
       closure, which resolves classes but breaks Laravel's exception renderer:
       it asks the registered loaders whether they are ClassLoader instances (to
       attribute the throw to a package) and a closure makes that fatal with
       "Class Composer\Autoload\ClassLoader not found". The error page then fails
       and every 500 becomes an unreadable dump -- which is exactly how the file
       download surfaced the bug. A behaviour-compatible shim is emitted here.

    WHAT THIS IS NOT: a release vendor/ must still come from a real
    `composer install` against composer.lock. The header says so.
    """
    psr4 = {}
    classmap = []

    # The project's own namespaces, from composer.json.
    composer = json.loads((ROOT / 'composer.json').read_text())
    for ns, paths in composer.get('autoload', {}).get('psr-4', {}).items():
        psr4[ns] = [ROOT / p for p in (paths if isinstance(paths, list) else [paths])]

    for name, _tag in installed:
        pkg = VENDOR / name
        meta = pkg / 'composer.json'
        if meta.exists():
            try:
                d = json.loads(meta.read_text())
                for ns, paths in (d.get('autoload', {}).get('psr-4', {}) or {}).items():
                    rel = paths if isinstance(paths, list) else [paths]
                    psr4.setdefault(ns, []).extend(pkg / p for p in rel)
                for f in (d.get('autoload', {}).get('files', []) or []):
                    classmap.append(pkg / f)
            except json.JSONDecodeError:
                pass

    def php_path(path) -> str:
        """A PHP expression for this path that survives moving the tree.

        vendor/ -> __DIR__ . '/…'; anything above it (app/, root autoload.files)
        -> dirname(__DIR__) . '/…'. A path outside both is kept absolute rather
        than emitted as something that resolves nowhere.
        """
        resolved = Path(path).resolve()
        for base, prefix in ((VENDOR.resolve(), '__DIR__ . '), (ROOT.resolve(), 'dirname(__DIR__) . ')):
            try:
                rel = resolved.relative_to(base)
                return prefix + json.dumps('/' + rel.as_posix())
            except ValueError:
                continue
        return json.dumps(str(resolved))

    out = []
    w = out.append

    w('<?php')
    w('/* Generated by tools/dev/reconstruct-vendor.py — NOT a Composer install.')
    w('')
    w('   This exists so the test suite can RUN in a sandbox without Packagist.')
    w('   A release archive must be built after a real `composer install`. */')
    w('')
    w('namespace Composer\\Autoload {')
    w('')
    w('    if (! class_exists(ClassLoader::class, false)) {')
    w(CLASSLOADER_SOURCE.rstrip())
    w('    }')
    w('}')
    w('')
    w('namespace {')
    w('')
    w('$viraLoader = new \\Composer\\Autoload\\ClassLoader();')
    w('')
    w('spl_autoload_register([$viraLoader, "loadClass"]);')
    w('')
    w('/* PSR-4 prefixes, in the same shape Composer generates. */')
    for ns, dirs in psr4.items():
        w(f'$viraLoader->add({json.dumps(ns)}, [{", ".join(php_path(d) for d in dirs)}]);')
    w('')

    # Composer `classmap` directories. Symfony's intl polyfills ship their
    # missing-extension classes as plain stubs under Resources/stubs — a classmap,
    # not PSR-4, because the class name (Normalizer) has no namespace to map from.
    # Without this, symfony/string dies on its very first constant
    # (\Normalizer::NFC) whenever ext-intl is absent, which is the common case on
    # shared cPanel hosting.
    # ONLY the intl polyfills: polyfill-php80/php83 also ship stubs, but those
    # redeclare classes the runtime already provides (Attribute, PhpToken,
    # ValueError…), so requiring them unconditionally is an instant fatal.
    for stub in sorted(VENDOR.glob('*/polyfill-intl-*/Resources/stubs/*.php')):
        if str(stub) not in [str(x) for x in classmap]:
            classmap.append(stub)

    # Files listed in the ROOT manifest's autoload.files, so a real composer
    # install and this loader load the same bootstrap files.
    root_manifest = ROOT / 'composer.json'
    if root_manifest.exists():
        manifest = json.loads(root_manifest.read_text(encoding='utf-8'))
        for rel in manifest.get('autoload', {}).get('files', []):
            path = ROOT / rel
            if path.exists() and str(path) not in [str(x) for x in classmap]:
                classmap.append(path)

    w('/* Function-only helper files. A PSR-4 autoloader never looks for a function,')
    w('   so Laravel dies on the first array_last() with "undefined function" -- which')
    w('   reads like a broken framework and is a missing require. */')
    for f in classmap:
        if Path(f).exists():
            w(f'require_once {php_path(f)};')

    # Sweep helper/bootstrap files that no package manifest declared.
    emitted = {str(Path(f)) for f in classmap}
    for pkg in sorted(VENDOR.iterdir()):
        if not pkg.is_dir():
            continue
        for pattern in ('*/helpers.php', 'helpers.php', 'bootstrap.php'):
            for sub in pkg.glob(pattern):
                if str(sub) not in emitted:
                    emitted.add(str(sub))
                    w(f'require_once {php_path(sub)};')

    w('')
    w('    return $viraLoader;')   # inside the global namespace block: PHP forbids
    w('}')                        # any statement outside it, including a bare return

    (VENDOR / 'autoload.php').write_text('\n'.join(out) + '\n')
    print(f'\nwrote {VENDOR / "autoload.php"} ({len(psr4)} namespaces)')



if __name__ == '__main__':
    sys.exit(main())



if __name__ == '__main__':
    sys.exit(main())
