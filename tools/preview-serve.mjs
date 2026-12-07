#!/usr/bin/env node
/**
 * preview-serve.mjs — a real HTTP server for manual page review.
 *
 * WHY THIS EXISTS
 * ---------------
 * The acceptance package tells the owner to look at pages. Until now the only way to
 * do that was to run the PHP-WASM CLI, which is not a web server, or to read the
 * committed screenshots, which are a snapshot from a commit rather than the current
 * build. Neither lets someone click through the app and decide for themselves.
 *
 * WHAT IT SERVES
 * --------------
 * A PHP built-in server cannot run under PHP-WASM, so this bridges the two: Node
 * accepts the HTTP request, writes a small PHP script that boots the application with
 * that request's superglobals, runs it through the same php-wasm runtime the tests
 * use, and returns the output.
 *
 * This is a REVIEW TOOL, not a production server. It is single-threaded, it starts a
 * fresh PHP interpreter per request, and it holds no session across requests beyond
 * what the application itself stores in the database. It is slow on purpose — a fast
 * approximation would let someone review something that is not the application.
 *
 * SECURITY
 * --------
 * It binds 127.0.0.1 by default. It serves whatever the app serves, with the app's
 * own authentication — so the first thing a reviewer sees is the login page. There is
 * no bypass, no debug route, and no seeded password in the output.
 *
 *   node tools/preview-serve.mjs --port=8080
 */
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PORT = Number((process.argv.find((a) => a.startsWith('--port=')) ?? '--port=8080').split('=')[1]);
const HOST = (process.argv.find((a) => a.startsWith('--host=')) ?? '--host=127.0.0.1').split('=')[1];

const DB = process.env.DB_DATABASE ?? '/tmp/vira-preview.sqlite';

/* ── one-time setup: migrate a preview database ──────────────────────────── */

if (! fs.existsSync(DB)) {
    console.log(`[preview] ${DB} does not exist — migrating`);
    const setup = spawnSync(
        process.execPath,
        ['docs/tools/php-cli.mjs', 'tools/preview-migrate.php'],
        {
            cwd: ROOT,
            encoding: 'utf8',
            env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: DB, APP_ENV: 'local' },
            timeout: 300_000,
        },
    );

    if (setup.status !== 0) {
        console.error('[preview] migration failed');
        console.error((setup.stderr || setup.stdout || '').slice(-3000));
        process.exit(1);
    }
}

/* ── the bridge ──────────────────────────────────────────────────────────── */

/*
 * Each request becomes a PHP script. The script sets the superglobals Laravel reads,
 * builds a real `Request` from them, runs it through the kernel, and prints the
 * response with its status and headers. Doing it this way means the application
 * handles routing, middleware, authentication and views exactly as it would under
 * FPM — nothing about the request is simulated.
 */
function phpFor(request, bodyBuffer) {
    const payload = {
        method: request.method,
        uri: request.url,
        headers: request.headers,
        body: bodyBuffer.toString('base64'),
        server: {
            HTTP_HOST: request.headers.host ?? `localhost:${PORT}`,
            REQUEST_METHOD: request.method,
            REQUEST_URI: request.url,
            QUERY_STRING: (request.url.split('?')[1] ?? ''),
            SERVER_PORT: String(PORT),
            REMOTE_ADDR: request.socket.remoteAddress ?? '127.0.0.1',
        },
    };

    const encoded = Buffer.from(JSON.stringify(payload)).toString('base64');

    return `<?php
$payload = json_decode(base64_decode('${encoded}'), true);

foreach ($payload['server'] as $k => $v) { $_SERVER[$k] = $v; }
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_TIME'] = time();

parse_str($payload['server']['QUERY_STRING'] ?? '', $_GET);
$_POST = [];
$_COOKIE = [];

foreach ($payload['headers'] as $name => $value) {
    if (strtolower((string) $name) === 'cookie') {
        foreach (explode(';', (string) $value) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($k !== '') $_COOKIE[$k] = urldecode($v);
        }
    }
}

$raw = base64_decode($payload['body']);

if ($raw !== '' && in_array($payload['method'], ['POST', 'PUT', 'PATCH'], true)) {
    $contentType = $payload['headers']['content-type'] ?? '';

    if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
        parse_str($raw, $_POST);
    }
}

/*
 * Absolute paths, not a relative require. (An earlier version of this comment
 *
 * The php-wasm runtime resolves the script path inside a virtual filesystem where
 * the script's own directory is not the host directory — the first version used a
 * relative require and the runtime looked outside the repository. The absolute host
 * path is substituted at generation time, which is why this is a template rather
 * than a fixed file.
 */
require '${ROOT}/vendor/autoload.php';
$app = require '${ROOT}/bootstrap/app.php';

$kernel = $app->make(Illuminate\\Contracts\\Http\\Kernel::class);

$request = Illuminate\\Http\\Request::create(
    $payload['server']['REQUEST_URI'],
    $payload['method'],
    $_POST,
    $_COOKIE,
    [],
    $_SERVER,
);

if ($raw !== '' && str_contains($payload['headers']['content-type'] ?? '', 'application/json')) {
    $request->headers->set('Content-Type', 'application/json');
    $request->replace((array) json_decode($raw, true));
}

try {
    $response = $kernel->handle($request);
} catch (Throwable $e) {
    echo json_encode(['__error' => get_class($e) . ': ' . $e->getMessage()]);
    exit(2);
}

$body = $response->getContent();

echo base64_encode(json_encode([
    'status' => $response->getStatusCode(),
    'headers' => $response->headers->all(),
    'body' => $body,
]));

$kernel->terminate($request, $response);
`;
}

/* ── request handling ───────────────────────────────────────────────────── */

let inFlight = 0;

const server = http.createServer((request, response) => {
    const chunks = [];

    request.on('data', (chunk) => chunks.push(chunk));

    request.on('end', () => {
        inFlight += 1;

        const bridge = path.join(ROOT, `.preview-bridge-${process.pid}-${Date.now()}-${inFlight}.php`);
        fs.writeFileSync(bridge, phpFor(request, Buffer.concat(chunks)));

        console.log(`[preview] ${request.method} ${request.url}`);

        const run = spawnSync(
            process.execPath,
            ['docs/tools/php-cli.mjs', bridge],
            {
                cwd: ROOT,
                encoding: 'utf8',
                env: {
                    ...process.env,
                    DB_CONNECTION: 'sqlite',
                    DB_DATABASE: DB,
                    APP_ENV: 'local',
                    APP_DEBUG: 'false',
                },
                timeout: 120_000,
                maxBuffer: 32 * 1024 * 1024,
            },
        );

        fs.unlinkSync(bridge);

        /*
         * The CLI wrapper prints a status line of its own; the app's payload is the
         * last base64 blob in the output. If the runtime crashed there is no payload
         * and the raw output is returned — a blank page with no explanation is the
         * failure mode this whole pass was written against.
         */
        const candidate = (run.stdout ?? '').trim().split('\n').filter((l) => /^[A-Za-z0-9+/=]{40,}$/.test(l.trim())).pop();

        if (! candidate) {
            response.writeHead(500, { 'content-type': 'text/html; charset=utf-8' });
            response.end(
                '<pre style="direction:ltr;white-space:pre-wrap">'
                + 'The PHP runtime produced no response.\n\n'
                + String(run.stderr || run.stdout || '').replace(/[<>&]/g, (c) => ({ '<': '&lt;', '>': '&gt;', '&': '&amp;' }[c]))
                + '</pre>',
            );
            return;
        }

        const decoded = JSON.parse(Buffer.from(candidate, 'base64').toString('utf8'));

        if (decoded.__error) {
            response.writeHead(500, { 'content-type': 'text/plain; charset=utf-8' });
            response.end(decoded.__error);
            return;
        }

        const headers = {};

        for (const [name, values] of Object.entries(decoded.headers ?? {})) {
            const lower = name.toLowerCase();

            if (['transfer-encoding', 'connection', 'content-length'].includes(lower)) continue;

            headers[name] = values;
        }

        response.writeHead(decoded.status ?? 200, headers);
        response.end(decoded.body ?? '');
    });
});

server.listen(PORT, HOST, () => {
    console.log('');
    console.log(`[preview] VIRA CRM review server`);
    console.log(`[preview] listening on http://${HOST}:${PORT}`);
    console.log(`[preview] database: ${DB}`);
    console.log(`[preview] log in with a user from this database — none is seeded here.`);
    console.log('');
});
