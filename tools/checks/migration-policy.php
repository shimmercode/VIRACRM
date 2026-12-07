<?php

declare(strict_types=1);

/**
 * THE ONLY WAY A TOOL ASKS "MAY THIS MIGRATION RUN?"
 *
 * Every tool in this repository used to answer that question with its own
 * hand-maintained list:
 *
 *   tools/migrate.php              C4_GATED_MIGRATIONS
 *   tools/checks/make-test-db.php  $forbidden
 *   tools/checks/query-performance.php  $forbidden
 *   tests/support/DatabaseHarness.php   FORBIDDEN_MIGRATIONS
 *   tools/checks/lib/flow-harness.mjs   PENDING_MIGRATIONS (by omission)
 *
 * Five lists. On 2026-12-04 one of them was missing an entry and the blocked
 * migration ran against the real development database. A rule that lives in
 * five places is five rules, four of which are wrong at any given time.
 *
 * This script is the single answer. It is deliberately tiny and dependency-free
 * apart from the policy class itself, so a shell script, a Node tool and a PHP
 * tool can all call it and get the same verdict:
 *
 *   php tools/checks/migration-policy.php --allow <migration-name>
 *       exit 0 = may run in this context
 *       exit 1 = must not run
 *
 *   php tools/checks/migration-policy.php --list
 *       prints `<state>\t<name>` for every migration on disk, one per line
 *
 *   php tools/checks/migration-policy.php --json
 *       the same as --list, as JSON
 *
 * IMPORTANT: `--allow` answers "is this UNRESTRICTED?" only. A BLOCKED
 * migration is not allowed here even when a grant exists on the command line,
 * because a tool that is preparing a database for other purposes is not the
 * place a grant is honoured. Grants are consumed by the migration itself.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Support\Migrations\MigrationPolicy;

$args = array_slice($argv, 1);

if ($args === [] || in_array('--help', $args, true)) {
    fwrite(STDERR, "usage: migration-policy.php --allow <migration> | --list | --json\n");
    exit(2);
}

if ($args[0] === '--allow') {
    $name = $args[1] ?? '';

    if ($name === '') {
        fwrite(STDERR, "missing migration name\n");
        exit(2);
    }

    /* Strip a .php suffix so callers may pass either a file name or a name. */
    $name = str_replace('.php', '', basename($name));

    $state = MigrationPolicy::for($name);

    if ($state === MigrationPolicy::UNRESTRICTED) {
        exit(0);
    }

    fwrite(STDERR, "{$name}: {$state} — not permitted in this context\n");

    exit(1);
}

if ($args[0] === '--list') {
    foreach (MigrationPolicy::onDisk() as $name) {
        echo MigrationPolicy::for($name) . "\t" . $name . "\n";
    }

    exit(0);
}

if ($args[0] === '--json') {
    $out = [];

    foreach (MigrationPolicy::onDisk() as $name) {
        $out[$name] = [
            'state'    => MigrationPolicy::for($name),
            'decision' => MigrationPolicy::decisionFor($name),
        ];
    }

    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

    exit(0);
}

fwrite(STDERR, "unknown option: {$args[0]}\n");
exit(2);
