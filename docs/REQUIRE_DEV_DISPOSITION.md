# require-dev disposition — RC2

The brief requires the 7 `require-dev` dependencies to be given a decision, not
left ambiguous. This is that decision, with the evidence behind it.

## The 7

| package | constraint | in `composer.lock` | in `vendor/` | in RC2 |
|---|---|---|---|---|
| `fakerphp/faker` | `^1.23` | no | absent | absent |
| `laravel/pail` | `^1.2.2` | no | absent | absent |
| `laravel/pint` | `^1.13` | no | absent | absent |
| `laravel/sail` | `^1.41` | no | absent | absent |
| `mockery/mockery` | `^1.6` | no | absent | absent |
| `nunomaduro/collision` | `^8.6` | no | absent | absent |
| `phpunit/phpunit` | `^11.5.3` | no | absent | absent |

## Decision: omitted from the release. This is correct, not a gap.

Three facts support it, and each was measured rather than assumed:

1. **No runtime package requires any of them.** Walking every `require` block
   in the 81 installed packages, none lists one of the 7. A host that never runs
   the test suite or a lint task never loads them.

2. **The shipped lock resolves them as absent.** `composer.lock` carries 81
   packages in `packages` and an **empty `packages-dev`**. The lock ships inside
   RC2 alongside `composer.json`, so anyone who later needs the dev set can
   `composer install` (which reads the dev section) rather than guessing
   versions. The lock is consistent with the vendor tree that ships beside it:
   **81/81 lock packages present, 0/7 dev packages present.**

3. **Shipping them would be worse.** A test framework on a production host is
   code that exists and should not: it has no route, but it has files, and every
   file is reachable by whatever bug the future brings. That reasoning is why
   the builder prunes the dev set at all.

## The consequence, stated plainly

`composer validate --strict` reports **7 lock errors** — one per `require-dev`
entry — because `composer.json` declares them and `composer.lock` does not
resolve them. That is an accurate report of a real inconsistency, not a false
alarm.

Resolving it requires generating a lock that includes `packages-dev`, which
requires `composer update` to reach a package repository.

**An earlier version of this paragraph said that was impossible because there
is no PHP CLI. That was wrong, and it was corrected by doing the work:** a real
Composer 2.7.7 client was built from source and run under php-wasm, and it did
perform `composer install` — 81 packages, its own autoloader, its own `@php`
script hook, 59/59 test classes on the resulting tree
(`docs/G5_COMPOSER_EXECUTION.md`, `docs/requirements/evidence/g5-composer-install.json`).

The actual blocker is narrower and is a network fact, not a missing binary:
`composer update` must resolve 7 packages against `repo.packagist.org`, and that
host is unreachable from this sandbox (http: curl 52 "Empty reply"; https: curl
35 `SSL_ERROR_SYSCALL`). Installing from an existing lock needs no resolution
and therefore works; resolving a new one does not. **This is one of the reasons
G-5 stays PARTIAL.**

It is deliberately *not* papered over. The options that would make the error go
away without doing the work — deleting the 7 from `composer.json`, or writing a
hand-made `packages-dev` section — would produce a lock that lies about what was
resolved. Neither was done.

## What closes it

On a host with a standard PHP CLI:

```
composer update --lock        # resolve the dev set into the lock
composer validate --strict    # expect: valid, no errors
composer install              # from a clean vendor/, verify the lock reproduces
```

Until that runs and is verified, this stays open and G-5 stays PARTIAL.
