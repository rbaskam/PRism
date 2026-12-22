<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Pages render without compiled assets, so tests don't depend on `npm run build`.
        $this->withoutVite();

        // A test that forgets to fake an answer fails, rather than asking GitHub.
        Http::preventStrayRequests();
    }
}
