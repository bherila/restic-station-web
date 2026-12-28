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
        auth()->logout();
        $this->get('/favicon.ico')->assertNotFound()->assertSessionMissing('url.intended');
    }

    public function test_scripts_may_only_come_from_this_site(): void
    {
        $policy = (string) $this->get('/sign-in')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("script-src 'self';", $policy);
        $this->assertStringNotContainsString('unsafe', $policy);
    }

    public function test_pages_choose_their_colours_before_they_are_drawn(): void
    {
        $console = $this->actingAs(User::factory()->create())->get('/')->getContent();
        $plain = $this->get('/oauth/nothing')->getContent();

        foreach ([$console, $plain] as $page) {
            // Neither deferred nor a module, which would run too late.
            $this->assertStringContainsString('<script src="'.asset('theme.js').'?v='.hash('crc32b', file_get_contents(public_path('theme.js'))).'"></script>', strstr($page, '</head>', true));
            $this->assertStringContainsString('<meta name="color-scheme" content="light dark">', $page);
        }
    }

    public function test_the_choice_is_the_one_that_the_sign_in_pages_keep(): void
    {
        $ours = file_get_contents(public_path('theme.js'));
        $theirs = file_get_contents(base_path('vendor/bherila/auth-manager/resources/views/layouts/theme-init.blade.php'));

        foreach (['/(?:^|;\s*)theme=(dark|light|system)(?:;|$)/', "localStorage.getItem('theme')", "classList.toggle('dark',"] as $shared) {
            $this->assertStringContainsString($shared, $ours);
            $this->assertStringContainsString($shared, $theirs);
        }
    }
}
