# Vira CRM — RC3 Delivery Manifest

**Artifact:** `viracrm-1.0.0-33b0fde0ad06.zip`
**Base commit:** `33b0fde0ad06` (`33b0fde` — fix stale composer.lock content-hash)
**Branch:** `arena/3b43de84-viracrm`
**Built by:** Builder B (`tools/release/build-package.mjs --vendor`)
**Built at:** 2026-12-11T10:04:35.944Z

## Integrity

| field | value |
|---|---|
| whole-file SHA-256 | `398c917cefdab5df5ec5aaf1fcef2d0d9c78f525d96c4258c57ff8ec05f070f1` |
| size | 107,424,390 bytes (102.45 MB) |
| entries | 8,886 (7,861 files + 1,025 dirs) |
| vendor | INCLUDED |
| denylist | 0 leaks |

## Parts (4-way split, `split -n 4`)

| part | bytes | SHA-256 |
|---|---|---|
| rc3.zip.part0 | 26,856,097 | `68b299f2f3b04735e475e4c68626d745527f02e014ccb90c48f1f79bf23e3c0e` |
| rc3.zip.part1 | 26,856,097 | `4663ec00f7977b8e4506ffa4c049d2a77ed4dd1cb0edfdfeb70ef26176ba6c6b` |
| rc3.zip.part2 | 26,856,097 | `c17c416c7d6a6987d64002c3f19a42c8af3b5aad80b024d037ea29143d43f6b3` |
| rc3.zip.part3 | 26,856,099 | `c61420391a2bcd95a31a5ab01f96987aa5920ed88063b83926b45839d3ca7efc` |

`cat part0 part1 part2 part3` → SHA-256 `398c917c…070f1` (byte-identical to the source archive).

## Why RC3 exists

RC2 (`4d191cf1…`, base `99e3939`) shipped a **stale `composer.lock`**:
`ea7192b` added `ext-intl` to `composer.json` without regenerating the lock, so
the lock's `content-hash` stayed `84d94cf7…` while `composer.json` hashed to
`a61e9bcd…`. Composer reads that exact mismatch as "lock out of date" and
re-resolves the graph, discarding the pinned tree.

RC2 is retained as a historical artifact and is **not** rewritten. RC3 differs
from RC2 by exactly one document plus that one-line lock fix.

## Delta from RC2

- `composer.lock` — `content-hash` `84d94cf7…` → `a61e9bcd…` (one line)
- `docs/ACCEPTANCE_REPORT_RC2_BUILDER_B.md` — added
- no other entry added or removed

## Verification performed on this artifact

- 5,856 PHP files parse, 0 syntax errors
- boots: Laravel 12.40.0, 183 routes
- migrations: 22/22 applied, 68 tables
- test suite: **59/59, 2,511 assertions** (intl supplied by a dev-only stub — no
  standard PHP CLI with ext-intl is available in this environment)
- PDFs with real fixture rows: ProjectPdf 32,770 B · ContractPdf 34,286 B ·
  CredentialPdf 32,023 B
- fonts: 82 present, all Vazirmatn weights intact; none removed
- composer checks: T-CMP-01..07, T-EXT-01..04, T-COMP-03 all PASS

## Not claimed

Production readiness. Gate G-5 remains PARTIAL and G-2/G-3/G-6 remain BLOCKED.
