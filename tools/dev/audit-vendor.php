<?php

/**
 * DEVELOPMENT ONLY — does vendor/ actually contain what it says it does?
 *
 *   node docs/tools/php-cli.mjs tools/dev/audit-vendor.php
 *
 * WHY THIS EXISTS
 * ---------------
 * tools/dev/reconstruct-vendor.py installs a hand-written list of packages,
 * because this sandbox cannot reach Packagist. Composer resolves the dependency
 * graph for you; a hand-written list does not. So a package that something
 * installed genuinely requires simply is not there, and the omission does not
 * surface until a test happens to touch the code path that needs it.
 *
 * That is not hypothetical. doctrine/lexer was absent, and it presented as
 * "POST valid customer -> 500" — a core feature appearing broken when the fault
 * was in the dependency set. Nine assertions across two suites were red because
 * of one missing package.
 *
 * This walks every installed composer.json and reports each `require` that is
 * neither installed nor part of the platform. Run it after any change to
 * PACKAGES in reconstruct-vendor.py, and before trusting a green fleet.
 *
 * Virtual packages (php, ext-*, lib-*, composer-runtime-api, psr-implementation)
 * are provided by the runtime, not downloaded, and are skipped.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';
/* Walk every installed package's composer.json 'require' and report anything the
 * platform cannot satisfy: a class/extension/package that is not installed. */
$vendor = dirname(__DIR__, 2) . '/vendor';
$missing = [];
$files = glob($vendor . '/*/*/composer.json');
$installed = [];
foreach ($files as $f) {
    $j = json_decode(file_get_contents($f), true);
    if (!empty($j['name'])) $installed[strtolower($j['name'])] = $j['version'] ?? '?';
}
foreach ($files as $f) {
    $j = json_decode(file_get_contents($f), true);
    if (empty($j['require'])) continue;
    $owner = $j['name'] ?? $f;
    foreach ($j['require'] as $dep => $constraint) {
        if ($dep === 'php' || str_starts_with($dep, 'ext-') || str_starts_with($dep, 'lib-')) continue;
        /* Composer provides these; they are contracts, not downloads. */
        if (str_starts_with($dep, 'composer-runtime-api') || str_ends_with($dep, '-implementation')) continue;
        if (!isset($installed[strtolower($dep)])) {
            $missing[$dep][] = $owner;
        }
    }
}
ksort($missing);
echo "packages installed: ", count($installed), "\n";
echo "required but not installed: ", count($missing), "\n";
foreach ($missing as $dep => $owners) {
    echo "  MISSING $dep  <- ", implode(', ', array_slice($owners, 0, 2)), "\n";
}

exit($missing === [] ? 0 : 1);
