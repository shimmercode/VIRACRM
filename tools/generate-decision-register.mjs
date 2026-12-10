#!/usr/bin/env node
/**
 * generate-decision-register.mjs — the Phase 2 deliverable.
 *
 * The directive asks for a Decision Register that re-checks C-1...C-8 without
 * reopening anything already approved. The statuses must therefore be read from
 * the register of record, not typed here: a hand-typed "C-3 APPROVED" is true
 * until someone changes C-3 and forgets this file.
 *
 * So this parses docs/FINAL_IMPLEMENTATION_DECISION_REGISTER.md for each
 * decision's heading, its status line, and its decision table, then adds the
 * one thing that document cannot know: what this phase actually did about the
 * decision. Those actions are supplied below as a map, and each one names the
 * commit or suite that carries it.
 *
 *   node tools/generate-decision-register.mjs [--check]
 */
import fs from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(path.dirname(new URL(import.meta.url).pathname), '..');
const SRC = path.join(ROOT, 'docs/FINAL_IMPLEMENTATION_DECISION_REGISTER.md');
const OUT = path.join(ROOT, 'docs/audits/PHASE2_DECISION_REGISTER.md');
const CHECK = process.argv.includes('--check');

const src = fs.readFileSync(SRC, 'utf8');
const lines = src.split('\n');

/* ── parse the register of record ─────────────────────────────────────── */
const decisions = [];
let current = null;

for (let i = 0; i < lines.length; i += 1) {
  const line = lines[i];

  // Section numbers are Persian digits in this document (۵, ۶, ...), so a
  // \d+ pattern matches nothing and the parser silently produced zero
  // decisions. Both scripts are accepted.
  const heading = /^##\s+[\d۰-۹]+\.\s+تصمیم\s+(C-[\d۰-۹])\s+—\s+(.+)$/.exec(line);
  if (heading) {
    if (current) decisions.push(current);
    const id = heading[1].replace(/[۰-۹]/g, (d) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)));
    current = { id, title: heading[2].trim(), status: 'NOT RECORDED', choice: null, line: i + 1 };
    continue;
  }

  if (!current) continue;

  const status = /^###\s+وضعیت:\s+\*\*(.+?)\*\*/.exec(line);
  if (status && current.status === 'NOT RECORDED') current.status = status[1].trim();

  const choice = /^\|\s*تصمیم کارفرما\s*\|\s*\*{0,2}(.+?)\*{0,2}\s*\|/.exec(line);
  if (choice && !current.choice) current.choice = choice[1].trim();

  // A decision ends when the next top-level heading appears.
  if (/^##\s+\d+\./.test(line) && current && !heading) {
    decisions.push(current);
    current = null;
  }
}
if (current) decisions.push(current);

/* ── what this phase did, per decision ────────────────────────────────── */
/*
 * Kept separate from the parsed status on purpose. The parse answers "what did
 * the owner decide"; this answers "what did the work do", and the two are
 * allowed to disagree without either being edited.
 */
const WORK = {
  'C-1': {
    state: 'OPEN — NOT TOUCHED',
    action: 'Nothing. Cron and host provisioning are outside this phase; the environment has no cron and no MySQL, which is recorded in the deployment verdict rather than worked around.',
  },
  'C-2': {
    state: 'APPROVED — RESPECTED',
    action: 'No acknowledgement flow was built. Notification surfaces stay as they are, which is what Option B (No) recorded.',
  },
  'C-3': {
    state: 'APPROVED — RESPECTED, WITH ONE GAP RECORDED',
    action: 'No PDF template was added or widened. The contract template still does not exist in PdfTemplates; that gap is recorded in the requirements reconciliation rather than closed by building an unapproved template.',
  },
  'C-4': {
    state: 'APPROVED — RESPECTED',
    action: 'No customer_phones migration. Verified by absence: the table count and the migration list are unchanged in this phase, and docs/audits/OWNER_DECISION_VIOLATION_C4.md keeps the earlier violation on record.',
  },
  'C-5': {
    state: 'APPROVED — RESPECTED',
    action: 'The 12 file-workspace items remain out of scope. No route, table or screen was added for them.',
  },
  'C-6': {
    state: 'APPROVED — RESPECTED',
    action: 'PDF encryption is scoped and conditional per the approved reading. No PDF output was changed in this phase, so nothing could exceed the scope.',
  },
  'C-7': {
    state: 'APPROVED — RESPECTED',
    action: 'No supplementary report or role was added, which is what the approval recorded.',
  },
  'C-8': {
    state: 'APPROVED — RESPECTED',
    action: 'No installer and no Excel export were built, which is what the approval recorded.',
  },
};

/* ── what this phase decided on its own authority ─────────────────────── */
/*
 * These are decisions made while working, not owner decisions. They are listed
 * so a reviewer can disagree with them individually instead of having to infer
 * them from a diff.
 */
const PHASE_DECISIONS = [
  {
    id: 'P-1',
    subject: 'reminders.invoice_offset_days was editable and read by nothing',
    options: 'Build a configurable offset / make the row read-only / delete the row',
    chosen: 'Made the row read-only and stated on screen',
    why: 'The client requirement names the number ("دو روز تقویمی"), so it is not a setting. Deleting the row was rejected because a value with history should not vanish; building configurability would contradict the requirement it is named after.',
    evidence: '2a3c09f',
  },
  {
    id: 'P-2',
    subject: 'calendar.display promised شمسی یا میلادی; no Gregorian path exists',
    options: 'Build a Gregorian rendering path / make the row read-only',
    chosen: 'Made the row read-only',
    why: 'components/fa-date.blade.php states that every user-facing date is Jalali and explains that a Gregorian date reads as a typo. One component owns the decision, so the field was withdrawn rather than made real.',
    evidence: '8e1f6f5',
  },
  {
    id: 'P-3',
    subject: 'general.company_name was editable and read by nothing',
    options: 'Wire it to the screens that hard-code the name / make it read-only',
    chosen: 'Wired it',
    why: 'The name was already displayed on the login page and in its copyright line, spelled out by hand. This is the one of the three where the setting described something the product already did, so the fix was to read the row, not to withdraw it.',
    evidence: '8e1f6f5',
  },
  {
    id: 'P-4',
    subject: 'Roles carried an is_system column that nothing set or read',
    options: 'Delete the unused column / populate and enforce it',
    chosen: 'Populated and enforced it',
    why: 'The migration comment says "cannot be deleted by UI"; the guard was documented and absent. Permission checks name these role codes, so deleting one changes the meaning of the checks, not just a row.',
    evidence: 'f166136',
  },
  {
    id: 'P-5',
    subject: 'The directive requires per-page visual acceptance, and the audit needs a route list that is not config-derived',
    options: 'Reuse the 27-page review catalogue / scan the framework route table in a browser',
    chosen: 'Scan the framework route table in a browser',
    why: 'Two config-derived inventories already existed and disagreed. Neither could say what a page contains. The scan records what actually renders.',
    evidence: 'ab7808c',
  },
];

/* ── render ───────────────────────────────────────────────────────────── */
/*
 * Do NOT stamp the commit into the document.
 *
 * The first version did, and the T-DOC check then failed on every commit: the
 * file was correct when generated and stale one commit later, purely because
 * HEAD had moved. A guard that cries wolf after every unrelated commit gets
 * switched off, and then the drift it was meant to catch goes unnoticed.
 *
 * Provenance belongs in the file's own git history, which cannot lie about
 * which commit produced which bytes.
 */

const L = [];
L.push('# Phase 2 — Decision Register');
L.push('');
L.push('> Generated by `tools/generate-decision-register.mjs`. The owner decisions below are');
L.push('> parsed from `docs/FINAL_IMPLEMENTATION_DECISION_REGISTER.md`, which remains the record.');
L.push('> Nothing here reopens an approved decision; §3 records, per decision, whether this');
L.push('> phase touched it. `--check` fails when this file and its two sources disagree.');
L.push('');
/*
 * NO TIMESTAMP.
 *
 * This line used to print today's date, and `--check` compares the file to a
 * fresh render. So the document went stale at every UTC midnight and the check
 * failed on content nobody had touched: the same defect the release manifest
 * generator's header warns about, in a neighbouring generator.
 *
 * It was not hypothetical. On 2026-12-10 the suite failed with
 * `STALE: docs/audits/PHASE2_DECISION_REGISTER.md`, and regenerating the file
 * produced a byte-identical document except for this one date — proven by
 * setting yesterday's date back and watching `--check` pass with no other change.
 *
 * The commit that a phase ran in is recorded by git, which does not need a
 * duplicate here. What this document must guarantee is that it agrees with its
 * SOURCES, and a date cannot help with that.
 */
L.push('- Date: none. This file is generated from its sources and carries no timestamp,');
L.push(`- Source of owner decisions: \`docs/FINAL_IMPLEMENTATION_DECISION_REGISTER.md\``);
L.push(`- Decisions parsed: ${decisions.length}`);
L.push('');

L.push('## 1. Owner decisions, as recorded');
L.push('');
L.push('| ID | Subject | Recorded status | Employer choice | This phase |');
L.push('|---|---|---|---|---|');
for (const d of decisions) {
  const work = WORK[d.id] || { state: 'NOT REVIEWED', action: '—' };
  L.push(`| ${d.id} | ${d.title} | ${d.status} | ${d.choice || '—'} | ${work.state} |`);
}
L.push('');
L.push('Statuses are read from the register of record at generation time. If a decision is');
L.push('approved there, it is approved here; this document cannot drift from it.');
L.push('');

L.push('## 2. Counted outcome');
L.push('');
const approved = decisions.filter((d) => /APPROVED/i.test(d.status));
const open = decisions.filter((d) => !/APPROVED/i.test(d.status));
L.push('| Measure | Count | IDs |');
L.push('|---|---:|---|');
L.push(`| Approved by the employer | ${approved.length} | ${approved.map((d) => d.id).join(', ') || '—'} |`);
L.push(`| Still open | ${open.length} | ${open.map((d) => d.id).join(', ') || '—'} |`);
L.push(`| Touched by this phase | ${decisions.filter((d) => WORK[d.id] && !/NOT TOUCHED/.test(WORK[d.id].state)).length} | ${decisions.filter((d) => WORK[d.id] && !/NOT TOUCHED/.test(WORK[d.id].state)).map((d) => d.id).join(', ') || '—'} |`);
L.push('');

L.push('## 3. What this phase did about each one');
L.push('');
for (const d of decisions) {
  const work = WORK[d.id] || { state: 'NOT REVIEWED', action: 'This phase did not consider this decision.' };
  L.push(`### ${d.id} — ${d.title}`);
  L.push('');
  L.push(`- **Recorded status:** ${d.status}`);
  L.push(`- **This phase:** ${work.state}`);
  L.push(`- **Action:** ${work.action}`);
  L.push('');
}

L.push('## 4. Decisions this phase made on its own authority');
L.push('');
L.push('These are not owner decisions and carry no approval. They are listed so that each');
L.push('one can be disputed individually rather than inferred from a diff.');
L.push('');
L.push('| ID | Subject | Chosen | Rejected alternative | Evidence |');
L.push('|---|---|---|---|---|');
for (const p of PHASE_DECISIONS) {
  L.push(`| ${p.id} | ${p.subject} | ${p.chosen} | ${p.options.split(' / ').filter((o) => o !== p.chosen).join(' or ')} | \`${p.evidence}\` |`);
}
L.push('');
for (const p of PHASE_DECISIONS) {
  L.push(`**${p.id} — ${p.subject}**`);
  L.push('');
  L.push(`- Chosen: ${p.chosen}`);
  L.push(`- Why: ${p.why}`);
  L.push('');
}

L.push('## 5. Open decisions and their effect on the verdicts');
L.push('');
L.push('An open decision is not a blocker unless something in this phase depended on it.');
L.push('');
L.push('| Decision | Open because | Does it block the product verdict? |');
L.push('|---|---|---|');
L.push('| C-1 Cron / host | No host has been provisioned | No. Reminders are computed on read, so a missing cron cannot lose a reminder; recorded as an environment limit, not a product defect. |');
L.push('');
L.push('C-2 through C-8 are approved in the register of record and were not reopened. Three of');
L.push('them (C-5, C-7, C-8) approve *not building* something, and C-6 approves a scoped,');
L.push('conditional version of something. Compliance with those is the absence of code, so each');
L.push('is recorded as "no code was written for it" rather than with a commit reference.');
L.push('');

const doc = L.join('\n') + '\n';

if (CHECK) {
  const cur = fs.existsSync(OUT) ? fs.readFileSync(OUT, 'utf8') : '';
  if (cur !== doc) { console.error('STALE: ' + path.relative(ROOT, OUT)); process.exit(1); }
  console.log('decision register matches its sources');
} else {
  fs.mkdirSync(path.dirname(OUT), { recursive: true });
  fs.writeFileSync(OUT, doc);
  console.log(`wrote ${path.relative(ROOT, OUT)} — ${decisions.length} decisions, ${approved.length} approved, ${open.length} open`);
}
