#!/usr/bin/env node
/**
 * WP-4 — §3, the customer dossier over HTTP.
 *
 * WHAT THE UNIT SUITE CANNOT PROVE
 * --------------------------------
 * `CustomerDossierTest` proves the `invoices()` relation exists, that it is
 * scoped to the right customer and that domain search normalises a pasted URL.
 * It calls the model directly. It cannot prove that the dossier page actually
 * renders the invoices, or — the assertion that matters most — that a user
 * WITHOUT `invoices.view` cannot see them.
 *
 * That second point is why this suite exists. The block was added to a page
 * everybody with `customers.view` can open, and an invoice amount on the
 * customer page is exactly the leak §6 forbids: a user who is refused the
 * invoices module would otherwise read the same figures from the dossier. The
 * controller does not even run the query without the permission, and this suite
 * checks both halves — renderer and refuser.
 */
import { Flow, Checks, ROOT } from './lib/flow-harness.mjs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

const c = new Checks('customer-dossier');
const check = (id, ok, detail) => c.check(id, ok, detail);

const flow = new Flow('customer-dossier');
await flow.setup();

const PASSWORD = `Cds-${Date.now().toString(36)}-K7`;
await flow.resetPassword({ password: PASSWORD, mustChange: false });
await flow.login('admin', PASSWORD);

const stamp = Date.now().toString(36);

/* ── a customer with a website, and an invoice ─────────────────────────── */
const customerId = await flow.query('select id from customers order by id limit 1');
const customerName = await flow.query(`select coalesce(company_name, first_name) from customers where id = ${customerId}`);

await flow.exec(
  `insert into customer_websites (customer_id, url, domain, label, created_at, updated_at)
   values (${customerId}, 'https://www.dossier-${stamp}.ir', 'dossier-${stamp}.ir', 'سایت آزمون', datetime('now'), datetime('now'))`,
);

/*
 * An invoice via INSERT. The accounting module has its own flow suite; what is
 * needed here is a row the dossier can be asked to display.
 */
await flow.exec(
  `insert into invoices (customer_id, service_type, issue_date, due_date, subtotal, total, status, payment_state, created_at, updated_at)
   values (${customerId}, 'other', '2026-01-15', '2026-02-15', 77000000, 77000000, 'issued', 'unpaid', datetime('now'), datetime('now'))`,
);

const invoiceId = await flow.query(`select max(id) from invoices where customer_id = ${customerId}`);

/* ── T-CD-01: the dossier renders ─────────────────────────────────────── */
const dossier = await flow.render({ uri: `/customers/${customerId}` });
check(
  'T-CD-01',
  dossier.status === 200 && dossier.body.includes(customerName),
  `GET /customers/${customerId} → ${dossier.status}`,
);

/* ── T-CD-02: it names the invoice section (§3) ───────────────────────── */
check(
  'T-CD-02',
  dossier.body.includes('>فاکتورها<'),
  'the dossier has a «فاکتورها» section — before WP-4 `grep -c invoice` on this view was 0',
);

/* ── T-CD-03: the actual invoice is listed and links to its page ──────── */
check(
  'T-CD-03',
  dossier.body.includes(`/invoices/${invoiceId}`),
  `the real invoice #${invoiceId} is listed and links to /invoices/${invoiceId}`,
);

/* ── T-CD-04: the amount is shown, in Persian digits ──────────────────── */
/*
 * 77,000,000 rial rendered as ۷۷٬۰۰۰٬۰۰۰. Asserting the digits rather than
 * "some number is present" — an ASCII 77000000 on a Persian page is the
 * calendar/locale bug this project has already had three times.
 */
check(
  'T-CD-04',
  dossier.body.includes('۷۷٬۰۰۰٬۰۰۰'),
  'the amount renders as ۷۷٬۰۰۰٬۰۰۰ ریال, not as ASCII digits',
);

/* ── T-CD-05: the website is listed (GAP-P2-02) ───────────────────────── */
check(
  'T-CD-05',
  dossier.body.includes(`dossier-${stamp}.ir`),
  'the customer website is shown in the dossier',
);

/* ── T-CD-06: the "all invoices" link is scoped to this customer ──────── */
/*
 * §6.2 forbids broken links. `invoices.index` had no customer_id filter, so this
 * link would have shown every customer's invoices while appearing to show one
 * customer's — a link that works and lies, which is worse than a 404.
 */
const allLink = (dossier.body.match(/href="[^"]*invoices\?customer_id=\d+[^"]*"/) || [])[0];
const filtered = allLink
  ? await flow.render({ uri: allLink.match(/href="([^"]*)"/)[1].replace(/^https?:\/\/[^/]+/, '') })
  : { status: 0, body: '' };

check(
  'T-CD-06',
  allLink !== undefined
    && filtered.status === 200
    && filtered.body.includes(`/invoices/${invoiceId}`),
  `the «همه» link (${allLink ? 'present' : 'MISSING'}) resolves to a filtered list containing this customer's invoice`,
);

/* ── T-CD-07: another customer's invoice is NOT on this dossier ───────── */
const otherCustomer = await flow.query(`select id from customers where id <> ${customerId} order by id limit 1`);
await flow.exec(
  `insert into invoices (customer_id, service_type, issue_date, due_date, subtotal, total, status, payment_state, created_at, updated_at)
   values (${otherCustomer}, 'other', '2026-01-16', '2026-02-16', 99000000, 99000000, 'issued', 'unpaid', datetime('now'), datetime('now'))`,
);
const otherInvoiceId = await flow.query(`select max(id) from invoices where customer_id = ${otherCustomer}`);

const dossierAgain = await flow.render({ uri: `/customers/${customerId}` });
check(
  'T-CD-07',
  !dossierAgain.body.includes(`/invoices/${otherInvoiceId}`),
  `customer ${otherCustomer}'s invoice #${otherInvoiceId} does not appear on customer ${customerId}'s dossier`,
);

/* ── T-CD-08: domain search finds the customer ────────────────────────── */
const searchPage = await flow.render({ uri: `/customers?q=${encodeURIComponent(`www.dossier-${stamp}.ir`)}` });
check(
  'T-CD-08',
  searchPage.status === 200 && searchPage.body.includes(customerName),
  `searching a pasted URL (www.dossier-${stamp}.ir) finds the customer`,
);

/* ── T-CD-09: the permission gate actually withholds the figures ──────── */
/*
 * THE IMPORTANT ONE. A viewer without `invoices.view` must not read an invoice
 * amount from the dossier. Both halves are asserted: the user can still see the
 * customer (they have customers.view) and the figures are gone.
 */
/*
 * The user must be able to open the dossier (customers.view) while being denied
 * the invoices (no invoices.view). Rather than manipulating `role_permissions`
 * with SQL — which would test a permission setup the application's own UI cannot
 * produce — the role is created through the real role form, with exactly one
 * permission ticked. That is also the only way to be sure the form's checkbox
 * binding works for a single permission.
 */
flow.jar.clear();
await flow.login('admin', PASSWORD);

const rolesForm = await flow.render({ uri: '/settings/roles/create' });
const roleSlug = `dossier_ro_${stamp}`.slice(0, 48);

const roleBody = new URLSearchParams({
  _token: Flow.token(rolesForm.body),
  title: 'کارشناس پرونده مشتری',
  code: roleSlug,
  description: 'فقط مشاهدهٔ پرونده مشتری، بدون دسترسی مالی',
});
roleBody.append('permissions[]', 'customers.view');

await flow.render({ method: 'POST', uri: '/settings/roles', body: roleBody.toString() });

const viewerRoleId = await flow.query(`select id from roles where code = '${roleSlug}'`);
const rolePerms = await flow.query(
  `select group_concat(p.code) from role_permissions rp
   join permissions p on p.id = rp.permission_id where rp.role_id = ${viewerRoleId}`,
);

check(
  'T-CD-09a',
  rolePerms === 'customers.view',
  `the role was created with exactly «${rolePerms}» — no invoices.view`,
);

await flow.resetPassword({ username: 'dossier-nofin', password: 'NoFin-K9x', mustChange: false, role: roleSlug });
flow.jar.clear();
await flow.login('dossier-nofin', 'NoFin-K9x');

const asViewer = await flow.render({ uri: `/customers/${customerId}` });
const viewerSeesAmount = asViewer.body.includes('۷۷٬۰۰۰٬۰۰۰');
const viewerSeesSection = asViewer.body.includes('>فاکتورها<');

check(
  'T-CD-09',
  asViewer.status === 200 && !viewerSeesAmount && !viewerSeesSection,
  `a viewer without invoices.view opens the dossier (${asViewer.status}) but sees neither the `
  + `invoice section (${viewerSeesSection}) nor its amount (${viewerSeesAmount})`,
);

/* ── T-CD-10: and the invoices module refuses them too, consistently ──── */
const viewerInvoices = await flow.render({ uri: '/invoices' });
check(
  'T-CD-10',
  viewerInvoices.status === 403 || viewerInvoices.status === 302,
  `the invoices module refuses the same user (${viewerInvoices.status}) — the dossier is not a way around it`,
);

/* ══ C-4 BOUNDARY — «شماره‌های تماس دیگر» §3 ═════════════════════════════
 *
 * This block used to assert that the customer form renders an extra-numbers
 * section, saves rows into `customer_phones`, normalises them and shows them on
 * the profile. Four checks, all red.
 *
 * They were red because the product is CORRECT, not because it is broken.
 * Owner decision C-4 approved the `customer_phones` design but forbade running
 * its migration without a separate authorization, and `Customer::extraPhones()`
 * therefore gates the section behind `extraPhonesAvailable()`. The migration is
 * refused by a hard guard in tools/migrate.php. A suite demanding the feature
 * was demanding that a standing owner decision be violated.
 *
 * What replaces it tests the boundary itself: the section is absent while C-4
 * holds, the two original phone columns still work end to end, and the
 * migration guard still refuses. If the owner authorizes C-4, this block must
 * be rewritten deliberately - which is the point. A silently-updated test cannot
 * tell you whether a boundary moved.
 */
{
  flow.jar.clear();
  await flow.login('admin', PASSWORD);

  const createPage = await flow.render({ uri: '/customers/create' });

  check(
    'T-CD-11',
    createPage.status === 200 && !createPage.body.includes('شماره‌های تماس دیگر'),
    `the extra-numbers section is absent while owner decision C-4 withholds authorization -> ${createPage.status}`,
  );

  const form = (o) => Object.entries(o)
    .filter(([, v]) => v !== null && v !== undefined)
    .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
    .join('&');

  const token = Flow.token(createPage.body);
  const unique = 'شرکت شماره‌های متعدد ' + Date.now().toString(36);

  /* The two original columns still carry both numbers, which is what a customer
   * can actually do today. This is the behaviour C-4 leaves intact. */
  const stored = await flow.render({
    method: 'POST',
    uri: '/customers',
    body: form({
      _token: token,
      type: 'legal',
      company_name: unique,
      status: 'active',
      mobile: '۰۹۱۲۹۹۹۸۸۷۷',
      phone: '۰۲۱۶۶۵۵۴۴۳۳',
    }),
  });

  const newId = await flow.query(`select id from customers where company_name = '${unique}'`);

  check(
    'T-CD-12',
    stored.status === 302 && newId !== '',
    `a customer with both original phone columns saves -> POST ${stored.status}, id ${newId || '(none)'}`,
  );

  /*
   * What matters is not that `mobile` holds ASCII - the UI is Persian and the
   * raw column deliberately keeps what the user typed. What matters is that the
   * DUPLICATE GUARD can compare two numbers typed in different scripts, which is
   * what `normalized_mobile` exists for. If that column held the Persian form,
   * "۰۹۱۲۹۹۹۸۸۷۷" and "09129998877" would look like two different people.
   */
  /*
   * flow.query() returns one trimmed string, so the two values are joined rather
   * than selected as columns. Asking for three columns and reading `.mobile` off
   * the result returned undefined and made a correct product look broken.
   */
  const normPair = await flow.query(
    `select normalized_mobile || '|' || mobile from customers where id = ${newId} limit 1`,
  );
  const [normMobile, rawMobile] = String(normPair).split('|');

  check(
    'T-CD-13',
    /^09\d{9}$/.test(normMobile ?? ''),
    `the duplicate-guard column holds ASCII digits so two scripts compare equal (${
      JSON.stringify(normMobile ?? null)
    }), while mobile keeps what the user typed (${JSON.stringify(rawMobile ?? null)})`,
  );

  const profile = await flow.render({ uri: `/customers/${newId}` });
  check(
    'T-CD-14',
    profile.status === 200 && /09129998877|۰۹۱۲۹۹۹۸۸۷۷/.test(profile.body),
    'the profile shows the mobile number back to the user',
  );

  /* The guard, not the migration. If someone runs migrate without the owner's
   * authorization, this is the check that should have made them stop.
   *
   * WHY --db= IS PASSED AND DB_DATABASE IS NOT ENOUGH. tools/migrate.php takes
   * its target from `--db=<path>`; it reads no environment variable at all. The
   * first version of this check passed DB_DATABASE=flow.db and nothing else, so
   * migrate.php ignored it, fell back to its hardcoded default and REBUILT
   * database/database.sqlite - the repository database - on every run of the
   * full suite. That is the sandbox escape the isolation check reported as
   * "2 table(s) changed content: migrations, domain_constraint_note".
   *
   * A test for the guard must point the guard at the data it is allowed to
   * touch. This one now targets the flow's own throwaway copy, and the isolation
   * check proves the repository database is never the target again.
   */
  const guard = spawnSync(process.execPath, [
    path.join(ROOT, 'docs/tools/php-cli.mjs'),
    path.join(ROOT, 'tools/migrate.php'),
    `--db=${flow.db}`,
  ], {
    encoding: 'utf8',
    timeout: 180_000,
  });

  const guardText = `${guard.stdout ?? ''}${guard.stderr ?? ''}`;

  check(
    'T-CD-15',
    /customer_phones/.test(guardText) && /C-4/.test(guardText),
    'tools/migrate.php still refuses customer_phones under C-4',
  );
}

const ok = c.summary();
process.exit(ok ? 0 : 1);
