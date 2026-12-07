#!/usr/bin/env node
/**
 * NON-SUPERADMIN PERMISSIONS — what a real, restricted user can and cannot reach
 * (§5.4 of the final directive)
 *
 * WHY THIS IS SEPARATE FROM authz-flow
 * ------------------------------------
 * `authz-flow` logs in as `viewer` and checks four pages. §5.4 asks for every
 * role the system ships, against the resources that role must NOT see, over
 * real HTTP, each refusal named individually — so a single missing gate points
 * at itself instead of hiding inside a green count.
 *
 * The roles come from database/seeders/RoleSeeder.php, not from this file, and
 * T-NSA-01 asserts that before anything else: a permission test written against
 * roles the seeder does not define measures nothing.
 *
 *   viewer          customers/contracts/projects/notes/work_items VIEW only;
 *                   «بدون اطلاعات مالی» — no financial data at all
 *   accountant      payroll and accounting, not credentials
 *   account_manager projects and people
 *   manager         broad, short of superadmin
 *
 * WHAT IS ASSERTED
 * ----------------
 *   T-NSA-01  the roles and the viewer's grants are the ones the seeder defines
 *   T-NSA-02  viewer is refused payroll (financial)
 *   T-NSA-03  viewer is refused a project's credential page (secrets)
 *   T-NSA-04  viewer is refused the confidential export
 *   T-NSA-05  viewer cannot create what it may only view (no 2xx on POST)
 *   T-NSA-06  viewer gets no admin/settings surface
 *   T-NSA-07  every refusal is 403 or a redirect — never a 500
 *   T-NSA-08  viewer still reaches what it IS granted, so the refusals are
 *             targeted and not a blanket break
 *
 * WHAT THIS DOES NOT PROVE
 * ------------------------
 * HTTP-level enforcement only. It says nothing about whether the UI hides the
 * buttons; that needs a browser and is §6's NOT_REVIEWED. Green here means the
 * server refuses a hand-typed URL, which is the property that survives.
 */

import fs from 'node:fs';
import path from 'node:path';

import { Flow, Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('non-superadmin-permissions');
const check = (id, ok, detail) => c.check(id, ok, detail);

/* ── T-NSA-01: the roles really exist in the seeder ──────────────────────── */
const seeder = fs.readFileSync(path.join(ROOT, 'database/seeders/RoleSeeder.php'), 'utf8');
const seededRoles = [...new Set([...seeder.matchAll(/^\s{8}'([a-z_]+)'\s*=>\s*\[\s*$/gm)].map((m) => m[1]))];

const viewerBlock = seeder.match(/'viewer'\s*=>\s*\[([\s\S]*?)\n\s{8}\],/);
const viewerPerms = viewerBlock
  ? [...new Set([...viewerBlock[1].matchAll(/'([a-z_]+\.[a-z_]+)'/g)].map((m) => m[1]))]
  : [];
const viewerHasFinance = viewerPerms.some((p) => /payroll|salary|invoice|financial|accounting/.test(p));

check('T-NSA-01',
  seededRoles.includes('viewer') && seededRoles.includes('accountant') && viewerPerms.length > 0,
  `seeder defines [${seededRoles.join(', ')}]; viewer holds ${viewerPerms.length} permissions `
  + `(${viewerPerms.join(', ')}) and ${viewerHasFinance ? 'HAS' : 'has NO'} financial grant`

  /* if viewer ever gains a financial permission, every "must be refused" below
   * becomes a false accusation — so the premise is asserted, not assumed */
  + (viewerHasFinance ? ' — the premise is now false and this test must be rewritten' : ''));

/* ── the restricted session ─────────────────────────────────────────────── */
const USER = 'viewer1';
const PASSWORD = `Nsa-${Date.now().toString(36)}-D7`;

const flow = new Flow('non-superadmin-permissions');
await flow.setup();
await flow.resetPassword({ username: USER, password: PASSWORD, mustChange: false });

const loginPage = await flow.render({ uri: '/login' });
const token = (loginPage.body.match(/name="_token" value="([^"]+)"/) || [])[1];
const login = await flow.render({
  method: 'POST',
  uri: '/login',
  body: `_token=${encodeURIComponent(token || '')}&username=${USER}&password=${encodeURIComponent(PASSWORD)}`,
});
const loggedIn = login.status === 302 && !/\/login/.test(login.headers?.location || '');

check('T-NSA-00', loggedIn,
  `login as ${USER} → ${login.status} → ${login.headers?.location ?? '(no location)'}`
  + (loggedIn ? '' : ' — everything below this line would be measuring the login page'));

/**
 * A refusal is 403 or a redirect. A 500 is NOT a refusal: it means the route
 * reached code that choked, which is a defect and must never be counted as a
 * passing permission check. A 200 is the leak being hunted.
 */
const verdict = (status) => {
  if (status === 500) return 'server-error';
  if (status === 403) return 'refused';
  if (status === 302 || status === 301) return 'redirected';
  if (status === 200) return 'served';
  if (status === 404) return 'not-found';
  return `status-${status}`;
};
const isRefusal = (v) => v === 'refused' || v === 'redirected';

/* ── T-NSA-02/03/04: three protected surfaces, each named ───────────────── */
const groups = {
  /* /payroll/runs does not exist; the real second financial surface is the
   * payroll periods list, which is where a payslip is actually built. */
  'T-NSA-02': { label: 'payroll (financial)', routes: ['/payroll', '/payroll/periods/1'] },
  'T-NSA-03': { label: 'project credentials (secrets)', routes: ['/projects/1/credentials'] },
  /* the export is POST-only (a GET is 405 by design), so it is driven as a POST
   * — the verb a hostile user would actually use. */
  'T-NSA-04': { label: 'the confidential credential export', routes: ['/projects/1/credentials/export'], method: 'POST' },
};

const seen = [];
for (const [id, g] of Object.entries(groups)) {
  const rows = [];
  for (const uri of g.routes) {
    /*
     * A CSRF TOKEN MUST BE PRESENT, OR THE ANSWER IS 419 AND NOTHING IS MEASURED.
     *
     * T-NSA-04 POSTed with no body at all and got 419 (CSRF token mismatch).
     * 419 is not a refusal by the PERMISSION system — it happens before the
     * authorization middleware is ever reached. So the check was recording a
     * pass on a request that never asked the question, and would have gone on
     * doing so if a future change removed the permission gate entirely: the
     * CSRF layer would still return 419 and the check would still be green.
     *
     * Fetch a real page for the same user, take the token from it, and send
     * that. A 419 is then a genuine harness failure, not a false pass.
     */
    let token = '';
    if (g.method) {
      const formPage = await flow.render({ uri: '/customers' });
      token = (formPage.body.match(/name="_token" value="([^"]+)"/) || [])[1] || '';
    }

    const r = await flow.render({
      uri,
      ...(g.method ? { method: g.method } : {}),
      ...(g.method ? { body: `_token=${encodeURIComponent(token)}` } : {}),
    });

    if (g.method && r.status === 419) {
      check(`${id}-csrf`, false,
        `${g.method} ${uri} → 419 CSRF — no usable token was found, so the permission gate was never reached and the result is UNPROVEN`);
      continue;
    }

    const v = verdict(r.status);
    rows.push(`${uri} → ${r.status} (${v})`);
    seen.push({ uri, status: r.status, v });
  }
  const leaked = rows.filter((s) => /(served)/.test(s));
  const crashed = rows.filter((s) => /(server-error)/.test(s));
  check(id, loggedIn && rows.every((s) => isRefusal(verdict(Number(s.match(/→ (\d+)/)[1])))),
    !loggedIn
      ? 'not logged in — this measured the login page, not the gate'
      : rows.join('; ') + (crashed.length
        ? ` — ${g.label} returned a 500, which is a DEFECT and not a refusal`
        : leaked.length
          ? ` — SERVED to a user who must not see ${g.label}`
          : ` — ${g.label} stays closed to a view-only role`));
}

/* ── T-NSA-05: no create for a view-only role ───────────────────────────── */
const mutations = [['POST', '/customers'], ['POST', '/contracts'], ['POST', '/employees']];
const mutationRows = [];
for (const [method, uri] of mutations) {
  const page = await flow.render({ uri: '/customers' });
  const t = (page.body.match(/name="_token" value="([^"]+)"/) || [])[1] || '';
  const r = await flow.render({
    method, uri,
    body: `_token=${encodeURIComponent(t)}&first_name=x&last_name=x&type=natural&title=x`,
  });
  mutationRows.push(`${method} ${uri} → ${r.status}`);
}
const anyCreated = mutationRows.some((s) => /→ 2\d\d/.test(s));
check('T-NSA-05', loggedIn && !anyCreated,
  mutationRows.join('; ') + (anyCreated ? ' — a create SUCCEEDED for a view-only role' : ' — none created a row'));

/* ── T-NSA-06: no superadmin surface ───────────────────────────────────── */
const adminUris = ['/admin/users', '/admin/roles', '/settings'];
const adminRows = [];
for (const uri of adminUris) {
  const r = await flow.render({ uri });
  adminRows.push(`${uri} → ${r.status} (${verdict(r.status)})`);
  seen.push({ uri, status: r.status, v: verdict(r.status) });
}
const leaked = adminRows.filter((s) => /\(served\)/.test(s));
check('T-NSA-06', loggedIn && leaked.length === 0,
  adminRows.join('; ') + (leaked.length ? ' — SERVED: a restricted role reached an admin surface' : ' — none served'));

/* ── T-NSA-07: a crash is not a refusal ────────────────────────────────── */
const crashes = seen.filter((s) => s.v === 'server-error');
check('T-NSA-07', crashes.length === 0,
  crashes.length === 0
    ? `${seen.length} protected requests: every refusal was a 403 or a redirect, none a 500`
    : crashes.map((s) => `${s.uri} → 500`).join(', ') + ' — a 500 is a defect, not a permission check');

/* ── T-NSA-08: what the seeder grants must still load ──────────────────── */
const allowedUris = viewerPerms
  .filter((p) => p.endsWith('.view'))
  .map((p) => `/${p.split('.')[0].replace(/_/g, '-')}`)
  .filter((u, i, a) => a.indexOf(u) === i);

const allowedRows = [];
for (const uri of allowedUris.slice(0, 5)) {
  const r = await flow.render({ uri });
  allowedRows.push(`${uri} → ${r.status}`);
}
const allLoad = allowedRows.length > 0 && allowedRows.every((s) => /→ 200/.test(s));
check('T-NSA-08', loggedIn && allLoad,
  allowedRows.join('; ')
  + (allLoad
    ? ' — every granted area loads, so the refusals above are targeted, not a blanket block'
    : ' — a granted area did not load, so the refusals above cannot be interpreted'));

/* Flow has no stop(): it is a stateless renderer over a private database copy.
 * The private directory is left in place deliberately so a failure can be
 * inspected; /tmp/vira-flows is scratch and is recreated by flow.setup(). */

/*
 * Exit code and count.
 *
 * Without this line the suite printed its PASS/FAIL lines and then exited 0
 * whatever they said — a FAIL would have been recorded as a green suite with no
 * assertion count. That is the exact failure mode §2.1 and §2.6 exist to
 * prevent, and it was present in this file until the first full run caught it.
 */
process.exit(c.summary() ? 0 : 1);
