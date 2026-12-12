/**
 * .htaccess RULE VERIFIER — what it proves and what it does not.
 *
 * There is no Apache in this environment, so "the .htaccess works" cannot be
 * proven by serving a request. This reads the REAL file, and evaluates the rules
 * by hand-written equivalents whose shape mirrors what Apache does for THIS
 * file: named-tree RewriteRules and FilesMatch extension/name blocks are
 * first-match-wins and independent of ordering between the two groups.
 *
 * It is NOT a substitute for an Apache test. It is enough to catch the bug that
 * matters: a secret that no rule covers.
 */
import fs from 'node:fs';
const ht = fs.readFileSync(new URL('../../.htaccess', import.meta.url).pathname, 'utf8');

// Pull the actual named trees out of the file, so a typo in .htaccess would show.
const treeLine = ht.match(/RewriteRule \^\(([^)]+)\)\/ - \[F,L\]/);
const TREES = treeLine ? treeLine[1].split('|') : [];
const extLine = ht.match(/<FilesMatch "\\\.\(([^)]+)\)\$">/);
const EXTS = extLine ? extLine[1].split('|') : [];

const DENY_NAMES = ['composer.json','composer.lock','package.json','package-lock.json',
  'vite.config.js','phpunit.xml','artisan','server.php'];
const DENY_PREFIXES = ['.env','.git','.htaccess','.htpasswd','.gitignore','.editorconfig'];

function denied(p) {
  const path = p.replace(/^\/+/, '');
  if (path === '') return null;
  const segs = path.split('/');
  const base = segs[segs.length - 1];

  if (TREES.includes(segs[0])) return `private tree "${segs[0]}"`;
  /* .htaccess denies the dot-name at the start of ANY segment: /.git/config
   * is covered by the segment rule, not just the basename. */
  for (const seg of segs) {
    for (const pre of DENY_PREFIXES) {
      if (seg === pre || seg.startsWith(pre + '.')) return `dotfile segment "${pre}"`;
    }
  }
  if (DENY_NAMES.includes(base)) return `named file "${base}"`;
  const ext = base.includes('.') ? base.split('.').pop() : '';
  if (EXTS.includes(ext)) return `extension .${ext}`;
  return null;
}

const mustDeny = ['/.env','/.env.example','/.git/config','/composer.json','/composer.lock',
  '/artisan','/phpunit.xml','/database/database.sqlite','/app/Services/Install/Installer.php',
  '/vendor/autoload.php','/storage/logs/laravel.log','/tests/ViraTestCase.php','/config/app.php',
  '/bootstrap/app.php','/routes/web.php','/resources/views/install/index.blade.php',
  '/tools/release/build-package.mjs','/docs/C4_F11_REMEDIATION.md','/.htaccess',
  '/package.json','/database/database.sqlite-journal','/storage/installer.lock'];
const mustAllow = ['/','/login','/install','/install/database','/build/css/app.css',
  '/favicon.ico','/robots.txt','/build/fonts/Vazirmatn-Regular.woff2'];

let fail = 0;

/* ═══ REQ-01.03 — THE TWO ARCHITECTURES, AND WHAT EACH MUST GUARANTEE ════
 *
 * The requirement says program files and sensitive data live OUTSIDE the web
 * root, and asks for "the safest compatible architecture" where the host
 * constrains that. There are therefore two cases, and they need different
 * guarantees — conflating them is how a deployment ends up looking safe:
 *
 *   PREFERRED  the document root is `public/`. Nothing else is reachable at
 *              all, and .htaccess is a defence in depth rather than the
 *              defence.
 *   FALLBACK   the host will not move the document root, so the whole checkout
 *              sits under it and .htaccess IS the defence. This is the case the
 *              deny list above exists for.
 *
 * The rules above prove the fallback. These checks prove the preferred case is
 * still the one the repository is built for, and that the fallback's deny list
 * actually names the sensitive trees — so neither architecture can silently
 * become the other without a check noticing.
 */
const PUBLIC_DIR = new URL('../../public/', import.meta.url).pathname;

console.log('\nARCHITECTURE (REQ-01.03)');

const publicEntries = fs.readdirSync(PUBLIC_DIR, { withFileTypes: true })
  .filter((e) => !e.name.startsWith('.'))
  .map((e) => e.name)
  .sort();

/* The document root must contain the front controller and nothing from the
 * application. An allow-list is used rather than a deny-list: a new directory
 * dropped into public/ by mistake is exactly the thing a deny-list misses. */
const ALLOWED_IN_PUBLIC = ['build', 'favicon.ico', 'index.php', 'robots.txt'];

const unexpected = publicEntries.filter((e) => !ALLOWED_IN_PUBLIC.includes(e));

console.log(`  PUBLIC   ${publicEntries.join(', ')}`);
if (unexpected.length) {
  fail++;
  console.log(`  FAIL  public/ holds ${unexpected.join(', ')} — not part of the document root`);
} else {
  console.log('  PASS  public/ holds only the front controller and built assets');
}

/* A `public/storage` symlink is the one Laravel convention that puts the
 * storage tree INSIDE the document root. It is legitimate for truly public
 * uploads and catastrophic for private ones, and this product stores contracts,
 * payslips and credential scans — so its absence is asserted rather than
 * assumed. */
const publicStorage = fs.existsSync(PUBLIC_DIR + 'storage');

if (publicStorage) {
  fail++;
  console.log('  FAIL  public/storage exists — it would expose the private storage tree');
} else {
  console.log('  PASS  no public/storage link, so the private tree is not served');
}

/* And the fallback's deny list must name the sensitive trees. If someone edits
 * .htaccess and drops one, the check above cannot see it. */
for (const tree of ['storage', 'config', 'database', 'app']) {
  if (!TREES.includes(tree)) {
    fail++;
    console.log(`  FAIL  .htaccess does not deny /${tree}/ — reachable under the fallback layout`);
  }
}

if (TREES.includes('storage') && TREES.includes('config')
    && TREES.includes('database') && TREES.includes('app')) {
  console.log(`  PASS  the fallback deny list names every sensitive tree (${TREES.join(', ')})`);
}
console.log(`parsed from .htaccess: ${TREES.length} private trees, ${EXTS.length} extensions\n`);
console.log('MUST BE DENIED');
for (const p of mustDeny) {
  const why = denied(p);
  if (!why) fail++;
  console.log(`  ${why ? 'PASS' : 'FAIL'}  ${p.padEnd(46)} ${why ?? '*** REACHABLE ***'}`);
}
console.log('\nMUST BE ALLOWED');
for (const p of mustAllow) {
  const why = denied(p);
  if (why) fail++;
  console.log(`  ${why ? 'FAIL' : 'PASS'}  ${p.padEnd(46)} ${why ? '*** DENIED ***' : 'reachable'}`);
}
console.log(fail === 0 ? '\nHTACCESS RULE SET: PASS' : `\nHTACCESS RULE SET: ${fail} FAILED`);
process.exit(fail === 0 ? 0 : 1);
