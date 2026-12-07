<?php

/**
 * VIRA CRM — diagnose a request without Laravel's exception renderer.
 *
 * DEVELOPMENT TOOL ONLY. Laravel's default renderer instantiates Composer's
 * ClassLoader to build its stack traces. This sandbox uses a custom autoloader
 * that has no such class, so every real application error would be masked by a
 * second-order "ClassLoader not found" page.
 *
 * This script installs a pass-through exception handler that re-throws, so the
 * original throwable reaches the catch block and is printed in full.
 *
 * Usage: same environment variables as tools/http-render.php.
 */

$root = getenv('VIRA_ROOT') ?: dirname(__DIR__);

$method = getenv('METHOD') ?: 'GET';
$uri = getenv('REQUEST_URI') ?: '/';
$host = getenv('HTTP_HOST') ?: 'localhost:8080';
$postBody = getenv('POST_BODY') ?: '';
$contentType = getenv('CONTENT_TYPE') ?: '';

foreach (explode(';', getenv('COOKIE') ?: '') as $pair) {
    if (str_contains($pair, '=')) {
        [$name, $value] = explode('=', $pair, 2);
        $_COOKIE[trim($name)] = urldecode(trim($value));
    }
}

/*
 * THE SAME GUARD AS tools/http-render.php, AND FOR THE SAME REASON.
 *
 * This script boots the whole application. A plain GET /login writes a session
 * row, and on a failed login it also writes `audit_logs` — straight into
 * whatever database Laravel resolves. With no DB_DATABASE in the environment
 * that is the shared database at database/database.sqlite.
 *
 * This was not theoretical: running this script once against the shared
 * database changed its bytes (a `Symfony` user-agent session row appeared) and
 * it had to be restored from a snapshot. A debugging tool must never be able
 * to mutate the reference database by being invoked the obvious way.
 *
 * So: the shared database has to be named on purpose, exactly as with
 * http-render.php. There is no `allow_shared_database` opt-out here because
 * this is a debugging backdoor, not a renderer that might legitimately need
 * the shared data; if you really need to debug against it, copy it first and
 * point DB_DATABASE at the copy.
 */
if (! getenv('DB_DATABASE')) {
    $shared = $root . '/database/database.sqlite';

    fwrite(STDERR, "refusing to boot the app without DB_DATABASE: a request may write\n");
    fwrite(STDERR, "(sessions, audit_logs) and would do so into the shared database at\n");
    fwrite(STDERR, "{$shared}. Set DB_DATABASE to an isolated copy — do not debug against\n");
    fwrite(STDERR, "the reference database.\n");
    exit(2);
}

require $root . '/vendor/autoload.php';

// A handler that does nothing but re-throw.
$passThrough = new class implements Illuminate\Contracts\Debug\ExceptionHandler {
    public function report(Throwable $e): void {}
    public function render($request, Throwable $e) { throw $e; }
    public function renderForConsole($output, Throwable $e): void { throw $e; }
    public function shouldRenderJsonWhen($request, Throwable $e): bool { return false; }
    public function shouldReport(Throwable $e): bool { return false; }
};

try {
    $app = require $root . '/bootstrap/app.php';

    $app->singleton(
        Illuminate\Contracts\Debug\ExceptionHandler::class,
        fn () => $passThrough
    );

    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

    $request = Illuminate\Http\Request::create(
        $uri, $method, [], $_COOKIE, [], [],
        $postBody !== '' ? $postBody : null
    );
    $request->headers->set('Host', $host);
    if ($contentType !== '') {
        $request->headers->set('Content-Type', $contentType);
    }

    $response = $kernel->handle($request);

    echo "STATUS " . $response->getStatusCode() . "\n";
    foreach ($response->headers->all() as $name => $values) {
        foreach ((array) $values as $value) {
            echo "HEADER $name: $value\n";
        }
    }
    echo "BODY\n";
    echo $response->getContent();
} catch (Throwable $e) {
    echo "STATUS 500\nBODY\n";
    echo get_class($e) . ': ' . $e->getMessage() . "\n";
    echo 'at ' . $e->getFile() . ':' . $e->getLine() . "\n\n";
    foreach (array_slice($e->getTrace(), 0, 12) as $i => $frame) {
        $loc = ($frame['file'] ?? '?') . ':' . ($frame['line'] ?? '?');
        $fn = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
        echo '  #' . $i . ' ' . $loc . ' ' . $fn . "\n";
    }
    if ($e->getPrevious()) {
        echo "\nPREVIOUS: " . get_class($e->getPrevious()) . ': ' . $e->getPrevious()->getMessage() . "\n";
        echo 'at ' . $e->getPrevious()->getFile() . ':' . $e->getPrevious()->getLine() . "\n";
    }
}
