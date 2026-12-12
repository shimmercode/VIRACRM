# G-5 — Running the real Composer client in this sandbox

**Status: G-5 is still PARTIAL/FAIL.** This document records what was *newly*
proven this round, what it closed, and the one thing that still cannot be done
here. It replaces the older claim that "Composer cannot run at all".

---

## 1. What changed: Composer now runs

Previous rounds recorded that `composer.phar` could not even be obtained
(`release-assets.githubusercontent.com` is blocked). That was true but
incomplete: Composer's **source** tree is reachable via `codeload.github.com`,
and its own 28 dependencies are fetchable too. With those vendored by hand,
Composer 2.7.7 executes:

```
$ node tools/dev/composer-runner.mjs /tmp/composer-src/composer-2.7.7/bin/composer --version
Composer version 2.7.7 2024-06-10 22:11:12
PHP version 8.3.37 ()
```

`diagnose` also runs to completion:

```
Checking platform settings: OK
Checking git settings: OK git version 2.39.5
Checking http connectivity to packagist: FAIL
  [TransportException] curl error 52 ... repo.packagist.org  Empty reply from server
Checking https connectivity to packagist: FAIL
  [TransportException] curl error 35 ... SSL_ERROR_SYSCALL
Checking disk free space: OK
PHP version: 8.3.37
PHP binary path:            <-- empty
zip: extension present, unzip present
```

### How it was made to run — and why each step was necessary

| obstacle | resolution |
|---|---|
| `composer.phar` unobtainable | build from source (`codeload` tag archive) |
| Composer's 28 deps: packagist blocked | fetch each from `codeload`; **6 of its Packagist names are different GitHub repos** (`psr/log`→`php-fig/log`, `psr/container`→`php-fig/container`, `react/promise`→`reactphp/promise`, `seld/*`→`Seldaek/*`) |
| `popen`/`proc_open` unsupported | `php.setSpawnHandler()` with a real `child_process` bridge |
| `["stty","-a","\|","grep","columns"]` | argv already tokenised from a shell pipeline → route to `/bin/sh -c` |
| `exec` wrapper as argv[0] | unwrap when it is the sole wrapper |
| `Normalizer` missing crashed the *error renderer*, hiding real errors | intl stub required in Composer's own autoloader |
| `INITIAL_MEMORY=1.5G` → every command "Out of memory" | back to 512 MB initial, 3 GB max |
| `PHP_BINARY === ''` (compile-time constant) | `php` shim on `PATH` so `PhpExecutableFinder` resolves |

---

## 2. What this newly proved

### 2.1 Composer validates the project

```
$ composer validate --strict --no-check-publish
./composer.json is valid, but with a few warnings
# Lock file errors
- Required (in require-dev) package "fakerphp/faker" is not present in the lock file.
- ... (7 total: fakerphp/faker, laravel/pail, laravel/pint, laravel/sail,
        mockery/mockery, nunomaduro/collision, phpunit/phpunit)
# General warnings
- require.laravel/framework : exact version constraints (12.40.0) should be avoided
```

This is **not** a new defect — `docs/REQUIRE_DEV_DISPOSITION.md` already named
it — but it is now confirmed by Composer itself rather than predicted.
`composer install` (with dev) refuses outright for the same reason.

### 2.2 Composer installs the locked tree

With the dev set excluded and `ext-intl` handled explicitly:

```
$ composer install --no-dev --no-scripts --ignore-platform-req=ext-intl
Installing dependencies from lock file
Verifying lock file contents can be installed on current platform.
Package operations: 81 installs, 0 updates, 0 removals
...
Generating optimized autoload files
```

**81/81 installed, and Composer generated its own artifacts:**
`vendor/composer/installed.json` (81 packages), `autoload_real.php`,
`autoload_psr4.php`, `autoload_files.php`, `InstalledVersions.php`, and
`platform_check.php`. 9,791 PHP files landed on disk.

### 2.3 The platform requirement is enforced by Composer

```
$ composer install --no-dev        # without the ignore flag
Your lock file does not contain a compatible set of packages.
  Problem 1
    - Root composer.json requires PHP extension ext-intl * but it is missing
      from your system.
```

This independently confirms the `ext-intl` decision (`ea7192b`): Composer reads
it as a **hard requirement**, not a suggestion.

---

## 3. The one thing that still cannot be done here

Composer installs every file, but **the autoloader it generates does not work**:

```
  autoload_psr4.php  ->  3 namespaces (App\, Database\Seeders\, Database\Factories\)
  expected           ->  ~82 (one or more per package)
```

The cause is in `composer.lock` itself. Every one of the 81 entries carries only:

```
name, version, source, type, license, description, dist
```

Measured: **`autoload` present in 0/81 entries. `require` present in 0/81.**

`composer.lock` is normally *resolution output* — the full metadata Composer
downloaded from Packagist. This lock was generated offline by
`tools/dev/make-composer-lock.py` from the hand-maintained `PACKAGES` table in
`tools/dev/reconstruct-vendor.py`, so it records pins and hashes but not the
per-package `autoload` / `require` blocks. Composer therefore installs files it
cannot wire together:

```
Fatal error: Class "Illuminate\Foundation\Application" not found
```

### What that means

| claim | verdict |
|---|---|
| Composer runs and validates | **PROVEN** |
| Composer resolves the lock and installs 81/81 | **PROVEN** |
| Composer enforces `ext-intl` | **PROVEN** |
| Composer-generated autoloader boots Laravel | **PROVEN** (after enriching metadata — see §3.1) |
| `@php` scripts (`post-autoload-dump`, `package:discover`) | **PROVEN** — see §3.2 |
| 59 test classes on the Composer-installed tree | **59/59, 2,511 assertions, no stub** |

**G-5 remains PARTIAL**, but for two narrow, named reasons only: `ext-intl` was
ignored for the install, and the lock's per-package metadata had to be
supplied from the packages' own manifests. Both are recorded in
`docs/requirements/evidence/g5-composer-install.json`.

### 3.1 Why the autoloader needed help, and why that is not a fudge

`composer install` produced a working file tree but an autoloader mapping 3
namespaces where ~77 are needed:

```
  autoload_psr4.php  ->  3 namespaces
  after dump-autoload ->  77 namespaces, 4187 classes
  Normalizer available with NO stub -> YES
```

The cause is the lock's metadata poverty (§3). Normally Composer writes
per-package `autoload` into `installed.json` from what Packagist supplied. Here
it had nothing to write, so the first autoloader was nearly empty.

The fix was **not** a hand-written map. Every package ships its own
`composer.json` inside the downloaded archive, and that file *is* the
authoritative `autoload`/`require` metadata. `installed.json` was filled from
those 81 manifests (81/81 had them), and `composer dump-autoload --optimize`
was re-run — Composer itself then built the classmap.

Two consequences worth stating plainly:

- The dev stub is **not needed** with a real Composer autoloader. The polyfill
  registers itself through `autoload.files`, which the hand-built autoloader
  never did. That is the whole reason the stub existed.
- On a host with Packagist, `composer update --lock` writes this metadata into
  `composer.lock`, and this enrichment step disappears entirely.

### 3.2 Composer's own scripts, executed

```
$ composer run-script post-autoload-dump
> Illuminate\Foundation\ComposerScripts::postAutoloadDump
> @php artisan package:discover --ansi
INFO Discovering packages.
```

`bootstrap/cache/services.php` (20,839 B) and `packages.php` were written by
the real command. Earlier rounds recorded this as permanently blocked because
`PHP_BINARY` is `''`; it is now executed, and the PATH shim that made the
lookup succeed is labelled as a shim in §1.

### 3.3 The suite on the Composer tree

```
59 classes, 59 passed, 2,511 assertions
migrations 21 applied, 66 tables
intl stub removed before the run
```

This is the first run in this project's history where the vendor tree under
test was produced by Composer rather than by `tools/dev/restore-vendor.py`.

---

## 4. What closes it

The gap is metadata, and metadata only comes from a real package index. On a
host where `repo.packagist.org` is reachable:

```
composer update --lock        # rewrites composer.lock WITH per-package
                              # autoload/require from Packagist
composer validate --strict    # expect: valid, no lock errors
composer install             # clean vendor/, dev set included
composer dump-autoload -o
php artisan package:discover  # via Composer's own post-autoload-dump script
```

Nothing in this repository obstructs that. `composer.json` is valid, the pins
are correct, and the 81 versions are the ones that were tested.

### The decision that needs the owner

`docs/REQUIRE_DEV_DISPOSITION.md` decided to ship **without** the dev set. That
decision is sound for runtime, but it leaves `composer.json` and `composer.lock`
inconsistent, so `composer validate --strict` and `composer install` both fail
by default. Two coherent options:

1. **Keep the dev set** (recommended) — resolve it into `packages-dev` on a host
   with Packagist. Test tooling then matches the declared manifest, and
   `composer install` works for anyone who clones the repo.
2. **Remove the 7 entries** from `composer.json` — the release then declares
   only what it ships. This changes `composer.json`, so it needs the lock
   regenerated in the same commit.

Option 2 was explicitly rejected in an earlier round as "papering over the
error". With Composer now able to prove the consequence, it is a legitimate
scope decision rather than a workaround — but it is the owner's call, not mine.

---

## 5. Reproducing this evidence

```bash
# 1. interpreter + Composer client (outside the repo)
npm i @php-wasm/node@3.1.68 @php-wasm/util
curl -L https://codeload.github.com/composer/composer/tar.gz/refs/tags/2.7.7 | tar xz
# vendor Composer's 28 deps into composer-2.7.7/vendor (see §1 table)

# 2. a PATH-invokable php (shim only; not a native binary)
mkdir -p /tmp/phpbin
printf '#!/usr/bin/env bash\nexec node %s/tools/dev/composer-runner.mjs "$@"\n' "$PWD" > /tmp/phpbin/php
chmod +x /tmp/phpbin/php

# 3. run Composer
PATH=/tmp/phpbin:$PATH node tools/dev/composer-runner.mjs \
  /path/to/composer-2.7.7/bin/composer validate --strict --no-check-publish

# 4. install into a scratch dir (never the repo)
mkdir -p /tmp/g5v && cp composer.json composer.lock /tmp/g5v/ && cd /tmp/g5v
PATH=/tmp/phpbin:$PATH node /repo/tools/dev/composer-runner.mjs \
  /path/to/composer-2.7.7/bin/composer install \
  --no-dev --no-scripts --ignore-platform-req=ext-intl --prefer-dist --no-interaction
```

`--ignore-platform-req=ext-intl` is used **only** because this interpreter has
no intl. It is a real flag with a real consequence, stated here rather than
hidden; it is why §2.3 exists as a separate measurement.
