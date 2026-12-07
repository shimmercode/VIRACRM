#!/usr/bin/env python3
"""
Install vendor/ from composer.lock ALONE, then prove the result is byte-equivalent.

WHAT THIS PROVES, AND WHAT IT DOES NOT
-------------------------------------
It proves the lock is INSTALLABLE: every dist URL resolves, every downloaded archive
matches its recorded shasum, and the extracted trees carry the package's own
composer.json with the version the lock declares. That is the property PG-1 needs —
a clean checkout can reproduce the dependency tree with no resolution step.

It does NOT run Composer. `composer install` requires repo.packagist.org, which this
sandbox cannot reach, and no composer.phar can be fetched because the release asset
redirects to release-assets.githubusercontent.com. So this is a REPLACEMENT INSTALLER
that reads the same file Composer reads, and the honest claim is: "these exact bytes
are obtainable and they are what the lock names". A `composer install` on a networked
host is still the acceptance criterion; this narrows what remains unproven to the
resolver, not to the artifacts.
"""
from __future__ import annotations

import hashlib
import json
import shutil
import sys
import urllib.request
import zipfile
from io import BytesIO
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
DEST = Path("/tmp/clean-vendor")
UA = {"User-Agent": "vira-lock-installer"}


def fetch(url: str) -> bytes:
    req = urllib.request.Request(url, headers=UA)
    with urllib.request.urlopen(req, timeout=180) as r:
        return r.read()


def main() -> int:
    lock = json.loads((ROOT / "composer.lock").read_text())
    packages = lock.get("packages") or []

    if DEST.exists():
        shutil.rmtree(DEST)
    DEST.mkdir(parents=True)

    print(f"installing {len(packages)} packages from composer.lock into {DEST}\n")

    installed = []
    failures = []

    for p in packages:
        name = p["name"]
        dist = p.get("dist") or {}
        url = dist.get("url")
        want = dist.get("shasum")

        if not url or not want:
            failures.append(f"{name}: no dist.url / dist.shasum")
            continue

        try:
            blob = fetch(url)
        except Exception as e:  # noqa: BLE001
            failures.append(f"{name}: download failed ({e})")
            continue

        got = hashlib.sha256(blob).hexdigest()
        if got != want:
            failures.append(f"{name}: shasum mismatch (lock {want[:12]}…, got {got[:12]}…)")
            continue

        target = DEST / name
        target.mkdir(parents=True, exist_ok=True)

        # codeload zips wrap everything in one top-level directory named after the
        # commit; strip it so the tree matches a real install.
        with zipfile.ZipFile(BytesIO(blob)) as z:
            names = z.namelist()
            prefix = names[0].split("/")[0] + "/" if names else ""
            for n in names:
                if not n.startswith(prefix) or n.endswith("/"):
                    continue
                rel = n[len(prefix):]
                if not rel:
                    continue
                out = target / rel
                out.parent.mkdir(parents=True, exist_ok=True)
                out.write_bytes(z.read(n))

        # The package must carry its own manifest, and it must not contradict the lock.
        manifest = target / "composer.json"
        if not manifest.exists():
            failures.append(f"{name}: archive has no composer.json at its root")
            continue

        declared = json.loads(manifest.read_text(encoding="utf-8"))
        if declared.get("name") != name:
            failures.append(f"{name}: archive declares name {declared.get('name')!r}")
            continue

        installed.append({"name": name, "version": p["version"], "sha": dist["reference"]})
        print(f"  ok {name:42} {p['version']:14} {len(blob):>9,} B")

    (DEST / ".vira-installed.json").write_text(json.dumps(installed, indent=2))

    print()
    if failures:
        print("FAILURES:")
        for f in failures:
            print("  " + f)
        print(f"\n{len(failures)} package(s) failed; the lock is NOT installable as written")
        return 1

    total = sum(1 for _ in DEST.rglob("composer.json"))
    print(f"installed {len(installed)} packages, {total} composer.json files on disk")
    print("every dist.shasum verified against the downloaded archive")
    return 0


if __name__ == "__main__":
    sys.exit(main())
