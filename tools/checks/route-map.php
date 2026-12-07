<?php

/*
|--------------------------------------------------------------------------
| Route → permission map
|--------------------------------------------------------------------------
|
| Emits JSON: every authenticated GET route, its URI template, its name and the
| permissions it declares.
|
| WHY THIS EXISTS
| ---------------
| The owner review guide tells the owner which account can open which page. That
| column was going to be filled from a table in a document, which is how the guide
| would drift from routes/web.php the first time a route changed. The router is the
| only authority for which permission gates which URI, so the map is read from it.
|
| Only GET is emitted: the review guide describes pages someone looks at, and a POST
| route has no page to accept.
|
| This command prints no secrets and touches no data. It is safe to run anywhere the
| application boots.
|
|   php tools/checks/route-map.php
*/

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$routes = [];

foreach (app('router')->getRoutes() as $route) {
    $methods = array_values(array_diff($route->methods(), ['HEAD']));

    if (($methods[0] ?? '') !== 'GET') {
        continue;
    }

    $middleware = array_map('strval', $route->gatherMiddleware());

    $authenticated = false;
    $permissions = [];

    foreach ($middleware as $mw) {
        if ($mw === 'auth' || str_starts_with($mw, 'auth:')) {
            $authenticated = true;
        }
        if (str_starts_with($mw, 'permission:')) {
            $permissions[] = substr($mw, strlen('permission:'));
        }
    }

    if (! $authenticated) {
        continue;
    }

    $routes[$route->uri()] = [
        'uri' => '/' . ltrim($route->uri(), '/'),
        'perms' => $permissions,
        'name' => $route->getName(),
        'param' => (bool) preg_match('/\{/', $route->uri()),
    ];
}

echo json_encode($routes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
