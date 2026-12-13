<?php
/**
 * Seed PdfTemplates::definitions() into the database named by argv[1].
 *
 * WHY THE DELETE IS KEYED ON `key`, NOT ON `group`
 * ------------------------------------------------
 * It used to be `delete from settings where "group" = 'pdf'`, which assumed the
 * group column always agrees with the prefix. That assumption is not enforced
 * anywhere — `group` is a free-text column with a default of 'general' — so a
 * row whose key is `pdf.credential.notice` but whose group is 'general' would
 * survive the delete and then collide on `settings_key_unique` during the
 * re-insert.
 *
 * That collision does not surface as a readable error in this runtime. PHP-WASM
 * turns an uncaught exception into `RuntimeError: unreachable` and the message
 * is lost, so the suite reported `T-SET-PDF-seed` with the first line of the
 * trap ("wasm://wasm/php.wasm …") and eight other checks fell over silently
 * behind it. A fixture whose failure mode is an unreadable VM trap wastes far
 * more time than the one it saves, so the delete now names the rows it means.
 */
$root = getenv('VIRA_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$db = $argv[1] ?? '';
if ($db === '' || ! is_file($db)) { fwrite(STDERR, "usage: seed-pdf-templates.php <db>\n"); exit(2); }

putenv('DB_DATABASE=' . $db);
$_ENV['DB_DATABASE'] = $db;

$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$definitions = App\Services\Pdf\PdfTemplates::definitions();
$keys = array_column($definitions, 'key');

// Remove exactly the rows this script is about to write, whatever their group.
$app->make('db')->table('settings')->whereIn('key', $keys)->delete();

foreach ($definitions as $row) {
    App\Models\Setting::query()->create($row);
}

App\Models\Setting::forget();

echo 'OK ' . count($definitions) . " templates\n";
