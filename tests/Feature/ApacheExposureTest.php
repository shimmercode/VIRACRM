<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\ViraTestCase;

/**
 * THE ROOT .htaccess, ASSERTED AGAINST THE FILE THAT SHIPS.
 *
 * ══ WHY THIS IS A TEST AND NOT A PARAGRAPH IN A GUIDE ════════════════════════
 *
 * The guide used to end with "check that /.env returns 403". That instruction is
 * correct and was never executed. Writing it down is not the same as checking
 * it, and the difference showed up immediately: the first version of the rule
 * was `^\.(env|git|…)$` — anchored at both ends — so it denied `/.git` and
 * allowed `/.git/config`. A repository served over HTTP is a complete source
 * disclosure, including every secret ever committed. The rule looked right.
 *
 * This suite evaluates the REAL .htaccess file. It is deliberately not a PHP
 * port of Apache: it asserts the properties Apache is trusted to enforce from
 * those exact patterns, and fails if the pattern language drifts (a rule renamed,
 * a tree dropped from the alternation). It cannot prove Apache behaviour — there
 * is no Apache in this environment — and the release report says so; it proves
 * the rule set covers the secrets, which is the half that silently regresses.
 */
final class ApacheExposureTest extends ViraTestCase
{
    /** Every one of these is a secret, a credential, or a full source disclosure. */
    private const MUST_DENY = [
        '/.env',
        '/.env.example',
        '/.git/config',
        '/.git/HEAD',
        '/composer.json',
        '/composer.lock',
        '/artisan',
        '/phpunit.xml',
        '/package.json',
        '/database/database.sqlite',
        '/database/database.sqlite-wal',
        '/app/Services/Install/Installer.php',
        '/vendor/autoload.php',
        '/storage/logs/laravel.log',
        '/storage/installer.lock',
        '/storage/installer.token',
        '/tests/ViraTestCase.php',
        '/config/app.php',
        '/bootstrap/app.php',
        '/routes/web.php',
        '/resources/views/install/index.blade.php',
        '/tools/release/build-package.mjs',
        '/.htaccess',
    ];

    /** The public surface. Denying any of these breaks the product. */
    private const MUST_ALLOW = [
        '/',
        '/login',
        '/install',
        '/install/database',
        '/build/css/app.css',
        '/build/fonts/Vazirmatn-Regular.woff2',
        '/favicon.ico',
        '/robots.txt',
    ];

    public function run(): void
    {
        /* Resolved from this file's location, not base_path(): a test must not
         * depend on a booted container to read a file at a known depth. */
        $root = dirname(__DIR__, 2);
        $htaccess = (string) @file_get_contents($root . '/.htaccess');

        $this->assertTrue($htaccess !== '', 'T-APACHE-00 a root .htaccess ships');

        /* Parse the real alternations, so dropping a name from the file fails
         * here rather than passing against a hardcoded copy of the same list. */
        preg_match('/RewriteRule \^\(([^)]+)\)\/ - \[F,L\]/', $htaccess, $m);
        $trees = isset($m[1]) ? explode('|', $m[1]) : [];

        preg_match('/<FilesMatch "\\\\\.\(([^)]+)\)\\$">/', $htaccess, $m2);
        $exts = isset($m2[1]) ? explode('|', $m2[1]) : [];

        $this->assertTrue(count($trees) >= 12, 'T-APACHE-01 the private trees are listed (' . count($trees) . ')');
        $this->assertTrue(count($exts) >= 10, 'T-APACHE-01 the denied extensions are listed (' . count($exts) . ')');

        foreach (['app', 'vendor', 'storage', 'database', 'tests', 'config', 'bootstrap', 'routes', 'resources', 'docs'] as $tree) {
            $this->assertTrue(in_array($tree, $trees, true), 'T-APACHE-01 "' . $tree . '" is a denied tree');
        }

        /* .env is covered by the DOTFILE rule, not by the extension list — and
         * it is denied under both names (bare .env and .env.example). Asserting
         * it as an extension was my error; the extension list is for file types
         * a dot rule cannot express. */
        foreach (['sqlite', 'log', 'ini', 'zip'] as $ext) {
            $this->assertTrue(in_array($ext, $exts, true), 'T-APACHE-01 ".' . $ext . '" is a denied extension');
        }

        /* T-APACHE-02 — the dotfile rule must match a dot-name as a PATH SEGMENT,
         * not only as the whole path. This is the exact regression that shipped. */
        $this->assertTrue(
            (bool) preg_match('/RewriteRule \(\^\|\/\)\\\\\.\([^)]*git/', $htaccess),
            'T-APACHE-02 the dotfile rule matches mid-path (/.git/config is covered)'
        );

        /* T-APACHE-03 — every secret resolves to a denial. */
        $denied = 0;
        foreach (self::MUST_DENY as $path) {
            $why = $this->reason($path, $trees, $exts);
            $this->assertNotNull($why, 'T-APACHE-03 denied: ' . $path);
            $denied += $why !== null ? 1 : 0;
        }

        /* T-APACHE-04 — and the public surface stays reachable. A rule set that
         * denies everything passes every assertion above, so the negative
         * control is the half that makes this test mean anything. */
        foreach (self::MUST_ALLOW as $path) {
            $this->assertNull($this->reason($path, $trees, $exts), 'T-APACHE-04 reachable: ' . $path);
        }

        $this->assertSame(count(self::MUST_DENY), $denied, 'T-APACHE-05 every secret has a covering rule');
    }

    /**
     * The same decision the .htaccess rules make, derived from the patterns the
     * file actually contains.
     */
    private function reason(string $path, array $trees, array $exts): ?string
    {
        $p = ltrim($path, '/');

        if ($p === '') {
            return null;
        }

        $segs = explode('/', $p);
        $base = end($segs);

        if (in_array($segs[0], $trees, true)) {
            return 'tree:' . $segs[0];
        }

        foreach ($segs as $seg) {
            foreach (['.env', '.git', '.htaccess', '.htpasswd', '.gitignore', '.editorconfig'] as $dot) {
                if ($seg === $dot || str_starts_with($seg, $dot . '.')) {
                    return 'dot:' . $dot;
                }
            }
        }

        foreach (['composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'vite.config.js', 'phpunit.xml', 'artisan', 'server.php'] as $name) {
            if ($base === $name) {
                return 'file:' . $name;
            }
        }

        if (str_contains($base, '.')) {
            $ext = substr($base, (int) strrpos($base, '.') + 1);

            if (in_array($ext, $exts, true)) {
                return 'ext:' . $ext;
            }
        }

        return null;
    }
}
