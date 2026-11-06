<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach a real service. Any HTTP call that is not matched by
        // an explicit Http::fake() throws instead of going out over the network.
        Http::preventStrayRequests();
    }
}
