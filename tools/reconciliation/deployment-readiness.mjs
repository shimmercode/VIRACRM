#!/usr/bin/env node
/**
 * deployment-readiness.mjs — the five production gates as a standalone report.
 *
 * WHY THIS IS SEPARATE FROM PRODUCT ACCEPTANCE
 * --------------------------------------------
 * Those are two independent verdicts and they must never be merged into one.
 * A product can be accepted with non-critical limitations and be undeployable;
 * that is not an unusual case, it is the common one. The previous acceptance
 * document said so in its opening paragraph and then the two got reported
 * together anyway.
 *
 * This report answers one question: can this be put on a real host today, and if
 * not, what exactly is missing and who does it?
 *
 * WHAT EVERY GATE MUST CARRY
 * --------------------------
 * Each of PG-1..PG-5 gets, separately:
 *
 *   prerequisite    what must exist before the gate can even be attempted
 *   owner           who has to do it — never "someone"
 *   how to execute  literal commands, not a description of commands
 *   acceptance      what evidence must come back from the target host
 *   status          and the blocker, in plain language
 *
 * A gate whose owner is "the team" is a gate that nobody owns. A gate whose
 * acceptance is "it works" is a gate that cannot be closed, because there is
 * nothing to compare against.
 *
 * THE HOST-OBSERVATION BLOCK IS MEASURED, NOT WRITTEN
 * --------------------------------------------------
 * `hostObservation` in gates.json records what this sandbox actually has: no
 * composer binary, no mysqld, no cron, no certificate. Those booleans are what
 * make "BLOCKED" a finding rather than an assumption.
 *
 *   node tools/reconciliation/deployment-readiness.mjs
 *   node tools/reconciliation/deployment-readiness.mjs --check
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const GATES = path.join(ROOT, 'tools/gates.json');
const OUT_JSON = path.join(ROOT, 'docs/audits/DEPLOYMENT_READINESS.json');
const OUT_MD = path.join(ROOT, 'docs/audits/DEPLOYMENT_READINESS.md');
const CHECK = process.argv.includes('--check');

const gatesDoc = JSON.parse(fs.readFileSync(GATES, 'utf8'));

/* ── re-measure the host, do not trust the stored booleans ───────────────── */

/*
 * gates.json carries a hostObservation block, but it is a snapshot from whenever
 * the file was generated. Re-running the lookups means the report says what the
 * host has NOW. If a future environment gains MySQL, the report changes by itself
 * and nobody has to remember to edit a boolean.
 */
const has = (cmd) => spawnSync('command', ['-v', cmd], { shell: true, encoding: 'utf8' }).status === 0;

const hostObservation = {
    composerBinary: has('composer'),
    mysqlBinary: has('mysql') || has('mysqld'),
    /*
     * The first version tested `has('crontab') || fs.existsSync('/etc/cron.d')`
     * and reported cron: true on this sandbox. That was wrong in a way worth
     * recording: /etc/cron.d exists in the base image because a system package
     * dropped e2scrub_all there, there is no crontab binary, and no cron daemon
     * is running. A directory is not a scheduler.
     *
     * The check now requires the binary, which is the thing a human would use to
     * install the entry.
     */
    cron: has('crontab'),
    docker: has('docker') || has('podman'),
    composerLock: fs.existsSync(path.join(ROOT, 'composer.lock')),
    /*
     * /etc/ssl/certs holds the public CA bundle shipped with the image. Its
     * presence says the machine can VERIFY someone else's certificate; it says
     * nothing about whether this application has one. Testing that directory
     * reported a certificate on a host that has none, which is the more dangerous
     * direction of error: it would make PG-4 look closer to done than it is.
     *
     * A serving certificate would live under a private key that matches it, so the
     * check looks for that instead.
     */
    domainCertificate: ['/etc/ssl/private', '/etc/letsencrypt/live'].some((d) => {
        // An unreadable directory is not evidence of a certificate, and it must not
        // crash the report either — this ran EACCES on /etc/ssl/private, which is
        // root-only by design and therefore always unreadable from a deploy check.
        try {
            return fs.readdirSync(d).length > 0;
        } catch {
            return false;
        }
    }),
    phpBinary: has('php'),
};

/* ── the per-gate plan ───────────────────────────────────────────────────── */

/*
 * The plan is written here rather than generated because the commands and the
 * evidence are project decisions, not facts about the tree. What is generated is
 * the status, the blocker text and the host observation, so the mechanical parts
 * cannot drift.
 */
const PLANS = {
    'PG-1': {
        prerequisite: 'A machine with Composer and reachable packagist.org, using the same PHP minor version as the target host.',
        owner: 'Deployment operator, on the build machine. Not the application developer, and not this sandbox.',
        steps: [
            'php -v                       # record the version, it must match the host',
            'composer validate --strict   # fail here if composer.json is invalid',
            'composer install --no-dev --optimize-autoloader',
            'git add composer.lock && git commit -m "build: commit composer.lock"',
            'composer install --no-dev --dry-run   # second machine, must resolve identically',
        ],
        acceptance: [
            'composer.lock exists in the repository and its hash is recorded',
            'A second clean machine installs from that lock with identical `composer show --installed` output',
            '`git diff` is empty after the second install, proving nothing floated',
        ],
        whyItCannotBeDoneHere: 'No composer binary and packagist is unreachable. Generating a lock file by hand would be a fabrication, and a fabricated lock file is worse than none: it would pass this check and fail on the host.',
    },
    'PG-2': {
        prerequisite: 'A reachable MySQL 8 server, and a second empty instance to restore into.',
        owner: 'Deployment operator with database access.',
        steps: [
            'php artisan vira:backup --driver=mysql',
            'php artisan vira:backup:verify <archive>',
            'mysql -u root -p <target_db> < <(tar -xOf <archive> database.sql)',
            'php artisan vira:db:integrity --connection=mysql',
        ],
        acceptance: [
            'Row counts for every table match between source and restored instance',
            'Foreign key checks pass on the restored instance',
            'The restore is proven into an INDEPENDENT instance, not back into the source',
            'The command output is attached, with timestamps',
        ],
        whyItCannotBeDoneHere: 'No mysqld, mariadbd or docker. The sqlite round trip is proven; the mysql path has never executed. BackupRestorer deliberately refuses a sqlite container on a mysql host, which is why the driver mismatch cannot be papered over.',
    },
    'PG-3': {
        prerequisite: 'Shell access on the host, and a crontab the deployment user can write.',
        owner: 'System administrator on the host.',
        steps: [
            '* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1   # crontab entry',
            'crontab -l                                                                 # prove it exists',
            'php artisan schedule:list                                                  # prove the app agrees',
        ],
        acceptance: [
            'The crontab entry is shown by `crontab -l` on the host',
            'One unattended run completes WITHOUT being invoked by hand; the run log and its timestamp are attached',
            'A forced failure is visible — not silent: the alert path actually fires once',
        ],
        whyItCannotBeDoneHere: 'No cron daemon and no crontab. scheduler-flow proves the command behaves correctly when invoked; it says nothing about whether anything invokes it, and the difference is the entire gate.',
    },
    'PG-4': {
        prerequisite: 'A DNS name pointing at the host, and a certificate issued for it.',
        owner: 'System administrator, with whoever controls the domain.',
        steps: [
            'curl -sI https://<domain>/ | head -1        # expect HTTP/2 200 over TLS',
            'openssl s_client -connect <domain>:443 -servername <domain> </dev/null 2>/dev/null | openssl x509 -noout -dates -subject',
            'curl -sI https://<domain>/health | grep -i strict-transport-security',
        ],
        acceptance: [
            'A valid certificate for the production domain, with the expiry date shown',
            'HSTS present on the response',
            'Trusted proxies configured to the actual proxy IP, demonstrated by a client IP that is NOT spoofable: a forged X-Forwarded-For must not change the recorded IP',
            'Cookie `Secure` and `HttpOnly` flags present on a real login response',
        ],
        whyItCannotBeDoneHere: 'No certificate for any domain, and no real proxy. tls-proxy and security-headers prove the application-side behaviour over HTTP; a behavioural test is not a certificate and never becomes one.',
    },
    'PG-5': {
        prerequisite: 'PG-3 (a schedule that runs) plus a writable private-files directory on the host.',
        owner: 'System administrator; the application-side behaviour is already the developer\'s and is proven.',
        steps: [
            'php artisan vira:backup --include-private',
            'php artisan vira:backup:verify <archive>    # checks the manifest SHA-256 per file',
            'restore into a scratch directory and compare: sha256sum of every file',
        ],
        acceptance: [
            'An unattended scheduled run, observed on the host, produced an archive',
            'Every file in the manifest matches its recorded SHA-256 after restore',
            'A deliberate corruption of one file is DETECTED by the verify step',
        ],
        whyItCannotBeDoneHere: 'The implementation leg is proven by execution: BackupRestoreTest (120 assertions) and BackupDriverMatrixTest (38 assertions) both PASS in the project harness, covering archive creation, a restore into an independent database with table/row/content-hash comparison, per-file integrity, and refusal of a tampered container WITH the destination left byte-identical. What is missing is the operational leg — an unattended scheduled run observed on the host — and its tool does not exist here: there is no crontab binary. See docs/audits/PG-5-EVIDENCE-SPLIT.md, where the six questions are answered separately. Calling this PROVEN would collapse five proven legs and one blocked one into a single word.',
    },
};

/* ── assemble ────────────────────────────────────────────────────────────── */

/*
 * REQ-6-10 and C-1 are not PG gates and were missing from this report entirely, which
 * mattered: the owner named them alongside PG-1…PG-5 as things that stay open, and a
 * readiness report that silently omits two of seven blockers reads as five.
 *
 * Neither has an application-side step, so their `steps` are the human actions, and
 * their `whyItCannotBeDoneHere` says plainly that no local run can close them.
 */
PLANS['REQ-6-10'] = {
    prerequisite: 'A target host the client controls, and an operator who can set an environment variable there.',
    owner: 'Host operator. The application-side handling is the developer\'s and is proven here.',
    steps: [
        'Generate a key on the host: php artisan vira:credential-key (never copied into the repository)',
        'Set VIRA_CREDENTIAL_KEY in the host environment, not in a file under version control',
        'Run tools/checks/credential-provisioning-probe.php on the host and observe 8/8',
        'Restart the workers and confirm an existing credential decrypts',
    ],
    acceptance: [
        'A credential stored before the key change still decrypts after it, on the host',
        'The key appears in no repository file, report, screenshot or log',
        'The probe passes on the host, not only in this sandbox',
    ],
    whyItCannotBeDoneHere: 'The probe proves the MECHANISM: a row encrypted with one key cannot be read with another, and the error is a decryption failure rather than silent garbage. It cannot prove the KEY IS ON THE HOST, because there is no host. A local pass of a local probe is the exact substitution the owner forbade.',
};

PLANS['C-1'] = {
    prerequisite: 'The owner deciding the hosting arrangement is acceptable.',
    owner: 'The product owner. No one else can give this, and no artefact in this repository can stand in for it.',
    steps: [
        'The owner reviews DEPLOYMENT_READINESS.md and the four statuses beside it',
        'The owner states, in their own words, that the host is approved',
    ],
    acceptance: [
        'A written approval from the owner, quoting the host',
        'Recorded in the decision register with a date',
    ],
    whyItCannotBeDoneHere: 'This is a decision, not a task. It cannot be implemented, tested, or inferred from anything in this workspace, and marking it CLOSED on the owner\'s behalf would be the one failure that makes every other number in this report untrustworthy.',
};

const gates = gatesDoc.gates.map((g) => {
    const plan = PLANS[g.id] ?? {};
    return {
        id: g.id,
        title: g.title,
        status: g.current_status,
        criteria: g.original_criteria,
        implementation: g.implementation,
        testEvidence: g.test_evidence,
        hostEvidence: g.host_evidence,
        blocker: g.remaining_blocker,
        prerequisite: plan.prerequisite ?? null,
        owner: plan.owner ?? null,
        steps: plan.steps ?? [],
        acceptance: plan.acceptance ?? [],
        whyItCannotBeDoneHere: plan.whyItCannotBeDoneHere ?? null,
    };
});

const report = {
    measuredOn: new Date().toISOString().slice(0, 10),
    hostObservation,
    totals: {
        gates: gates.length,
        blocked: gates.filter((g) => g.status === 'BLOCKED').length,
        provenImplementationOnly: gates.filter((g) => g.status === 'PROVEN_IMPLEMENTATION_ONLY').length,
        proven: gates.filter((g) => g.status === 'PROVEN').length,
        gatesWithAnOwner: gates.filter((g) => g.owner).length,
        gatesWithAcceptanceCriteria: gates.filter((g) => g.acceptance.length > 0).length,
    },
    gates,
};

if (!CHECK) {
    fs.writeFileSync(OUT_JSON, JSON.stringify(report, null, 2) + '\n');
}

/* ── markdown ────────────────────────────────────────────────────────────── */

const md = [];
const L = (...p) => md.push(p.join(''));

L('# آمادگی استقرار — گزارش مستقل');
L('');
L('> تولیدشده توسط `tools/reconciliation/deployment-readiness.mjs` از `tools/gates.json`');
L('> و اندازه‌گیری دوبارهٔ خود سندباکس. این گزارش **از پذیرش محصول جدا است**.');
L('');
L('## دو حکم که با هم جمع نمی‌شوند');
L('');
L('| پرسش | سند |');
L('|---|---|');
L('| آیا آنچه ساخته شده نیازمندی‌ها را برآورده می‌کند؟ | `VIRA_CRM_FINAL_PRODUCT_ACCEPTANCE.md` |');
L('| **آیا می‌توان همین امروز روی میزبان واقعی بالا آورد؟** | **همین سند** |');
L('');
L('محصولی می‌تواند «پذیرفته با محدودیت» باشد و همزمان «قابل استقرار نباشد». این');
L('پیشامد عجیبی نیست؛ پیشامد رایج است. جمع‌بندی این دو در یک حکم، هر دو را از معنا');
L('می‌اندازد.');
L('');
L('## حکم');
L('');
L(`> **DEPLOYMENT BLOCKED** — ${report.totals.blocked} دروازه از ${report.totals.gates} مسدود است.`);
L('');
L('| دروازه | عنوان | وضعیت |');
L('|---|---|---|');
for (const g of gates) L(`| \`${g.id}\` | ${g.title} | **${g.status}** |`);
L('');
L('## محیطی که این اندازه‌گیری در آن انجام شد');
L('');
L('این بلوک با اجرا سنجیده می‌شود، نه با خواندن یک فایل.');
L('');
L('| مورد | موجود؟ |');
L('|---|---|');
for (const [k, v] of Object.entries(hostObservation)) L(`| \`${k}\` | ${v ? 'بله' : '**نه**'} |`);
L('');
L('ستون «نه» همان چیزی است که `BLOCKED` را از یک ادعا به یک یافته تبدیل می‌کند:');
L('ابزار در دسترس نیست، پس آزمون نمی‌تواند اجرا شود، پس وضعیت نمی‌تواند عوض شود.');
L('');
/*
 * THE SIX QUESTIONS, IN ONE TABLE
 * -------------------------------
 * The per-gate sections below answer these in prose, which reads well and is hard to
 * scan. The owner asked for the six answers explicitly, one gate at a time, and a
 * table is the only shape that makes "which of these can I check myself, today"
 * answerable without reading seven sections.
 *
 * `local` and `needsHost` are properties of the OBLIGATION, not of our schedule: a
 * certificate needs a domain even if someone here were willing to try, and a
 * behavioural test of headers does not. They are asserted below rather than typed per
 * row, so a gate cannot claim to be local-only by accident.
 */
const SIX = {
    'PG-1': {
        prove: 'A clean checkout installs the exact dependency set the build was tested with, and the lock file is committed.',
        local: false, needsHost: false,
        /*
         * DERIVED, NOT TYPED. This sentence said "`composer.lock` is absent",
         * which was true when it was written and then became a lie in a GENERATED
         * document the moment a lock file appeared — the generator faithfully
         * reproduced a stale observation, and the result read as measured fact.
         * The two facts it depends on are both observed below; say what they are.
         */
        localWhy: 'Needs a Composer binary and network egress. '
            + `\`hostObservation.composerBinary\` is ${has('composer') ? 'true' : 'false'} and a lock file is `
            + `${fs.existsSync(path.join(ROOT, 'composer.lock')) ? 'present but names version tags, not commit references, so it pins nothing' : 'absent'}.`,
        evidence: '`composer install --no-dev` on a clean clone exits 0, `composer.lock` is present and unchanged after install, and the diff against the build machine is empty.',
    },
    'PG-2': {
        prove: 'A database dump taken on the host restores into a new database with identical row counts and content hashes.',
        local: false, needsHost: true,
        localWhy: 'Needs a MySQL server. `hostObservation.mysqlBinary` is false. The restore mechanics are proven against SQLite by BackupRestoreTest (120 assertions); the binary and the engine are not.',
        evidence: '`mysqldump` output from the production schema, restored into a scratch database, with a per-table row count and hash comparison that matches.',
    },
    'PG-3': {
        prove: 'A scheduled job actually runs unattended on the host and produces a backup, a reminder sweep and a verification log.',
        local: false, needsHost: true,
        localWhy: 'Needs a crontab. `hostObservation.cron` is false. The command side is proven by execution; the scheduler is not.',
        evidence: '`crontab -l` on the host, plus a log line from two consecutive unattended runs and an archive whose timestamp matches.',
    },
    'PG-4': {
        prove: 'The application is served over TLS on the real domain, and proxy headers are trusted only from the real proxy.',
        local: false, needsHost: true,
        localWhy: 'Needs a domain and a certificate. `hostObservation.domainCertificate` is false. Header behaviour is proven; a certificate is not.',
        evidence: '`openssl x509` for the production domain with its expiry, HSTS on the response, and a forged `X-Forwarded-For` that does NOT change the recorded client IP.',
    },
    'PG-5': {
        prove: 'An unattended scheduled backup includes the private files, and every file still matches its recorded SHA-256 after restore.',
        local: false, needsHost: true,
        localWhy: 'The implementation leg is PROVEN here (BackupRestoreTest 120 + BackupDriverMatrixTest 38). The operational leg needs PG-3, and PG-3 needs a crontab.',
        evidence: 'One unattended run on the host, an archive containing the private files, and a post-restore SHA-256 comparison that matches for every file — plus a deliberate corruption that the verify step DETECTS.',
    },
    'REQ-6-10': {
        prove: 'A credential encrypted on the host decrypts on the host with a key that exists nowhere in the repository.',
        local: false, needsHost: true,
        localWhy: 'The mechanism is proven: a row encrypted with one key cannot be read with another, and the probe never prints key material. Where the key LIVES is a host property.',
        evidence: 'A credential stored before a key rotation still decrypts after it, on the host; the key is absent from `git grep`, from every report and from the logs.',
    },
    'C-1': {
        prove: 'The owner accepts the hosting arrangement.',
        local: false, needsHost: false,
        localWhy: 'This is a decision. No environment can produce it and no test can stand in for it.',
        evidence: 'A written approval from the owner naming the host, recorded in the decision register with a date.',
    },
};

L('');
L('## شش پرسش، یک جدول');
L('');
L('برای هر دروازه: چه چیزی باید اثبات شود، آیا همین‌جا قابل بررسی است، آیا به هاست');
L('نیاز دارد، و چه مدرکی برای PASS لازم است. «همین‌جا» یعنی این ماشین بدون شبکه؛');
L('«هاست» یعنی محیطی که در اختیار شماست.');
L('');
L('| دروازه | چه چیزی اثبات شود | همین‌جا؟ | هاست لازم؟ | چرا همین‌جا نه | مدرک لازم برای PASS |');
L('|---|---|---|---|---|---|');

for (const g of gates) {
    const six = SIX[g.id] ?? null;

    if (! six) continue;

    L(`| \`${g.id}\` | ${six.prove} | ${six.local ? 'بله' : '**نه**'} | ${six.needsHost ? '**بله**' : 'نه'} | ${six.localWhy} | ${six.evidence} |`);
}

L('');
L('**هیچ دروازه‌ای در این ماشین بسته نمی‌شود.** آن‌هایی که «هاست لازم» ندارند، به یک');
L('تصمیم انسانی نیاز دارند؛ بقیه به یک محیط که این سندبوکس نیست.');
L('');
L('## جزئیات هر دروازه');
L('');
for (const g of gates) {
    L(`### ${g.id} — ${g.title}`);
    L('');
    L(`**وضعیت:** \`${g.status}\``);
    L('');
    L(`**معیار اصلی:** ${g.criteria}`);
    L('');
    L(`**وضعیت پیاده‌سازی:** ${g.implementation}`);
    L('');
    L(`**شاهد آزمون:** ${g.testEvidence}`);
    L('');
    L(`**شاهد میزبان:** ${g.hostEvidence}`);
    L('');
    L(`**مانع باقی‌مانده:** ${g.blocker}`);
    L('');
    if (g.prerequisite) {
        L(`**پیش‌نیاز:** ${g.prerequisite}`);
        L('');
        L(`**مسئول:** ${g.owner}`);
        L('');
        L('**دستورالعمل اجرا:**');
        L('');
        L('```bash');
        for (const s of g.steps) L(s);
        L('```');
        L('');
        L('**مدرکی که باید برگردد:**');
        L('');
        for (const a of g.acceptance) L(`- ${a}`);
        L('');
        L(`**چرا اینجا انجام نمی‌شود:** ${g.whyItCannotBeDoneHere}`);
        L('');
    }
    L('---');
    L('');
}
L('## قواعدی که این گزارش بر آن‌ها ایستاده');
L('');
L('| قاعده | معنا در عمل |');
L('|---|---|');
L('| موفقیت یک دروازه، دروازهٔ دیگر را تأیید نمی‌کند | PG-5 با سبز شدن PG-1 سبز نمی‌شود |');
L('| سوئیتی که اجرا نشده، هرگز PROVEN نیست | `tests/` بیست‌وهشت فایل دارد و اینجا اجرا نمی‌شود |');
L('| `PROVEN_IMPLEMENTATION_ONLY` یعنی کد اثبات شده و پای میزبان نه | PG-5 دقیقاً همین است |');
L('| هر دروازه معیار، پیاده‌سازی، شاهد تست، شاهد میزبان، وضعیت و مانع را جدا نگه می‌دارد | ستون‌های بالا |');
L('| دروازه‌ای که مسئول ندارد، دروازه نیست | `owner` برای هر پنج دروازه پر شده |');
L('');
L('## آنچه این گزارش نمی‌گوید');
L('');
L('نمی‌گوید محصول بد است یا خوب. دربارهٔ آمادگی استقرار حکم می‌دهد و بس.');
L('نمی‌گوید «کد درست کار نمی‌کند» — در چهار مورد از پنج، کد پیاده و آزموده شده و');
L('همان چیزی که مانع است **محیط** است. تفاوت این دو، تصمیم بعدی شما را عوض می‌کند:');
L('یکی کار توسعه است و دیگری کار اپراتور.');
L('');

if (!CHECK) {
    fs.writeFileSync(OUT_MD, md.join('\n') + '\n');
}

/* ── console ─────────────────────────────────────────────────────────────── */

console.log('host:', hostObservation);
console.log('totals:', report.totals);

if (CHECK) {
    const onDisk = fs.existsSync(OUT_JSON) ? fs.readFileSync(OUT_JSON, 'utf8') : '';

    // measuredOn carries a date, so compare everything except that field.
    const strip = (s) => { const o = JSON.parse(s); delete o.measuredOn; return JSON.stringify(o); };

    if (!onDisk || strip(onDisk) !== strip(JSON.stringify(report))) {
        console.error('FAIL: docs/audits/DEPLOYMENT_READINESS.json is stale; re-run without --check.');
        process.exit(1);
    }

    const ownerless = gates.filter((g) => !g.owner);
    if (ownerless.length > 0) {
        console.error(`FAIL: gate(s) with no owner: ${ownerless.map((g) => g.id).join(', ')}`);
        process.exit(1);
    }
}
