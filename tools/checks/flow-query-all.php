<?php

/**
 * DEVELOPMENT ONLY — run one read-only SQL query and print EVERY row as JSON.
 *
 *   php tools/checks/flow-query-all.php <db-path> "select key from settings"
 *
 *   → [{"key":"contracts.expiry_warning_days"},{"key":"backup.retain_daily"}, ...]
 *
 * WHY THIS EXISTS NEXT TO flow-query.php
 * --------------------------------------
 * `flow-query.php` prints the first column of the FIRST row, which is the right
 * shape for "how many rows" and the wrong shape for "which rows". settings-page
 * needed the second: it builds a full form payload from every seeded setting so
 * a partial POST cannot be mistaken for a save that did nothing.
 *
 * Without this, that test guessed the key list — and the guess went stale the
 * moment a new setting was seeded. The failure it produced ("the save did not
 * persist") was caused by the test posting four of seven fields, and it accused
 * the product of a defect it did not have. Reading the keys from the database
 * removes the guess.
 *
 * SELECT only, same as its sibling: an assertion must not be able to mutate.
 */

$dbPath = $argv[1] ?? null;
$sql = $argv[2] ?? null;

if ($dbPath === null || $sql === null) {
    fwrite(STDERR, "usage: flow-query-all.php <db-path> \"<select ...>\"\n");
    exit(2);
}

if (! is_file($dbPath)) {
    fwrite(STDERR, "no database at {$dbPath}\n");
    exit(2);
}

if (! preg_match('/^\s*select\b/i', $sql)) {
    fwrite(STDERR, "only SELECT is allowed\n");
    exit(2);
}

try {
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 10,
    ]);

    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'query failed: ' . $e->getMessage() . "\n");
    exit(1);
}
