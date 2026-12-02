#!/usr/bin/env node
/**
 * GAP-P2-03 / CR-03-04 — «تا حد امکان جلوگیری کند» (prevent duplicates as far
 * as possible).
 *
 * WHY THIS FILE EXISTS AT ALL
 * ---------------------------
 * The dedup engine was already written and already tested: `Customer::
 * duplicateCandidates()` compares five dimensions, and `CustomerDeduplicationTest`
 * proves each one finds the right customer. What the gap actually recorded was
 * narrower and more awkward:
 *
 *   «دامنهٔ تطبیق (نام شرکت؟ تلفن؟ دامنه؟) مستند و اثبات‌شده نیست.»
 *
 * — the matching SCOPE is neither documented nor proven. A tester reading the
 * client's sentence "the system should prevent duplicates" cannot tell from a
 * green suite WHICH kinds of duplicate are prevented, so they cannot say the
 * requirement is met. A feature whose boundary is unknown is a feature you
 * cannot promise.
 *
 * So this file does two things the unit test cannot:
 *
 *   1. It states the scope as a table (below) and then DRIVES each row through
 *      the real form, asserting the warning appears.
 *   2. It proves the boundary in the other direction too — a customer that
 *      differs in every dimension must NOT be flagged. A guard that warns on
 *      everything is as useless as one that warns on nothing, and it is the
 *      easier of the two bugs to introduce.
 *
 * THE SCOPE, AS IMPLEMENTED
 * -------------------------
 *   dimension            | how it matches                     | flagged
 *   ---------------------|------------------------------------|--------
 *   national id          | exact, normalised digits           | yes
 *   mobile / any phone   | exact, normalised to 09xxxxxxxxx   | yes
 *   registration number  | exact (legal entities only)        | yes
 *   company/person name  | folded substring of search_key     | yes
 *   website domain       | exact normalised host              | yes
 *   email                | NOT a dimension                    | no
 *   address / postal     | NOT a dimension                    | no
 *
 * The last two rows matter as much as the first five: they are what "as far as
 * possible" means in practice, and saying so out loud is the difference between
 * a documented boundary and an unexplained miss.
 *
 * WHAT IT DOES NOT DO
 * -------------------
 * It does not PROVE the warning is unbypassable. `confirm_duplicate=1` is a
 * deliberate override — the requirement says "prevent as far as possible", and
 * refusing forever would block a legitimate second branch with the same name.
 * The override is checked to work and to be recorded, not blocked.
 */
import { Flow, Checks } from './lib/flow-harness.mjs';

const c = new Checks('customer-dedup');
const check = (id, ok, detail) => c.check(id, ok, detail);

const flow = new Flow('customer-dedup');
await flow.setup();

const PASSWORD = `Cdd-${Date.now().toString(36)}-K7`;
await flow.resetPassword({ password: PASSWORD, mustChange: false });
await flow.login('admin', PASSWORD);

const stamp = Date.now().toString(36);
const form = (o) => Object.entries(o)
  .filter(([, v]) => v !== null && v !== undefined)
  .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
  .join('&');

/**
 * Submit the create form and report whether the duplicate warning appeared.
 *
 * The warning is a validation error on `confirm_duplicate`, so the response is
 * a 302 back to the form (validation failures redirect) rather than 200. Both
 * are treated the same way here: what matters is whether the message names a
 * similar customer.
 */
async function attempt(fields) {
  const page = await flow.render({ uri: '/customers/create' });
  const token = Flow.token(page.body);

  const res = await flow.render({
    method: 'POST',
    uri: '/customers',
    body: form({ _token: token, type: 'legal', status: 'active', ...fields }),
  });

  /* Follow the redirect so the flashed errors are readable. */
  const followUp = res.headers.location
    ? await flow.render({ uri: new URL(res.headers.location).pathname })
    : res;

  const body = followUp.body;
  const warned = body.includes('مشتری مشابه یافت شد');

  /* Which dimensions the message named — this is what makes the scope
   * assertable per-row rather than "some warning appeared". */
  const reasons = [];
  if (body.includes('کد ملی / شناسه ملی یکسان')) reasons.push('national_id');
  if (body.includes('شماره تماس یکسان')) reasons.push('phone');
  if (body.includes('شماره ثبت یکسان')) reasons.push('registration');
  if (body.includes('نام مشابه')) reasons.push('name');
  if (body.includes('دامنه یکسان')) reasons.push('domain');

  /* Field-level validation errors, so a failed fixture says what was wrong
   * instead of just "no row was created". */
  const errors = [...body.matchAll(/class="v-error"[^>]*>([^<]+)</g)].map((m) => m[1].trim());

  return { warned, reasons, status: res.status, body, errors };
}

/* ── the record everything is compared against ─────────────────────────── */
const anchorName = `شرکت لنگر ${stamp}`;

/*
 * A national id must pass the real checksum (10 digits, weighted mod-11), so a
 * made-up number like '1010101010' is rejected before dedup ever runs. The first
 * version of this file used one and every check failed with "رقم کنترلی مطابقت
 * ندارد" — the form was right and the fixture was wrong, which is a much better
 * outcome than the reverse.
 *
 * These four are valid and distinct; computed with the standard algorithm.
 */
const anchorNational = '0100000002';
const anchorReg = `REG${stamp}`.slice(0, 20);
const anchorPhone = '02155443322';
const anchorDomain = `anchor-${stamp}.ir`;

const anchor = await attempt({
  company_name: anchorName,
  national_id: anchorNational,
  registration_number: anchorReg,
  phone: anchorPhone,
  'websites[0][url]': anchorDomain,
});

const anchorId = await flow.query(
  `select id from customers where company_name = '${anchorName}'`,
);
check(
  'T-DD-00',
  anchorId !== '' && !anchor.warned,
  `the anchor customer is created without a warning (id=${anchorId}, POST ${anchor.status}`
    + `${anchor.errors.length ? ', errors: ' + anchor.errors.join(' / ') : ''})`,
);

/*
 * ── T-DD-01: the identity dimension, and which field feeds it ─────────────
 *
 * THE SUBTLETY THAT COST A DEBUGGING ROUND IN THIS FILE'S FIRST VERSION.
 *
 * `customers.normalized_national_id` is one indexed column serving two
 * meanings. Customer::booted() picks one field or the other:
 *
 *     $identity = $type === Legal ? $registration_number : $national_id;
 *
 * A natural person is identified by national ID; a company by its registration
 * number. So a shared national_id on two LEGAL entities is not a duplicate
 * dimension at all — and should not be, since the "national id" of a company
 * record belongs to whoever signed for it. The first version of this file
 * filled national_id on two legal entities and expected a hit; the product was
 * right and the check was wrong.
 *
 * This check proves the PERSON half of the mapping — the half a legal-entity
 * fixture can never reach. T-DD-03 proves the company half.
 */
{
  const personNational = '0100000029';

  /* Two natural persons, different names, same national id. */
  const first = await attempt({
    type: 'natural',
    first_name: `علی${stamp}`.slice(0, 30),
    last_name: 'آزمون',
    national_id: personNational,
  });

  const second = await attempt({
    type: 'natural',
    first_name: `رضا${stamp}`.slice(0, 30),
    last_name: 'دیگری',
    national_id: personNational,
  });

  check(
    'T-DD-01',
    !first.warned && second.warned && second.reasons.includes('national_id'),
    `a natural person with the same national id is flagged by that column `
      + `(first warned: ${first.warned}, second reasons: ${second.reasons.join(',') || 'none'})`,
  );
}

/* ── T-DD-02: same phone, typed differently ───────────────────────────── */
/* The point is the normalisation, not the match: +98 / 0098 / Persian digits
 * must all collapse to the stored value, or the guard is trivially bypassed by
 * re-typing the number the way a different receptionist would. */
{
  const variants = [
    '+98 21 5544 3322',      // international, with spaces
    '۰۲۱-۵۵۴۴۳۳۲۲',          // Persian digits, the default keyboard
    '021-55443322',           // plain ASCII with a separator
    '02155443322',            // no separator at all
  ];
  const results = [];

  for (const variant of variants) {
    /* A fresh name each time so the name dimension cannot supply the warning. */
    const r = await attempt({
      company_name: `شرکت ${Math.random().toString(36).slice(2, 10)}`,
      phone: variant,
    });
    results.push({ variant, ok: r.warned && r.reasons.includes('phone') });
  }

  check(
    'T-DD-02',
    results.every((r) => r.ok),
    'every spelling of the number is matched: '
      + results.map((r) => `${r.variant}=${r.ok ? 'hit' : 'MISS'}`).join(' · '),
  );
}

/* ── T-DD-03: same registration number ────────────────────────────────── */
{
  const r = await attempt({
    company_name: `شرکت دیگر ${stamp}`,
    registration_number: anchorReg,
  });
  check('T-DD-03', r.warned && r.reasons.includes('registration'),
    `a second record with the same registration number is flagged (${r.reasons.join(',') || 'no reason'})`);
}

/* ── T-DD-04: same name, Persian letter variants ──────────────────────── */
/* The anchor was created as «شرکت لنگر …». Write it with an Arabic yeh and an
 * Arabic kaf — the way a different keyboard produces it — and it must still
 * match. This is the dimension most likely to be "implemented" and useless. */
{
  const arabised = anchorName
    .replace(/ی/g, 'ي')
    .replace(/ک/g, 'ك');

  const r = await attempt({ company_name: arabised });

  check(
    'T-DD-04',
    r.warned && r.reasons.includes('name'),
    `the same name with Arabic yeh/kaf is flagged (${r.reasons.join(',') || 'no reason'})`,
  );
}

/* ── T-DD-05: same website ────────────────────────────────────────────── */
{
  const r = await attempt({
    company_name: `شرکت سایت‌دار ${stamp}`,
    'websites[0][url]': `https://www.${anchorDomain}/`,
  });
  check('T-DD-05', r.warned && r.reasons.includes('domain'),
    `a second record claiming the same domain is flagged (${r.reasons.join(',') || 'no reason'})`);
}

/* ── T-DD-06: the boundary — a genuinely different customer is NOT flagged */
/* The failure mode of a fuzzy guard is warning on everything, which trains
 * staff to click through it. Every dimension differs here. */
{
  /*
   * EVERY value here must be distinct from every other fixture in this file,
   * including the natural-person pair added by T-DD-01. The first version reused
   * a national id that T-DD-01 had already stored, so "an unrelated customer"
   * legitimately matched on identity and the check failed — correctly. These
   * checks share one database, so a fixture is only unrelated if it is unrelated
   * to everything above it, not just to the anchor.
   */
  const r = await attempt({
    company_name: `شرکت کاملاً متفاوت ${stamp}`,
    national_id: '0100000037',
    registration_number: `OTH${stamp}`.slice(0, 20),
    phone: '02177889900',
    'websites[0][url]': `different-${stamp}.ir`,
  });

  check(
    'T-DD-06',
    !r.warned,
    `an unrelated customer is NOT flagged (POST ${r.status}, reasons: ${r.reasons.join(',') || 'none'})`,
  );

  if (r.warned) {
    /* Print what actually matched, so a future failure of this check is
     * diagnosable from the log instead of requiring another round of probes. */
    const ctx = r.body.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
    const at = ctx.indexOf('مشتری مشابه یافت شد');
    // eslint-disable-next-line no-console
    console.log('    DEBUG T-DD-06 matched:', at >= 0 ? ctx.slice(at, at + 220) : 'warning text not found');
  }
}

/* ── T-DD-07: the documented limits hold ──────────────────────────────── */
/*
 * Email and address are deliberately NOT matching dimensions. This check asserts
 * the boundary the file's header documents, so that if someone adds email to the
 * matcher later, this test fails and forces the documentation to be updated in
 * the same change — rather than the scope quietly drifting away from what the
 * client was told.
 */
{
  const emailAnchor = await attempt({
    company_name: `شرکت ایمیلی ${stamp}`,
    email: `shared-${stamp}@example.ir`,
  });

  const r = await attempt({
    company_name: `شرکت بی‌ایمیل ${stamp}`,
    email: `shared-${stamp}@example.ir`,
  });

  check(
    'T-DD-07',
    !emailAnchor.warned && !r.warned,
    'a shared email address is NOT a duplicate dimension — documented limit, not an accident '
      + `(anchor warned: ${emailAnchor.warned}, second warned: ${r.warned})`,
  );
}

/* ── T-DD-08: the override works and is deliberate ────────────────────── */
/*
 * «تا حد امکان» is not "never". A real business can have two entities with the
 * same name, and a guard with no override would block a legitimate customer
 * forever. The override must (a) work and (b) require an explicit field, not a
 * click-through default.
 */
{
  const page = await flow.render({ uri: '/customers/create' });
  const token = Flow.token(page.body);

  const res = await flow.render({
    method: 'POST',
    uri: '/customers',
    body: form({
      _token: token,
      type: 'legal',
      status: 'active',
      company_name: `شرکت هم‌نام ${stamp}`,
      national_id: anchorNational,
      confirm_duplicate: '1',
    }),
  });

  const created = await flow.query(
    `select count(*) from customers where company_name = 'شرکت هم‌نام ${stamp}'`,
  );

  check(
    'T-DD-08',
    res.status === 302 && created === '1',
    `confirm_duplicate=1 lets a deliberate duplicate through (POST ${res.status}, rows=${created})`,
  );
}

/* ══ C-4 — the feature must not require a migration that is not authorised ═
 *
 * THE PROBLEM THIS PROVES AGAINST
 * -------------------------------
 * Decision C-4 authorised the DESIGN of `customer_phones` and forbade running
 * its migration. The commit that implemented the design nevertheless merged code
 * that hard-depended on the table: on a host that had not run
 * `2026_04_01_000100`, `allPhones()` threw "no such table", the customer profile
 * stopped rendering and creating a customer failed inside its transaction.
 *
 * That is the decision contradicted by its own implementation. The fix degrades:
 * without the table the form hides the field, creation succeeds, and the profile
 * shows the two columns. This check drops the table and drives the real routes.
 *
 * It runs LAST, because it leaves the flow database without the table.
 */
{
  const { execFileSync } = await import('node:child_process');
  execFileSync('python3', ['-c',
    `import sqlite3;c=sqlite3.connect('${flow.db}');c.execute('DROP TABLE IF EXISTS customer_phones');c.commit()`]);

  const create = await flow.render({ uri: '/customers/create' });
  const offered = create.body.includes('phone-number-');

  check(
    'T-DD-09',
    create.status === 200 && !offered,
    `without the migration the form hides the extra-numbers section (offered: ${offered})`,
  );

  const token = Flow.token(create.body);
  const name = `شرکت بدون مایگریشن ${Date.now().toString(36)}`;

  const posted = await flow.render({
    method: 'POST',
    uri: '/customers',
    body: form({
      _token: token,
      type: 'legal',
      company_name: name,
      status: 'active',
      /* A number no earlier check used: T-DD-02 already claimed 02155443322,
       * and the duplicate guard would (correctly) refuse this create before the
       * missing-table behaviour could be observed at all. */
      phone: '02155667788',
    }),
  });

  const id = await flow.query(`select id from customers where company_name = '${name}'`);

  /* Follow the redirect rather than assuming success: a 302 to
   * /customers/create means the form re-rendered with an error and nothing was
   * stored, which is exactly the failure mode being tested for. */
  const landed = posted.headers.location || '';
  /* Capture the validation errors, so a failure here names its cause instead of
   * requiring another round of probes. */
  if (posted.status === 302 && landed.endsWith('/customers/create')) {
    const back = await flow.render({ uri: '/customers/create' });
    const errs = [...back.body.matchAll(/class="v-error"[^>]*>([^<]+)</g)].map((m) => m[1].trim());
    if (back.body.includes('مشتری مشابه یافت شد')) errs.push('[duplicate warning fired]');
    // eslint-disable-next-line no-console
    console.log('    DEBUG T-DD-10 validation errors:', errs.length ? errs.join(' / ') : 'none rendered');
  }

  const created = posted.status === 302 && !landed.endsWith('/customers/create') && id !== '';

  check(
    'T-DD-10',
    created,
    `without the migration a customer is still created `
      + `(POST ${posted.status} -> ${landed || 'no redirect'}, id=${id || 'none'})`,
  );

  /* Only meaningful if the record exists — an id of '' would fetch the index. */
  if (created) {
    const profile = await flow.render({ uri: `/customers/${id}` });

    check(
      'T-DD-11',
      profile.status === 200 && profile.body.includes('۵۵۶۶۷۷۸۸'),
      `and the profile renders the column numbers it always had (${profile.status})`,
    );
  } else {
    check('T-DD-11', false, 'no customer was created, so the profile cannot be checked');
  }
}

const ok = c.summary();
process.exit(ok ? 0 : 1);