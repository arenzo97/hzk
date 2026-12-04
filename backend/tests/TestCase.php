<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Pinned here because a real process env var (e.g. in the container) beats phpunit.xml's <env>.
        config(['assets.public_url' => 'http://localhost/documents']);
    }
}
