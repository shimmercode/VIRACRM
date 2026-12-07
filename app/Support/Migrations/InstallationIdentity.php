<?php

declare(strict_types=1);

namespace App\Support\Migrations;

/**
 * F8 — AN INSTALLATION IDENTITY THAT DOES NOT MOVE WITH THE KEY.
 *
 * ══ THE DEFECT THIS CLOSES ═══════════════════════════════════════════════════
 *
 * The anchor's `inst` field used to be
 *
 *     inst = HMAC(APP_KEY-derived subkey, "install:" + base_path())
 *
 * which does two contradictory things. It is supposed to NAME the installation,
 * so a witness transplanted from another host is recognisable. Because it is
 * derived from APP_KEY, it moves when the key rotates — so the routine operation
 * of rotating a key silently changes the name of the installation, and a
 * staging→production anchor transplant under a shared key and a shared deploy
 * path is indistinguishable from a legitimate anchor (OD-C4-12, F8 OPEN).
 *
 * ══ THE FIX, AND ITS SHAPE ══════════════════════════════════════════════════
 *
 * Two values, per ADR-C4-13:
 *
 *   install id     16 random bytes, hex — NAMES the installation, not secret
 *   install secret 32 random bytes, binary — AUTHENTICATES it, never leaves disk
 *
 *     install_key = HKDF-SHA256(IKM = secret, salt = id, info = "vira:…:install:v1", L = 32)
 *
 * The key is now a function of the INSTALLATION, not of APP_KEY. Rotating
 * APP_KEY leaves it untouched, which is what makes the name stable.
 *
 * ══ THE LOAD-BEARING RULE: NEVER GENERATE ON DEMAND ═════════════════════════
 *
 * A host that silently mints an identity when its file is missing converts
 * "someone deleted the witness" into "this is a fresh installation" — which is
 * the exact failure the anchor exists to prevent. So `load()` never writes.
 * Generation happens only through the explicit `vira:install-identity --generate`
 * command, on a host that has been decided to be a new installation.
 *
 * A MISSING IDENTITY IS THEREFORE A REAL, REPORTED STATE — `ABSENT` — and every
 * caller that needs one must handle it rather than receive a plausible-looking
 * value.
 */
final class InstallationIdentity
{
    public const ID_FILE = '.vira-install-id';

    public const SECRET_FILE = '.vira-install-secret';

    /** Domain separation for the HKDF expansion. Changing it invalidates every key. */
    private const INFO = 'vira:migration-ledger:install:v1';

    /** The directory the two files live in. `storage/app`, outside the repository. */
    private static ?string $directory = null;

    /** Cached parse result for this process. */
    private static bool $resolved = false;

    private static ?self $cached = null;

    private static ?string $problem = null;

    public function __construct(
        private readonly string $id,
        private readonly string $secret,
    ) {}

    /* ═══════════════════════════════════════════════════════════════════════
     * READING
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * Load the identity for this installation, or null when there is none.
     *
     * Never writes. See the class docblock for why.
     */
    public static function load(): ?self
    {
        if (self::$resolved) {
            return self::$cached;
        }

        self::$resolved = true;

        $dir = self::directory();

        $idPath = $dir . '/' . self::ID_FILE;
        $secretPath = $dir . '/' . self::SECRET_FILE;

        if (! is_file($idPath) || ! is_file($secretPath)) {
            self::$problem = 'ABSENT';

            return self::$cached = null;
        }

        $id = trim((string) @file_get_contents($idPath));

        if (! preg_match('/^[0-9a-f]{32}$/', $id)) {
            self::$problem = 'ID_MALFORMED';

            return self::$cached = null;
        }

        $secretRaw = @file_get_contents($secretPath);

        if (! is_string($secretRaw) || strlen(trim($secretRaw)) !== 64 || ! ctype_xdigit(trim($secretRaw))) {
            self::$problem = 'SECRET_MALFORMED';

            return self::$cached = null;
        }

        $secret = (string) hex2bin(trim($secretRaw));

        if (strlen($secret) !== 32) {
            self::$problem = 'SECRET_MALFORMED';

            return self::$cached = null;
        }

        /* Refuse a world-readable secret. The file mode is the only thing keeping
         * the secret from a neighbouring account on shared hosting, so a mode
         * that grants group/other read is treated as a broken identity rather
         * than a warning: the operator can chmod it and re-verify. */
        $perms = @fileperms($secretPath);

        if ($perms !== false && ($perms & 0077) !== 0) {
            self::$problem = 'SECRET_PERMISSIVE';

            return self::$cached = null;
        }

        return self::$cached = new self($id, $secret);
    }

    /** Why load() returned null: ABSENT, ID_MALFORMED, SECRET_MALFORMED, SECRET_PERMISSIVE. */
    public static function problem(): ?string
    {
        self::load();

        return self::$problem;
    }

    /** Forget the cached read. Tests and the generate command only. */
    public static function forget(): void
    {
        self::$resolved = false;
        self::$cached = null;
        self::$problem = null;
    }

    /** Tests only: point the class at a different directory. */
    public static function useDirectory(?string $dir): void
    {
        self::$directory = $dir;
        self::forget();
    }

    public static function directory(): string
    {
        if (self::$directory !== null) {
            return self::$directory;
        }

        /* app/Support/Migrations/ -> three levels up is the application root. */
        return dirname(__DIR__, 3) . '/storage/app';
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * GENERATION — explicit, once, and refusing to overwrite
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * Create the two files. Refuses if either already exists.
     *
     * @return array{ok:bool,id?:string,message:string}
     */
    public static function generate(?string $dir = null): array
    {
        /* Writing to one directory while load() reads another is a footgun that
         * cost a debugging round: generate() and load() must agree on where the
         * identity lives. Passing a directory adopts it for this process. */
        if ($dir !== null) {
            self::useDirectory($dir);
        }

        $dir ??= self::directory();

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            return ['ok' => false, 'message' => 'پوشهٔ ' . $dir . ' ساخته نشد.'];
        }

        $idPath = $dir . '/' . self::ID_FILE;
        $secretPath = $dir . '/' . self::SECRET_FILE;

        if (is_file($idPath) || is_file($secretPath)) {
            return [
                'ok' => false,
                'message' => 'هویت نصب از قبل وجود دارد. جایگزینی هویت یک رویهٔ جداگانه و با تأیید مالک است؛ دستور --force وجود ندارد.',
            ];
        }

        $id = bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(32));

        /* Written with an exclusive create so two concurrent --generate runs
         * cannot both believe they won and leave a half-written pair. */
        if (! self::writeExclusive($idPath, $id)) {
            return ['ok' => false, 'message' => 'فایل شناسه نوشته نشد.'];
        }

        if (! self::writeExclusive($secretPath, $secret)) {
            @unlink($idPath);

            return ['ok' => false, 'message' => 'فایل کلید نوشته نشد.'];
        }

        self::forget();
        self::load();

        return ['ok' => true, 'id' => $id, 'message' => 'هویت نصب ساخته شد.'];
    }

    private static function writeExclusive(string $path, string $contents): bool
    {
        $handle = @fopen($path, 'x');

        if ($handle === false) {
            return false;
        }

        $ok = fwrite($handle, $contents) === strlen($contents);
        fclose($handle);

        @chmod($path, 0600);

        return $ok;
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * ACCESSORS
     * ═══════════════════════════════════════════════════════════════════════ */

    /** The public name. Safe in the anchor, in a log line, in a support ticket. */
    public function id(): string
    {
        return $this->id;
    }

    /** The 8-hex key id: lets a mismatch be diagnosed instead of anonymous. */
    public function keyId(): string
    {
        return substr(hash('sha256', $this->key()), 0, 8);
    }

    /**
     * The derived 32-byte key: HKDF-SHA256(secret, salt = id, info = …).
     *
     * hash_hkdf() is the same construction the ADR specifies; using the PHP
     * primitive rather than hand-rolling extract-then-expand is the difference
     * between "matches the spec" and "matches our reading of the spec".
     */
    public function key(): string
    {
        return hash_hkdf('sha256', $this->secret, 32, self::INFO, (string) hex2bin($this->id));
    }

    /** Never log this. Exists for the verify command's comparison only. */
    public function secretDigest(): string
    {
        return hash('sha256', $this->secret);
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * VERIFY
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * @return array{ok:bool,state:string,id:?string,kid:?string,message:string}
     */
    public static function verify(?string $dir = null): array
    {
        if ($dir !== null) {
            self::useDirectory($dir);
        }

        $identity = self::load();
        $problem = self::problem();

        if ($identity === null) {
            return [
                'ok' => false,
                'state' => $problem ?? 'ABSENT',
                'id' => null,
                'kid' => null,
                'message' => match ($problem) {
                    'SECRET_PERMISSIVE' => 'مجوز فایل کلید بیش از حد باز است (باید 0600 باشد).',
                    'ID_MALFORMED' => 'فایل شناسه معتبر نیست (باید ۳۲ نویسهٔ هگز باشد).',
                    'SECRET_MALFORMED' => 'فایل کلید معتبر نیست (باید ۶۴ نویسهٔ هگز باشد).',
                    default => 'هویت نصب وجود ندارد. با دستور vira:install-identity --generate بسازید.',
                },
            ];
        }

        return [
            'ok' => true,
            'state' => 'OK',
            'id' => $identity->id(),
            'kid' => $identity->keyId(),
            'message' => 'هویت نصب معتبر است.',
        ];
    }
}
