<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
| Feature tests boot the app on a fresh in-memory database.
| Unit tests run on plain PHPUnit, with no app.
|
| Each test file declares its own namespace (named after the file), so file-level
| helper functions and constants don't clash between files. Inside a helper,
| test() is the running test case, e.g. test()->actingAs($user).
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');
