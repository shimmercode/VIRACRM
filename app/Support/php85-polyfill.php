<?php

/*
 * PHP 8.5 function polyfills.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * composer.json pins laravel/framework 12.40.0. That release calls the native
 * array_last() from Illuminate\Collections\helpers.php:last(),
 * Illuminate\Container\Container::getLastParameterOverride() and four other
 * places, but array_last() only became a PHP core function in 8.5.0 — it is not
 * in 8.2, 8.3 or 8.4, and symfony/polyfill-php84 does not provide it either
 * (verified against PHP's own manual, php.net/function.array-last).
 *
 * So the dependency graph is internally inconsistent: framework wants 8.5,
 * composer.json declares "^8.2", and app/Services/Install/Installer.php gates a
 * cPanel install on ">= 8.2.0". On a host running 8.2/8.3/8.4 the installer
 * reports PASS and then the very first container resolution dies with
 * "Call to undefined function Illuminate\Container\array_last()". That failure
 * appears during boot, before the error handler is installed, so the operator
 * sees a blank 500 and no log line.
 *
 * These declarations are guarded with function_exists(), so on PHP 8.5+ the
 * native implementation wins and this file does nothing.
 *
 * REMOVAL CONDITION
 * -----------------
 * Delete this file and the "files" entry in composer.json once the framework
 * pin is one that either requires php >= 8.5 explicitly or ships its own
 * polyfill. This is a compatibility shim, not a feature.
 */

if (! function_exists('array_last')) {
    /**
     * Get the last value of an array, or null when the array is empty.
     */
    function array_last(array $array): mixed
    {
        return $array === [] ? null : $array[array_key_last($array)];
    }
}

if (! function_exists('array_first')) {
    /**
     * Get the first value of an array, or null when the array is empty.
     */
    function array_first(array $array): mixed
    {
        return $array === [] ? null : $array[array_key_first($array)];
    }
}
