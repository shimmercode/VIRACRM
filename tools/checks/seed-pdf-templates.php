<?php
/** Seed PdfTemplates::definitions() into the database named by argv[1]. */
$root = getenv('VIRA_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$db = $argv[1] ?? '';
if ($db === '' || ! is_file($db)) { fwrite(STDERR, "usage: seed-pdf-templates.php <db>\n"); exit(2); }

putenv('DB_DATABASE=' . $db);
$_ENV['DB_DATABASE'] = $db;

$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$app->make('db')->statement('delete from settings where "group" = ?', ['pdf']);

foreach (App\Services\Pdf\PdfTemplates::definitions() as $row) {
    App\Models\Setting::query()->create($row);
}

App\Models\Setting::forget();

echo "OK " . count(App\Services\Pdf\PdfTemplates::definitions()) . " templates\n";
