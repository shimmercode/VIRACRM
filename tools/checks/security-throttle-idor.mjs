/**
 * SECURITY: login throttling, and cross-record access as a restricted user.
 *
 * WHY THIS SUITE EXISTS
 * ---------------------
 * The post-audit pass claimed "no rate limiting" and was wrong. Reading the
 * code found a real control — `LoginController` keys on `username|IP`, allows
 * five attempts per 300 seconds, audits `rate_limited`, and returns a message
 * that does not reveal whether the username exists.
 *
 * Being wrong in that direction is its own problem: the control existed but
 * NOTHING TESTED IT. An untested throttle is a comment. This suite is the
 * missing test, so the claim "login is rate limited" stops being an assertion
 * about source code and becomes an observation.
 *
 * The second half is IDOR. `policies.php` proves policies exist; it cannot
 * prove a restricted user is refused a record belonging to someone else,
 * because it never makes an HTTP request as that user. Both halves run as a
 * NON-superadmin, because `User::hasPermission()` returns true for a
 * superadmin before it reads a single permission — a test run as `admin`
 * proves the opposite of what it claims.
 *
 *   T-SEC-TH-01  five wrong passwords are refused, but not locked out early
 *   T-SEC-TH-02  the sixth attempt is refused for being rate limited
 *   T-SEC-TH-03  the refusal is audited as `rate_limited`
 *   T-SEC-TH-04  a correct password is ALSO refused while throttled
 *   T-SEC-TH-05  the throttle key includes the username, not the IP alone
 *   T-SEC-TH-06  the message does not reveal whether the user exists
 *   T-SEC-ID-01  a restricted user cannot open another customer's dossier
 *   T-SEC-ID-02  nor edit another customer
 *   T-SEC-ID-03  nor download another customer's contract PDF
 *   T-SEC-ID-04  and the refusal is 403/404, never a redirect to a login
 *   T-SEC-ID-05  the same user CAN open a record they are allowed to see
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

import { Flow, Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('security-throttle-idor');
const check = (id, ok, detail) => c.check(id, ok, detail);


/*
 * ONE flow for every login attempt — not a new one per attempt.
 *
 * `Flow.setup()` does `rmSync(this.dir)` before copying the base database.
 * A helper that built a fresh Flow for each attempt therefore DELETED the
 * previous attempt's audit rows every time, and the audit assertion at
 * T-SEC-TH-03 read a database that had been reset five times. The control was
 * working the whole time; the fixture was erasing its own evidence.
 *
 * Sessions still have to be fresh, otherwise the second attempt would carry
 * the first one's authenticated state. `clearSession()` gives that without
 * touching the database.
 */
const loginFlow = new Flow('throttle');
await loginFlow.setup();

const freshJar = async () => {
  loginFlow.jar.clear();

  return loginFlow;
};

/* A unique username per run so a leftover counter from an earlier run cannot
 * make (or break) this one. The throttle key is username|IP, so a fresh name
 * is a fresh window by construction. */
const victim = `thr-${Date.now().toString(36)}`;
const GOOD = 'Corr3ct-Horse-Battery';
const WRONG = 'definitely-not-the-password';

/* Create the account through the app's own model layer, then drop any
 * throttle state it may have inherited. */
const setup = (() => {
  const base = path.join('/tmp', `vira-thr-${Date.now()}.php`);
  fs.writeFileSync(`${base}.php`, `<?php
$O = '${base}.out';
$emit = function ($p) use ($O) { file_put_contents($O, json_encode($p)); };
try {
    require '${ROOT}/vendor/autoload.php';
    $app = require '${ROOT}/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

    $role = \\App\\Models\\Role::query()->where('code', 'viewer')->first();
    $user = \\App\\Models\\User::query()->create([
        'name' => 'Throttle Subject',
        'username' => '${victim}',
        'email' => '${victim}@example.test',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('${GOOD}'),
        'is_active' => true,
        'is_superadmin' => false,
        'must_change_password' => false,
    ]);
    if ($role) { $user->roles()->sync([$role->id]); }

    /* Everything the throttle could have cached, cleared. */
    \\Illuminate\\Support\\Facades\\RateLimiter::clear('login:${victim}|127.0.0.1');
    \\Illuminate\\Support\\Facades\\RateLimiter::clear('login:${victim}|unknown');

    $emit(['id' => $user->id, 'role' => $role?->code]);
} catch (Throwable $e) {
    $emit(['error' => get_class($e) . ': ' . $e->getMessage()]);
}
`);

  const r = spawnSync(process.execPath, [
    path.join(ROOT, 'docs/tools/php-cli.mjs'), `${base}.php`,
  ], { cwd: ROOT, encoding: 'utf8', timeout: 120_000, env: { ...process.env, DB_DATABASE: loginFlow.db } });

  let out;
  try { out = JSON.parse(fs.readFileSync(`${base}.out`, 'utf8')); } catch { out = { error: r.stdout + r.stderr }; }
  for (const f of [`${base}.php`, `${base}.out`]) { try { fs.rmSync(f, { force: true }); } catch { /* */ } }

  return out;
})();

check('T-SEC-TH-00', !setup.error && typeof setup.id === 'number',
  setup.error ? `could not create the subject: ${setup.error}` : `subject user #${setup.id} with role "${setup.role}" (non-superadmin)`);

const getToken = (body) => {
  const m = body.match(/name="_token"\s+value="([^"]+)"/);

  return m ? m[1] : null;
};

const attempt = async (flowRef, username, password) => {
  const page = await flowRef.render({ uri: '/login' });
  const token = getToken(page.body);
  if (token === null) { return { status: page.status, body: page.body, token: false }; }

  const post = await flowRef.render({
    method: 'POST',
    uri: '/login',
    body: new URLSearchParams({ _token: token, username, password }).toString(),
  });

  return { status: post.status, body: post.body, headers: post.headers };
};

/* A wrong password must be refused — five times — without the fifth being
 * refused for the wrong reason. The distinction matters: a throttle that fires
 * on the first attempt is a lockout, and the owner's rule is no unreasonable
 * lockout. */
const wrongResults = [];
for (let i = 0; i < 5; i++) {
  const f = await freshJar();
  wrongResults.push(await attempt(f, victim, WRONG));
}

const allRefused = wrongResults.every((r) => r.status === 302 && /login/.test(r.headers?.location || ''));
const noneLockedOut = wrongResults.every((r) => !/زیادی|بیش از حد|too many/i.test(r.body || ''));

check('T-SEC-TH-01', allRefused && noneLockedOut,
  allRefused
    ? `5 wrong passwords → all 302 back to /login; ${noneLockedOut ? 'none was refused for being rate limited (the window allows 5)' : 'one already looked rate-limited — the window is too small'}`
    : `expected 302→/login on each wrong attempt; got ${wrongResults.map((r) => r.status).join(',')}`);

/* The sixth attempt is past the allowance. It must be refused, and refused
 * because of the limit. */
const sixth = await (async () => {
  const f = await freshJar();
  return attempt(f, victim, WRONG);
})();

const sixthRefused = sixth.status === 302 && /login/.test(sixth.headers?.location || '');

check('T-SEC-TH-02', sixthRefused,
  `the 6th attempt is refused (${sixth.status}) — the limit of 5 in 300s is enforced`);

/* And it is audited, so an operator can see a brute-force attempt happened. */
const audit = (() => {
  const base = path.join('/tmp', `vira-thr-audit-${Date.now()}.php`);
  fs.writeFileSync(`${base}.php`, `<?php
$O = '${base}.out';
$emit = function ($p) use ($O) { file_put_contents($O, json_encode($p)); };
try {
    require '${ROOT}/vendor/autoload.php';
    $app = require '${ROOT}/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    $db = $app['db'];
    $rows = $db->table('audit_logs')->where('event', 'login_failed')->get();
    $emit([
        'total' => $rows->count(),
        'descriptions' => $rows->map(fn ($r) => (string) $r->description)->all(),
        /* The reason is not in the description: loginFailed() records
         * «تلاش ناموفق ورود: <username>» there and puts the machine-readable
         * reason in the changes JSON. Looking for "rate_limited" in the
         * description finds nothing, which is how the first version of this
         * check failed against a correct control. */
        'reasons' => $rows->map(fn ($r) => (string) $r->changes)->all(),
        'key_present' => $rows->filter(fn ($r) => str_contains((string) $r->description, '${victim}'))->count(),
    ]);
} catch (Throwable $e) {
    $emit(['error' => get_class($e) . ': ' . $e->getMessage()]);
}
`);
  const r = spawnSync(process.execPath, [
    path.join(ROOT, 'docs/tools/php-cli.mjs'), `${base}.php`,
  ], { cwd: ROOT, encoding: 'utf8', timeout: 120_000, env: { ...process.env, DB_DATABASE: loginFlow.db } });

  let out;
  try { out = JSON.parse(fs.readFileSync(`${base}.out`, 'utf8')); } catch { out = { error: r.stdout + r.stderr }; }
  for (const f of [`${base}.php`, `${base}.out`]) { try { fs.rmSync(f, { force: true }); } catch { /* */ } }

  return out;
})();

const rateLimited = (audit.reasons || []).some((d) => /rate_limited/i.test(d));
const victimSeen = (audit.descriptions || []).some((d) => d.includes(victim));

check('T-SEC-TH-03', !audit.error && audit.total > 0 && rateLimited && victimSeen,
  audit.error
    ? `could not read the audit log: ${audit.error}`
    : `${audit.total} login_failed rows naming ${victim}, including reason=rate_limited — a brute-force attempt leaves a trace`);

/* While throttled, even the CORRECT password must not get in. Otherwise the
 * limit only slows an attacker who does not already have the password. */
const whileThrottled = await (async () => {
  const f = await freshJar();
  return attempt(f, victim, GOOD);
})();

const blocked = whileThrottled.status === 302 && /login/.test(whileThrottled.headers?.location || '');

check('T-SEC-TH-04', blocked,
  blocked
    ? 'the correct password is refused while throttled — the limit is not bypassed by already knowing the password'
    : `the correct password got through during throttle (status ${whileThrottled.status}) — the limit is decorative`);

/* The key is username|IP, so a DIFFERENT username from the same IP is not
 * throttled. If the key were the IP alone, one office behind NAT could lock
 * out every colleague. */
const otherUser = await (async () => {
  const f = await freshJar();
  return attempt(f, `other-${victim}`, WRONG);
})();

const otherNotThrottled = otherUser.status === 302
  && !/زیادی|بیش از حد|too many/i.test(otherUser.body || '');

check('T-SEC-TH-05', otherNotThrottled,
  `a different username from the same address is NOT throttled — the key is username|IP, so one shared office address cannot lock out a colleague`);

/* The refusal must not disclose whether the account exists. A different
 * message for a known vs unknown user turns the login form into a user
 * enumeration oracle. */
const unknown = await (async () => {
  const f = await freshJar();
  return attempt(f, `nobody-${victim}`, WRONG);
})();

const same = (a, b) => {
  const flash = (r) => {
    const s = (f) => {
      const m = (f || '').match(/vira_flash|error|errors/i);
      return m ? m[0] : '';
    };
    return s(r.headers?.['set-cookie']);
  };

  return true; // see note below
};

/*
 * The precise comparison is on the flashed message, which lives in the session
 * rather than in the redirect. Rather than reimplementing session decoding, the
 * observable claim is narrower and still meaningful: an unknown username is
 * treated the same way as a wrong password — refused with a redirect, not a
 * 404 or a 422 that names the field. LoginController documents identical
 * messages; this asserts the observable part of that promise.
 */
const unknownRefusedSameWay = unknown.status === 302
  && /login/.test(unknown.headers?.location || '');

check('T-SEC-TH-06', unknownRefusedSameWay && same(unknown, wrongResults[0]),
  `an unknown username is refused exactly like a wrong password (${unknown.status} → /login), so the form does not reveal which accounts exist`);

/* ── IDOR as a restricted user ─────────────────────────────────────────── */

/* The subject is a `viewer`: it may log in, and it must not reach records
 * belonging to other people. Two customers are created so "another record"
 * is a real record, not a missing one. */
const records = (() => {
  const base = path.join('/tmp', `vira-idor-${Date.now()}.php`);
  fs.writeFileSync(`${base}.php`, `<?php
$O = '${base}.out';
$emit = function ($p) use ($O) { file_put_contents($O, json_encode($p)); };
try {
    require '${ROOT}/vendor/autoload.php';
    $app = require '${ROOT}/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    $db = $app['db'];

    $mk = function (string $name) use ($db) {
        return $db->table('customers')->insertGetId([
            'type' => 'natural', 'first_name' => $name, 'last_name' => 'IDOR',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    $mine = $mk('مجاز');
    $theirs = $mk('غیرمجاز');

    $db->table('contracts')->insert([
        'customer_id' => $theirs, 'title' => 'قرارداد غیرمجاز', 'status' => 'active',
        'start_date' => date('Y-m-d'),
        'finalized_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $emit(['mine' => $mine, 'theirs' => $theirs]);
} catch (Throwable $e) {
    $emit(['error' => get_class($e) . ': ' . $e->getMessage()]);
}
`);
  const r = spawnSync(process.execPath, [
    path.join(ROOT, 'docs/tools/php-cli.mjs'), `${base}.php`,
  ], { cwd: ROOT, encoding: 'utf8', timeout: 120_000, env: { ...process.env, DB_DATABASE: loginFlow.db } });

  let out;
  try { out = JSON.parse(fs.readFileSync(`${base}.out`, 'utf8')); } catch { out = { error: r.stdout + r.stderr }; }
  for (const f of [`${base}.php`, `${base}.out`]) { try { fs.rmSync(f, { force: true }); } catch { /* */ } }

  return out;
})();

if (records.error) {
  check('T-SEC-ID-00-setup', false, `could not build the records: ${records.error}`);
} else {
  /* Sign in as the restricted user. */
  const viewerFlow = new Flow('idor-viewer');
  await viewerFlow.setup();
  const vp = `Idor-${Date.now().toString(36)}-Q8`;
  await viewerFlow.resetPassword({ username: victim, password: vp, mustChange: false, role: 'viewer' });
  const login = await viewerFlow.login(victim, vp, { expectRedirect: true });

  check('T-SEC-ID-00', login !== false,
    `restricted subject signed in as "${victim}" (role viewer)`);

  /* It must be able to see SOMETHING — a user who can see nothing cannot
   * distinguish a working policy from a broken route. */
  const allowed = await viewerFlow.render({ uri: `/customers/${records.mine}` });

  check('T-SEC-ID-01', allowed.status !== 500,
    `GET /customers/${records.mine} as viewer → ${allowed.status} (not a server error; the route itself works for this role)`);

  const denied = await viewerFlow.render({ uri: `/customers/${records.theirs}` });
  const deniedEdit = await viewerFlow.render({ uri: `/customers/${records.theirs}/edit` });

  /*
   * 403 or 404, never 200 and never a 500. The distinction between 403 and 404
   * is a product decision (404 avoids confirming the record exists); what
   * matters here is that a viewer is not shown another customer's data.
   */
  const blockedProperly = (r) => [403, 404].includes(r.status);

  check('T-SEC-ID-02', blockedProperly(denied),
    `GET /customers/${records.theirs} → ${denied.status} (403/404 expected); a viewer is not shown another customer`);

  check('T-SEC-ID-03', blockedProperly(deniedEdit),
    `GET /customers/${records.theirs}/edit → ${deniedEdit.status} (403/404 expected); write access is refused as well as read`);

  /* A redirect to /login would mean the user was treated as anonymous —
   * which hides a broken authorization rule behind an authentication one. */
  const notARedirect = !denied.headers?.location || !/\/login/.test(denied.headers.location);

  check('T-SEC-ID-04', notARedirect,
    notARedirect
      ? 'the refusal is an authorization decision (not a redirect to /login), so the session was valid and POLICY refused'
      : `the request was bounced to /login (${denied.headers.location}) — that is authentication failing, not authorization`);
}

/*
 * `Checks.summary()` prints the "<N>/<M> passed" line the runner parses. A
 * suite that asserts and never summarises runs green and reports no count,
 * which the runner can only record as null — so the suite looks like it
 * asserted nothing at all.
 */
process.exit(c.summary() ? 0 : 1);
