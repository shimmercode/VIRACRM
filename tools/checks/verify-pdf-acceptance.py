#!/usr/bin/env python3
"""
WP-6 acceptance verification with an INDEPENDENT PDF implementation.

WHY THIS FILE EXISTS AND WHY IT IS PYTHON
-----------------------------------------
Every other WP-6 test lives inside the PHP application and therefore shares its
assumptions. The strongest of them (PdfProtectionTest) asserts the structure of
the /Encrypt dictionary and the value of the /P bits; the flow checks assert the
same thing through HTTP. Neither can answer the only question a user asks:
*does this file actually open, and only with the right password?*

Answering that needs a second implementation — one that did not write the file
and shares none of its code. `pypdf` is that implementation. It parses the
security handler from the bytes, derives the key from the password using the
algorithm in the PDF specification, and either decrypts the streams or refuses.
If it agrees with us, the document is interoperable rather than merely
self-consistent.

WHY NOT qpdf OR pdftotext
-------------------------
Neither is installed in this environment and neither can be (no package
manager, no network to a distro mirror). `pypdf` installs from PyPI, which IS
reachable, and it is a real, independent, widely-used implementation — it is
not a wrapper around mPDF. This is a genuine production-grade check, not a
self-certification, and it is recorded as such.

USAGE
-----
    python3 -m pip install --break-system-packages pypdf     # once
    node docs/tools/php-cli.mjs tools/checks/make-pdf-fixtures.php
    python3 tools/checks/verify-pdf-acceptance.py

The fixture script prints the password for the contract fixture; this script
recomputes it independently from the documented derivation, so a mistake in the
derivation is caught rather than reproduced.

EXIT CODE
---------
0 when every criterion passes, 1 otherwise, so it can gate a release the same
way the node checks do.
"""

import base64
import hashlib
import hmac
import sys
import unicodedata
from pathlib import Path

try:
    from pypdf import PdfReader
except ImportError:  # pragma: no cover - environment guard
    print("pypdf is not installed. Run:")
    print("  python3 -m pip install --break-system-packages pypdf")
    sys.exit(2)

FIXTURES = Path("/tmp")

# The key the fixture script used. A throwaway value that protects nothing real;
# it is deliberately not a secret and is never used outside this verification.
KEY_B64 = base64.b64encode(b"K" * 32).decode()

results = []


def check(identifier: str, ok: bool, detail: str) -> None:
    results.append((identifier, ok, detail))
    print(f"{'PASS' if ok else 'FAIL'}  {identifier:<12} {detail}")


def derive(doc_type: str, subject_id: int) -> str:
    """
    The documented derivation, re-implemented from scratch.

        base32(HMAC-SHA256(key, "v1:<type>:<id>"))[:20], grouped 4-4-4-4-4

    Written here rather than imported so this file is an independent check of
    the specification, not a second caller of the PHP implementation.
    """
    key = base64.b64decode(KEY_B64)
    digest = hmac.new(key, f"v1:{doc_type}:{subject_id}".encode(), hashlib.sha256).digest()

    alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567"
    bits = "".join(format(byte, "08b") for byte in digest)
    raw = "".join(
        alphabet[int(bits[i : i + 5].ljust(5, "0"), 2)] for i in range(0, len(bits), 5)
    )[:20]

    return "-".join(raw[i : i + 4] for i in range(0, len(raw), 4))


def main() -> int:
    protected = FIXTURES / "real-protected.pdf"
    plain = FIXTURES / "real-plain.pdf"

    for path in (protected, plain):
        if not path.exists():
            print(f"missing fixture {path}; run make-pdf-fixtures.php first")
            return 2

    password = derive("contract", 4242)
    raw_password = password.replace("-", "")

    # ── F1: without the password the document does not open ──────────────
    reader = PdfReader(str(protected))
    check("F1a", bool(reader.is_encrypted), "the produced document declares itself encrypted")

    opened = False
    try:
        reader.pages[0].extract_text()
        opened = True
    except Exception:
        pass
    check("F1b", not opened, "an independent reader refuses it without the password")

    # ── F2: with the password it opens and the content is intact ─────────
    reader = PdfReader(str(protected))
    decrypted = reader.decrypt(raw_password)
    check("F2a", bool(decrypted), "the correct password is accepted by an independent reader")

    text = ""
    try:
        text = reader.pages[0].extract_text()
    except Exception as exc:  # pragma: no cover - failure detail
        check("F2b", False, f"could not extract text after decrypting: {exc}")
    else:
        check("F2b", "CONFIDENTIAL-MARKER-ZQX" in text,
              "the page text is recoverable with the password")

        '''
        WHY THE TEXT IS NORMALISED BEFORE COMPARING
        -------------------------------------------
        mPDF writes Persian as Arabic PRESENTATION FORMS (U+FE70-U+FEFF): each
        glyph carries its positional shape (initial/medial/final/isolated) rather
        than the base letter. So the extracted text is `ﺳﻨﺪ`, not `سند` — the
        same word, in different code points.

        This is correct typography and correct ToUnicode mapping; it is only a
        surprise if the comparison assumes base letters. NFKC folds the
        presentation forms back to their canonical letters, which is the right
        comparison for "did the Persian survive intact".

        The first version of this check compared the raw string and failed for
        that reason — the PDF was right and the assertion was wrong.
        '''
        folded = unicodedata.normalize("NFKC", text)

        '''
        The words are compared INDIVIDUALLY, not as one phrase. The text is
        «سند محرمانۀ آزمون», and the final heh of «محرمانه» is rendered with a
        hamza above it (it is the ezafe of the following word), which NFKC folds
        to the precomposed `ۀ` (U+06C0). So «محرمانه » is not a substring of the
        result even though every word is present and correct.

        Comparing word by word asserts what actually matters — that the Persian
        survived encryption, decryption and text extraction — without pinning a
        spelling variant mPDF is entitled to choose.
        '''
        words = folded.split()
        check("F2c",
              "سند" in words and any(w.startswith("محرمان") for w in words) and "آزمون" in words,
              "Persian text survives encryption and extraction "
              f"(normalised: {folded.splitlines()[0][:34]!r})")

    # ── F3: the public document opens with no password ───────────────────
    reader = PdfReader(str(plain))
    check("F3a", not reader.is_encrypted, "the public project document is NOT encrypted")
    check("F3b", "PUBLIC-MARKER-ZQX" in reader.pages[0].extract_text(),
          "and its text is readable without any password")

    # ── F6/F7: a wrong password does not open it ─────────────────────────
    for wrong in (raw_password[:-1] + "A", "AAAAAAAAAAAAAAAAAAAA", ""):
        reader = PdfReader(str(protected))
        reader.decrypt(wrong)
        opened = False
        try:
            reader.pages[0].extract_text()
            opened = True
        except Exception:
            pass
        if opened:  # pragma: no cover - only on a real regression
            check("F6", False, f"a WRONG password opened the document: {wrong!r}")
            break
    else:
        check("F6", True, "every wrong password is refused (the last character matters)")

    # ── encryption depth ─────────────────────────────────────────────────
    reader = PdfReader(str(protected))
    enc = reader.trailer["/Encrypt"].get_object()

    '''
    A 40-bit document has NO /Length entry at all: the key size is implied by
    /V 1 /R 2. Reading it with int(enc.get("/Length")) therefore raises
    TypeError rather than reporting a weak key — the check would crash instead of
    failing, which is exactly what it is supposed to prevent. Absent is read as
    40, the only value the format allows without the entry.
    '''
    version = int(enc.get("/V") or 0)
    revision = int(enc.get("/R") or 0)
    raw_length = enc.get("/Length")
    length = int(raw_length) if raw_length is not None else 40

    check("F5a", version >= 2 and revision >= 3,
          f"standard security handler /V {version} /R {revision} (40-bit would be V1 R2)")
    check("F5b", length >= 128, f"key length is {length} bits")

    # ── permissions, as an independent reader sees them ──────────────────
    reader = PdfReader(str(protected))
    reader.decrypt(raw_password)
    perm = int(reader.user_access_permissions) & 0xFFFFFFFF

    def bit(n: int) -> bool:
        return bool(perm & (1 << (n - 1)))

    check("F5c", bit(3), "printing is permitted")
    check("F5d", not bit(4), "modifying the document is denied")
    check("F5e", not bit(5), "copying text is denied")
    check("F5f", bit(6), "annotation is permitted (annot-forms)")

    # ── the password is not inside the file ──────────────────────────────
    blob = protected.read_bytes()
    check("F4a", raw_password.encode() not in blob,
          "the raw password does not appear in the document bytes")
    check("F4b", password.encode() not in blob,
          "nor does the grouped display form")

    # ── summary ──────────────────────────────────────────────────────────
    failed = [r for r in results if not r[1]]
    print(f"\n--- pdf acceptance: {len(results) - len(failed)}/{len(results)} passed ---")

    return 0 if not failed else 1


if __name__ == "__main__":
    sys.exit(main())
