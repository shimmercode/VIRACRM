<?php

declare(strict_types=1);

namespace App\Support\Migrations;

/**
 * THE DURABLE HALF OF THE ONE-SHOT GUARANTEE — AND WHAT IT DOES NOT GUARANTEE.
 *
 * A grant key is `token:direction:nonce`. The first process to present it
 * records it here, before any SQL runs. A second process presenting the same
 * key — after a crash, after a restore, or from shell history — is refused.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * THREAT MODEL — READ THIS BEFORE TRUSTING ANYTHING BELOW
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * WHAT THIS RESISTS
 *
 *   A. ACCIDENTAL REPLAY. A grant left in shell history, a Makefile run twice,
 *      a retried CI job. This is the realistic failure and it is covered
 *      across processes, not just within one.
 *
 *   B. TWO PROCESSES AT ONCE. Both present the same nonce. `flock(LOCK_EX)`
 *      around read-modify-write serialises them on one host with a local
 *      filesystem; the second finds the line the first wrote.
 *
 *   C. CASUAL EDITING OF A SINGLE LINE. Every record carries the SHA-256 of the
 *      previous record, so changing or removing a line breaks the chain. The
 *      chain is verified on every read, and a break is fatal (LedgerIntegrityError).
 *
 *   D. DELETION OR REPLACEMENT WITH AN OLDER COPY, WHEN THE ANCHOR SURVIVES.
 *      The anchor file (see ANCHOR below) records the head hash and the record
 *      count. A ledger that is shorter than the anchor says, or whose head does
 *      not match, is refused. This is the case a plain append-only file cannot
 *      detect at all: an attacker who deletes the file removes the only witness.
 *
 * WHAT THIS DOES NOT RESIST — STATED PLAINLY
 *
 *   E. AN ATTACKER WHO CAN WRITE BOTH THE LEDGER AND THE ANCHOR. Anyone with
 *      write access to `storage/` can rewrite the chain from scratch and set the
 *      anchor to match. Nothing in a directory both files live in can prevent
 *      that; it is a property of the filesystem, not of this code.
 *
 *      The only defence that actually works against E is an append-only log on
 *      a system the migration account cannot rewrite — a remote syslog, an object
 *      store with WORM retention, a hardware token. That is an infrastructure
 *      decision this repository cannot make. It is recorded as OPEN in
 *      docs/OPEN_DECISIONS.md (`LEDGER-ANCHOR-EXTERNAL`) rather than pretended.
 *
 *   F. `flock()` ACROSS A NETWORK FILESYSTEM. On NFS, flock is advisory and
 *      unreliable across hosts. Two hosts sharing storage/ can both pass. If
 *      `storage/` is on a shared mount, case B is not covered. There is no way
 *      to detect this from inside PHP; it is documented and unavoidable.
 *
 *   G. LOST UPDATES FROM A KILLED PROCESS. If the process dies after the SQL
 *      commits but before the record is written, the grant is not recorded and
 *      could be replayed. The window is small and the write happens FIRST (before
 *      the SQL), so the more dangerous ordering — SQL committed, grant unspent —
 *      cannot happen. A crash between record and SQL wastes the grant, which is
 *      the fail-closed direction.
 *
 * WHY A FILE AND NOT A TABLE
 * --------------------------
 * A table cannot be used: migrations run against databases that may not have the
 * table yet. The first `migrate` on an empty database happens before `audit_logs`
 * exists, and `cache`/`cache_locks` are themselves created by migrations.
 * Anything the ledger depends on would have to be exempt from the ledger, which
 * puts the exemption exactly where the risk is.
 *
 * WHY THE ANCHOR IS A SEPARATE FILE AND NOT A COLUMN
 * --------------------------------------------------
 * A copy inside the ledger is not a witness to the ledger — deleting the file
 * deletes both. The anchor must live somewhere the ledger's own write path does
 * not touch, so that a missing or truncated ledger is *visible*. It is in
 * `storage/framework/` rather than `storage/logs/` for that reason: two
 * directories, both under storage, so one careless `rm storage/logs/*` does not
 * take out both.
 *
 * WHAT THE ANCHOR IS NOT
 * ----------------------
 * It is not a signature and not a secret. It detects divergence between two
 * copies; it cannot make a forged pair of files detectable. See E.
 */

final class MigrationGrantLedger
{
    /** Overridable so tests can point at a scratch file. */
    private static ?string $path = null;

    /** Tests only — the anchor follows the ledger unless overridden. */
    private static ?string $anchorPath = null;

    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * THE HIGHEST SIGNATURE VERSION THAT HAS EVER BEEN WRITTEN TO THIS LEDGER.
     *
     * Recorded in the anchor, because the anchor is the only thing an attacker
     * with write access to the ledger cannot rewrite without also rewriting the
     * witness. It is what makes the downgrade detectable.
     *
     * THE HOLE THIS CLOSES
     * --------------------
     * The anchor used to store only `count` and `head`. `head` is
     * `hmac ?? hash` — version-agnostic. So an attacker could take a v2 record,
     * delete `v` and `hmac`, write `hash = sha256(canonical)`, set the anchor's
     * head to that hash, and the ledger verified. Measured before this: accepted.
     *
     * With the version recorded, a ledger whose newest record is v1 against an
     * anchor that says `v2` is refused: the chain went backwards, and nothing
     * legitimate does that — records are only ever appended.
     */
    private const ANCHOR_VERSION_KEY = 'sig';

    /**
     * THE ANCHOR IS AUTHENTICATED (C-4 critical remediation, F4).
     *
     * The anchor used to be a plain JSON object: `count`, `head`, `ts`, `sig`. It
     * was a *copy*, not a *witness* — anyone who could rewrite the ledger could
     * rewrite the anchor to match, and the pair verified. Measured before this:
     * truncating the newest record and rebuilding the anchor consistently was
     * ACCEPTED, and the deleted grant's nonce became spendable again.
     *
     * An `mac` field, keyed from APP_KEY with its own domain-separation string,
     * makes a consistent rewrite forgery rather than a config change. Combined
     * with the `inst` field below it also refuses an anchor copied in from another
     * installation.
     *
     * `fmt` is written explicitly so "no mac" can be distinguished from "mac was
     * stripped": an anchor without `fmt` is a pre-remediation anchor and follows
     * the one-way upgrade path; an anchor WITH `fmt` and no valid mac is refused
     * permanently.
     */
    private const ANCHOR_FORMAT_KEY = 'fmt';

    private const ANCHOR_FORMAT = 3;

    private const ANCHOR_MAC_KEY = 'mac';

    /** A random per-installation identifier; makes a transplanted anchor visible. */
    private const ANCHOR_INSTALL_KEY = 'inst';

    /**
     * F8 — which installation key signed this anchor (first 8 hex of its digest).
     *
     * Without it, replacing the installation secret produces an anonymous MAC
     * failure, and the operator cannot tell "the secret was rotated" from "this
     * anchor is foreign". With it the message can say which key wrote the anchor
     * and which key this host holds, which is a sentence someone can act on.
     */
    private const ANCHOR_KID_KEY = 'kid';

    /**
     * THE MARKER IS A WITNESS, AND IT MUST BE INSPECTED AS ONE (F1).
     *
     * `v2MarkerExists()` used to be `is_file()`. A symlink to an existing file
     * reports `true` through `is_file`, and a *dangling* symlink reports `false` —
     * so replacing the marker with a dangling link made the host look like one
     * that had never written a v2 record, and the v2 -> v1 downgrade the marker
     * exists to catch went through. Measured: ACCEPTED. `lstat`-first inspection
     * closes that, and every ambiguous state is refused rather than read as
     * "absent".
     */
    private const MARKER_ABSENT = 'absent';

    /** The pre-remediation format: a file containing exactly `v2`. */
    private const MARKER_LEGACY = 'legacy';

    /** The current format: JSON carrying the installation id and its own MAC. */
    private const MARKER_SIGNED = 'signed';

    public static function path(): string
    {
        return self::$path ?? storage_path('logs/migration-grants.log');
    }

    /**
     * The witness file. Deliberately in a DIFFERENT directory from the ledger:
     * one `rm` in logs/ must not remove both halves of the evidence.
     */
    public static function anchorPath(): string
    {
        if (self::$anchorPath !== null) {
            return self::$anchorPath;
        }

        return self::$path !== null
            ? self::$path . '.anchor'
            : storage_path('framework/migration-grants.anchor');
    }

    /** Tests only — production code never calls this. */
    public static function usePath(?string $path): void
    {
        self::$path = $path;
    }

    /** Tests only. */
    public static function useAnchorPath(?string $path): void
    {
        self::$anchorPath = $path;
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * CONSUME
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * Record the key, or throw when the ledger cannot be trusted or the key is
     * already there.
     *
     * Order of operations inside the lock:
     *
     *   1. read and VERIFY the whole ledger (chain + anchor + shape);
     *   2. refuse if the key is present;
     *   3. append the record, fsync;
     *   4. update the anchor, fsync.
     *
     * A failure at any step throws before the caller reaches the SQL.
     */
    public static function consumeOnce(string $token, string $direction, string $nonce): void
    {
        /*
         * THE KEY IS CHECKED BEFORE ANYTHING IS CREATED, READ OR WRITTEN (F5.6).
         *
         * `sign()` refuses without a key, but by the time it runs the lock is
         * taken, the ledger directory may have been created, the ledger may have
         * been staged into existence and the diagnosis may already have been
         * computed. A refusal is supposed to mean "nothing happened", so the check
         * belongs at the top — before the first side effect, not before the first
         * signature.
         *
         * This ordering is also what makes the refusal idempotent: a host with no
         * key can be re-run any number of times and the filesystem is untouched
         * each time.
         */
        if (! self::canIssueSignedGrants()) {
            throw new BlockedMigrationException(
                'APP_KEY is not available: refusing to issue any migration grant. A grant is '
                . 'the durable record that an approval happened, and an unsigned one is not '
                . 'evidence — it can be forged by anyone who can write the file. No record was '
                . 'appended, no anchor was moved and no lock was taken. Set APP_KEY and run '
                . 'again. (Existing v1 records remain readable; new grants will be v2.)'
            );
        }

        $path = self::path();
        $dir  = dirname($path);

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new BlockedMigrationException(
                "grant ledger directory is not writable: {$dir}"
            );
        }

        self::restrictDirectory($dir, 'grant ledger directory', ownerOnly: false);

        /*
         * VERIFY THE ANCHOR BEFORE CREATING THE FILE.
         *
         * `c+b` creates the file when it is missing. That is correct on a fresh
         * install and catastrophic after a deletion: the act of checking whether
         * the ledger was tampered with would recreate it empty, and the next read
         * (another process, or the same one after the write) would see a
         * one-record ledger whose anchor claims N. The window is small but the
         * consequence is that the tamper is half-concealed by the detector.
         *
         * So the anchor is consulted first. If it says grants were recorded and
         * the file is gone, the command stops before `fopen` can paper over it.
         */
        if (! is_file($path)) {
            [$anchorCount] = self::readAnchor();

            if ($anchorCount > 0) {
                throw new LedgerIntegrityError(
                    "the grant ledger file is missing but the anchor records {$anchorCount} "
                    . "spent grant(s): {$path}. Refusing to recreate it — a deleted ledger is "
                    . 'how a spent nonce becomes spendable again.'
                );
            }
        }

        self::refuseSymlink($path, 'grant ledger');

        /*
         * THERE MUST BE NO INSTANT AT WHICH THE LEDGER EXISTS WORLD-READABLE.
         *
         * `fopen($path, 'c+b')` is where the file first exists, and on this runtime
         * it is created `0666`. Measured, twice:
         *
         *     fopen under umask 0022   ->  0666
         *     fopen under umask 0077   ->  0666     ← the umask is IGNORED
         *
         * So `umask(0077)` around the `fopen` — the first version of this fix — does
         * nothing here, and `chmod` afterwards necessarily leaves a window. On a
         * native filesystem the umask would apply and the window would be `0644`;
         * it would still not be zero.
         *
         * THE FIX THAT DOES NOT DEPEND ON THE RUNTIME
         * -------------------------------------------
         * Create the file somewhere else, fix its mode there, and `rename` it into
         * place. `rename` is atomic within a directory, and the destination never
         * exists at any mode — it is created by the rename with the source's mode
         * already applied. Measured on this runtime: `rename` of a 0600 file yields
         * a 0600 file.
         *
         * The staging file is created in the SAME directory as the destination, so
         * the rename cannot cross filesystems (which would make it a copy and
         * reintroduce the window).
         */
        if (! is_file($path)) {
            self::createOwnerOnlyFile($path, 'grant ledger');
        }

        /*
         * Opening an EXISTING file is not a creation, so there is no window: the
         * file already has whatever mode it has, and `restrictToOwner` below both
         * tightens it and refuses if it cannot.
         */
        $handle = @fopen($path, 'c+b');

        if ($handle === false) {
            throw new BlockedMigrationException(
                "grant ledger cannot be opened for append: {$path}"
            );
        }

        /* Re-assert on every use, not only at creation: the file may have been
         * widened since the last run. */
        self::restrictToOwner($path, 'grant ledger');

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new BlockedMigrationException(
                    "grant ledger could not be locked: {$path}"
                );
            }

            try {
                [$rows, $head] = self::readVerified($handle);

                /* Re-read the anchor's version: readVerified already proved it is
                 * consistent, and the value is needed to keep `sig` monotonic. */
                [, , $anchorSig] = self::readAnchor();

                $key = $token . ':' . $direction . ':' . $nonce;

                foreach ($rows as $row) {
                    if (($row['key'] ?? null) === $key) {
                        throw new BlockedMigrationException(
                            'grant already recorded at ' . ($row['ts'] ?? 'an unknown time')
                            . " — refusing to replay {$token}:{$direction}"
                        );
                    }
                }

                $row = [
                    'seq'    => count($rows) + 1,
                    'key'    => $key,
                    'token'  => $token,
                    'direction' => $direction,
                    'nonce'  => $nonce,
                    'event'  => 'grant_consumed',
                    'pid'    => getmypid(),
                    'ts'     => gmdate('c'),
                    'prev'   => $head,
                ];

                $row = self::sign($row);

                /* The marker goes down BEFORE the record it vouches for, so a crash
                 * between the two leaves the marker without the record — the safe
                 * direction: the host is then known to be a v2 host, which is true. */
                if (((int) ($row['v'] ?? 1)) >= 2) {
                    self::writeV2Marker();
                }

                $line = self::encode($row) . "\n";

                fseek($handle, 0, SEEK_END);
                self::writeFully($handle, $line, 'grant ledger');

                /* Persist the highest version the chain has reached, so a later
                 * downgrade is detectable even after a crash between the append and
                 * this write: the recovery path re-derives it from the chain. */
                self::writeAnchor(
                    count($rows) + 1,
                    self::signatureOf($row),
                    max($anchorSig, (int) ($row['v'] ?? 1)),
                );
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * READ + VERIFY
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * Read every row and prove the file is intact, then prove it matches the
     * anchor.
     *
     * @param  resource|null  $handle  An already-open handle (consume path) or null
     * @return array{0: list<array>, 1: string}  rows, head hash
     *
     * @throws LedgerIntegrityError
     */
    public static function readVerified($handle = null): array
    {
        /*
         * READING IS A SECURITY OPERATION TOO.
         *
         * The write path tightened permissions and the read path did not, so a
         * ledger widened to 0666 after the fact was read without comment and left
         * widened. That is a silent downgrade of the only property the mode exists
         * for: with other accounts able to write, the anchor and the chain can be
         * rewritten between two reads and the record is worthless even when each
         * individual verification passes.
         *
         * THE POLICY, ONE RULE FOR BOTH PATHS
         * -----------------------------------
         *   - symlink           → refuse, always, on read and on write;
         *   - group/other bits  → refuse on read. The write path tightens the file;
         *                          the read path cannot, because tightening a file
         *                          the caller does not own would be a silent write
         *                          to someone else's data.
         *
         * Refusing rather than tightening on read is deliberate: a read has no
         * mandate to modify the filesystem, and a chmod that fails halfway leaves a
         * state no test can describe.
         */
        if ($handle === null) {
            self::assertReadablePosture();
        }

        if ($handle !== null) {
            /* The consume path already holds an exclusive lock and an open handle. */
            rewind($handle);
            $raw = (string) stream_get_contents($handle);
        } elseif (is_file(self::path())) {
            $raw = (string) @file_get_contents(self::path());
        } else {
            $raw = '';
        }

        $rows = self::verifyChainText($raw);

        /*
         * THE ANCHOR IS CONSULTED FOR EVERY CASE, INCLUDING AN EMPTY LEDGER.
         *
         * A missing ledger and a fresh install look identical from the file alone;
         * only the anchor can tell them apart, which is the whole reason it lives
         * in a separate directory. Without the anchor, deleting the file would be
         * indistinguishable from never having written one.
         */
        [$count, $anchorHead, $anchorSig, $anchorPresent] = self::readAnchor();

        /*
         * AN UNSIGNED ANCHOR IS ONLY LEGITIMATE ON A HOST THAT HAS NEVER SIGNED
         * ANYTHING (F4).
         *
         * The first version of this fix upgraded any anchor without `fmt` by
         * re-signing it from the ledger. That turned the fix into a bypass: an
         * attacker deletes `fmt` and `mac` from the anchor, the code calls it
         * "legacy", and the code itself produces a valid MAC over the attacker's
         * count and head. Measured: ACCEPTED.
         *
         * The missing ingredient was an independent witness. The MARKER is one, and
         * it is signed. So:
         *
         *   marker SIGNED, anchor unsigned  → the host HAS signed before, therefore
         *                                     this anchor has been stripped. REFUSE.
         *   marker LEGACY, anchor unsigned  → a genuine pre-remediation pair; the
         *                                     upgrade is real, and one-time.
         *   no marker,    anchor unsigned   → a v1-only host that predates this
         *                                     build. Accept-and-upgrade once; the
         *                                     MAC is mandatory from then on.
         *
         * There is no state in which an unsigned anchor is accepted *without* being
         * upgraded, and no state in which a signed marker coexists with an unsigned
         * anchor.
         */
        if ($anchorPresent && ! self::anchorCarriesFormatMarker()) {
            if (self::v2MarkerExists()) {
                throw new LedgerIntegrityError(
                    'the anchor carries no MAC, but this host holds a v2 marker: the anchor '
                    . 'has been stripped back to the pre-remediation format. Refusing to '
                    . 're-sign it — re-signing would launder a rewritten count and head into '
                    . 'an authentic-looking witness.'
                );
            }

            /*
             * READING A LEGACY HOST MUST NOT REQUIRE A KEY (F5.3/F5.4).
             *
             * The upgrade is desirable but it is a WRITE, and a read has no mandate to
             * write. Forcing it here meant a host that predates key signing could not
             * even be inspected after its key was removed — the read failed with
             * "APP_KEY is not available, so the anchor cannot be signed", which is
             * both surprising and wrong: the caller asked what the ledger SAYS, not
             * for it to be re-signed.
             *
             * So: when the chain is v1-only and there is no key, the anchor is accepted
             * UNSIGNED for the duration of this read, and the caller is told the trust
             * level is `LEGACY_UNVERIFIED` — never `HEALTHY`. The upgrade happens on
             * the first read that has a key, or on the first append, whichever comes
             * first.
             *
             * This does NOT create a bypass. An unsigned anchor is only tolerable when
             * the chain itself is unsigned, so nothing is being upgraded in trust: a
             * v1 chain proves internal consistency with or without a signed anchor.
             * A v2 chain always carries the format marker, so this branch is not
             * reached for it — a signed chain still requires a signed anchor.
             */
            $isLegacyChainOnly = self::newestSignatureVersion($rows) < 2;

            if (! self::canIssueSignedGrants() && $isLegacyChainOnly) {
                /* No key and nothing to protect: read it as legacy and say so. The
                 * `sig`/`head`/`count` checks below still run. */
                if ($anchorSig === null) {
                    $anchorSig = 1;
                }
            } else {
                self::upgradeLegacyAnchor(
                    $count,
                    $anchorHead,
                    $anchorSig ?? max(1, self::newestSignatureVersion($rows))
                );
            }
        }

        if ($count !== count($rows)) {
            $explanation = $count < count($rows)
                ? ' The ledger is AHEAD of the anchor, which is what an interrupted write '
                    . 'leaves behind — see `php artisan vira:migration-ledger-recover`.'
                : ' The anchor is AHEAD of the ledger: a record has been REMOVED.';

            throw new LedgerIntegrityError(
                'the grant ledger has ' . count($rows) . ' record(s) but the anchor says '
                . $count . '.' . $explanation
            );
        }

        $head = $rows === [] ? self::GENESIS : self::signatureOf($rows[count($rows) - 1]);

        if ($anchorHead !== self::GENESIS && ! hash_equals($anchorHead, $head)) {
            throw new LedgerIntegrityError(
                'the ledger head does not match the anchor. The ledger is not the one that '
                . 'was last written by this class.'
            );
        }

        /*
         * THE CHAIN MAY NOT GO BACKWARDS.
         *
         * Records are only ever appended, so the newest signature version can only
         * stay the same or rise. If the anchor says the ledger reached v2 and the
         * newest record is v1, then a v2 record was replaced by a v1 one — that is
         * a downgrade, not a legacy chain.
         *
         * A genuinely legacy chain never grew past v1, so its anchor says 1 and this
         * check does not fire. That is the whole distinction the audit asked for:
         * a chain that never had a v2 record is not the same as one that lost it.
         */
        $ledgerSig = self::newestSignatureVersion($rows);

        /*
         * AN ANCHOR THAT LOST `sig` ON A HOST THAT HAS WRITTEN v2 IS TAMPERED WITH.
         *
         * The marker is the second witness: it is written once, the first time a
         * v2 record is appended, and never removed. If it is present and the anchor
         * does not say `sig: 2` or higher, the anchor is not the one this class
         * wrote.
         */
        if ($anchorSig === null) {
            if (self::v2MarkerExists()) {
                throw new LedgerIntegrityError(
                    'the anchor has lost its signature-version field, but this host has '
                    . 'written key-signed records (see ' . self::v2MarkerPath() . '). Refusing '
                    . 'to treat a tampered anchor as a legacy one.'
                );
            }

            $anchorSig = 1;   /* genuinely legacy: no marker, no field */
        }

        if ($ledgerSig < $anchorSig) {
            throw new LedgerIntegrityError(
                'the ledger has been downgraded: the anchor records that this ledger reached '
                . "signature version {$anchorSig}, but its newest record is version {$ledgerSig}. "
                . 'Records are only ever appended, so a lower version means a key-signed '
                . 'record was replaced by one without a MAC. Refusing to treat that as a '
                . 'legacy chain.'
            );
        }

        /*
         * THE MARKER RAISES THE FLOOR; IT IS NOT MERELY A TIE-BREAKER (F2).
         *
         * This is the replay hole the audit proved. The checks above compare the
         * ledger against the ANCHOR, and both files are writable by the same
         * attacker. Take a host that has genuinely written v2 (marker on disk),
         * delete the record that spent a grant, keep some other record so the file
         * stays non-empty, and write an anchor saying `count: 1, sig: 1`. Every old
         * check passes: counts agree, head agrees, ledgerSig (1) is not below
         * anchorSig (1). Measured before this: ACCEPTED, and the deleted grant's
         * nonce was spendable a second time.
         *
         * The fact the attacker cannot forge is the MARKER: it is signed, it is
         * created once, and it says this host reached v2. So when a marker is
         * present, a chain that ends in v1 is impossible on an honest host, and an
         * anchor claiming `sig: 1` is a lie regardless of what the ledger says.
         *
         * `sig` can only go UP on a marker host. This is checked against the marker
         * itself, not against the anchor, which is why rewriting the anchor to 1 does
         * not help.
         */
        /*
         * THE MARKER IS INSPECTED, NOT MERELY ENOUGH-TESTED (F1).
         *
         * `v2MarkerExists()` answers "is there a witness?" and folds every odd state
         * into `true` so the guards stay on the safe side. That is the right answer
         * for a predicate, and the wrong answer for a read: a marker that is a
         * symlink, a directory, empty, corrupt or foreign must STOP the read with a
         * message that names the problem — otherwise the ledger verifies and the
         * damaged witness is silently tolerated, which is the state the audit found.
         *
         * This call throws for every such state. It is deliberately placed before
         * the floor checks so the more specific message wins.
         */
        self::markerState();

        /*
         * A LEGACY MARKER IS UPGRADED ON THE READ PATH TOO (F1).
         *
         * `writeV2Marker()` upgrades a legacy marker, but it only runs on an APPEND.
         * A host that has stopped appending — a frozen deployment, a restored
         * backup — would otherwise keep a marker that anyone can regenerate from
         * four bytes, so "is the marker authentic?" would stay answerable only by
         * "does the file say v2?", which is not a question that needs a key.
         *
         * Upgrading it here is safe and idempotent: it turns an unauthenticated
         * witness into an authenticated one, and `writeV2Marker()` refuses if the
         * key is unavailable rather than leaving it unsigned.
         *
         * THIS IS NOT "REPAIRING THE EVIDENCE". Nothing about the ledger or the
         * anchor changes; the marker records a fact that is already true (this host
         * has written signed records) in a form that can no longer be forged.
         */
        if (self::markerState() === self::MARKER_LEGACY) {
            self::writeV2Marker();
        }

        if (self::v2MarkerExists()) {
            if ($rows === []) {
                /*
                 * A v2 host with an EMPTY ledger. Deleting every record and leaving
                 * the signed marker behind is the cheapest replay there is: the
                 * ledger looks like a fresh install and every nonce is spendable
                 * again. The marker is the only thing that remembers.
                 *
                 * This is not "the first run": a first run has no marker.
                 */
                throw new LedgerIntegrityError(
                    'this host has written key-signed records (see ' . self::v2MarkerPath()
                    . '), but the ledger is now EMPTY. Deleting the records would make every '
                    . 'spent grant spendable again, and an honest host never returns to an '
                    . 'empty ledger. Restore the ledger from a known-good copy; refusing to '
                    . 'treat an erased ledger as a fresh install.'
                );
            }

            if ($ledgerSig < 2) {
                throw new LedgerIntegrityError(
                    'this host has written key-signed records (see ' . self::v2MarkerPath()
                    . '), but the ledger now ends in an UNSIGNED record (version '
                    . "{$ledgerSig}). A v1 record carries no MAC, so it can be forged by "
                    . 'anyone who can write the file, and an honest host never steps back '
                    . 'down. Records were deleted, replaced or injected. Refusing the chain: '
                    . 'a grant that this ledger once recorded may be spendable again.'
                );
            }

            if ($anchorSig < 2) {
                throw new LedgerIntegrityError(
                    'this host has written key-signed records (see ' . self::v2MarkerPath()
                    . "), but the anchor claims signature version {$anchorSig}. The anchor is "
                    . 'not the one this class wrote — the marker says the ledger reached v2, '
                    . 'so the anchor can only claim 2 or higher.'
                );
            }
        }

        return [$rows, $head];
    }

    /**
     * Verify a ledger held in memory or on disk: chain, sequence, signature, and
     * the trailing-newline rule. Does NOT consult the anchor — `readVerified` adds
     * that on top, and repair has to be able to walk a chain whose anchor is
     * behind (see repairAnchorFromVerifiedLedger).
     *
     * @return list<array>
     */
    private static function verifyChainText(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        /*
         * A trailing newline is required. Without it the last line may be a partial
         * write from a killed process. A complete-looking line that is not
         * newline-terminated is treated as damage, not as data.
         */
        if (! str_ends_with($raw, "\n")) {
            throw new LedgerIntegrityError(
                'the grant ledger does not end with a newline, so its last record may be a '
                . 'partial write. Refusing to proceed rather than guess.'
            );
        }

        $rows = [];
        $head = self::GENESIS;
        $seq = 0;

        /* The highest version seen so far, for the monotonic-transition rule. */
        $seenVersion = 1;

        /* A v2 record has been seen: from then on no record may be v1 (F2). */
        $v2Started = false;

        foreach (explode("\n", substr($raw, 0, -1)) as $line) {
            if ($line === '') {
                continue;
            }

            $row = json_decode($line, true);

            if (! is_array($row)) {
                throw new LedgerIntegrityError(
                    'the grant ledger contains a line that is not a JSON object. Refusing to '
                    . 'proceed: the set of spent grants is unknown.'
                );
            }

            foreach (['seq', 'key', 'prev'] as $field) {
                if (! isset($row[$field])) {
                    throw new LedgerIntegrityError(
                        "grant ledger record is missing '{$field}'. The file has been altered "
                        . 'or written by something other than this class.'
                    );
                }
            }

            /*
             * THE VERSION TRANSITION IS ONE-WAY (F2).
             *
             * A v1 record carries no MAC: anyone who can write the file can forge
             * one, and forging it leaves a *valid* chain because v1 verification is
             * self-contained. So once a chain has produced a key-signed record, a v1
             * record anywhere after it is forged by construction — legitimate
             * appends never step back down, because `sign()` emits v2 whenever a key
             * exists.
             *
             * This is what closes the injection half of the replay hole: the audit
             * found a ledger whose last record had been replaced with a v1 copy of
             * itself, with a decoy v1 record kept alive so the file stayed
             * non-empty. That chain's records are individually well-formed; only the
             * transition rule rejects it.
             */
            $thisVersion = (int) ($row['v'] ?? 1);

            if ($thisVersion < 1 || $thisVersion > 2) {
                throw new LedgerIntegrityError(
                    "grant ledger record {$seq} declares an unknown signature version "
                    . "({$thisVersion}). Refusing to interpret a format this build does not know."
                );
            }

            if ($v2Started && $thisVersion < 2) {
                throw new LedgerIntegrityError(
                    'the grant ledger steps BACK DOWN to an unsigned record after a key-signed '
                    . 'one. A v1 record carries no MAC and can be forged by anyone who can '
                    . 'write the file, so a chain that contains one after a v2 record has been '
                    . 'tampered with. Refusing the whole chain.'
                );
            }

            if ($thisVersion > $seenVersion) {
                $seenVersion = $thisVersion;
            }

            if ($thisVersion >= 2) {
                $v2Started = true;
            }

            $seq++;

            if ((int) $row['seq'] !== $seq) {
                throw new LedgerIntegrityError(
                    "grant ledger sequence is broken at record {$seq} (file says "
                    . "{$row['seq']}). A record has been removed or reordered."
                );
            }

            if ($row['prev'] !== $head) {
                throw new LedgerIntegrityError(
                    "grant ledger chain is broken at record {$seq}: prev does not match the "
                    . 'previous record. A record has been altered or removed.'
                );
            }

            self::verifySignature($row, $seq);

            $head = self::signatureOf($row);
            $rows[] = $row;
        }

        return $rows;
    }

    /** Walk the on-disk chain without consulting the anchor (used by repair). */
    private static function verifyChainOnly(): array
    {
        $raw = is_file(self::path()) ? (string) @file_get_contents(self::path()) : '';

        return self::verifyChainText($raw);
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * ANCHOR
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * @return array{0: int, 1: string, 2: int, 3: bool}  count, head, sig version, anchor-present
     *
     * A CORRUPT anchor is fatal: it may be the only remaining witness, so "cannot
     * read it" must not be treated as "it said nothing".
     *
     * A MISSING anchor is reported as such rather than as "count 0". Those two
     * states are not the same and the recovery path has to tell them apart: count 0
     * with the file present is a fresh install, count 0 with the file absent is a
     * destroyed witness.
     */
    private static function readAnchor(): array
    {
        $path = self::anchorPath();

        /* lstat first: a symlinked anchor is refused before any read follows it. */
        clearstatcache(true, $path);

        if (is_link($path)) {
            throw new LedgerIntegrityError(
                "the grant ledger anchor is a symbolic link: {$path}. A witness that can "
                . 'be re-pointed is not a witness. Refusing.'
            );
        }

        if (! is_file($path)) {
            return [0, self::GENESIS, 0, false];
        }

        $raw = @file_get_contents($path);

        if ($raw === false) {
            throw new LedgerIntegrityError(
                "the grant ledger anchor exists but cannot be read: {$path}. Refusing to "
                . 'guess how many grants have been spent.'
            );
        }

        $data = json_decode($raw, true);

        if (! is_array($data) || ! isset($data['count'], $data['head'])) {
            throw new LedgerIntegrityError(
                "the grant ledger anchor is corrupt: {$path}. Refusing to proceed."
            );
        }

        /* F4: an anchor that carries a format marker MUST carry a valid MAC. An
         * anchor without a format marker is the pre-remediation format and is
         * handled by the explicit, one-way upgrade path below. */
        if (array_key_exists(self::ANCHOR_FORMAT_KEY, $data)) {
            self::verifyAnchorMac($data, $path);
        }

        /*
         * `sig` IS THE HIGHEST SIGNATURE VERSION THIS LEDGER HAS EVER REACHED.
         *
         * ABSENT `sig` IS NOT THE SAME AS `sig: 1`, AND THAT IS THE WHOLE POINT.
         *
         * Treating a missing field as version 1 was the first version of this fix,
         * and it was defeated by deleting one key: an attacker rewrote the newest
         * record as v1 and dropped `sig` from the anchor, and the guard read that
         * as "a legacy ledger that never had a v2 record". Measured: accepted.
         *
         * The anchor alone therefore cannot carry this property, because the
         * attacker can rewrite the anchor. A SEPARATE MARKER records that this host
         * has written a v2 record, in a file the attacker must also find and
         * delete, and the anchor's `sig` is checked against it.
         *
         * `null` means "the field is absent": a genuinely legacy anchor. It is
         * accepted as version 1 ONLY IF the marker file does not exist. If the
         * marker exists, this host has written v2 records and an anchor that has
         * lost `sig` has been tampered with.
         */
        $sig = array_key_exists(self::ANCHOR_VERSION_KEY, $data)
            ? (int) $data[self::ANCHOR_VERSION_KEY]
            : null;

        return [(int) $data['count'], (string) $data['head'], $sig, true];
    }

    /**
     * The canonical bytes an anchor MAC covers.
     *
     * EVERY FIELD THAT AFFECTS A SECURITY DECISION IS INCLUDED. `count`, `head`,
     * `sig` and `fmt` all feed the read path; `inst` is what tells this
     * installation's anchor from another's; `mac` is excluded because it is the
     * signature over the rest. `ts` is deliberately EXCLUDED: it is informational
     * only — no decision reads it — and including it would make every anchor written
     * by an older build with a different clock skew unverifiable for no security
     * gain.
     */
    private static function canonicalAnchor(array $data): string
    {
        $covered = [];

        foreach ([
            self::ANCHOR_FORMAT_KEY,
            self::ANCHOR_INSTALL_KEY,
            self::ANCHOR_KID_KEY,   // F8: authenticated, so it cannot be swapped to misdirect the diagnosis
            'count',
            'head',
            self::ANCHOR_VERSION_KEY,
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $covered[$field] = $data[$field];
            }
        }

        ksort($covered);

        return (string) json_encode($covered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Refuse an anchor whose MAC does not verify.
     *
     * FAIL-CLOSED ON EVERY AMBIGUITY: no key, no `mac`, wrong `mac`, wrong
     * installation, unknown format — all refused with distinct messages so the
     * operator can tell "key rotated" from "anchor forged".
     */
    private static function verifyAnchorMac(array $data, string $path): void
    {
        $format = (int) ($data[self::ANCHOR_FORMAT_KEY] ?? 0);

        if ($format !== self::ANCHOR_FORMAT) {
            throw new LedgerIntegrityError(
                "the grant ledger anchor declares an unknown format ({$format}): {$path}. "
                . 'Refusing to interpret a format this build does not know.'
            );
        }

        if (! isset($data[self::ANCHOR_MAC_KEY])) {
            throw new LedgerIntegrityError(
                "the grant ledger anchor carries a format marker but no MAC: {$path}. A "
                . 'format that should be signed and is not has been altered. Refusing.'
            );
        }

        /* F8: an anchor that carries `kid` was signed under the installation key,
         * not under APP_KEY. That is what lets a routine APP_KEY rotation leave the
         * ledger's evidence intact, and what makes a staging→production transplant
         * detectable when both hosts share the APP_KEY and the deploy path.
         *
         * The discriminator is PRESENCE OF `kid`, not "does this host have an
         * identity":
         *
         *   anchor has kid + host has identity -> F8 path
         *   anchor has kid + host has NO identity -> refused by name (below),
         *       because a host cannot verify an installation signature it does
         *       not hold, and pretending otherwise is how a stuck host becomes a
         *       silently-accepted one
         *   anchor has no kid -> legacy path, exactly as before this build.
         *       Those anchors are real evidence from real hosts; an upgrade must
         *       not invalidate them, and the next anchor write re-issues under F8.
         *
         * An attacker cannot strip `kid` to force the weaker path: `kid` is inside
         * canonicalAnchor(), so removing it changes the MAC input and the legacy
         * check then fails on `mac`.
         */
        $identity = self::installationIdentity();
        $anchorKid = (string) ($data[self::ANCHOR_KID_KEY] ?? '');

        if ($anchorKid !== '' && $identity === null) {
            throw new LedgerIntegrityError(
                "the grant ledger anchor was signed by this installation (key {$anchorKid}) but the "
                . "installation identity file is missing or invalid on this host: {$path} ("
                . (InstallationIdentity::problem() ?? 'ABSENT')
                . '). Restore storage/app/' . InstallationIdentity::ID_FILE
                . ' and ' . InstallationIdentity::SECRET_FILE . ' from backup. Refusing to '
                . 'treat a missing identity as a new installation.'
            );
        }

        if ($identity !== null && $anchorKid !== '') {
            $expected = hash_hmac('sha256', self::canonicalAnchor($data), $identity->key());

            if (! hash_equals($identity->keyId(), $anchorKid)) {
                throw new LedgerIntegrityError(
                    "the grant ledger anchor was written under installation key {$anchorKid}, but this "
                    . "host holds {$identity->keyId()}: {$path}. The installation secret was "
                    . 'replaced, or the anchor came from another installation. Refusing.'
                );
            }

            if (! hash_equals($expected, (string) $data[self::ANCHOR_MAC_KEY])) {
                throw new LedgerIntegrityError(
                    "the grant ledger anchor failed its MAC check: {$path}. It was not produced "
                    . 'by this installation, or has been altered since it was. Refusing.'
                );
            }

            return;
        }

        $key = self::subkey(self::ANCHOR_HMAC_CONTEXT);

        if ($key === null) {
            throw new LedgerIntegrityError(
                "the grant ledger anchor is key-signed but APP_KEY is not available: {$path}. "
                . 'A key that was rotated or removed makes the anchor unverifiable — which is '
                . 'not the same as verified, and must not be treated as such.'
            );
        }

        $expected = hash_hmac('sha256', self::canonicalAnchor($data), $key);

        if (! hash_equals($expected, (string) $data[self::ANCHOR_MAC_KEY])) {
            throw new LedgerIntegrityError(
                "the grant ledger anchor failed its MAC check: {$path}. It was not produced "
                . 'by this application with the configured APP_KEY: it has been altered, '
                . 'forged, or copied from another installation.'
            );
        }

        $expectedInstall = self::installationId();

        if ($expectedInstall === null) {
            throw new LedgerIntegrityError(
                "the installation identity cannot be derived (APP_KEY missing): {$path}."
            );
        }

        if (! hash_equals($expectedInstall, (string) ($data[self::ANCHOR_INSTALL_KEY] ?? ''))) {
            throw new LedgerIntegrityError(
                "the grant ledger anchor belongs to a different installation: {$path}. The "
                . 'witness was copied in from another host, or the application was moved to a '
                . 'new path without this anchor being re-issued. Refusing to accept another '
                . "installation's count as this one's."
            );
        }
    }

    /**
     * The anchor is a pre-remediation one (no `fmt`), so it cannot be
     * authenticated. Accepting it silently is exactly the hole F4 closes, so this
     * is a ONE-WAY UPGRADE: the anchor is re-signed in place from the ledger the
     * caller has ALREADY verified, and every subsequent read requires the MAC.
     *
     * REFUSED WHEN APP_KEY IS MISSING: re-signing would bind the new anchor to
     * nothing, and a later key rotation would then be indistinguishable from
     * tampering.
     */
    private static function upgradeLegacyAnchor(int $count, string $head, int $sigVersion): void
    {
        if (self::subkey(self::ANCHOR_HMAC_CONTEXT) === null) {
            throw new LedgerIntegrityError(
                'the grant ledger anchor has no MAC and APP_KEY is not available, so it '
                . 'cannot be upgraded to an authenticated anchor. Refusing to accept an '
                . 'unsigned witness while the key that would sign it is missing.'
            );
        }

        /*
         * THE MARKER GOES DOWN WITH THE UPGRADE, OR THE UPGRADE IS A NEW HOLE (F1).
         *
         * The marker is what makes "this host signs its records" a fact an attacker
         * cannot un-say. An upgrade that produces a signed anchor WITHOUT leaving
         * that fact behind is worse than no upgrade at all: the anchor looks
         * authenticated, and stripping `fmt`/`mac` a second time sends the next read
         * back down the legacy branch to be re-signed again — a free signature over
         * whatever the attacker put in the file.
         *
         * Measured before this line existed: upgrade, strip the anchor, accepted.
         *
         * A PURE v1 CHAIN GETS NO MARKER, deliberately. The marker means "this host
         * has produced a key-signed record", and writing one for a chain that has
         * none would then make the v1->v1 read path refuse itself (the marker raises
         * the floor to v2). The upgrade itself is what needs remembering, and the
         * anchor's own `fmt`/`mac` is the record of it: strip them and, with no
         * marker, the legacy branch runs — but the ledger is v1 and stays readable,
         * which is correct for a host that genuinely has signed nothing.
         */
        if ($sigVersion >= 2) {
            self::writeV2Marker();
        }

        self::writeAnchor($count, $head, $sigVersion);
    }

    /**
     * Build the signed anchor payload (F4).
     *
     * The MAC is computed over every decision-bearing field, then written into the
     * object. It is checked on every read by `verifyAnchorMac`.
     */
    private static function anchorPayload(int $count, string $head, int $sigVersion): array
    {
        $data = [
            self::ANCHOR_FORMAT_KEY  => self::ANCHOR_FORMAT,
            self::ANCHOR_INSTALL_KEY => (string) self::installationId(),
            'count' => $count,
            'head'  => $head,
            'ts'    => gmdate('c'),
            self::ANCHOR_VERSION_KEY => $sigVersion,
        ];

        $identity = self::installationIdentity();

        if ($identity !== null) {
            $data[self::ANCHOR_KID_KEY] = $identity->keyId();
            $data[self::ANCHOR_MAC_KEY] = hash_hmac('sha256', self::canonicalAnchor($data), $identity->key());

            return $data;
        }

        $key = self::subkey(self::ANCHOR_HMAC_CONTEXT);

        if ($key === null) {
            /*
             * An anchor must never be written unsigned. Without a key there is
             * nothing to sign with, and writing a plain anchor would silently
             * recreate the pre-remediation hole — and would then be refused by the
             * next read, turning a missing key into a stuck host with a *false*
             * tamper report. Refusing here says what actually happened.
             */
            throw new BlockedMigrationException(
                'APP_KEY is not available, so the grant ledger anchor cannot be signed. '
                . 'Refusing to write an unauthenticated witness. Set APP_KEY before running '
                . 'migrations.'
            );
        }

        $data[self::ANCHOR_MAC_KEY] = hash_hmac('sha256', self::canonicalAnchor($data), $key);

        return $data;
    }

    /**
     * Write the anchor atomically: temp file, fsync, rename.
     *
     * A half-written anchor would be indistinguishable from a tampered one on
     * the next read, and would fail closed against a perfectly good ledger.
     * rename() within one directory is atomic on every POSIX filesystem.
     */
    private static function writeAnchor(int $count, string $head, int $sigVersion = 1): void
    {
        $path = self::anchorPath();
        $dir  = dirname($path);

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new BlockedMigrationException(
                "grant ledger anchor directory is not writable: {$dir}"
            );
        }

        /* The anchor directory is as much a part of the evidence as the ledger
         * directory, and was the one the guard did not check: an anchor in a 0777
         * directory can be renamed over or deleted by any local account, which is
         * strictly worse than being able to append to the ledger. */
        self::restrictDirectory($dir, 'grant ledger anchor directory', ownerOnly: false);

        /* A symlinked anchor is refused before anything is written: `rename` would
         * replace the link and leave the original target untouched, so the witness
         * would silently move. */
        self::refuseSymlink($path, 'grant ledger anchor');
        self::refuseSymlink($path . '.tmp', 'grant ledger anchor temporary file');

        $payload = json_encode(
            self::anchorPayload($count, $head, $sigVersion),
            JSON_UNESCAPED_SLASHES
        );

        $tmp = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';

        /*
         * The temporary anchor is never readable by anyone else either.
         *
         * The umask is not relied on here for the same reason as the ledger: it is
         * ignored on this runtime. The window is closed by the fact that the file is
         * a STAGING file that `restrictToOwner` runs on BEFORE the data is written,
         * and it is renamed into place. See createOwnerOnlyFile for the full
         * reasoning and the measurements.
         */
        $handle = @fopen($tmp, 'xb');

        if ($handle === false) {
            throw new BlockedMigrationException(
                "grant ledger anchor cannot be written: {$tmp}"
            );
        }

        self::restrictToOwner($tmp, 'grant ledger anchor');

        try {
            self::writeFully($handle, (string) $payload, 'grant ledger anchor');
        } finally {
            fclose($handle);
        }

        if (! @rename($tmp, $path)) {
            @unlink($tmp);

            throw new BlockedMigrationException(
                "grant ledger anchor could not be committed to {$path}"
            );
        }
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * FILE PERMISSIONS
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * THE LEDGER IS OWNER-ONLY, AND ENFORCING THAT IS PART OF THE GUARD.
     *
     * MEASURED BEFORE THIS EXISTED
     * ----------------------------
     * `fopen($path, 'c+b')` creates the file with the process umask applied. In
     * this environment the umask is 0022 on a normal host and something laxer
     * under php-wasm, and the measured result was:
     *
     *     grants.log    0666     ← every local account could append to it
     *     anchor.json   0666
     *     the directory 0755
     *
     * A world-writable ledger defeats most of the threat model: any local user
     * could append a forged record, truncate the file, or rewrite both files and
     * the anchor to match. The hash chain detects accidental damage and casual
     * edits by someone who does not know the format; it cannot detect an
     * attacker who can write the bytes AND read the class.
     *
     * WHAT THIS DOES AND DOES NOT BUY
     * -------------------------------
     * With mode 0600 and a 0700 directory, "attacker with write access to the
     * ledger" in the threat model means "attacker who is already the account
     * running migrations" — i.e. the application's own user. That is a much
     * narrower threat, and it is the narrowest a file can express. It does NOT
     * defend against that account; see threat case E.
     *
     * WHY chmod IS FAIL-CLOSED HERE
     * -----------------------------
     * If the mode cannot be tightened, the ledger may be readable or writable by
     * other accounts. Refusing to spend a grant in that state is the honest
     * answer: the operation has not started yet, so nothing is half-done.
     */
    /**
     * TIGHTEN AN EXISTING DIRECTORY, OR MOVE IT TO 0700 IF WE CREATED IT.
     *
     * `mkdir($dir, 0700)` only applies at creation. A directory that already
     * exists keeps whatever mode it had — and `storage/logs` is 0755 on a default
     * install, so the ledger file ends up owner-only inside a world-readable
     * directory. That still leaks the filenames and the sizes, and on some systems
     * enables a rename race.
     *
     * WHY THIS DOES NOT ALWAYS CHMOD TO 0700
     * --------------------------------------
     * `storage/logs` may be shared with the application's own logs, and tightening
     * it to 0700 could break the web server's ability to write them. So this
     * only reports and refuses when the directory is WORLD-WRITABLE, which is the
     * condition that actually undermines the ledger. A 0755 directory holding a
     * 0600 file is acceptable: the file cannot be written by others, and that is
     * what the guarantee rests on.
     */
    private static function restrictDirectory(string $dir, string $what, bool $ownerOnly): void
    {
        clearstatcache(true, $dir);

        $mode = @fileperms($dir);

        if ($mode === false) {
            throw new BlockedMigrationException("{$what} permissions cannot be read: {$dir}");
        }

        if ($ownerOnly) {
            @chmod($dir, 0700);
            clearstatcache(true, $dir);
            $mode = @fileperms($dir) ?: $mode;
        }

        /*
         * WORLD-WRITABLE IS FATAL, WITH ONE EXCEPTION THAT IS NOT AN EXCEPTION
         * --------------------------------------------------------------------
         * `0002` means any local account can create or replace files here, which
         * would let one put a forged ledger in place of ours. Refuse.
         *
         * `/tmp` is `1777` — also world-writable, but with the sticky bit set. That
         * bit restricts deletion and rename to the file's owner, so another account
         * cannot replace OUR ledger even though it can create its own files in the
         * same directory. The semantics are different and the difference is exactly
         * the one that matters here, so the sticky bit is honoured.
         *
         * This is not a loophole: a 1777 directory is how every Unix system stores
         * temporary files, and the tests must be able to use it. A 0777 directory
         * with no sticky bit is still refused.
         */
        $worldWritable = ($mode & 0002) !== 0;
        $sticky = ($mode & 01000) !== 0;

        if ($worldWritable && ! $sticky) {
            throw new BlockedMigrationException(
                "{$what} is world-writable without the sticky bit ("
                . sprintf('%04o', $mode & 07777) . "): {$dir}. Refusing to keep the grant "
                . 'ledger where any local account can replace it.'
            );
        }
    }

    private static function restrictToOwner(string $path, string $what): void
    {
        if (! @chmod($path, 0600)) {
            throw new BlockedMigrationException(
                "{$what} could not be restricted to owner-only permissions ({$path}). "
                . 'Refusing to record a grant in a file other accounts may be able to alter.'
            );
        }

        clearstatcache(true, $path);

        $mode = @fileperms($path);

        if ($mode === false) {
            throw new BlockedMigrationException(
                "{$what} permissions cannot be read back ({$path})."
            );
        }

        /* The low 9 bits are the permission triad. 0077 must be clear: no group
         * and no other bits of any kind. Checking the readback rather than
         * trusting chmod's return value also covers a filesystem that accepts
         * the call and ignores it (FAT, some network mounts). */
        if (($mode & 0077) !== 0) {
            throw new BlockedMigrationException(
                "{$what} is not owner-only after chmod: mode " . sprintf('%04o', $mode & 07777)
                . " ({$path}). A ledger other accounts can read or write is not a record."
            );
        }
    }

    /**
     * The current permission posture, for diagnostics and for the audit report.
     *
     * @return array{ledger: ?string, anchor: ?string, ledger_dir: ?string, anchor_dir: ?string}
     */
    public static function permissions(): array
    {
        $mode = static function (string $p): ?string {
            clearstatcache(true, $p);
            $m = @fileperms($p);

            return $m === false ? null : sprintf('%04o', $m & 07777);
        };

        return [
            'ledger' => $mode(self::path()),
            'anchor' => $mode(self::anchorPath()),
            'ledger_dir' => $mode(dirname(self::path())),
            'anchor_dir' => $mode(dirname(self::anchorPath())),
        ];
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * SMALL HELPERS
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * ═══════════════════════════════════════════════════════════════════════
     * WHY PLAIN SHA-256 IS THE FALLBACK AND HMAC IS THE DEFAULT
     * ═══════════════════════════════════════════════════════════════════════
     *
     * WHAT A PLAIN HASH DOES AND DOES NOT DO
     * --------------------------------------
     * `sha256(row)` proves the row is internally consistent. Anyone who can read
     * the code — and the code is in the repository — can recompute it. So it
     * detects:
     *
     *   - accidental damage (disk, editor, interrupted write)
     *   - casual editing by someone who does not know the format
     *   - removal or reordering of a record
     *
     * It does NOT detect an attacker who rewrites the whole chain and the anchor
     * to match, because nothing in the file is secret. That was threat case E and
     * it was the one real gap left in the design.
     *
     * WHY HMAC CLOSES MOST OF THAT GAP
     * --------------------------------
     * `hmac_sha256(row, k)` where `k` is derived from `APP_KEY` cannot be
     * recomputed by someone who can write the file but cannot read the key.
     * Rewriting the chain then produces records that fail verification, so the
     * tamper is detected rather than concealed.
     *
     * THE GAP THAT REMAINS, STATED PLAINLY
     * ------------------------------------
     * An attacker with write access to `storage/` very often also has read access
     * to `.env`, which holds `APP_KEY`. Against that attacker HMAC buys nothing —
     * they derive the same key. What HMAC changes is the set of people who can
     * forge the ledger: it shrinks from "anyone with write access to storage" to
     * "anyone with write access to storage AND read access to the application
     * key". That is a real reduction and it is not a proof of immunity. Nothing
     * local can be.
     *
     * KEY DERIVATION, AND WHY THE RAW KEY NEVER APPEARS
     * -------------------------------------------------
     * The subkey is `hmac_sha256("vira:migration-ledger:v2", APP_KEY, raw=true)`.
     * The context string makes this key useless for any other purpose in the
     * application, so a ledger forgery cannot be turned into a session forgery or
     * a decryption. The raw `APP_KEY` is never written to the ledger, the anchor,
     * the audit log, an exception message or a refusal message — only a 64-char
     * hex MAC that is a one-way function of it.
     *
     * BACKWARD COMPATIBILITY — OLD RECORDS ARE NOT REWRITTEN
     * -----------------------------------------------------
     * Records written before this change have no `v` field and carry a plain
     * `hash`. They keep verifying exactly as before. New records carry `v: 2` and
     * an `hmac`. The chain links `prev` to whatever the previous record produced,
     * so a mixed chain is consistent. Nothing is migrated in place: rewriting
     * historical records would destroy the very evidence they represent.
     *
     * A missing `APP_KEY` FAILS CLOSED for anything v2: reading a v2 record
     * without the key cannot establish whether it is authentic, and "cannot
     * verify" must never read as "verified". A ledger that is entirely v1 stays
     * readable without the key, which is correct — those records never claimed
     * key-backed integrity.
     */

    /** Context string for key derivation. Changing it invalidates every v2 record. */
    private const HMAC_CONTEXT = 'vira:migration-ledger:v2';

    /**
     * A SEPARATE DERIVATION FOR THE ANCHOR (F4).
     *
     * The anchor MAC must not be computable with the same key as the record MAC.
     * If they shared a key, a record hmac could be lifted into the anchor's `mac`
     * field or vice versa, and the two structures would authenticate each other by
     * accident rather than by design. Different context strings, same root, means
     * a compromise of the anchor key does not yield the record key.
     */
    private const ANCHOR_HMAC_CONTEXT = 'vira:migration-ledger:anchor:v3';

    /** And a third for the marker (F1): it is a witness, not an anchor. */
    private const MARKER_HMAC_CONTEXT = 'vira:migration-ledger:marker:v3';

    /** Cached derived subkeys for this process. Never persisted. */
    private static array $subkeyCache = [];

    /** True once the key has been looked up, so a missing key is not re-read. */
    private static bool $subkeyResolved = false;

    /** The raw key material, cached alongside the subkeys. Never persisted. */
    private static ?string $keyMaterial = null;

    /**
     * The derived MAC key for a given domain, or null when `APP_KEY` is unavailable.
     *
     * Deliberately does not throw: the caller knows whether a missing key is
     * fatal for the record it is looking at. A v1 record does not need it.
     */
    private static function subkey(string $context = self::HMAC_CONTEXT): ?string
    {
        if (self::$subkeyResolved) {
            return self::$subkeyCache[$context] ?? null;
        }

        $appKey = null;
        $containerReady = true;

        try {
            $appKey = \Illuminate\Support\Facades\Config::get('app.key');
        } catch (\Throwable) {
            /*
             * NO CONTAINER YET — AND THAT IS NOT THE SAME AS NO KEY (F10).
             *
             * This branch used to be indistinguishable from "the key is absent":
             * both fell through to `return null`, and `$subkeyResolved` had already
             * been set to true. A process that asked the question before the
             * framework booted therefore cached "no key" for its entire lifetime.
             *
             * Measured, in exactly the order `tests/Concurrency/worker.php` runs —
             * path overrides first, `bootstrap/app.php` second:
             *
             *     before bootstrap   canIssueSignedGrants()  -> false
             *     after  bootstrap   canIssueSignedGrants()  -> false   (stale)
             *     after  forgetDerivedKey()                  -> true
             *
             * The consequence is a host that HAS a key refusing every grant, with a
             * message telling the operator to set APP_KEY — which they already did.
             * Nothing is bypassed, so this is not a security hole; it is a
             * fail-closed path that fires for the wrong reason, and a stuck host
             * whose diagnostic points at the wrong thing is a real operational bug.
             *
             * The fix is to cache only a RESOLVED answer. A miss caused by the
             * framework not being up yet leaves the cache empty, so the next caller
             * — after bootstrap — resolves again and finds the key.
             */
            $containerReady = false;
        }

        /*
         * Only a call that actually reached the configuration may be cached. The
         * `$subkeyResolved` flag means "the answer is known", not "we have asked",
         * and conflating those two is what made the stale value permanent.
         */
        if ($containerReady) {
            self::$subkeyResolved = true;
        }

        if (! is_string($appKey) || $appKey === '') {
            return null;
        }

        /*
         * `app.key` is stored as `base64:<32 bytes>`. The raw binary is the actual
         * key material; using the base64 text as the HMAC key would work but would
         * tie the MAC to the encoding rather than the key, so a re-encoded
         * .env (same key, different base64 wrapping) would invalidate every
         * record for no reason.
         */
        $material = str_starts_with($appKey, 'base64:')
            ? (string) base64_decode(substr($appKey, 7), true)
            : $appKey;

        if ($material === '') {
            return null;
        }

        self::$keyMaterial = $material;

        /* Derive every domain eagerly so a later call cannot be surprised by the
         * resolution flag being set with a partial cache. */
        foreach ([self::HMAC_CONTEXT, self::ANCHOR_HMAC_CONTEXT, self::MARKER_HMAC_CONTEXT] as $ctx) {
            self::$subkeyCache[$ctx] = hash_hmac('sha256', $ctx, $material, true);
        }

        return self::$subkeyCache[$context] ?? null;
    }

    /** Tests only: forget the cached key so a changed APP_KEY is picked up. */
    public static function forgetDerivedKey(): void
    {
        self::$subkeyCache = [];
        self::$subkeyResolved = false;
        self::$keyMaterial = null;
        self::$installId = null;
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * INSTALLATION IDENTITY (F4)
     * ═══════════════════════════════════════════════════════════════════════
     * An anchor copied from another installation has a perfectly valid MAC — its
     * own installation's MAC. Without an identity in the payload, restoring the
     * wrong anchor, or transplanting one from a staging host that shares the
     * APP_KEY, would verify here.
     *
     * `inst` is DERIVED, not stored: it is an HMAC of the application's
     * `base_path()`. That means it needs no new file, no new env var, and no
     * migration; it changes when the code is deployed to a different path, which
     * is the coarse but honest notion of "different installation" available
     * without a persistent identity store.
     *
     * WHAT THIS DOES NOT DO
     * ---------------------
     * Two installations sharing an APP_KEY *and* the same absolute path are
     * indistinguishable here. That is a real limitation and it is recorded, not
     * hidden: a per-installation secret would close it, and adding a new secret is
     * an owner decision (OD-C4-12).
     */
    private static ?string $installId = null;

    /**
     * Override injected by tests. `InstallationIdentity` caches its own read, so
     * the ledger does NOT cache a second copy: two caches over one file is how a
     * host ends up with a ledger that believes something different from the class
     * that owns the value. That bug was real — a test set the identity directory,
     * the ledger kept the null it had cached earlier, and every anchor silently
     * fell back to the legacy path.
     */
    private static ?InstallationIdentity $identityOverride = null;

    private static bool $hasIdentityOverride = false;

    /**
     * The installation identity used for the anchor, or null if this host has none.
     *
     * F8 CLOSED. This used to be HMAC(APP_KEY subkey, "install:" + base_path()),
     * which had two defects at once: it moved when APP_KEY rotated (so the name of
     * the installation changed during routine key hygiene), and two hosts sharing
     * a key and a deploy path were indistinguishable — the staging→production
     * anchor transplant was undetectable in the ordinary configuration.
     *
     * The name now comes from `storage/app/.vira-install-id`, created once by an
     * explicit command, and never derived from the key. A host with no identity
     * returns null — and every caller must handle that, because "no identity" and
     * "some identity" are different facts and conflating them is how a deleted
     * witness becomes a fresh installation.
     */
    private static function installationIdentity(): ?InstallationIdentity
    {
        if (self::$hasIdentityOverride) {
            return self::$identityOverride;
        }

        return InstallationIdentity::load();
    }

    /**
     * Tests: force a value (or force "no identity") without touching the disk.
     * Passing null means "pretend there is none", which is different from
     * clearing the override — hence the separate flag.
     */
    public static function overrideIdentityForTests(?InstallationIdentity $identity): void
    {
        self::$hasIdentityOverride = true;
        self::$identityOverride = $identity;
    }

    /** Drop the override and let the filesystem answer again. */
    public static function clearIdentityOverrideForTests(): void
    {
        self::$hasIdentityOverride = false;
        self::$identityOverride = null;
    }

    /**
     * The installation id written into NEW anchors: the F8 identity when this host
     * has one, otherwise the legacy derivation.
     */
    private static function installationId(): ?string
    {
        if (self::$installId !== null) {
            return self::$installId;
        }

        $identity = self::installationIdentity();

        if ($identity !== null) {
            return self::$installId = $identity->id();
        }

        return self::$installId = self::legacyInstallationId();
    }

    /**
     * THE PRE-F8 DERIVATION, KEPT ONLY SO EXISTING INSTALLATIONS DO NOT BREAK.
     *
     * HMAC(APP_KEY subkey, "install:" + base_path()) is the value every anchor
     * written before this build carries in `inst`. An upgrade that changed how
     * `inst` is computed WITHOUT keeping this path would make every existing
     * anchor unverifiable — a stuck host, on upgrade, for everyone. So the old
     * derivation stays, used for reading old anchors and for hosts that have not
     * run `vira:install-identity --generate` yet.
     *
     * It is not used for anything new on a host that HAS an identity: new anchors
     * carry `kid`, so the F8 branch is taken and this never runs.
     */
    private static function legacyInstallationId(): ?string
    {
        $material = self::subkey(self::ANCHOR_HMAC_CONTEXT);

        if ($material === null) {
            return null;
        }

        $base = '';

        try {
            $base = (string) base_path();
        } catch (\Throwable) {
            $base = (string) getcwd();
        }

        return hash_hmac('sha256', 'install:' . $base, $material);
    }

    /** Tests only: pretend the application lives somewhere else, for transplant tests. */
    public static function overrideInstallationIdForTests(?string $id): void
    {
        self::$installId = $id;
    }

    /**
     * The canonical bytes a record is signed over.
     *
     * Keys sorted, `hash` and `hmac` excluded, so re-encoding by any JSON
     * implementation gives the same bytes. This is the one function whose output
     * must never change without a version bump.
     */
    private static function canonical(array $row): string
    {
        unset($row['hash'], $row['hmac']);

        ksort($row);

        return (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Sign a new record. REQUIRES a key — there is no unsigned path (F5).
     *
     * THE HOLE THIS CLOSES
     * --------------------
     * This used to fall back to `v: 1` + a plain SHA-256 when APP_KEY was absent,
     * on the reasoning that refusing outright would make the first migration on a
     * host without a written `.env` impossible. Measured, that reasoning produced a
     * worse outcome than the problem it avoided:
     *
     *   - a missing APP_KEY silently produced an UNFORGEABLE-BY-ACCIDENT record —
     *     anyone who could write the file could add, edit or delete one and the
     *     chain would still verify, because a v1 record needs no secret;
     *   - the ledger then *looked* like a legitimate legacy chain, so the
     *     `LEGACY_UNVERIFIED` state was reached by a host that had merely lost its
     *     key, not by one that predated signing;
     *   - and a host that had signed before, then lost its key, could not append at
     *     all — so the fallback did not even solve the case it existed for.
     *
     * "The .env is not written yet" is a deployment error. It is loud, it is
     * fixable in seconds by setting APP_KEY, and it must not be absorbed by
     * downgrading the evidence. Fail closed.
     *
     * v1 RECORDS ARE STILL READABLE — see verifySignature(). The distinction is
     * between *reading history* (must keep working, or every legacy install is
     * bricked) and *writing a new authorisation* (must never be unsigned).
     */
    private static function sign(array $row): array
    {
        $key = self::subkey();

        if ($key === null) {
            throw new BlockedMigrationException(
                'APP_KEY is not available, so a migration grant cannot be signed. Refusing to '
                . 'issue an unsigned (v1) grant: a v1 record carries no MAC and can be forged '
                . 'by anyone who can write the ledger, so it is not evidence that a grant was '
                . 'authorised. Set APP_KEY and run the command again. If this host genuinely '
                . 'predates key signing, its existing v1 records stay readable — but new grants '
                . 'will be v2.'
            );
        }

        $row['v'] = 2;
        $row['hmac'] = hash_hmac('sha256', self::canonical($row), $key);

        return $row;
    }

    /**
     * True when this process can sign a grant.
     *
     * Exposed so a command can refuse BEFORE it starts work, rather than after it
     * has already changed something. `consumeOnce` still checks on its own — this
     * is an early, legible answer, not a replacement for the guard.
     */
    public static function canIssueSignedGrants(): bool
    {
        return self::subkey() !== null;
    }

    /**
     * Verify one record against its own signature. Throws on mismatch.
     *
     * The two failure modes are kept distinct in the message because they call
     * for different operator action: a v1 mismatch means the file was damaged, a
     * v2 mismatch means either damage or forgery, and a v2 record with no key
     * means the key was rotated or removed.
     */
    private static function verifySignature(array $row, int $seq): void
    {
        $version = (int) ($row['v'] ?? 1);

        if ($version === 2) {
            if (! isset($row['hmac'])) {
                throw new LedgerIntegrityError(
                    "grant ledger record {$seq} claims version 2 but carries no MAC. "
                    . 'The record has been altered.'
                );
            }

            $key = self::subkey();

            if ($key === null) {
                throw new LedgerIntegrityError(
                    "grant ledger record {$seq} is key-signed but APP_KEY is not available, "
                    . 'so its authenticity cannot be established. A key that was rotated or '
                    . 'removed makes every v2 record unverifiable — which is not the same as '
                    . 'verified, and must not be treated as such.'
                );
            }

            $expected = hash_hmac('sha256', self::canonical($row), $key);

            if (! hash_equals($expected, (string) $row['hmac'])) {
                throw new LedgerIntegrityError(
                    "grant ledger record {$seq} failed its MAC check. The record was not "
                    . 'produced by this application with the configured APP_KEY: it has been '
                    . 'altered, or forged.'
                );
            }

            return;
        }

        if ($version !== 1) {
            throw new LedgerIntegrityError(
                "grant ledger record {$seq} declares an unknown signature version "
                . "({$version}). Refusing to interpret a format this build does not know."
            );
        }

        /*
         * v1 — READABLE, AND EXPLICITLY NOT TRUSTED (F5.4).
         *
         * A v1 record is self-hashed with SHA-256 and no key. That proves the file
         * is internally consistent; it proves NOTHING about who wrote it, because
         * anyone who can write the file can compute the same hash. This branch
         * therefore keeps legacy installs readable without ever reporting them as
         * verified: `readVerified` returns them only alongside the
         * `LEGACY_UNVERIFIED` state, and `diagnose` names it.
         *
         * No new v1 record can be produced — `sign()` refuses without a key — so
         * this branch exists strictly to read history.
         */
        if (! isset($row['hash'])) {
            throw new LedgerIntegrityError(
                "grant ledger record {$seq} has no signature at all. The file has been "
                . 'altered or written by something other than this class.'
            );
        }

        $expected = hash('sha256', self::canonical($row));

        if (! hash_equals($expected, (string) $row['hash'])) {
            throw new LedgerIntegrityError(
                "grant ledger record {$seq} has been modified: its hash does not match "
                . 'its contents.'
            );
        }
    }

    /**
     * Refuse to read a ledger or anchor that any other account can reach.
     *
     * Runs on every read that is not already inside the consume path (which has
     * just chmod'd the file itself, so the posture is already proven).
     *
     * A MISSING FILE IS NOT AN UNSAFE FILE. A fresh install has neither file and
     * must keep working, so absence is allowed here and caught by the anchor logic
     * — the point of this method is the MODE of a file that exists.
     */
    private static function assertReadablePosture(): void
    {
        $ledger = self::path();
        $anchor = self::anchorPath();

        self::refuseSymlink($ledger, 'grant ledger');
        self::refuseSymlink($anchor, 'grant ledger anchor');

        foreach ([$ledger => 'grant ledger', $anchor => 'grant ledger anchor'] as $path => $what) {
            if (! is_file($path)) {
                continue;
            }

            clearstatcache(true, $path);

            $mode = @fileperms($path);

            if ($mode === false) {
                throw new LedgerIntegrityError(
                    "{$what} permissions cannot be read: {$path}. Refusing to trust a file "
                    . 'whose exposure cannot be established.'
                );
            }

            if (($mode & 0077) !== 0) {
                throw new LedgerIntegrityError(
                    "{$what} is readable or writable by accounts other than its owner "
                    . '(mode ' . sprintf('%04o', $mode & 07777) . "): {$path}. The record cannot be "
                    . 'trusted while another account can rewrite it between reads. Run the '
                    . 'migration from a shell that owns the file, or chmod 0600 it.'
                );
            }
        }
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * THE v2 MARKER — A SECOND WITNESS FOR THE SIGNATURE VERSION
     * ═══════════════════════════════════════════════════════════════════════
     * The anchor's `sig` field alone is not enough: an attacker who rewrites the
     * ledger can also rewrite the anchor, and then `sig` is whatever they say.
     *
     * So the first time a v2 record is appended, a marker file is created next to
     * the anchor. It holds no secret and no count — its EXISTENCE is the fact. Once
     * it exists, an anchor without `sig` is refused, and a ledger whose newest
     * record is v1 is refused.
     *
     * WHAT AN ATTACKER MUST NOW DO
     * ----------------------------
     * Delete the ledger, delete the anchor, delete the marker, and rebuild all
     * three consistently. That is the threat-E case documented in the class
     * docblock — deletion of every witness — and it is NOT solved here. What is
     * solved is the cheaper attack: rewriting the record and editing one field.
     *
     * WHY A SEPARATE FILE AND NOT A FIELD IN THE ANCHOR
     * -------------------------------------------------
     * Because the anchor is rewritten on every append, and a rewrite is an
     * opportunity to drop a field. The marker is written ONCE, with `'x'` mode, so
     * a later append cannot silently re-create or re-derive it.
     *
     * WHERE IT LIVES, AND WHY NOT BESIDE THE ANCHOR
     * ---------------------------------------------
     * The first version put it next to the anchor, on the reasoning that both are
     * witnesses and belong together. That was wrong for a practical reason the
     * tests caught immediately: the anchor path is overridden independently of the
     * ledger path (a test or tool may point the ledger at a scratch directory and
     * leave the anchor at the default), and the marker then lands in a directory
     * that may not exist or may not be writable — refusing a grant that has
     * nothing wrong with it.
     *
     * The ledger's own directory is the right home: the marker is written at the
     * moment a ledger record is appended, so that directory is by definition
     * writable at that moment, and it moves with the ledger when the path is
     * overridden. Fewer states, fewer surprises.
     */
    private static function v2MarkerPath(): string
    {
        /*
         * DERIVED FROM THE LEDGER PATH, ALWAYS (F1).
         *
         * The marker is a statement about the ledger it sits beside, so it must
         * resolve from that ledger and from nothing else. It must NOT be overridable
         * independently: a marker path that could diverge from the ledger path would
         * let a test (or a misconfiguration) point the ledger at a scratch directory
         * while reading the production marker — mixing two environments' evidence and
         * answering a question about one file using a fact about another.
         *
         * There is deliberately no `useMarkerPath()`. The single derivation below is
         * the whole rule: `dirname(ledger) . '/migration-grants.v2'`.
         */
        return dirname(self::path()) . '/migration-grants.v2';
    }

    /**
     * INSPECT THE MARKER WITHOUT FOLLOWING IT (F1).
     *
     * Returns one of the `MARKER_*` constants, or throws. Everything ambiguous
     * throws: this method's job is to say what the file IS, and a `null`-ish answer
     * that callers fold into "no marker" is exactly the bug being fixed.
     *
     *   absent    → nothing at that path (lstat fails)
     *   legacy    → the pre-remediation format: a regular file reading `v2`
     *   signed    → the current format: JSON with `inst` and a valid `mac`
     *
     * REFUSED: symlink (dangling or not), directory, FIFO/socket, empty file,
     * unparseable file, file whose MAC is wrong, file belonging to another
     * installation. A marker that has been *changed* is not a marker that is
     * *missing*, and conflating the two is what let the downgrade through.
     */
    private static function markerState(): string
    {
        $path = self::v2MarkerPath();

        clearstatcache(true, $path);

        /*
         * lstat FIRST, BEFORE is_file / file_get_contents / fopen.
         *
         * This ordering is the fix. `is_file()` follows links, so it returns TRUE
         * for a symlink to an existing file and FALSE for a symlink to nothing —
         * meaning the old `if (is_file($path)) { return; }` guard both (a) never
         * reached `refuseSymlink` for a live link, and (b) treated a dangling link
         * as "no marker". Measured: after replacing the marker with a dangling
         * symlink, a v2→v1 downgrade was ACCEPTED.
         */
        if (is_link($path)) {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker is a symbolic link: {$path}. The marker is a "
                . 'witness; a witness that can be re-pointed at will is not one. Refusing — '
                . 'a symlinked marker is never a legitimate state, dangling or not.'
            );
        }

        if (! file_exists($path)) {
            return self::MARKER_ABSENT;
        }

        if (is_dir($path)) {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker is a directory: {$path}. It is not a witness in "
                . 'any form this class wrote. Refusing.'
            );
        }

        if (! is_file($path)) {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker is not a regular file: {$path}. Refusing to "
                . 'interpret an entry this class never creates.'
            );
        }

        $raw = @file_get_contents($path);

        if ($raw === false) {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker exists but cannot be read: {$path}. A witness "
                . 'whose contents cannot be established is not evidence of absence.'
            );
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker is empty: {$path}. An empty marker is a damaged "
                . 'witness — it neither records a version nor denies one. Refusing.'
            );
        }

        if ($trimmed === 'v2') {
            return self::MARKER_LEGACY;
        }

        $data = json_decode($trimmed, true);

        if (! is_array($data)) {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker is corrupt: {$path}. Its content is neither the "
                . 'legacy marker nor a signed one. Refusing to guess what it witnessed.'
            );
        }

        if ((int) ($data[self::ANCHOR_FORMAT_KEY] ?? 0) !== self::ANCHOR_FORMAT) {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker declares an unknown format: {$path}. Refusing to "
                . 'interpret a format this build does not know.'
            );
        }

        $key = self::subkey(self::MARKER_HMAC_CONTEXT);

        if ($key === null) {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker is signed but APP_KEY is not available: {$path}. "
                . 'Its authenticity cannot be established, and "cannot verify" is not '
                . '"verified".'
            );
        }

        $mac = (string) ($data[self::ANCHOR_MAC_KEY] ?? '');

        $covered = [];

        foreach ([self::ANCHOR_FORMAT_KEY, self::ANCHOR_INSTALL_KEY, 'v'] as $field) {
            if (array_key_exists($field, $data)) {
                $covered[$field] = $data[$field];
            }
        }

        ksort($covered);

        $expected = hash_hmac(
            'sha256',
            (string) json_encode($covered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $key
        );

        if (! hash_equals($expected, $mac)) {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker failed its MAC check: {$path}. It has been "
                . 'altered or forged. Refusing to read a tampered witness.'
            );
        }

        if (! hash_equals((string) self::installationId(), (string) ($data[self::ANCHOR_INSTALL_KEY] ?? ''))) {
            throw new LedgerIntegrityError(
                "the grant ledger v2 marker belongs to a different installation: {$path}. "
                . 'Refusing to inherit another environment\'s claim that this host is v2.'
            );
        }

        return self::MARKER_SIGNED;
    }

    /** True when a marker is present in ANY recognised form. Never throws. */
    private static function v2MarkerExists(): bool
    {
        try {
            return self::markerState() !== self::MARKER_ABSENT;
        } catch (LedgerIntegrityError) {
            /*
             * A marker that exists but is unreadable, tampered with or foreign is
             * STILL A MARKER for the purpose of this predicate: the safe reading is
             * "this host has written v2", which makes every guard strictly *more*
             * suspicious. Returning false here would be the fail-open direction.
             */
            clearstatcache(true, self::v2MarkerPath());

            return file_exists(self::v2MarkerPath()) || is_link(self::v2MarkerPath());
        }
    }

    /** True when the on-disk anchor carries an explicit `sig` field. */
    private static function anchorCarriesSigVersion(): bool
    {
        $raw = @file_get_contents(self::anchorPath());

        if ($raw === false) {
            return false;
        }

        $data = json_decode($raw, true);

        return is_array($data) && array_key_exists(self::ANCHOR_VERSION_KEY, $data);
    }

    /** True when the anchor is in the post-F4 signed format. */
    private static function anchorCarriesFormatMarker(): bool
    {
        $raw = @file_get_contents(self::anchorPath());

        if ($raw === false) {
            return false;
        }

        $data = json_decode($raw, true);

        return is_array($data) && array_key_exists(self::ANCHOR_FORMAT_KEY, $data);
    }

    /**
     * Record that this host has written a key-signed record. Idempotent, and never
     * removes or replaces the marker.
     *
     * ATOMIC: `'xb'` is O_CREAT|O_EXCL, so exactly one writer creates it and two
     * processes cannot disagree about what it says. A pre-existing marker in ANY
     * form is validated rather than overwritten — a legacy marker is upgraded once,
     * in place, under the same exclusive create discipline.
     */
    private static function writeV2Marker(): void
    {
        $state = self::markerState();

        if ($state === self::MARKER_SIGNED) {
            return;
        }

        $path = self::v2MarkerPath();

        $key = self::subkey(self::MARKER_HMAC_CONTEXT);

        if ($key === null) {
            throw new BlockedMigrationException(
                'APP_KEY is not available, so the grant ledger v2 marker cannot be signed. '
                . 'Refusing to write an unauthenticated witness.'
            );
        }

        $fresh = self::markerPayload();

        if ($state === self::MARKER_LEGACY) {
            /*
             * Upgrade the legacy marker in place. `rename` over a regular file is
             * atomic, and the source is a staging file created 0600 before any data
             * is written — the same discipline as the anchor.
             */
            self::replaceAtomically($path, (string) json_encode($fresh, JSON_UNESCAPED_SLASHES), 'grant ledger v2 marker');

            return;
        }

        self::createExclusively($path, (string) json_encode($fresh, JSON_UNESCAPED_SLASHES), 'grant ledger v2 marker');
    }

    /** The signed marker payload. Holds no count and no head: its EXISTENCE is the fact. */
    private static function markerPayload(): array
    {
        $data = [
            self::ANCHOR_FORMAT_KEY  => self::ANCHOR_FORMAT,
            self::ANCHOR_INSTALL_KEY => (string) self::installationId(),
            'v' => 2,
            'ts' => gmdate('c'),
        ];

        $covered = [];

        foreach ([self::ANCHOR_FORMAT_KEY, self::ANCHOR_INSTALL_KEY, 'v'] as $field) {
            $covered[$field] = $data[$field];
        }

        ksort($covered);

        $key = (string) self::subkey(self::MARKER_HMAC_CONTEXT);

        $data[self::ANCHOR_MAC_KEY] = hash_hmac(
            'sha256',
            (string) json_encode($covered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $key
        );

        return $data;
    }

    /**
     * Create a file only if it does not exist, 0600 from the first instant.
     *
     * `'xb'` is the exclusive create. The mode is fixed with `restrictToOwner`
     * immediately after, then re-asserted after the write — the umask is ignored on
     * this runtime, so the file must never be trusted to be private on its own.
     */
    private static function createExclusively(string $path, string $payload, string $what): void
    {
        self::refuseSymlink($path, $what);

        $handle = @fopen($path, 'xb');

        if ($handle === false) {
            /* Lost the race. Re-inspect rather than assume: a valid signed marker
             * created by the winner is fine; anything else is not. */
            if (self::markerState() === self::MARKER_SIGNED) {
                return;
            }

            throw new BlockedMigrationException(
                "{$what} cannot be created: {$path}. Refusing to append a key-signed record "
                . 'without the witness that this host has one.'
            );
        }

        try {
            self::restrictToOwner($path, $what);
            self::writeFully($handle, $payload . "\n", $what);
        } finally {
            fclose($handle);
        }

        self::restrictToOwner($path, $what);
    }

    /** Write `$payload` to `$path` via a 0600 staging file and an atomic rename. */
    private static function replaceAtomically(string $path, string $payload, string $what): void
    {
        $dir = dirname($path);

        $staging = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.new';

        self::refuseSymlink($staging, "{$what} staging file");

        $handle = @fopen($staging, 'xb');

        if ($handle === false) {
            throw new BlockedMigrationException("{$what} cannot be staged: {$staging}");
        }

        try {
            self::restrictToOwner($staging, $what);
            self::writeFully($handle, $payload . "\n", $what);
        } finally {
            fclose($handle);
        }

        self::restrictToOwner($staging, $what);

        if (! @rename($staging, $path)) {
            @unlink($staging);

            throw new BlockedMigrationException("{$what} could not be moved into place: {$path}");
        }

        self::restrictToOwner($path, $what);
    }

    /**
     * The NEWEST record's signature version; 0 for an empty ledger.
     *
     * WHY THE LAST RECORD AND NOT THE MAXIMUM
     * ---------------------------------------
     * The first version of this returned the maximum across the chain, and it let
     * the injection attack through: a ledger of `v2, v2, v1(forged)` still had a
     * maximum of 2, which matched an anchor saying 2, and verified. Measured:
     * accepted.
     *
     * What the anchor records is the version the chain reached at its END — the
     * head. Records are only appended, so the sequence can never step down; if the
     * newest record is a version lower than the anchor's, the newest records were
     * replaced or new ones were forged without a MAC. Comparing the head catches
     * both; the maximum catches neither once any earlier record is v2.
     */
    private static function newestSignatureVersion(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        return (int) ($rows[count($rows) - 1]['v'] ?? 1);
    }

    /**
     * Create a file that is owner-only from the instant it exists, whatever the
     * runtime does with umask.
     *
     * The staging file lives in the same directory as the destination so the rename
     * cannot cross a filesystem boundary; a cross-device rename becomes a copy and
     * the copy would be created with the umask mode, reintroducing the very window
     * this exists to close.
     *
     * `rename` over an existing path would silently replace the target, so the
     * destination is checked first and the caller is expected to have established
     * that it does not exist. `rename` is still used rather than `link` + `unlink`
     * because it is atomic and is not affected by the sticky bit.
     */
    private static function createOwnerOnlyFile(string $path, string $what): void
    {
        $dir = dirname($path);
        $staging = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.new';

        self::refuseSymlink($staging, "{$what} staging file");

        $handle = @fopen($staging, 'xb');

        if ($handle === false) {
            throw new BlockedMigrationException(
                "{$what} cannot be staged for creation: {$staging}"
            );
        }

        fclose($handle);

        /* Tighten BEFORE the rename, so the destination is never seen at any other
         * mode. `restrictToOwner` re-reads the mode and throws if it cannot reach
         * 0600 — a staging file that cannot be protected must not become the ledger. */
        self::restrictToOwner($staging, $what);

        if (! @rename($staging, $path)) {
            @unlink($staging);

            throw new BlockedMigrationException(
                "{$what} could not be moved into place: {$path}"
            );
        }

        /* Re-assert on the destination: the rename preserves the mode, but the
         * assertion costs one syscall and makes the property local to this method. */
        self::restrictToOwner($path, $what);
    }

    /**
     * REFUSE A SYMLINK BEFORE TOUCHING IT.
     *
     * `chmod`, `fopen` and `rename` all act on the *target* of a symlink, not on
     * the link. So a symlinked ledger path means:
     *
     *   - `chmod($path, 0600)` silently re-modes whatever the link points at,
     *     which may be a file the operator never meant to change;
     *   - records are appended through the link to an attacker-chosen file;
     *   - `rename($tmp, $path)` replaces the link, leaving the old target intact,
     *     so the witness moves without any error.
     *
     * None of those is a legitimate configuration. A ledger is a fixed file in a
     * directory the application owns; it is never a link.
     *
     * WHAT THIS DOES NOT DO
     * ---------------------
     * `is_link()` is a separate `lstat` from the `fopen` that follows, so a
     * determined attacker who can write the directory could swap a regular file
     * for a link between the two calls. PHP has no `O_NOFOLLOW` in `fopen`, so
     * that race cannot be closed from here. The mitigation is the directory mode:
     * a 0700 directory the attacker cannot write makes the swap impossible, which
     * is why `restrictDirectory` runs first. Documented rather than claimed.
     */
    private static function refuseSymlink(string $path, string $what): void
    {
        clearstatcache(true, $path);

        if (is_link($path)) {
            throw new BlockedMigrationException(
                "{$what} is a symbolic link: {$path}. A ledger or anchor must be a regular "
                . 'file — otherwise chmod, append and rename all act on a target nobody '
                . 'chose. Refusing.'
            );
        }
    }

    /** The signature field a record exposes, whichever version produced it. */
    private static function signatureOf(array $row): string
    {
        return (string) ($row['hmac'] ?? $row['hash'] ?? '');
    }

    private static function encode(array $row): string
    {
        return (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param resource $handle */
    private static function writeFully($handle, string $data, string $what): void
    {
        $written = fwrite($handle, $data);

        if ($written === false || $written !== strlen($data)) {
            throw new BlockedMigrationException(
                "{$what} write was incomplete — refusing the grant"
            );
        }

        if (! fflush($handle)) {
            throw new BlockedMigrationException(
                "{$what} flush failed — refusing the grant"
            );
        }

        if (function_exists('fsync')) {
            @fsync($handle);
        }
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * QUERIES
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * True when this exact key is already recorded.
     *
     * Verifies the chain first: "not found" from a damaged ledger is not an
     * answer, and returning false would be exactly the wrong one.
     */
    public static function has(string $token, string $direction, string $nonce): bool
    {
        [$rows] = self::readVerified();
        $key = $token . ':' . $direction . ':' . $nonce;

        foreach ($rows as $row) {
            if (($row['key'] ?? null) === $key) {
                return true;
            }
        }

        return false;
    }

    /** All recorded entries, oldest first, after verification. */
    public static function entries(): array
    {
        [$rows] = self::readVerified();

        return $rows;
    }

    /**
     * True when the ledger and anchor are consistent.
     *
     * A thin wrapper so a caller can ask the question without catching an
     * exception, and so a test can state "a fresh install is acceptable" as an
     * assertion rather than as the absence of a throw.
     */
    public static function integrityCheckPasses(): bool
    {
        try {
            self::readVerified();

            return true;
        } catch (LedgerIntegrityError) {
            return false;
        }
    }


    /* ═══════════════════════════════════════════════════════════════════════
     * CRASH RECOVERY — DIAGNOSIS FIRST, REPAIR ONLY ON EXPLICIT REQUEST
     * ═══════════════════════════════════════════════════════════════════════
     *
     * THE STATE THIS ADDRESSES
     * ------------------------
     * `consumeOnce` appends the record, then writes the anchor. A process killed
     * between those two steps leaves a ledger with N records and an anchor saying
     * N-1. That is not tampering — it is what an interrupted write looks like —
     * and `readVerified` refuses it, correctly, because on its own it cannot tell
     * the two apart.
     *
     * WHAT WAS WRONG WITHOUT THIS
     * ---------------------------
     * The refusal was permanent and there was no supported way forward, so a single
     * crash during a deploy locked the host out of every future migration. The only
     * escape was deleting the ledger — the exact tamper this design detects.
     * Fail-closed had become fail-stuck: safe, and unusable.
     *
     * THE RULE
     * --------
     * Repair is allowed in exactly ONE direction: the ledger may hold MORE
     * verified, correctly chained and correctly signed records than the anchor
     * says. It may never hold fewer. "Anchor ahead" means a record was written and
     * has disappeared, which is deletion, and deletion is never repaired.
     *
     * Every record is verified (chain + sequence + MAC) before the anchor moves, so
     * a forged record cannot be laundered by running the repair.
     *
     * This never runs on its own. A system that quietly repairs its own evidence
     * cannot be used as evidence. An operator runs
     * `php artisan vira:migration-ledger-recover --force` and reads what it says.
     */

    /**
     * Describe the state of the ledger WITHOUT changing anything (F3).
     *
     * WHY THIS WAS REWRITTEN
     * ----------------------
     * It used to count lines. A ledger whose newest record had a broken MAC came
     * back as `ok`, and the command printed "the ledger and the anchor agree" and
     * exited 0 — while every real migration was refusing to run. A torn write (a
     * half-appended line) was reported as `anchor-ahead`, i.e. "a record has been
     * REMOVED", sending the operator to look for a deletion that never happened.
     * Both were measured.
     *
     * A diagnosis that cannot tell damage from deletion is worse than none: it
     * names an action ("restore the ledger") for a state that needs a different one
     * ("the last append was torn; re-run the command").
     *
     * WHAT IT DOES NOW
     * ----------------
     * It runs the REAL verifier and reports why it failed, in the order that makes
     * the failure legible: structure and MAC of the chain first (a chain that does
     * not verify makes every count meaningless), then the anchor, then the marker,
     * then the counts.
     *
     * STATES (mutually exclusive, each with its own exit code in the command):
     *
     *   HEALTHY            everything verifies; the anchor matches the chain
     *   LEGACY_UNVERIFIED  a pure v1 chain: readable, but MAC-less by construction
     *   LEDGER_AHEAD       the ledger holds more verified records than the anchor
     *   ANCHOR_AHEAD       the anchor claims more than the ledger holds
     *   ANCHOR_MISSING     the ledger is non-empty and the witness is gone
     *   ANCHOR_INVALID     the anchor is corrupt, unsigned-when-signed, or forged
     *   MAC_INVALID        a record's MAC does not verify
     *   MARKER_INVALID     the marker is a link/directory/corrupt/foreign
     *   CHAIN_INVALID      sequence, chain, trailing newline, or version regression
     *   UNREADABLE         permissions or I/O — nothing could be established
     *
     * @return array{state: string, records: int, anchor_count: int, detail: string, exit: int}
     */
    public static function diagnose(): array
    {
        $path = self::path();

        /* Count only what is actually there, for the report, without trusting it. */
        $raw = is_file($path) ? (string) @file_get_contents($path) : '';
        $records = 0;

        foreach (explode("\n", $raw) as $line) {
            if (trim($line) !== '') {
                $records++;
            }
        }

        /* ── 1. posture: mode and symlinks, before anything is read ───────── */
        try {
            self::assertReadablePosture();
        } catch (LedgerIntegrityError $e) {
            return self::diag('UNREADABLE', $records, -1, $e->getMessage(), 5);
        }

        /* ── 2. the marker, inspected as a witness (F1) ────────────────────── */
        $markerState = self::MARKER_ABSENT;

        try {
            $markerState = self::markerState();
        } catch (LedgerIntegrityError $e) {
            return self::diag('MARKER_INVALID', $records, -1, $e->getMessage(), 7);
        }

        /* ── 3. the chain: real verification, not line counting ────────────── */
        $rows = [];
        $chainError = null;

        try {
            $rows = self::verifyChainText($raw);
        } catch (LedgerIntegrityError $e) {
            $chainError = $e;
        }

        if ($chainError !== null) {
            $message = $chainError->getMessage();

            /* Distinguish a MAC failure from a structural one: the operator action
             * differs ("the file was edited" vs "the file was cut short"). */
            $state = str_contains($message, 'MAC')
                || str_contains($message, 'hash does not match')
                || str_contains($message, 'no signature at all')
                || str_contains($message, 'carries no MAC')
                    ? 'MAC_INVALID'
                    : 'CHAIN_INVALID';

            /* A ledger that does not end in a newline is a torn append, which is the
             * crash case — but only when everything ELSE about the prefix verifies.
             * Saying "anchor-ahead" here, as the old code did, sends the operator
             * looking for a deletion that did not happen. */
            if (str_contains($message, 'does not end with a newline')) {
                return self::diag(
                    'CHAIN_INVALID',
                    $records,
                    -1,
                    $message . ' This is the signature of an append that was interrupted, '
                        . 'not of a removed record.',
                    8
                );
            }

            return self::diag($state, $records, -1, $message, $state === 'MAC_INVALID' ? 6 : 8);
        }

        /* ── 4. the anchor, authenticated (F4) ────────────────────────────── */
        try {
            [$anchorCount, $anchorHead, $anchorSig, $anchorPresent] = self::readAnchor();
        } catch (LedgerIntegrityError $e) {
            return self::diag('ANCHOR_INVALID', count($rows), -1, $e->getMessage(), 9);
        }

        /*
         * A MISSING ANCHOR IS NOT AN ANCHOR THAT SAYS ZERO.
         *
         * `readAnchor` reports absent as count 0, and with a non-empty ledger that
         * looks exactly like "ledger ahead" — the state a crash between the append
         * and the anchor write leaves behind. It is also exactly what an attacker
         * who deleted the witness leaves behind. Those two are indistinguishable
         * from the files alone, so the honest answer is a state of its own that
         * recovery refuses to repair automatically.
         */
        if (! $anchorPresent && $rows !== []) {
            return self::diag(
                'ANCHOR_MISSING',
                count($rows),
                0,
                'the anchor file does not exist but the ledger holds ' . count($rows)
                    . ' record(s). A missing witness cannot be told apart from a deleted one: '
                    . 'an interrupted write would have left the previous anchor in place, so '
                    . 'this is not the crash-recovery case. It is not repaired automatically.',
                3
            );
        }

        /* ── 5. the marker's floor on a signing host (F2) ──────────────────── */
        $newest = self::newestSignatureVersion($rows);

        if ($markerState !== self::MARKER_ABSENT && $newest < 2) {
            return self::diag(
                'MARKER_INVALID',
                count($rows),
                $anchorCount,
                'this host has a v2 marker but the ledger ends in an unsigned record '
                    . "(version {$newest}). Records were deleted, replaced or injected: an "
                    . 'honest host never steps back down once it has signed a record.',
                7
            );
        }

        if ($markerState !== self::MARKER_ABSENT && $anchorSig !== null && $anchorSig < 2) {
            return self::diag(
                'MARKER_INVALID',
                count($rows),
                $anchorCount,
                "this host has a v2 marker but the anchor claims signature version "
                    . "{$anchorSig}. The anchor is not the one this class wrote.",
                7
            );
        }

        /* ── 6. counts ─────────────────────────────────────────────────────── */
        if (count($rows) === $anchorCount) {
            $head = $rows === [] ? self::GENESIS : self::signatureOf($rows[count($rows) - 1]);

            if ($anchorPresent) {
                /* The anchor's format marker is required on a v2 host: an anchor that
                 * lost `fmt` while a signed marker exists is not the one we wrote. */
                if ($markerState !== self::MARKER_ABSENT && ! self::anchorCarriesFormatMarker()) {
                    return self::diag(
                        'ANCHOR_INVALID',
                        count($rows),
                        $anchorCount,
                        'the anchor lost its format/mac fields while this host holds a signed '
                            . 'v2 marker. The anchor is not the one this class wrote.',
                        9
                    );
                }

                if ($anchorHead !== self::GENESIS && ! hash_equals($anchorHead, $head)) {
                    return self::diag(
                        'ANCHOR_INVALID',
                        count($rows),
                        $anchorCount,
                        'the ledger head does not match the anchor: the anchor describes a '
                            . 'different chain.',
                        9
                    );
                }

                if ($anchorSig !== null && $newest < $anchorSig) {
                    return self::diag(
                        'CHAIN_INVALID',
                        count($rows),
                        $anchorCount,
                        "the anchor records version {$anchorSig} but the newest record is "
                            . "version {$newest}: the chain went backwards.",
                        8
                    );
                }
            }

            /*
             * AN EMPTY LEDGER IS HEALTHY, NOT UNVERIFIED (F6.2).
             *
             * `newestSignatureVersion([])` returns 1, so a host that has never
             * consumed a grant fell into the v1 branch below and was reported
             * `LEGACY_UNVERIFIED`, exit 10. Measured on a fresh install: no ledger
             * file, and also an empty ledger file, both diagnosed that way.
             *
             * That is the opposite of fail-closed in the direction that matters for
             * a deploy: every new installation would start life looking like a host
             * whose evidence cannot be trusted, and an operator who learns to ignore
             * exit 10 on a fresh host will ignore it on a real v1 host too. There is
             * nothing to be unverified about: no grant has ever been recorded, and
             * the anchor agrees (count 0, no head).
             *
             * A v1 chain with at least one record is the case the state exists for.
             */
            if ($rows === []) {
                return self::diag(
                    'HEALTHY',
                    0,
                    $anchorCount,
                    'no grant has ever been recorded on this host, and the anchor agrees. '
                        . 'There is no evidence to verify because there is no evidence yet.',
                    0
                );
            }

            if ($newest < 2) {
                return self::diag(
                    'LEGACY_UNVERIFIED',
                    count($rows),
                    $anchorCount,
                    'the ledger is a pure v1 chain: its records are self-hashed, not '
                        . 'key-signed, so it proves internal consistency and nothing more. No '
                        . 'MAC can be checked because none exists. This is readable, and it is '
                        . 'NOT equivalent to a verified ledger — recorded as a lower trust '
                        . 'level, never as HEALTHY.',
                    LedgerExitCode::LEGACY_UNVERIFIED
                );
            }

            return self::diag(
                'HEALTHY',
                count($rows),
                $anchorCount,
                'every record verifies (chain, sequence, MAC), the anchor is authenticated and '
                    . 'matches, and the marker is consistent',
                0
            );
        }

        if (count($rows) > $anchorCount) {
            return self::diag(
                'LEDGER_AHEAD',
                count($rows),
                $anchorCount,
                'the ledger has ' . (count($rows) - $anchorCount)
                    . ' verified record(s) the anchor has not seen. That is what an interrupted '
                    . 'write leaves behind, and it can be repaired after verification.',
                2
            );
        }

        return self::diag(
            'ANCHOR_AHEAD',
            count($rows),
            $anchorCount,
            'the anchor records ' . ($anchorCount - count($rows))
                . ' more grant(s) than the ledger holds. A record has been REMOVED. This is not '
                . 'repairable here: deletion is the attack the ledger exists to detect.',
            3
        );
    }

    /**
     * Shape a diagnosis consistently.
     *
     * THE `exit` FIELD COMES FROM `LedgerExitCode`, NEVER FROM A LITERAL (F11.b).
     *
     * It used to be a bare parameter, so each of the ten `self::diag(...)` call
     * sites passed its own number. Nine agreed with the command's table and one —
     * `LEGACY_UNVERIFIED` — did not, and nothing in the code could notice: the
     * number a caller read from the array and the number the CLI returned were
     * produced by two separate edits in two separate files.
     *
     * `$exit` is still accepted so the existing call sites keep reading naturally,
     * but it is now only a CROSS-CHECK. If a caller passes a number the policy
     * disagrees with, the policy wins and the disagreement throws — which turns a
     * silent drift into a loud failure at the exact line that caused it.
     *
     * @throws LedgerIntegrityError when a call site disagrees with the policy
     */
    private static function diag(string $state, int $records, int $anchorCount, string $detail, int $exit): array
    {
        $code = LedgerExitCode::for($state);

        if ($exit !== $code) {
            throw new LedgerIntegrityError(
                "diagnosis of {$state} would report exit {$exit}, but the exit-code policy says "
                . "{$code}. diagnose() and the CLI must never disagree about the same state; "
                . 'fix the call site, not the policy.'
            );
        }

        return [
            'state' => $state,
            'records' => $records,
            'anchor_count' => $anchorCount,
            'detail' => $detail,
            'exit' => $code,
        ];
    }

    /**
     * Advance the anchor to match a fully verified ledger. Refuses in every other case.
     *
     * @return array{before: int, after: int, head: string}
     *
     * @throws LedgerIntegrityError|BlockedMigrationException
     */
    public static function repairAnchorFromVerifiedLedger(): array
    {
        $diagnosis = self::diagnose();

        /*
         * REPAIR IS ALLOWED FROM EXACTLY ONE STATE (F3).
         *
         * `HEALTHY` and `LEGACY_UNVERIFIED` are both consistent — there is nothing
         * to repair, and moving the anchor would only make it describe something the
         * operator never asked for. Everything else is a refusal, and the message is
         * the diagnosis so the operator is told which of the ten states was found
         * rather than a generic "refused".
         *
         * This is where the old code was silent-dangerous: a chain with a broken MAC
         * diagnosed as `ok`, so `--force` fell through to "nothing to repair" and
         * exited 0 while every migration was blocked.
         */
        if ($diagnosis['state'] === 'HEALTHY' || $diagnosis['state'] === 'LEGACY_UNVERIFIED') {
            throw new BlockedMigrationException(
                'nothing to repair: ' . $diagnosis['detail']
            );
        }

        if ($diagnosis['state'] === 'ANCHOR_MISSING') {
            throw new LedgerIntegrityError(
                'refusing to repair: the anchor file is missing. A crash between the append '
                . 'and the anchor write leaves the PREVIOUS anchor in place, so an absent '
                . 'anchor is not that case — it is a destroyed witness. Rebuilding it from '
                . 'the ledger would let anyone who deleted the witness get a clean slate, so '
                . 'this needs an owner decision, not a repair. Restore the anchor from a '
                . 'known-good copy, or record a new owner decision for this host.'
            );
        }

        if ($diagnosis['state'] !== 'LEDGER_AHEAD') {
            /* MAC_INVALID / MARKER_INVALID / CHAIN_INVALID / ANCHOR_INVALID /
             * ANCHOR_AHEAD / UNREADABLE — none of them is ever made healthy by
             * moving the anchor. Repairing a damaged chain would launder the damage
             * into a signed anchor. */
            throw new LedgerIntegrityError(
                "refusing to repair ({$diagnosis['state']}): " . $diagnosis['detail']
                    . ' A repair may only advance the anchor over records that already '
                    . 'verify; it may never turn an invalid chain into a healthy one.'
            );
        }

        /*
         * VERIFY WITHOUT CONSULTING THE ANCHOR — the anchor is the thing under
         * repair, so it cannot also be the judge. The chain and every MAC are
         * still checked, which is what stops a forgery being laundered here.
         */
        $rows = self::verifyChainOnly();

        if ($rows === []) {
            throw new LedgerIntegrityError('refusing to repair an empty ledger.');
        }

        /*
         * A v1 CHAIN IS NEVER REPAIRED (F11.a).
         *
         * The previous code computed `$version = newestSignatureVersion($rows)` and
         * called `writeAnchor(..., max($version, 1))`. For a v1 chain that is
         * `max(1, 1)`, so the anchor was written with `sig: 1` — the *unsigned*
         * signature level — while still carrying `fmt: 3` and a valid `mac`. The
         * witness then advertised the new container format with the old signature
         * level.
         *
         * MEASURED BEFORE THIS FIX (v1 chain, 3 records, anchor claiming 2):
         *
         *     before repair : LEDGER_AHEAD      exit 2
         *     after  repair : LEGACY_UNVERIFIED exit 10
         *     anchor        : fmt=3 sig=1 count=3 mac=...
         *
         * A repair that leaves the host reporting a WORSE state than the one it
         * repaired is not a repair. Worse: it wrote a witness whose `sig` field
         * claims a signature version the records do not support, which is a factual
         * misstatement in the very file whose job is to be accurate about facts.
         *
         * WHY REFUSE RATHER THAN FIX THE VERSION NUMBER
         * ---------------------------------------------
         * Writing `sig: 2` would be a lie of a different kind. `sig` describes the
         * signature level of the *witness*, and the witness would indeed be MAC'd —
         * but the records it vouches for are unsigned, so advancing the anchor to
         * cover them would assert "these unsigned records were verified", which is
         * false. There is no honest anchor for a v1 chain: the information needed to
         * authenticate it does not exist.
         *
         * The chain is already internally consistent — that is why it diagnosed
         * LEDGER_AHEAD and not something worse. Nothing is broken. What is missing is
         * that one *real* grant, appended with APP_KEY set, would upgrade the host to
         * v2 permanently; from then on every record can be signed and every future
         * repair is honest. That is the documented path, and it is one operator
         * action, not a migration of the past.
         *
         * The refusal touches NOTHING: no ledger byte, no anchor byte, no marker.
         * That is asserted by `repairOfV1TouchesNothing`.
         */
        $version = self::newestSignatureVersion($rows);

        if ($version < 2) {
            throw new BlockedMigrationException(
                'refusing to repair a legacy v1 chain: this ledger has '
                    . count($rows) . ' unsigned record(s), so there is no MAC to verify and '
                    . 'no honest anchor can be written for it. Advancing the anchor here '
                    . 'would produce a witness that claims a signature level the records do '
                    . 'not have — which is what made a repaired host report LEGACY_UNVERIFIED '
                    . 'instead of the LEDGER_AHEAD it started with. The records are intact and '
                    . 'INTERNALLY consistent; nothing about them is broken. To upgrade this '
                    . 'host, set APP_KEY and consume one real grant (e.g. run one authorised '
                    . 'migration): that appends a v2 record and upgrades the chain '
                    . 'permanently. Nothing was changed by this refusal.'
            );
        }

        /* The marker is re-asserted BEFORE the anchor moves, exactly as in
         * consumeOnce: the safe direction is a marker without the record it
         * vouches for, never a signed anchor without the fact it was signed. */
        self::writeV2Marker();

        $before = $diagnosis['anchor_count'];
        $head = self::signatureOf($rows[count($rows) - 1]);

        self::writeAnchor(count($rows), $head, $version);

        return ['before' => $before, 'after' => count($rows), 'head' => $head];
    }

    /** Summary for diagnostics — never used for a decision. */
    public static function summary(): array
    {
        [$rows, $head] = self::readVerified();
        [$count] = self::readAnchor();

        return [
            'path' => self::path(),
            'anchor' => self::anchorPath(),
            'records' => count($rows),
            'anchor_count' => $count,
            'head' => $head,
        ];
    }

    /**
     * Tests only: leave the anchor describing an EARLIER state of the ledger,
     * exactly as an interrupted write does.
     *
     * WHY THIS EXISTS. A crash between the append and the anchor write leaves the
     * PREVIOUS anchor intact — a properly signed anchor that simply does not cover
     * the last record. Before F4 a test could reproduce that by reading the anchor
     * JSON and lowering `count`; now that would invalidate the MAC, and such a
     * fixture would be measuring "the anchor was forged" instead of "the write was
     * interrupted". The two are different states and the guard must treat them
     * differently, so the fixture has to be able to produce the real one.
     *
     * Production code never calls this. It re-signs with the same key, so a caller
     * who can invoke it can already write the anchor directly.
     *
     * @param  int  $count  how many records the stale anchor should claim to have seen
     */
    public static function simulateInterruptedAnchorForTests(int $count): void
    {
        $rows = self::verifyChainOnly();

        if ($count < 0 || $count > count($rows)) {
            throw new \InvalidArgumentException('interrupted-anchor simulation needs 0 <= count <= records');
        }

        $head = $count === 0 ? self::GENESIS : self::signatureOf($rows[$count - 1]);
        $version = $count === 0 ? 1 : (int) ($rows[$count - 1]['v'] ?? 1);

        /* The marker is real state, not part of the simulation: an honest crash does
         * not un-write it. */
        if ($version >= 2) {
            self::writeV2Marker();
        }

        /*
         * THE FIXTURE MUST NOT REPRODUCE THE BUG IT IS USED TO TEST (F11.a).
         *
         * `max($version, 1)` here would write an anchor whose `sig` is 1 — an
         * unsigned witness — over a chain the caller believes is signed, producing
         * the same factual misstatement `repairAnchorFromVerifiedLedger` used to
         * produce. A fixture that can build the broken state cannot be used to
         * assert that the broken state does not occur.
         *
         * A v1 prefix legitimately has no MAC, so `sig: 1` is CORRECT for it and the
         * anchor is written unsigned. That is the honest representation of a stale
         * witness for unsigned records, and it is what `diagnose()` expects to see
         * when it reports LEGACY_UNVERIFIED.
         */
        self::writeAnchor($count, $head, $version);
    }

    /** Tests only: remove the ledger and its anchor together. */
    /**
     * Tests only: remove the ledger, its anchor AND the v2 marker together.
     *
     * THE MARKER BELONGS HERE (F1/F2). A fixture that removed the first two and
     * left the third would create a state no real host produces by accident and no
     * attacker bothers to produce deliberately — and the guard now (correctly)
     * refuses exactly that state as "someone deleted the records". Leaving it out
     * made unrelated tests fail for a reason that had nothing to do with what they
     * were measuring, so the honest fix is to make `truncate()` mean "forget
     * everything this class wrote", which is what its callers already assume.
     */
    public static function truncate(): void
    {
        foreach ([self::path(), self::anchorPath(), self::v2MarkerPath()] as $path) {
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }
        }
    }

    /** Tests only: forget the overridden paths. */
    public static function resetPaths(): void
    {
        self::$path = null;
        self::$anchorPath = null;
    }
}
