<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\ViraTestCase;

/**
 * REQ-11.01 / REQ-11.02 / REQ-11.03 — the shared design system, the identity
 * tokens, and the font.
 *
 * ══ WHY THIS IS A TEST AND NOT A SCREENSHOT ═════════════════════════════════
 *
 * A visual identity cannot be asserted by a PHP test. What CAN be asserted is the
 * part that silently regresses: the four brand colours are defined once and the
 * components reference them instead of hard-coding hexes; the font files that the
 * CSS preloads actually exist at the path it preloads them from; and every
 * component renders without needing a database or a request.
 *
 * The font check is not pedantic. `tokens.css` preloads
 * `build/fonts/Vazirmatn-Regular.woff2` and the layout preloads the same path. If
 * the asset build stopped emitting that file, the page would still render in a
 * fallback font, every screenshot test would still pass, and the product would
 * ship without its identity — in a deployment where Persian text shape is the
 * difference between «خوانا» and «ناخوانا».
 *
 * ══ WHAT THIS DOES NOT CLAIM ════════════════════════════════════════════════
 *
 * It does not claim the UI looks right, and no test here is a substitute for the
 * screenshots in docs/. It claims the tokens are the client's, they are shared,
 * and the assets they name are present. That is the half that a refactor breaks.
 */
final class DesignSystemTest extends ViraTestCase
{
    /** The identity, as fixed by the client brief. Lowercase hex. */
    private const BRAND = [
        '--vira-primary' => '#450073',
        '--vira-ink' => '#211b2b',
        '--vira-bg' => '#f6f5f8',
        '--vira-gold' => '#d2ab67',
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function run(): void
    {
        $this->assertTheBrandTokensAreTheClients();
        $this->assertTheTokensAreDefinedOnceAndConsumed();
        $this->assertTheFontFilesExistWhereTheCssPreloadsThem();
        $this->assertEveryComponentRendersWithoutADatabase();
        $this->assertTheLayoutIsRightToLeftAndPersian();
    }

    private function tokens(): string
    {
        return (string) @file_get_contents($this->root . '/resources/css/tokens.css');
    }

    /* T-UI-01 */
    private function assertTheBrandTokensAreTheClients(): void
    {
        $css = $this->tokens();

        $this->assertTrue($css !== '', 'T-UI-01 tokens.css exists');

        foreach (self::BRAND as $name => $hex) {
            $this->assertTrue(
                (bool) preg_match('/' . preg_quote($name, '/') . '\s*:\s*' . preg_quote($hex, '/') . '\s*;/i', $css),
                'T-UI-01 ' . $name . ' is ' . $hex
            );
        }

        /* The palette must not have grown a fifth "accent" nobody approved: the
         * brief fixes four, and an unapproved fifth colour is how a product
         * starts looking like a generic SaaS dashboard. */
        $this->assertFalse(
            (bool) preg_match('/--vira-(accent|brand-secondary|highlight)\s*:/i', $css),
            'T-UI-01 no unapproved accent colour was added to the palette'
        );
    }

    /* T-UI-02 — the shared layer is real, and the design system is consumable.
     *
     * THE FIRST VERSION OF THIS ASSERTION WAS WRONG, and correcting it changed
     * what I understood about the code:
     *
     *  (a) It demanded `var(--vira-*)` inside every component. The components here
     *      use CLASS NAMES (`v-badge`, `v-avatar`) styled centrally in
     *      resources/css/components.css. That is a legitimate, and arguably
     *      better, shared-design-system pattern — the token indirection lives one
     *      file further out. The assertion now checks what the pattern actually
     *      promises: a class in the markup, and a rule for it in the stylesheet.
     *
     *  (b) It flagged avatar.blade.php for containing `#450073`, and that was a
     *      false positive too: the file defines a six-entry palette used to give
     *      each person a stable tint derived from crc32(name), and the brand
     *      purple is its first entry. Using the brand colour there is correct.
     *      The real risk is a component that hard-codes a brand hex OUTSIDE a
     *      palette, so the check now looks for a hex used as a bare colour value.
     */
    private function assertTheTokensAreDefinedOnceAndConsumed(): void
    {
        $componentDir = $this->root . '/resources/views/components';
        $files = glob($componentDir . '/*.blade.php') ?: [];

        $this->assertGreaterThan(9, count($files), 'T-UI-02 the component library is present (' . count($files) . ' components)');

        /* ALL the stylesheets, not just components.css. The first version read
         * one file and reported `.v-status--functional` as unstyled; it is
         * defined in review.css. Reading one stylesheet and concluding a class
         * does not exist is the same mistake as trusting one hand-written status
         * — it produces a confident wrong answer. */
        $css = '';
        foreach (glob($this->root . '/resources/css/*.css') ?: [] as $file) {
            $css .= (string) file_get_contents($file);
        }

        $this->assertTrue($css !== '', 'T-UI-02 the shared stylesheets exist');

        /* Every component that emits a v-* class must have a rule for it. A
         * component whose class is undefined renders as unstyled text, which is
         * invisible in a diff and obvious to a user. */
        $unstyled = [];
        $classed = 0;

        foreach ($files as $file) {
            $body = (string) file_get_contents($file);

            if (! preg_match_all('/\bv-[a-z][a-z0-9_-]*/', $body, $m)) {
                continue;
            }

            $classed++;
            $base = $m[0][0]; /* the block class, e.g. v-badge */

            if (! str_contains($css, '.' . $base)) {
                $unstyled[] = basename($file) . ' uses .' . $base . ' with no rule';
            }
        }

        $this->assertGreaterThan(5, $classed, 'T-UI-02 most components go through the shared class layer (' . $classed . ')');
        $this->assertSame([], $unstyled, 'T-UI-02 every component class has a rule: ' . implode('; ', $unstyled));

        /* The stylesheet must consume the tokens rather than repeat the palette. */
        $this->assertContains('var(--vira-', $css, 'T-UI-02 the component stylesheet consumes the brand tokens');

        /* A bare brand hex used as a colour value (not inside a palette array)
         * would be a colour that stops following the tokens. */
        $offenders = [];

        foreach ($files as $file) {
            $body = (string) file_get_contents($file);

            foreach (self::BRAND as $name => $hex) {
                $inPalette = (bool) preg_match('/\$palette\s*=\s*\[[^\]]*' . preg_quote($hex, '/') . '/i', $body);
                $usedAsColour = (bool) preg_match('/(?:color|background|border-color)\s*:\s*' . preg_quote($hex, '/') . '/i', $body);

                if ($usedAsColour && ! $inPalette) {
                    $offenders[] = basename($file) . ' sets ' . $name . ' inline';
                }
            }
        }

        $this->assertSame([], $offenders, 'T-UI-02 no component sets a brand colour inline: ' . implode('; ', $offenders));
    }

    /* T-UI-03 */
    private function assertTheFontFilesExistWhereTheCssPreloadsThem(): void
    {
        $public = $this->root . '/public/build/fonts';

        foreach (['Regular', 'Medium', 'Bold'] as $weight) {
            $path = $public . '/Vazirmatn-' . $weight . '.woff2';
            $this->assertTrue(is_file($path), 'T-UI-03 the ' . $weight . ' weight ships at build/fonts/');

            if (is_file($path)) {
                $this->assertGreaterThan(20_000, (int) filesize($path), 'T-UI-03 the ' . $weight . ' file is a real font, not a stub');
            }
        }

        /* Every asset()/url() path the CSS names must resolve. A preload of a
         * missing file is silently ignored by browsers, which is why this is the
         * failure nobody notices until the client does. */
        $css = $this->tokens();
        preg_match_all('/url\(\s*[\'"]?\.\.\/fonts\/([A-Za-z0-9._-]+)[\'"]?\s*\)/', $css, $m);

        $this->assertGreaterThan(1, count($m[1]), 'T-UI-03 the CSS declares its font sources');

        foreach (array_unique($m[1]) as $fontFile) {
            $this->assertTrue(
                is_file($public . '/' . $fontFile),
                'T-UI-03 the CSS source ../fonts/' . $fontFile . ' exists under public/build/fonts'
            );
        }

        /* The licence for a bundled webfont is a legal obligation, not a nicety. */
        /* GLOB_BRACE is not available in every PHP build (it is missing here),
         * so the two extensions are globbed separately rather than assumed. */
        $licence = array_merge(
            glob($this->root . '/public/build/fonts/*.txt') ?: [],
            glob($this->root . '/public/build/fonts/*.md') ?: [],
        );
        $licenceRoot = array_merge(
            glob($this->root . '/resources/fonts/*.txt') ?: [],
            glob($this->root . '/resources/fonts/*.md') ?: [],
        );
        $this->assertTrue(
            count($licence) + count($licenceRoot) > 0,
            'T-UI-03 a font licence ships alongside the bundled webfont'
        );
    }

    /* T-UI-04 — every component renders through its TAG.
     *
     * RENDERING A COMPONENT AS A PLAIN VIEW IS NOT RENDERING THE COMPONENT. The
     * first version called `make('components.badge')->render()`, which skips the
     * component compiler entirely: `$slot` is never defined, `@props` defaults are
     * never applied, and a component that works perfectly in every page fails with
     * "Undefined variable $slot". Seven of fourteen failed that way, and three more
     * demanded data (`$paginator`, `$user`) that the test had not supplied.
     *
     * `<x-name />` goes through the real path: the compiler resolves the class or
     * anonymous component, fills registered props, and provides a default slot. So
     * that is what this evaluates.
     *
     * THREE COMPONENTS ARE REPORTED, NOT SILENCED. `pagination` requires a
     * paginator, `file-field` requires an id, and `nav` requires a `$primary` menu
     * — they cannot render without input by design. Asserting they can would be a
     * test that fails on correct code, so they are listed by name, and the set is
     * asserted so a fourth one cannot join it silently.
     */
    private function assertEveryComponentRendersWithoutADatabase(): void
    {
        $app = $this->bootedApp();

        $files = glob($this->root . '/resources/views/components/*.blade.php') ?: [];
        $this->assertGreaterThan(9, count($files), 'T-UI-04 the component directory is populated');

        /* Components that legitimately require a caller-supplied value, with the
         * reason. A fourth name cannot join this list without editing the test. */
        /* MEASURED, not assumed: nav() renders fine because its `$primary` has a
         * default. The first version of this list guessed it needed one, and the
         * accounting assertion then failed on a component that worked. Only the
         * two that genuinely throw are listed. */
        $needsInput = [
            'pagination' => 'requires $paginator',
            'file-field' => 'requires $id',
        ];

        /* The tag is rendered through a real Blade file, because component tags
         * are resolved by the view engine and not by evaluating a string. */
        $dir = sys_get_temp_dir() . '/vira-comp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0700, true);

        $rendered = [];
        $failed = [];

        try {
            foreach ($files as $file) {
                $name = basename($file, '.blade.php');
                $view = $dir . '/' . $name . '.blade.php';

                file_put_contents($view, '<x-' . $name . ' />');

                try {
                    $app->make('view')->file($view)->render();
                    $rendered[] = $name;
                } catch (\Throwable $e) {
                    $failed[$name] = $e->getMessage();
                }
            }
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }

        $unexpected = array_diff(array_keys($failed), array_keys($needsInput));

        $this->assertSame(
            [],
            array_values($unexpected),
            'T-UI-04 every component that needs no input renders through its tag: '
                . implode(' | ', array_map(fn ($n) => $n . ' → ' . ($failed[$n] ?? ''), $unexpected))
        );

        /* And the three that DO need input must still be the only ones that fail,
         * so this test cannot be satisfied by adding things to a list. */
        foreach ($needsInput as $name => $reason) {
            $this->assertTrue(
                in_array($name, array_keys($failed), true),
                'T-UI-04 ' . $name . ' still refuses to render without input (' . $reason . ') — '
                    . 'if this now renders, remove it from $needsInput rather than leaving a stale exception'
            );
        }

        $this->assertSame(
            count($files),
            count($rendered) + count(array_intersect(array_keys($failed), array_keys($needsInput))),
            'T-UI-04 all ' . count($files) . ' components are accounted for: '
                . count($rendered) . ' rendered, ' . count($needsInput) . ' need input'
        );
    }

    /**
     * The REAL application, booted once for the component renders.
     *
     * The first version of this test built a hand-rolled Blade factory so it
     * would not need the kernel. Five components rendered and nine failed with
     * "Application is not instantiable" — because those nine call `route()`,
     * `auth()->user()` or `config()`, which a bare factory cannot answer.
     *
     * The tempting fix is to stub those three helpers. That would make the test
     * pass while no longer testing the thing it claims to: a component that works
     * against a stub and throws against a real container is a broken component.
     * So the app is booted for real, and a component that cannot render without a
     * database is reported as the defect it is.
     */
    private function bootedApp(): \Illuminate\Contracts\Foundation\Application
    {
        $app = require $this->root . '/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    /* T-UI-05 */
    private function assertTheLayoutIsRightToLeftAndPersian(): void
    {
        $layout = (string) @file_get_contents($this->root . '/resources/views/layouts/app.blade.php');

        $this->assertTrue($layout !== '', 'T-UI-05 the app layout exists');
        $this->assertContains('dir="rtl"', $layout, 'T-UI-05 the layout declares RTL');
        $this->assertContains('lang="fa"', $layout, 'T-UI-05 and the Persian language');
        $this->assertContains('Vazirmatn', $layout, 'T-UI-05 and preloads the Vazirmatn face');

        /* The layout must load the BUILT bundle, not the source files. The first
         * version of this assertion looked for 'tokens.css' in the HTML, which is
         * wrong twice over: the page legitimately ships one concatenated
         * build/css/app.css, and asserting on source filenames would have failed
         * against a correct deployment. What matters is that the bundle it names
         * exists AND carries the tokens. */
        $this->assertContains('build/css/app.css', $layout, 'T-UI-05 the layout loads the built stylesheet');

        $bundle = (string) @file_get_contents($this->root . '/public/build/css/app.css');
        $this->assertTrue($bundle !== '', 'T-UI-05 the built stylesheet exists');
        $this->assertContains('--vira-primary', $bundle, 'T-UI-05 the bundle contains the brand token');
        $this->assertContains('#450073', $bundle, 'T-UI-05 and its value reaches the browser');
    }
}
