<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PagesTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('screens')]
    public function test_every_screen_address_loads_the_app_without_data_in_it(string $address): void
    {
        $person = User::factory()->create();

        $this->actingAs($person)->get($address)->assertOk()
            ->assertSee('<div id="app"></div>', false)
            ->assertDontSee($person->email)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    /** @return array<string, array{string}> */
    public static function screens(): array
    {
        return ['start' => ['/'], 'one computer' => ['/computers/7'], 'looks like the API' => ['/apiary'], 'unknown' => ['/no/such/page']];
    }

    public function test_addresses_that_belong_to_the_server_are_not_screens(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/api/v1/nothing')->assertNotFound()->assertHeader('Content-Type', 'application/json');
        $this->get('/build/missing.js')->assertNotFound();
        $this->get('/auth/login')->assertNotFound();
        $this->get('/.well-known/nothing')->assertNotFound();
        $this->get('/oauth/nothing')->assertNotFound()->assertSee('Page not found');
    }

    public function test_scripts_may_only_come_from_this_site(): void
    {
        $policy = (string) $this->get('/sign-in')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("script-src 'self';", $policy);
        $this->assertStringNotContainsString('unsafe', $policy);
    }
}
