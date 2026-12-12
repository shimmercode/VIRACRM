<!--
DEV-ONLY TOOL — NOT PART OF THE PRODUCT.

Runs the real Composer 2.7.7 client under php-wasm so that Composer's own
commands (validate / diagnose / install / dump-autoload) can be executed in this
sandbox. It exists to close a measurement gap, not to stand in for Composer:
every verdict reported from it is produced by Composer's own code paths.

WHY IT IS NOT A SUBSTITUTE FOR A STANDARD PHP CLI
-------------------------------------------------
`PHP_BINARY` is a compile-time constant in wasm and evaluates to the empty
string, so `@php` event handlers cannot resolve an interpreter by construction.
The `php` shim on PATH (see docs/G5_COMPOSER_EXECUTION.md) works around the
*lookup* but does not make this a native PHP CLI. Gate G-5 still requires a real
host; this tool narrows what remains unknown.

SETUP (outside the repo)
------------------------
  npm i @php-wasm/node@3.1.68 @php-wasm/util     # into PHP_WASM_PATH
  curl -L https://codeload.github.com/composer/composer/tar.gz/refs/tags/2.7.7 | tar xz
  # then vendor Composer's own 28 deps (6 of its Packagist names map to
  # different GitHub repos — see docs/G5_COMPOSER_EXECUTION.md §2)

  PATH=/tmp/phpbin:$PATH node tools/dev/composer-runner.mjs /path/to/composer/bin/composer <args...>
-->
import path from 'node:path';
import { spawn } from 'node:child_process';

const phpWasmPath = process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules';
const { useHostFilesystem, loadNodeRuntime } = await import(path.join(phpWasmPath, '@php-wasm/node/index.js'));
const { PHP } = await import(path.join(phpWasmPath, '@php-wasm/universal/index.js'));
const { createSpawnHandler } = await import(path.join(phpWasmPath, '@php-wasm/util/index.js'));

/*
 * Heap: 512 MB initial with growth allowed to 3 GB.
 *
 * An earlier attempt set INITIAL_MEMORY to 1.5 GB and every command (even
 * `--version`) died with "Out of memory" — reserving that much up front is what
 * killed it. The Composer install below needs headroom but not a huge floor.
 */
const rt = await loadNodeRuntime('8.3', {
  emscriptenOptions: {
    processId: 300,
    INITIAL_MEMORY: 512 * 1024 * 1024,
    ALLOW_MEMORY_GROWTH: 1,
    MAXIMUM_MEMORY: 3072 * 1024 * 1024,
  },
});
const php = new PHP(rt);
useHostFilesystem(php);

/*
 * Real process spawning.
 *
 * Composer shells out constantly: `git`, `stty`, `sudo -K`, and `@php` scripts.
 * Without a spawn handler popen/proc_open throw, so this is what makes Composer
 * a real client rather than a simulate-only one.
 *
 * Two details were learned the hard way:
 *   - libc's `exec` wrapper appears as argv[0]='exec' with the real command
 *     after it; unwrap it only when it is the sole wrapper (no leading flag).
 *   - some commands arrive already tokenised from a shell pipeline, e.g.
 *     ["stty","-a","|","grep","columns"]. Passing that to spawn() makes `stty`
 *     receive "|" as an argument and it prints its usage. Such argv was meant
 *     for /bin/sh, so it is routed there.
 */
const SHELL_OPS = ['|', '||', '&&', ';', '>', '>>', '2>&1', '<'];
php.setSpawnHandler(createSpawnHandler(async (command, api, options) => {
  let cmd = command.slice();
  if (process.env.SPAWN_DEBUG) console.error('SPAWN:', JSON.stringify(cmd));
  if (path.basename(cmd[0]) === 'exec' && cmd.length > 1 && !cmd[1].startsWith('-')) {
    cmd = cmd.slice(1);
  }
  const cwd = options?.cwd && options.cwd !== '/' ? options.cwd : process.cwd();
  const env = { ...process.env, ...(options?.env || {}) };
  const isShell = cmd.some((a) => SHELL_OPS.includes(a));
  const child = isShell
    ? spawn('/bin/sh', ['-c', cmd.join(' ')], { cwd, env })
    : spawn(cmd[0], cmd.slice(1), { cwd, env });
  child.stdout.on('data', (d) => api.stdout(d));
  child.stderr.on('data', (d) => api.stderr(d));
  api.on('stdin', (d) => { try { child.stdin.write(d); } catch {} });
  api.on('stdinEnd', () => { try { child.stdin.end(); } catch {} });
  child.on('error', (err) => { api.stderr(String(err.message)); api.exit(127); });
  child.on('close', (code) => api.exit(code ?? 0));
}));

const r = await php.cli(['php', process.argv[2], ...process.argv.slice(3)], {
  env: { ...process.env, PHP_ERROR_REPORTING: 'E_ALL' },
});
const [out, err] = await Promise.all([r.stdoutText, r.stderrText]);
process.stdout.write(out || '');
if (err) process.stderr.write(err);
process.exit(await r.exitCode);
