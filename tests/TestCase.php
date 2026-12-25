<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();
        config(['bherila-auth.oauth_client' => [
            ...config('bherila-auth.oauth_client'),
            'provider' => 'auth-manager',
            'base_url' => 'https://auth.example.com',
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'redirect_uri' => 'http://localhost/oauth/callback',
        ]]);
    }
}
