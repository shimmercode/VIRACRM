<?php
/**
 * Migration for the preview database.
 *
 * Deliberately does NOT seed a demo password: the review seeder refuses to run
 * without VIRA_REVIEW_DEMO_PASSWORD, and writing one into this file would put a
 * working credential in the repository. The reviewer sets the variable, or creates a
 * user, and that is on purpose.
 */
require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
echo Illuminate\Support\Facades\Artisan::output();
