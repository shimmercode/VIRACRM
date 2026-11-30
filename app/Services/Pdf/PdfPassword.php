<?php

namespace App\Services\Pdf;

/**
 * Derives the open password for a confidential PDF.
 *
 * THE RULE (docs/PDF_SECURITY_POLICY.md §3.2)
 * -------------------------------------------
 * PDF only supports a TEXT password — binary passwords have no portable
 * representation in the format. The key is 32 random bytes, which is not
 * something anybody types. So the password is derived from the key rather than
 * being the key:
 *
 *     password = base32(HMAC-SHA256(key, "pdf:v1:<docType>:<subjectId>"))[0:20]
 *
 * WHY DERIVED AND NOT STORED
 * --------------------------
 * Three properties fall out of deriving instead of storing, and all three were
 * the reason for choosing it:
 *
 *  1. NO PASSWORD TABLE. There is nothing to back up, nothing to leak, and
 *     nothing to lose. The password for any document that exists can be
 *     recomputed by whoever holds the key.
 *
 *  2. PER-DOCUMENT PASSWORDS. Because the subject id is in the HMAC message, a
 *     password that leaks opens exactly one document — not every document in
 *     the project. A shared password would make every export a copy of the same
 *     secret.
 *
 *  3. TYPE SEPARATION. `<docType>` is in the message too, so the password for a
 *     payslip cannot open a contract even when both belong to the same person.
 *
 * Guessability is the HMAC's job: without the key nobody can compute the
 * password from a document id, so the id being visible in a URL or a filename
 * reveals nothing.
 *
 * VERSIONING: `v1` is in the message on purpose. Changing the derivation later
 * (a longer password, a different KDF) means bumping to `v2` without
 * invalidating every PDF already issued — they keep verifying under `v1`.
 *
 * WHY base32 AND NOT base64
 * -------------------------
 * The password is read from a screen and typed by a person. base32's alphabet
 * (A–Z, 2–7) has no case sensitivity and no characters that look alike in a
 * Persian-friendly font — no `0`/`O`, no `1`/`l`/`I`, no `+`/`/`. The grouping
 * dashes are presentation only and are stripped before use.
 */
final class PdfPassword
{
    /** The derivation version. Bump only alongside a compatibility path. */
    public const VERSION = 'v1';

    /**
     * Domain separation prefix — docs/PDF_SECURITY_POLICY.md §3.
     *
     * Keeps this HMAC from ever colliding with another derivation that happens
     * to hash a version-prefixed string. It is a constant, not configuration:
     * changing it changes every password, so it moves only with a version bump.
     */
    private const DOMAIN = 'pdf';

    /**
     * The document types whose PDFs are encrypted — docs/PDF_SECURITY_POLICY.md §2.
     *
     * THIS LIST IS THE AUTHORITY. The controller, the route bindings and the
     * audit rows all read it rather than repeating the three strings, because a
     * fourth copy of this vocabulary is how a type gets encrypted under one name
     * and asked for under another. `ProjectPdf` is deliberately absent: it is the
     * public document and must stay openable by anyone.
     *
     * A docType outside this list is a programming error, not user input.
     */
    public const TYPES = ['credential', 'payslip', 'contract'];

    public static function supports(string $docType): bool
    {
        return in_array($docType, self::TYPES, true);
    }

    /** Characters of the derived secret used in the password. */
    private const LENGTH = 20;

    /** Presentation grouping, e.g. AAAA-BBBB-CCCC-DDDD-EEEE. */
    private const GROUP = 4;

    /**
     * The active key first, then any retired keys still needed to open documents
     * issued before a rotation. Base64, 32 bytes each; blanks are ignored.
     *
     * @var list<string|null>
     */
    private readonly array $keys;

    /**
     * When each key in `$keys` became active, same indexes. Null means unknown,
     * which is treated as "always" for the active key and "unknown" for retired
     * ones — an unknown retirement date must not silently claim to be older than
     * it is.
     *
     * @var list<\DateTimeInterface|null>
     */
    private readonly array $rotatedAt;

    /**
     * @param  string|null  $key      base64-encoded 32 bytes, or null when unset
     * @param  list<string|null>  $retired  previous keys, newest first
     * @param  list<\DateTimeInterface|null>  $retiredSince  when each retired key
     *         stopped being active, same order as `$retired`
     */
    public function __construct(?string $key, array $retired = [], array $retiredSince = [])
    {
        $keys = [$key];
        $since = [null];

        foreach (array_values($retired) as $i => $retiredKey) {
            if ($retiredKey === null || trim((string) $retiredKey) === '') {
                continue;
            }

            $keys[] = $retiredKey;
            $since[] = $retiredSince[$i] ?? null;
        }

        $this->keys = $keys;
        $this->rotatedAt = $since;
    }

    /**
     * True when a usable key is configured.
     *
     * Callers must refuse to build a confidential PDF when this is false —
     * emitting one without a password is the failure mode the policy forbids.
     */
    public function isConfigured(): bool
    {
        return self::decodeKey($this->keys[0] ?? null) !== null;
    }

    /**
     * True when a rotation has happened — there is a live key and at least one
     * retired one still needed for documents already in circulation.
     */
    public function isRotated(): bool
    {
        return $this->isConfigured() && count($this->keys) > 1;
    }

    /**
     * The password for one document, with the readable grouping.
     */
    public function for(string $docType, int|string $subjectId): string
    {
        return self::group($this->raw($docType, $subjectId));
    }

    /**
     * Every password that could open this document, active key first.
     *
     * WHY THIS EXISTS
     * ---------------
     * A PDF carries the password baked into its bytes at the moment it was
     * written. Rotating VIRA_PDF_KEY does NOT re-encrypt files already sent out:
     * they still need the password derived from the key that was active then.
     * Without a record of retired keys, a rotation silently strands every
     * document issued before it — the file is intact, the data is intact, and
     * nobody can open it.
     *
     * So the derivations are computed against the active key and then every
     * retired key, and the caller shows the one that MATCHES the document's
     * issue date (or shows the active one when the document is being issued
     * now). `for()` keeps returning the active password for new exports.
     *
     * Order is deliberate: index 0 is the current key, so a caller that does not
     * care about history gets today's password without thinking about rotation.
     *
     * @return list<string> display-grouped passwords
     */
    public function candidates(string $docType, int|string $subjectId): array
    {
        $out = [];

        foreach ($this->keys as $candidate) {
            $decoded = self::decodeKey($candidate);

            if ($decoded === null) {
                continue;
            }

            $out[] = self::group($this->derive($decoded, $docType, $subjectId));
        }

        return $out;
    }

    /**
     * Which candidate belongs to an ISSUE DATE.
     *
     * `$issuedAt` is when the PDF was produced. The key that was active then is
     * the one whose `pdf_key_rotated_at` is the latest date at or before it. This
     * is the only way to answer "the user downloaded this file last month, which
     * password opens it?" without storing a password per file — the whole point
     * of deriving instead of storing.
     *
     * When nothing is known about rotation history (the common case: no rotation
     * has ever happened) this returns the active password.
     */
    public function forIssuedAt(string $docType, int|string $subjectId, ?\DateTimeInterface $issuedAt = null): string
    {
        $candidates = $this->candidates($docType, $subjectId);

        if ($candidates === []) {
            // No configured key: same refusal as raw(), same message path.
            $this->raw($docType, $subjectId);
        }

        if ($issuedAt === null || count($candidates) === 1) {
            return $candidates[0];
        }

        /*
         * Select the key that was active on the issue date.
         *
         * $this->keys[0] is the active key and `rotatedAt[0]` is when it became
         * active; each subsequent entry is progressively older. Walk oldest to
         * newest and keep the last one that had already become active by then.
         */
        $chosen = $candidates[count($candidates) - 1];

        foreach ($this->rotatedAt as $index => $since) {
            if ($since !== null && $since <= $issuedAt) {
                $chosen = $candidates[$index];

                break;
            }
        }

        return $chosen;
    }

    /**
     * The password without grouping — what is actually fed to the PDF library.
     *
     * Kept separate from for() so a caller that needs the exact bytes does not
     * have to strip dashes and risk forgetting.
     */
    public function raw(string $docType, int|string $subjectId): string
    {
        $key = self::decodeKey($this->keys[0] ?? null);

        if ($key === null) {
            // Not a validation error the caller can retry: without a key there
            // is no password, and a confidential PDF without one must not exist.
            throw new PdfProtectedException(
                'کلید رمزگذاری PDF تنظیم نشده است. صدور سند محرمانه بدون رمز مجاز نیست.'
            );
        }

        /*
         * Refuse an unknown type HERE as well as in the controller.
         *
         * Defence in depth is not ceremony in this case: the whole point of
         * putting the type in the HMAC message is that a password for one
         * document cannot open another. A free-form type would let a caller
         * invent `contract/x` and derive a password that opens nothing — or,
         * worse, make the namespace ambiguous for a future type that collides
         * with an existing string.
         */
        if (! self::supports($docType)) {
            throw new PdfProtectedException('نوع سند محرمانهٔ ناشناخته: ' . $docType);
        }

        return self::derive($key, $docType, $subjectId);
    }

    /**
     * The ONE place the derivation is expressed.
     *
     * `raw()` and `candidates()` both call this. Two copies of the HMAC message
     * would be two things to keep in step, and the failure mode is silent: the
     * password shown to a user would simply not open the file, with no error
     * anywhere. That is precisely the defect this refactor closes — the route
     * and the document service disagreed about the subject id, and every test
     * still passed because it only checked the password's FORMAT.
     *
     * @param  string  $key  decoded 32 bytes
     */
    private static function derive(string $key, string $docType, int|string $subjectId): string
    {
        /*
         * The domain prefix is part of the derivation, not decoration.
         *
         * The policy document specifies
         *     "pdf:v1:<docType>:<subjectId>"
         * and this method used to build "v1:..." — the "pdf:" separator was
         * missing. Without it, the HMAC input is a bare "<version>:<type>:<id>"
         * that shares a namespace with any other v1 derivation the product
         * might add later, and a future feature that hashed "v1:contract:42"
         * for an unrelated purpose would compute the same secret.
         *
         * It was caught by reimplementing the documented formula independently
         * and comparing, which is the only check that notices: every
         * format-level check passed against the wrong message.
         *
         * Nothing persisted is invalidated by this change. Passwords are
         * derived per export and never stored, and no key rotation has
         * happened, so there is no issued document whose password depended on
         * the old message.
         */
        $message = self::DOMAIN . ':' . self::VERSION . ':' . $docType . ':' . (string) $subjectId;

        $digest = hash_hmac('sha256', $message, $key, true);

        return substr(self::base32($digest), 0, self::LENGTH);
    }

    /**
     * Decode and validate the key.
     *
     * A wrong-length key is treated as no key. Accepting a short key would
     * silently weaken every password derived from it, and the operator would
     * have no way to notice.
     */
    private static function decodeKey(?string $key): ?string
    {
        if ($key === null || trim($key) === '') {
            return null;
        }

        $decoded = base64_decode(trim($key), true);

        if ($decoded === false || strlen($decoded) !== 32) {
            return null;
        }

        return $decoded;
    }

    private static function base32(string $bytes): string
    {
        static $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            // The final chunk is padded to 5 bits with zeros rather than
            // dropped — base32 without padding is still unambiguous for our
            // fixed-length prefix, and dropping would waste entropy.
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $out .= $alphabet[bindec($chunk)];
        }

        return $out;
    }

    private static function group(string $raw): string
    {
        return implode('-', str_split($raw, self::GROUP));
    }

    /**
     * Generate a fresh key, base64-encoded. Used by `vira:pdf-key`.
     */
    public static function generateKey(): string
    {
        return base64_encode(random_bytes(32));
    }
}
