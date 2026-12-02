<?php
/**
 * Render one project PDF's HTML against the database named by argv[1].
 *
 * Used by settings-page to prove that a template edited on the settings screen
 * reaches the document — the last link in a chain that is easy to leave half
 * wired, because saving the row always works.
 *
 * Prints the HTML so the caller can grep it. Exits 2 rather than 1 on a setup
 * problem so a test can tell "the document refused to build" from "the helper
 * was called wrong".
 */
$root = getenv('VIRA_ROOT') ?: dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$db = $argv[1] ?? '';
if ($db === '' || ! is_file($db)) {
    fwrite(STDERR, "usage: render-project-pdf.php <db>\n");
    exit(2);
}

putenv('DB_DATABASE=' . $db);
$_ENV['DB_DATABASE'] = $db;

$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$project = App\Models\Project::query()->orderBy('id')->first();

if ($project === null) {
    fwrite(STDERR, "no project row in the database to render\n");
    exit(2);
}

echo (new App\Services\Pdf\ProjectPdf(new App\Services\Pdf\PdfEngine()))->html($project);
