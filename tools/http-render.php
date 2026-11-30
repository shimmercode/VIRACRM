<?php

/**
 * VIRA CRM — render one HTTP request through the real Laravel kernel.
 *
 * Emits a framed response on stdout so the Node dev server can split headers
 * from body without guessing:
 *
 *     VIRA_STATUS <code>
 *     VIRA_HEADER  <name>: <value>
 *     VIRA_BODY
 *     <raw body bytes>
 *
 * USAGE (all input arrives as argv, see the note below):
 *
 *     php tools/http-render.php <json-request-file>
 *
 * The JSON file contains:
 *     { "method", "uri", "host", "cookie", "post_body", "content_type", "accept" }
 *
 * WHY ARGV AND NOT ENVIRONMENT VARIABLES:
 *   The PHP-WASM runtime used in this sandbox does NOT inherit the parent
 *   process environment — `getenv('REQUEST_URI')` returns `false` even when the
 *   variable is set on the command line. An earlier version of this harness
 *   read its input from getenv(), silently fell back to `'/'` for every field,
 *   and therefore rendered the dashboard for every URL requested. Every request
 *   "passed" while testing nothing.
 *
 *   Passing a file path in argv is the only channel that demonstrably works
 *   here: argv is delivered by the runtime, and the file is read from the
 *   mounted host filesystem.
 *
 * SECOND CONSEQUENCE OF THE SAME LIMITATION: `php://input` is unavailable under
 * the CLI SAPI, so a POST body cannot be streamed. It is read from the JSON
 * file and installed into the Request instance directly. Application code still
 * sees an ordinary Illuminate\Http\Request.
 */

$root = dirname(__DIR__);

$specPath = $argv[1] ?? null;

if ($specPath === null || ! is_file($specPath)) {
    fwrite(STDERR, "usage: php tools/http-render.php <json-request-file>\n");
    exit(2);
}

$spec = json_decode((string) file_get_contents($specPath), true);

if (! is_array($spec)) {
    fwrite(STDERR, "invalid request spec JSON\n");
    exit(2);
}

$method = strtoupper((string) ($spec['method'] ?? 'GET'));
$uri = (string) ($spec['uri'] ?? '/');
$host = (string) ($spec['host'] ?? 'localhost:8080');
$cookie = (string) ($spec['cookie'] ?? '');
$postBody = (string) ($spec['post_body'] ?? '');
$contentType = (string) ($spec['content_type'] ?? '');
$accept = (string) ($spec['accept'] ?? 'text/html,application/xhtml+xml');

/*
 * PER-FLOW ENVIRONMENT OVERRIDES
 *
 * Specs may carry an "env" map. It is applied BEFORE bootstrap, because that is
 * the only point where it has any effect: Laravel's Dotenv is immutable and
 * only writes a key that is absent from $_ENV/$_SERVER, so a value present
 * before bootstrap always wins over .env.
 *
 * This is what lets each regression flow own a private database: point
 * DB_DATABASE at a per-flow copy and the flow can create, update and delete
 * records, and log sessions in and out, without touching the shared database
 * or any other flow.
 */
$envOverrides = is_array($spec['env'] ?? null) ? $spec['env'] : [];

/*
 * REFUSE TO RENDER AGAINST THE SHARED DATABASE BY ACCIDENT.
 *
 * Without DB_DATABASE this file boots against database/database.sqlite — the
 * product's working database. A renderer that silently falls back to the shared
 * file is a renderer that writes to it: every login attempt posts an
 * `audit_logs` row, so a forgotten env block turns a debug script into a
 * mutation of the shared database. That happened for real. `check403.mjs`, a
 * phase-2 leftover nobody ran through the runner, logged a `login_failed` row
 * into database/database.sqlite on every invocation, and the fingerprint check
 * in run-all.mjs was the only thing that could ever have noticed.
 *
 * A default that mutates is the wrong default. The shared database must be
 * named explicitly, by the caller, on purpose.
 */
if (! isset($envOverrides['DB_DATABASE'])) {
    $shared = $root . '/database/database.sqlite';

    if (! isset($spec['allow_shared_database']) || $spec['allow_shared_database'] !== true) {
        fwrite(STDERR, "refusing to render without DB_DATABASE: a request may write\n");
        fwrite(STDERR, "(sessions, audit_logs) and would do so into the shared database at\n");
        fwrite(STDERR, "{$shared}. Pass env.DB_DATABASE, or set allow_shared_database\n");
        fwrite(STDERR, "to true if reading the shared database is genuinely what you want.\n");
        exit(2);
    }
}

foreach ($envOverrides as $key => $value) {
    if (! is_string($key) || ! preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
        fwrite(STDERR, "refusing malformed env key\n");
        exit(2);
    }

    $value = (string) $value;

    // Set all three: config() reads $_ENV/$_SERVER through Env::getRepository(),
    // while anything calling getenv() directly needs the C-level variable.
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
    putenv($key . '=' . $value);
}

$parts = parse_url($uri);
$query = $parts['query'] ?? '';

// The superglobals matter: Laravel's URL generator, session cookie domain and
// CSRF handling read them rather than the Request instance alone.
$_SERVER['REQUEST_METHOD'] = $method;
$_SERVER['REQUEST_URI'] = $uri;
$_SERVER['QUERY_STRING'] = $query;
$_SERVER['HTTP_HOST'] = $host;
$_SERVER['SERVER_NAME'] = explode(':', $host)[0];
$_SERVER['SERVER_PORT'] = explode(':', $host)[1] ?? '80';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/public/index.php';
$_SERVER['DOCUMENT_ROOT'] = $root . '/public';
/*
 * The remote address. Defaults to 127.0.0.1, which is what the dev server sees
 * for a direct request.
 *
 * It is overridable so the trusted-proxy tests can simulate the two cases that
 * actually matter and are otherwise impossible to distinguish here: a request
 * arriving FROM the configured proxy (whose X-Forwarded-For must be believed)
 * and a request arriving from anywhere else (whose X-Forwarded-For must be
 * ignored, or an attacker spoofs their address and walks past IP throttling).
 * Validated as an IP literal so a spec cannot inject arbitrary $_SERVER keys.
 */
$remoteAddr = (string) ($spec['remote_addr'] ?? '127.0.0.1');
$_SERVER['REMOTE_ADDR'] = filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false
    ? $remoteAddr
    : '127.0.0.1';
$_SERVER['HTTP_ACCEPT'] = $accept;
$_SERVER['HTTP_USER_AGENT'] = (string) ($spec['user_agent'] ?? 'vira-dev-server');

/*
 * Arbitrary request headers, e.g. X-CSRF-TOKEN.
 *
 * WHY THIS IS NEEDED: the app's own JavaScript sends the CSRF token as an
 * X-CSRF-TOKEN header, not as a form field. The dev-server proxy used to
 * forward only a fixed list (cookie, content-type, accept) and silently
 * dropped everything else, so every fetch() from a page got 419 in the
 * preview environment while working on a real host. A test that posted the
 * token in the body passed, which is exactly how the gap survived.
 *
 * Header names are validated so a spec cannot inject arbitrary $_SERVER keys.
 */
foreach ((array) ($spec['headers'] ?? []) as $headerName => $headerValue) {
    if (! is_string($headerName) || ! preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $headerName)) {
        fwrite(STDERR, "refusing malformed header name\n");
        continue;
    }

    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $headerName));
    $_SERVER[$key] = (string) $headerValue;
}
$_SERVER['CONTENT_TYPE'] = $contentType;
$_SERVER['CONTENT_LENGTH'] = (string) strlen($postBody);
$_SERVER['HTTPS'] = 'off';

/*
 * Proxy headers, when the caller supplies them.
 *
 * The preview harness terminates TLS and talks plain HTTP to the dev server. If
 * this renderer ignores that, Laravel emits `http://` asset URLs that an HTTPS
 * page blocks as mixed content. Setting the superglobals (not only the Request
 * headers) is what makes the URL generator and the session cookie pick it up.
 */
$forwardedProto = (string) ($spec['forwarded_proto'] ?? '');
$forwardedHost = (string) ($spec['forwarded_host'] ?? '');

if ($forwardedProto !== '') {
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = $forwardedProto;
    if ($forwardedProto === 'https') {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SERVER_PORT'] = '443';
    }
}

if ($forwardedHost !== '') {
    $_SERVER['HTTP_X_FORWARDED_HOST'] = $forwardedHost;
}

parse_str($query, $_GET);

if ($postBody !== '' && str_contains($contentType, 'application/x-www-form-urlencoded')) {
    parse_str($postBody, $_POST);
}

/*
 * Plain form fields alongside uploaded files.
 *
 * A multipart request carries its scalar fields in the same body as the file —
 * including `_token`, which the web middleware will reject the request for
 * lacking. `parse_str` cannot read them (multipart is not urlencoded), so the
 * caller passes them separately as `fields` and they are installed here.
 */
if (is_array($spec['fields'] ?? null)) {
    foreach ($spec['fields'] as $field => $value) {
        if (is_string($field)) {
            $_POST[$field] = $value;
        }
    }
}

if ($cookie !== '') {
    foreach (explode(';', $cookie) as $pair) {
        if (! str_contains($pair, '=')) {
            continue;
        }
        [$name, $value] = explode('=', $pair, 2);
        $_COOKIE[trim($name)] = urldecode(trim($value));
    }
}

require $root . '/vendor/autoload.php';

try {
    $app = require $root . '/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

    /*
     * Multipart bodies: a real uploaded file.
     *
     * Request::create() has no notion of an upload, and the harness could only
     * send `application/x-www-form-urlencoded`. That was invisible while the
     * application had no upload at all — and became the gap that mattered the
     * moment file attachments arrived: every one of the three file flows (signed
     * contract, employee contract, project invoice) would have shipped with its
     * POST never once executed through the HTTP layer. A feature whose happy
     * path has never run is not implemented, whatever the unit tests say.
     *
     * `files` is `{ field: { filename, content_type, base64 } }`. The bytes are
     * written to a temp file and wrapped in an UploadedFile with `$test = true`,
     * because `is_uploaded_file()` is false for anything this process created —
     * it only accepts files PHP itself received through a real SAPI upload. The
     * flag does not skip validation; it skips that one filesystem-origin check,
     * and `getMimeType()` still sniffs the actual bytes, which is what the
     * service trusts.
     */
    $uploads = [];

    foreach ((array) ($spec['files'] ?? []) as $field => $fileSpec) {
        if (! preg_match('/^[A-Za-z0-9_]+$/', (string) $field) || ! is_array($fileSpec)) {
            continue;
        }

        $bytes = base64_decode((string) ($fileSpec['base64'] ?? ''), true);

        if ($bytes === false) {
            continue;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'vira-upload-');

        if ($tmp === false) {
            continue;
        }

        file_put_contents($tmp, $bytes);

        $uploads[$field] = new Illuminate\Http\UploadedFile(
            $tmp,
            (string) ($fileSpec['filename'] ?? 'upload.bin'),
            (string) ($fileSpec['content_type'] ?? 'application/octet-stream'),
            null,
            true,
        );
    }

    $request = Illuminate\Http\Request::create(
        $uri,
        $method,
        $method === 'POST' ? $_POST : [],
        $_COOKIE,
        [],
        [],
        $postBody !== '' ? $postBody : null
    );

    // Attached after create() because Request::create() would route the array
    // through Symfony's FileBag, which reconstructs UploadedFile without the
    // test flag and then fails the is_uploaded_file check.
    foreach ($uploads as $field => $uploaded) {
        $request->files->set($field, $uploaded);
    }

    $request->headers->set('Host', $host);
    $request->headers->set('Accept', $accept);
    $request->headers->set('User-Agent', $_SERVER['HTTP_USER_AGENT']);

    // Request::create() ignores the superglobals above, so anything the app
    // reads through the Request object has to be attached here as well.
    foreach ((array) ($spec['headers'] ?? []) as $headerName => $headerValue) {
        if (is_string($headerName) && preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $headerName)) {
            $request->headers->set($headerName, (string) $headerValue);
        }
    }

    /*
     * Request::create() builds its own server bag from its arguments and
     * ignores the superglobals this file set above. So the proxy headers have
     * to be attached to the Request as well — otherwise they exist in
     * $_SERVER, are never read, and TrustPreviewProxy sees a direct http
     * connection. That was the second half of the "page opens unstyled" bug.
     */
    if ($forwardedProto !== '') {
        $request->headers->set('X-Forwarded-Proto', $forwardedProto);
    }
    if ($forwardedHost !== '') {
        $request->headers->set('X-Forwarded-Host', $forwardedHost);
    }
    if ($forwardedProto === 'https') {
        $request->server->set('HTTPS', 'on');
        $request->server->set('SERVER_PORT', '443');
    }

    /*
     * And the same reason a third time, for the peer address.
     *
     * Symfony's Request::create() defaults REMOTE_ADDR to 127.0.0.1 and never
     * reads the superglobal, so setting only $_SERVER['REMOTE_ADDR'] left
     * $request->ip() permanently 127.0.0.1. The consequence was not merely a
     * missing test: anything reading $request->ip() — users.last_login_ip, the
     * audit log, login throttling — was unobservable through this harness, so
     * a check on client IP would have passed on the default value whatever the
     * trusted-proxy configuration actually did.
     */
    $request->server->set('REMOTE_ADDR', $_SERVER['REMOTE_ADDR']);

    if ($contentType !== '') {
        $request->headers->set('Content-Type', $contentType);
    }

    $response = $kernel->handle($request);

    echo 'VIRA_STATUS ' . $response->getStatusCode() . "\n";

    foreach ($response->headers->all() as $name => $values) {
        foreach ((array) $values as $value) {
            // Newlines inside a header value would corrupt the frame.
            echo 'VIRA_HEADER ' . $name . ': ' . str_replace(["\r", "\n"], ' ', $value) . "\n";
        }
    }

    /*
     * Tell the caller when the body is not safe to print as text.
     *
     * This renderer speaks a line protocol over stdout, and the parent decodes
     * stdout as UTF-8. A ZIP or a PDF is not UTF-8, so without this marker a
     * download arrives as mojibake whose first two bytes are no longer "PK" —
     * and a test that only checked `status === 200` would call that a pass.
     * The marker puts base64 in the body instead, which IS text.
     */
    $binary = str_contains((string) $response->headers->get('content-type'), 'application/vnd.openxmlformats')
        || str_contains((string) $response->headers->get('content-type'), 'application/pdf')
        || $response->headers->get('content-disposition') !== null;

    if ($binary) {
        echo "VIRA_ENCODING base64\n";
    }

    echo "VIRA_BODY\n";

    /*
     * Streamed responses have no content to get.
     *
     * `getContent()` returns false for a StreamedResponse, so every download and
     * every generated PDF printed an empty body here — the status and headers
     * looked right, and the bytes were never once inspected. That is how a
     * download whose file is corrupt, truncated or a different file entirely
     * would still pass. Downloading is the half of "upload without real
     * download" (§6.2) that proves the other half.
     *
     * sendContent() runs the callback and prints to the output buffer, so it is
     * captured the same way ordinary content is.
     */
    if ($response instanceof Symfony\Component\HttpFoundation\StreamedResponse) {
        ob_start();
        $response->sendContent();
        $body = ob_get_clean();
    } else {
        $body = $response->getContent();
    }

    echo $binary ? base64_encode((string) $body) : $body;

    $kernel->terminate($request, $response);
} catch (Throwable $e) {
    echo "VIRA_STATUS 500\n";
    echo "VIRA_HEADER content-type: text/plain; charset=utf-8\n";
    echo "VIRA_BODY\n";
    echo 'Unhandled: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    echo $e->getFile() . ':' . $e->getLine() . "\n";
}
