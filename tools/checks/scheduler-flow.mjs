#!/usr/bin/env node
/**
 * VIRA CRM — the Scheduler's real execution path (REQ-05.17 / REQ-12.05).
 *
 * WHAT IS AND IS NOT CLAIMED HERE
 * -------------------------------
 * This suite proves the COMMAND the schedule entry runs actually works: it
 * creates the obligations a project's schedule implies, and running it twice
 * creates nothing the second time.
 *
 * It does NOT claim cron is configured on the target host. Laravel's scheduler
 * fires only when the host calls `schedule:run` once a minute; this repository
 * cannot create that entry and the host's cron availability is unverified
 * (docs/FINAL_BLOCKER_REGISTER.md V-1, gate PG-3). Certifying host cron
 * requires evidence FROM that host, and no test in this file can produce it.
 *
 * WHY THE COMMAND IS CALLED IN-PROCESS
 * ------------------------------------
 * The schedule entry uses `->call()` rather than `->command()` on purpose:
 * `Schedule::command()` builds a shell string through ProcessUtils, and
 * proc_open throws SPAWN_UNSUPPORTED in the PHP-WASM runtime — which took down
 * `schedule:list`, `migrate` and every other artisan command merely by
 * REGISTERING the schedule. `call()` runs in-process through Artisan, touching
 * no process API. This suite exercises the same path for the same reason.
 *
 * THE DEFECT THIS SUITE EXISTS FOR
 * --------------------------------
 * The suite was written after finding that `vira:generate-work-items` reported
 * "0 created, بدون تغییر" for every project on every run — and it was not
 * broken. DemoDataSeeder created SEO projects but no `seo_project_details` row,
 * and the generator reads invoice_due_date / report_due_date from there and
 * deliberately invents nothing when they are absent. The command was being
 * given nothing to do. A Scheduler entry that can never produce work is not a
 * tested Scheduler entry.
 *
 *   T-SCHED-01  the generator CREATES the obligations a schedule implies
 *   T-SCHED-02  a second run creates nothing (idempotent)
 *   T-SCHED-03  the UNIQUE(project, kind, period) index is what makes it safe
 *   T-SCHED-04  the schedule entry is registered, daily at 06:00, without overlap
 *   T-SCHED-05  --dry-run reports work without writing it
 *   T-SCHED-06  a project with no schedule row produces no obligation
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const c = new Checks('scheduler');
const check = (id, ok, detail) => c.check(id, ok, detail);

/*
 * EVERY PROBE RUNS AGAINST A PRIVATE COPY.
 *
 * The first version passed process.env straight through and therefore ran
 * `vira:generate-work-items` against DB_DATABASE itself — which under the
 * runner is the shared base database. The command creates work items and
 * writes audit rows, so the run ended with:
 *
 *     ── shared database untouched ──
 *       BAD audit_logs  e3b0c44298… -> e5db7574f2…
 *       BAD work_items  eb0fa5bf2d… -> a267c97061…
 *     isolation  SHARED DATABASE WAS MODIFIED
 *
 * The isolation guard was right and this suite was the violator. A regression
 * suite that mutates the database every other suite measures is worse than no
 * suite: the next run starts from a different state and the numbers stop being
 * comparable.
 *
 * Each probe now gets its own copy in a throwaway directory, and the copy is
 * removed afterwards. The base database is read exactly once, to make the copy.
 */
const BASE_DB = process.env.VIRA_BASE_DB || process.env.DB_DATABASE;
const WORK = fs.mkdtempSync(path.join('/tmp', 'vira-sched-'));

if (!BASE_DB || !fs.existsSync(BASE_DB)) {
  console.error(`no base database at ${BASE_DB || '(unset)'}; set VIRA_BASE_DB.`);
  process.exit(2);
}

const PRIVATE_DB = path.join(WORK, 'scheduler.sqlite');
fs.copyFileSync(BASE_DB, PRIVATE_DB);
for (const suffix of ['-wal', '-shm']) {
  if (fs.existsSync(BASE_DB + suffix)) fs.copyFileSync(BASE_DB + suffix, PRIVATE_DB + suffix);
}

/* The probe environment: anything else the caller had, but pointing at the copy. */
const PROBE_ENV = { ...process.env, DB_DATABASE: PRIVATE_DB };

/* Each probe is its own PHP process: the generator takes a Cache lock, and a
 * shared process would carry state between assertions. */
const probe = (body) => {
  const file = path.join('/tmp', `vira-sched-${Date.now()}-${Math.random().toString(36).slice(2)}.php`);
  /*
   * The probe writes its result to a FILE, never to stdout.
   *
   * Artisan::output() and any notice along the way land on stdout, and the PHP
   * runtime prints its own timing line there too. Reading the result from
   * stdout meant a single deprecation notice turned a correct run into
   * "probe failed" — the assertions were fine, the transport was not.
   */
  const src = `<?php
$O = '${file}.out';
$emit = function ($payload) use ($O) { file_put_contents($O, json_encode($payload)); };
try {
    require '${ROOT}/vendor/autoload.php';
    $app = require '${ROOT}/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    $db = $app['db'];
    $result = (function () use ($db) {
${body}
    })();
    $emit($result);
} catch (Throwable $e) {
    $emit(['error' => get_class($e) . ': ' . $e->getMessage()]);
}
`;
  const phpFile = `${file}.php`;
  fs.writeFileSync(phpFile, src);

  const run = spawnSync(process.execPath, [
    path.join(ROOT, 'docs/tools/php-cli.mjs'), phpFile,
  ], { cwd: ROOT, encoding: 'utf8', timeout: 180_000, env: PROBE_ENV });

  let parsed = {};
  try {
    parsed = JSON.parse(fs.readFileSync(`${file}.out`, 'utf8'));
  } catch {
    parsed = { error: (run.stdout || '') + (run.stderr || '') };
  }

  for (const f of [phpFile, `${file}.out`]) {
    try { fs.rmSync(f, { force: true }); } catch { /* best effort */ }
  }

  return parsed;
};

/* ── T-SCHED-01: it creates the obligations a schedule implies ────────── */
const created = probe(`
    $before = $db->table('work_items')->count();

    /* Delete one project's open items so there is real work to do. A run that
     * has nothing to create proves nothing, which is exactly how the original
     * defect stayed invisible. */
    $victim = $db->table('work_items')->where('state', 'pending')->value('project_id');
    $removed = $victim ? $db->table('work_items')->where('project_id', $victim)
        ->where('state', 'pending')->delete() : 0;

    $code = Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items');
    $output = Illuminate\\Support\\Facades\\Artisan::output();
    $after = $db->table('work_items')->count();

    return [
        'before' => $before, 'removed' => $removed, 'after' => $after,
        'exit' => $code, 'output' => trim($output), 'victim' => $victim,
    ];
`);

check('T-SCHED-01',
  !created.error && created.exit === 0 && created.after > created.before - created.removed,
  created.error
    ? `probe failed: ${String(created.error).slice(0, 200)}`
    : `removed ${created.removed} pending item(s) from project #${created.victim}, `
      + `then the scheduled command recreated to ${created.after} rows `
      + `(was ${created.before}): ${String(created.output).split('\n').pop()}`);

/* ── T-SCHED-02: a second run creates nothing ─────────────────────────── */
const again = probe(`
    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items');
    $first = $db->table('work_items')->count();

    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items');
    $second = $db->table('work_items')->count();

    return ['first' => $first, 'second' => $second];
`);

check('T-SCHED-02',
  !again.error && again.first === again.second,
  again.error
    ? `probe failed: ${String(again.error).slice(0, 200)}`
    : `two consecutive runs: ${again.first} then ${again.second} rows — `
      + `${again.first === again.second ? 'nothing created twice' : 'THE SECOND RUN DUPLICATED WORK'}`);

/* ── T-SCHED-03: the unique index is what makes concurrency safe ──────── */
const index = probe(`
    $idx = [];
    foreach ($db->select("pragma index_list('work_items')") as $i) {
        $cols = array_map(fn ($x) => $x->name, $db->select("pragma index_info('{$i->name}')"));
        $idx[] = ['name' => $i->name, 'unique' => (bool) $i->unique, 'columns' => $cols];
    }
    return $idx;
`);

const uniqueOnPeriod = Array.isArray(index)
  && index.some((i) => i.unique
    && ['project_id', 'kind', 'period'].every((col) => i.columns.includes(col)));

check('T-SCHED-03', uniqueOnPeriod,
  uniqueOnPeriod
    ? 'a UNIQUE index covers (project_id, kind, period), so a concurrent second '
      + 'run cannot duplicate an obligation even if it takes the lock'
    : `no UNIQUE index over (project_id, kind, period): ${JSON.stringify(index).slice(0, 240)}`);

/* ── T-SCHED-04: the entry is registered as designed ──────────────────── */
const bootstrap = fs.readFileSync(path.join(ROOT, 'bootstrap/app.php'), 'utf8');

const hasEntry = /withSchedule\(/.test(bootstrap);
const dailySix = /dailyAt\('06:00'\)/.test(bootstrap);
const noOverlap = /withoutOverlapping\(/.test(bootstrap);
const oneServer = /onOneServer\(\)/.test(bootstrap);
const usesCall = /->call\(function/.test(bootstrap);
const namesIt = /->name\('vira:generate-work-items'\)/.test(bootstrap);

check('T-SCHED-04',
  hasEntry && dailySix && noOverlap && oneServer && usesCall && namesIt,
  `registered=${hasEntry} dailyAt06:00=${dailySix} withoutOverlapping=${noOverlap} `
  + `onOneServer=${oneServer} inProcess=${usesCall} named=${namesIt} — `
  + `call() is required here: Schedule::command() shells out and proc_open is `
  + `unsupported in this runtime`);

/* ── T-SCHED-05: --dry-run writes nothing ─────────────────────────────── */
const dry = probe(`
    $victim = $db->table('work_items')->where('state', 'pending')->value('project_id');
    $db->table('work_items')->where('project_id', $victim)->where('state', 'pending')->delete();
    $before = $db->table('work_items')->count();

    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--dry-run' => true]);
    $output = Illuminate\\Support\\Facades\\Artisan::output();
    $after = $db->table('work_items')->count();

    return ['before' => $before, 'after' => $after, 'output' => trim($output)];
`);

check('T-SCHED-05',
  !dry.error && dry.before === dry.after,
  dry.error
    ? `probe failed: ${String(dry.error).slice(0, 200)}`
    : `--dry-run reported "${String(dry.output).split('\n').pop()}" and wrote nothing `
      + `(${dry.before} rows before and after)`);

/* ── T-SCHED-06: no schedule row means no obligation, by design ───────── */
const noSchedule = probe(`
    $design = $db->table('projects')->where('type', 'design')->first();
    $detail = $design
        ? $db->table('seo_project_details')->where('project_id', $design->id)->count()
        : 0;

    $before = $db->table('work_items')->where('project_id', $design->id ?? 0)->count();
    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items');
    $after = $db->table('work_items')->where('project_id', $design->id ?? 0)->count();

    return [
        'project' => $design->id ?? null, 'detail_rows' => $detail,
        'before' => $before, 'after' => $after,
    ];
`);

check('T-SCHED-06',
  !noSchedule.error && noSchedule.before === noSchedule.after,
  noSchedule.error
    ? `probe failed: ${String(noSchedule.error).slice(0, 200)}`
    : `non-SEO project #${noSchedule.project} has ${noSchedule.detail_rows} schedule row(s) `
      + `and gained no obligation (${noSchedule.before} -> ${noSchedule.after}) — the `
      + `generator invents no date where none was given`);

fs.rmSync(WORK, { recursive: true, force: true });

process.exit(c.summary() ? 0 : 1);
