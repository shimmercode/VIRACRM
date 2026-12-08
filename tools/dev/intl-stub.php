<?php

/**
 * TEST-ENVIRONMENT ONLY — a minimal \Normalizer for a PHP build without ext-intl.
 *
 * WHY THIS EXISTS
 * ---------------
 * The php-wasm build used for the regression suites has no ext-intl. symfony/string
 * declares `public const NFC = \Normalizer::NFC;` as a CLASS CONSTANT, which PHP
 * evaluates the moment the class is loaded — so on this build, touching
 * Illuminate\Support\Str at all is a fatal error:
 *
 *     Error: Class "Normalizer" not found
 *
 * symfony/polyfill-intl-normalizer is installed, but its own constants are written
 * as `public const NFC = \Normalizer::NFC;` — they defer to the global class rather
 * than defining it. So the polyfill cannot bootstrap itself when intl is absent;
 * it only defines the normalizer_normalize()/normalizer_is_normalized() FUNCTIONS.
 *
 * That is fine in the real world, because `symfony/polyfill-intl-normalizer` is
 * only ever installed on hosts that have intl, or where something else provides
 * the class. Here nothing does.
 *
 * WHAT THIS IS
 * ------------
 * The constants are the values the Unicode standard fixes and ICU has always used
 * (NFC=4, NFD=2, NFKC=5, NFKD=3, and the FORM_* aliases). `normalize()` and
 * `isNormalized()` delegate to the polyfill, which is a real implementation of
 * UTF-8 normalisation in pure PHP.
 *
 * WHAT THIS IS NOT
 * ----------------
 * It is not a shipped part of the product. Nothing in app/ requires it, no
 * release archive contains it, and it is loaded only by tools/dev scripts. The
 * real host has ext-intl (`docs/SERVER_REQUIREMENTS.md` §3 requires it), and
 * `vira:install-check` reports its absence as a WARN naming the fallback.
 *
 * It exists so the 108 regression suites can run in this sandbox after the
 * workspace was re-cloned without vendor/. Without it every suite fails at boot,
 * which would make the whole roster unmeasurable rather than merely degraded.
 */

if (! class_exists('Normalizer', false)) {
    /*
     * The values are fixed by UAX #15 / ICU and have not changed:
     *   FORM_C  = 4  NFC
     *   FORM_D  = 2  NFD
     *   FORM_KC = 5  NFKC
     *   FORM_KD = 3  NFKD
     */
    class Normalizer
    {
        public const FORM_D = 2;
        public const FORM_KD = 3;
        public const FORM_C = 4;
        public const FORM_KC = 5;
        public const NFD = 2;
        public const NFKD = 3;
        public const NFC = 4;
        public const NFKC = 5;

        /** @var bool Guards against recursion through the polyfill. */
        private static bool $inside = false;

        private static function polyfill(): ?string
        {
            $class = 'Symfony\\Polyfill\\Intl\\Normalizer\\Normalizer';

            return class_exists($class) ? $class : null;
        }

        public static function isNormalized(string $string, int $form = self::FORM_C): bool
        {
            $p = self::polyfill();

            if ($p === null || self::$inside) {
                /* No implementation available: claim already-normalised. Callers
                 * treat that as "nothing to do", which is the safe direction — it
                 * cannot corrupt text, it only skips an optimisation. */
                return true;
            }

            self::$inside = true;
            try {
                return $p::isNormalized($string, $form);
            } finally {
                self::$inside = false;
            }
        }

        public static function normalize(string $string, int $form = self::FORM_C): string|false
        {
            $p = self::polyfill();

            if ($p === null || self::$inside) {
                return $string;
            }

            self::$inside = true;
            try {
                return $p::normalize($string, $form);
            } finally {
                self::$inside = false;
            }
        }
    }
}
