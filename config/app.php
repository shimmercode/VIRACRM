<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Version  (REQ-15.04 — «شماره نسخه»)
    |--------------------------------------------------------------------------
    |
    | Read from the VERSION file at the repository root, not typed here. A
    | version constant in two places drifts: the file is the single source and
    | this reads it. `VIRA_APP_VERSION` can override it for a deployment that
    | stamps a build number.
    |
    | A missing file is not fatal — it yields null rather than crashing a
    | production request over a release nicety.
    |
    */
    'version' => env('VIRA_APP_VERSION') ?: (
        is_file(base_path('VERSION'))
            ? trim((string) file_get_contents(base_path('VERSION')))
            : null
    ),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
     * Root for asset() URLs.
     *
     * Behind the preview proxy the application's own origin is not knowable in
     * advance: the proxy terminates TLS, forwards plaintext, and does not
     * reliably tell the app which host and scheme the browser used. An absolute
     * asset URL built from a guess is wrong in a way that leaves the page
     * unstyled and unframeable — and it was wrong twice, once as http-on-https
     * and once as the wrong port.
     *
     * Setting this to "/" makes asset() emit "/build/css/app.css". The browser
     * resolves that against the origin it is already on, so it cannot be wrong,
     * whatever the proxy forwards. The review environment sets ASSET_URL=/;
     * a production deploy leaves it unset and keeps absolute URLs, which it may
     * need for a CDN or a sub-path.
     */
    'asset_url' => env('ASSET_URL'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions.
    |
    | NOT A HARDCODED 'UTC' ANY MORE. It was a literal, which made the install
    | step's timezone question impossible to honour: the installer wrote a value
    | into .env and this file never read it. The fallback stays 'UTC' so an
    | install that predates this key keeps behaving exactly as it did — changing
    | the fallback would silently shift every stored timestamp's interpretation
    | on upgrade, which is a data migration, not a config default.
    |
    | The installer requires an explicit choice (see InstallController), so on a
    | fresh install the value is never the fallback by accident.
    |
    */

    'timezone' => env('APP_TIMEZONE', 'UTC'),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
