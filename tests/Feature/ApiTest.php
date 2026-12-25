<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\ChecksDescription;
use Tests\TestCase;

/** Checks real answers against docs/openapi.yaml, through HTTP only. */
final class ApiTest extends TestCase
{
    use ChecksDescription, RefreshDatabase;

    public function test_me_is_the_signed_in_person(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Alex Rivera', 'email' => 'alex@example.com']));

        $answer = $this->getJson('/api/v1/me')->assertOk()
            ->assertExactJson(['data' => ['name' => 'Alex Rivera', 'email' => 'alex@example.com']]);
        $this->assertDescribed($answer, 'get', '/api/v1/me');
    }

    public function test_me_needs_a_session(): void
    {
        $this->assertDescribed($this->getJson('/api/v1/me')->assertUnauthorized(), 'get', '/api/v1/me');
        // The API never redirects, whatever the caller says it accepts.
        $this->get('/api/v1/me')->assertUnauthorized();
    }

    public function test_signing_out_ends_the_session_and_names_the_next_address(): void
    {
        $this->actingAs(User::factory()->create());

        $answer = $this->postJson('/api/v1/sign-out')->assertOk();
        $this->assertStringStartsWith('https://auth.example.com/oauth/end-session', $answer->json('data.redirect'));
        $this->assertDescribed($answer, 'post', '/api/v1/sign-out');
        $this->assertGuest();

        // Again, from a page left open.
        $this->postJson('/api/v1/sign-out')->assertOk();
    }

    public function test_the_descriptions_list_exactly_the_routes_that_exist(): void
    {
        $described = [];
        foreach (['openapi.yaml', 'computer-api.yaml'] as $file) {
            $description = Yaml::parseFile(base_path('docs/'.$file));
            foreach ($description['paths'] as $path => $operations) {
                foreach (array_keys($operations) as $method) {
                    $described[] = strtoupper($method).' '.$description['servers'][0]['url'].$path;
                }
            }
        }

        $existing = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $existing[] = $method.' /'.$route->uri();
                }
            }
        }

        $this->assertEqualsCanonicalizing($described, $existing);
    }
}
