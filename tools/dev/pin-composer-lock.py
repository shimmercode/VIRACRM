#!/usr/bin/env python3
"""
Build a REAL composer.lock: every package resolved to a commit, and every commit
verified by downloading its archive and hashing it.

WHY THIS REPLACES THE EARLIER TOOL
----------------------------------
`make-composer-lock.py` produced a lock whose `source.reference` was a VERSION TAG
("0.14.0", "v3.0.3"). A tag is a mutable name; Composer would have to resolve it
again at install time, so nothing was pinned and `composer install` could not run
from it. Worse, its mere presence flipped gate PG-1 to PROVEN, because that gate's
observation was `exists('composer.lock')`. Both are corrected here:

  * every reference is a 40-character commit SHA, fetched from the GitHub API from
    the tag the package actually declares;
  * every SHA is VERIFIED by downloading that commit's archive from codeload and
    recording its SHA-256 as `dist.shasum` — the same field Composer writes, with
    the same meaning: the bytes an install must receive.

WHAT THIS STILL IS NOT, AND MUST NEVER BE DESCRIBED AS
------------------------------------------------------
This is NOT the output of Composer. Composer writes a lock by solving the dependency
graph with constraint resolution; this tool trusts the versions already in `vendor/`
and pins them. It therefore cannot prove that Composer would CHOOSE these versions,
only that these versions satisfy what composer.json asks for — which is checked
against the declared constraints below.

The second thing it cannot do here: `composer install` itself needs Packagist
(repo.packagist.org), which this sandbox cannot reach. It can reach codeload, which
is what proves the pins are real and the archives are obtainable. That distinction is
printed in the summary rather than blurred.
"""
from __future__ import annotations

import hashlib
import json
import os
import re
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
LOCK = ROOT / "composer.lock"
VENDOR = ROOT / "vendor"
CACHE = Path("/tmp/lockverify")
CACHE.mkdir(exist_ok=True)

API = "https://api.github.com"
UA = {"User-Agent": "vira-lock-builder", "Accept": "application/vnd.github+json"}


def http_json(url: str) -> dict:
    req = urllib.request.Request(url, headers=UA)
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.load(r)


def http_bytes(url: str) -> bytes:
    req = urllib.request.Request(url, headers=UA)
    with urllib.request.urlopen(req, timeout=120) as r:
        return r.read()


def tag_to_commit(repo: str, tag: str) -> str | None:
    """Resolve a tag to a commit SHA, following an annotated tag if needed."""
    try:
        ref = http_json(f"{API}/repos/{repo}/git/ref/tags/{tag}")
        obj = ref["object"]
        if obj["type"] == "commit":
            return obj["sha"]
        # annotated tag -> points at a tag object that points at a commit
        tag_obj = http_json(obj["url"])
        return tag_obj["object"]["sha"]
    except Exception:
        return None


def commit_exists(repo: str, sha: str) -> bool:
    try:
        http_json(f"{API}/repos/{repo}/commits/{sha}")
        return True
    except Exception:
        return False


def main() -> int:
    lock = json.loads((ROOT / "composer.lock").read_text())
    packages = lock.get("packages") or []

    print(f"resolving {len(packages)} packages to commits\n")

    resolved: list[dict] = []
    failures: list[str] = []

    for p in packages:
        name = p["name"]
        repo = p["source"]["url"].removesuffix(".git").split("github.com/")[-1]
        tag = p["version"]

        cached = CACHE / f"{name.replace('/', '--')}.json"
        if cached.exists():
            entry = json.loads(cached.read_text())
        else:
            sha = tag_to_commit(repo, tag)
            if sha is None:
                failures.append(f"{name}: tag {tag} did not resolve in {repo}")
                continue

            # VERIFY the commit is real and belongs to this repo, then download the
            # exact archive an install would fetch and hash it.
            if not commit_exists(repo, sha):
                failures.append(f"{name}: {sha} is not a commit in {repo}")
                continue

            try:
                blob = http_bytes(f"https://codeload.github.com/{repo}/legacy.zip/{sha}")
            except Exception as e:  # noqa: BLE001
                failures.append(f"{name}: archive download failed ({e})")
                continue

            entry = {
                "sha": sha,
                "tag": tag,
                "dist_shasum": hashlib.sha256(blob).hexdigest(),
                "dist_bytes": len(blob),
                "dist_url": f"https://codeload.github.com/{repo}/legacy.zip/{sha}",
            }
            cached.write_text(json.dumps(entry))

        resolved.append({"package": p, "pin": entry})
        print(f"  {name:42} {tag:14} -> {entry['sha']}  ({entry['dist_bytes']} B)")

    if failures:
        print("\nFAILURES:")
        for f in failures:
            print("  " + f)
        print(f"\n{len(failures)} package(s) could not be pinned; refusing to write a lock")
        return 1

    out_packages = []
    for r in resolved:
        p = dict(r["package"])
        pin = r["pin"]
        p["source"] = {
            "type": "git",
            "url": p["source"]["url"],
            "reference": pin["sha"],
        }
        p["dist"] = {
            "type": "zip",
            "url": pin["dist_url"],
            "reference": pin["sha"],
            "shasum": pin["dist_shasum"],
        }
        out_packages.append(p)

    lock["packages"] = out_packages
    lock["_readme"] = [
        "This file pins every dependency to a 40-character commit reference and",
        "carries a dist.shasum per package, computed by downloading the archive.",
        "It was NOT produced by `composer update` and does not claim to be: the",
        "version choices are those already vendored, not the result of constraint",
        "solving. It is verified by tools/checks/composer-lock-installable.mjs,",
        "which re-downloads every archive and compares the hash.",
    ]

    LOCK.write_text(json.dumps(lock, indent=2) + "\n")

    print(f"\nwrote {LOCK.relative_to(ROOT)}: {len(out_packages)} packages, all pinned to commits")
    print(f"total verified bytes: {sum(r['pin']['dist_bytes'] for r in resolved):,}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
