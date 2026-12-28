<?php

namespace Tests\Feature;

use App\Computers\Connections;
use App\Models\Change;
use App\Models\Computer;
use App\Models\ConnectionRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ChecksDescription;
use Tests\TestCase;

/** Connecting a computer, from both sides, through HTTP only. */
final class ConnectingTest extends TestCase
{
    use ChecksDescription, RefreshDatabase;

    private const string CONNECTION = '/api/computer/v1/connection';

    private const array COMPUTER = ['name' => 'alex-laptop', 'platform' => 'macos', 'version' => '0.1.6'];

    private string $key;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = self::key('a');
        $this->person = User::factory()->create(['name' => 'Alex Rivera', 'email' => 'alex@example.com']);
    }

    public function test_a_computer_is_connected_after_a_yes_from_both_sides(): void
    {
        config(['app.url' => 'https://console.example.com']);
        $start = $this->withToken($this->key)->postJson(self::CONNECTION, self::COMPUTER)->assertCreated();
        $this->assertDescribed($start, 'post', self::CONNECTION);
        $this->assertRequestDescribed('post', self::CONNECTION);
        $this->assertSame('https://console.example.com/computers/add', $start->json('data.enterAt'));
        $code = $start->json('data.code');

        $this->assertComputerSees('waiting', null);

        // Typed without the dash and in small letters.
        $typed = strtolower(str_replace('-', ' ', $code));
        $found = $this->asPerson()->postJson('/api/v1/connections/find', ['code' => $typed])->assertOk();
        $this->assertDescribed($found, 'post', '/api/v1/connections/find');
        $this->assertSame('alex-laptop', $found->json('data.name'));
        $this->assertSame('waiting', $found->json('data.status'));
        $this->assertComputerSees('waiting', null); // looking changes nothing

        $claimed = $this->asPerson()->postJson('/api/v1/connections/claim', ['code' => $code])->assertOk();
        $this->assertDescribed($claimed, 'post', '/api/v1/connections/claim');
        $this->assertComputerSees('claimed', 'alex@example.com');

        // Nothing is connected until the computer agrees.
        $this->assertDatabaseCount('computers', 0);
        $this->withToken($this->key)->postJson('/api/computer/v1/check-ins')->assertUnauthorized();

        $confirmed = $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertOk();
        $this->assertDescribed($confirmed, 'post', self::CONNECTION.'/confirm');
        $this->assertComputerSees('connected', 'alex@example.com');

        // The answer may have got lost, so asking again must not make a second computer.
        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertOk();
        $this->assertDatabaseCount('computers', 1);

        $address = '/api/v1/connections/'.$claimed->json('data.id');
        $now = $this->asPerson()->getJson($address)->assertOk()->assertJsonPath('data.status', 'connected');
        $this->assertDescribed($now, 'get', '/api/v1/connections/{id}');
    }

    public function test_the_key_and_the_code_are_not_stored(): void
    {
        $code = $this->start();
        $this->claim($code);
        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertOk();

        $stored = json_encode([DB::table('computers')->get(), DB::table('connection_requests')->get()]);
        $this->assertStringContainsString('alex-laptop', $stored);
        $this->assertStringNotContainsString($this->key, $stored);
        $this->assertStringNotContainsString($code, $stored);
        $this->assertStringNotContainsString(str_replace('-', '', $code), $stored);
    }

    public function test_confirming_needs_a_person_first(): void
    {
        $this->start();

        $answer = $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertConflict();
        $this->assertDescribed($answer, 'post', self::CONNECTION.'/confirm');
        $this->assertDatabaseCount('computers', 0);
    }

    /** One request asks for the state while another confirms. */
    public function test_a_confirm_between_two_reads_is_not_the_end(): void
    {
        $this->claim($this->start());
        $confirmed = false;
        DB::listen(function () use (&$confirmed): void {
            if (! $confirmed) {
                $confirmed = true;
                app(Connections::class)->confirm($this->key);
            }
        });

        $this->withToken($this->key)->getJson(self::CONNECTION)->assertOk()->assertJsonPath('data.status', 'connected');
        $this->assertTrue($confirmed);
    }

    public function test_confirming_can_be_repeated_days_later(): void
    {
        $this->claim($this->start());
        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertOk();
        $this->travel(3)->days();
        $mine = $this->key;
        $this->key = self::key('b');
        $this->start(); // which clears old requests

        $this->withToken($mine)->postJson(self::CONNECTION.'/confirm')->assertOk();
        $this->assertDatabaseCount('computers', 1);
    }

    public function test_a_code_works_once_and_for_one_person(): void
    {
        $code = $this->start();
        $id = $this->claim($code)->json('data.id');
        $this->claim($code)->assertOk(); // the same person, again

        $this->actingAs(User::factory()->create());
        foreach (['find', 'claim'] as $action) {
            $answer = $this->postJson("/api/v1/connections/$action", ['code' => $code])->assertNotFound();
            $this->assertDescribed($answer, 'post', "/api/v1/connections/$action");
        }
        $this->getJson("/api/v1/connections/$id")->assertNotFound();
        $this->assertComputerSees('claimed', 'alex@example.com');
    }

    public function test_a_code_ends_after_15_minutes(): void
    {
        $code = $this->start();
        $this->travel(15)->minutes();
        $this->travel(1)->seconds();

        $this->claim($code)->assertNotFound();
        $this->withToken($this->key)->getJson(self::CONNECTION)->assertUnauthorized();
    }

    public function test_the_computer_has_15_minutes_to_agree(): void
    {
        $id = $this->claim($this->start())->json('data.id');
        $this->travel(16)->minutes();

        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertUnauthorized();
        $this->asPerson()->getJson("/api/v1/connections/$id")->assertOk()->assertJsonPath('data.status', 'expired');
    }

    public function test_asking_again_replaces_the_code_until_it_is_used(): void
    {
        $first = $this->start();
        $second = $this->start();
        $this->claim($first)->assertNotFound();
        $this->claim($second)->assertOk();

        $answer = $this->withToken($this->key)->postJson(self::CONNECTION, self::COMPUTER)->assertConflict();
        $this->assertDescribed($answer, 'post', self::CONNECTION);

        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertOk();
        $this->withToken($this->key)->postJson(self::CONNECTION, self::COMPUTER)->assertConflict();
    }

    public function test_the_computer_can_say_no(): void
    {
        $id = $this->claim($this->start())->json('data.id');

        $answer = $this->withToken($this->key)->deleteJson(self::CONNECTION)->assertNoContent();
        $this->assertDescribed($answer, 'delete', self::CONNECTION);
        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertUnauthorized();
        $this->asPerson()->getJson("/api/v1/connections/$id")->assertNotFound();
    }

    public function test_a_computer_that_disconnects_itself_cannot_come_back_with_the_same_key(): void
    {
        $this->claim($this->start());
        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertOk();

        $this->withToken($this->key)->deleteJson(self::CONNECTION)->assertNoContent();
        $this->withToken($this->key)->deleteJson(self::CONNECTION)->assertNoContent();

        $this->withToken($this->key)->getJson(self::CONNECTION)->assertUnauthorized();
        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertUnauthorized();
        $this->assertSame('disconnected', Computer::sole()->state());

        // Once each, although the computer said it twice. Nobody in the console did it.
        $this->assertSame([[Change::CONNECTED, $this->person->id], [Change::DISCONNECTED, null]],
            Change::orderBy('id')->get()->map(fn (Change $change) => [$change->what, $change->made_by])->all());
    }

    public function test_a_disconnected_computer_cannot_confirm_itself_back_in(): void
    {
        $this->claim($this->start());
        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertOk();
        $this->asPerson()->deleteJson('/api/v1/computers/'.Computer::sole()->id)->assertNoContent();

        $this->withToken($this->key)->postJson(self::CONNECTION.'/confirm')->assertUnauthorized();
        $this->withToken($this->key)->getJson(self::CONNECTION)->assertUnauthorized();
        $this->assertDatabaseCount('computers', 1);
    }

    public function test_a_request_needs_a_long_random_key(): void
    {
        foreach (['', 'rsc_short', str_repeat('a', 47), $this->key."\n", $this->key.'a'] as $key) {
            $answer = $this->withHeader('Authorization', 'Bearer '.$key)->postJson(self::CONNECTION, self::COMPUTER);
            $answer->assertUnauthorized()->assertJsonPath('code', 'no_key');
            $this->assertDescribed($answer, 'post', self::CONNECTION);
        }
        $this->assertDatabaseCount('connection_requests', 0);
    }

    public function test_a_signed_in_browser_is_not_a_computer(): void
    {
        $this->asPerson()->getJson(self::CONNECTION)->assertUnauthorized();
    }

    public function test_codes_cannot_be_guessed_quickly(): void
    {
        $this->asPerson();
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/v1/connections/'.['find', 'claim'][$i % 2], ['code' => 'BBBB-BBBB'])->assertNotFound();
        }

        $answer = $this->postJson('/api/v1/connections/claim', ['code' => 'BBBB-BBBB'])->assertTooManyRequests();
        $this->assertDescribed($answer, 'post', '/api/v1/connections/claim');
    }

    public function test_visitors_behind_a_trusted_proxy_have_limits_of_their_own(): void
    {
        config(['trustedproxy.proxies' => '127.0.0.1']);
        for ($i = 0; $i < 12; $i++) {
            $this->withHeader('X-Forwarded-For', "192.0.2.$i")->withToken(self::key(chr(97 + $i)))->postJson(self::CONNECTION, self::COMPUTER)->assertCreated();
        }
        for ($i = 0; $i < 5; $i++) {
            $last = $this->withHeader('X-Forwarded-For', '192.0.2.1')->withToken($this->key)->postJson(self::CONNECTION, self::COMPUTER);
        }
        $last->assertTooManyRequests();
    }

    public function test_old_requests_are_cleared_away(): void
    {
        $this->start();
        $this->travel(2)->days();
        $this->key = self::key('b');
        $this->start();

        $this->assertDatabaseCount('connection_requests', 1);
    }

    public function test_many_waiting_computers_do_not_fill_the_database(): void
    {
        $code = $this->start();
        foreach (array_chunk(range(1, 5000), 500) as $numbers) {
            ConnectionRequest::insert(array_map(fn (int $i): array => [
                ...self::COMPUTER, 'id' => Str::uuid7(), 'key_hash' => hash('sha256', "k$i"), 'code_hash' => hash('sha256', "c$i"), 'expires_at' => now()->addMinute(),
            ], $numbers));
        }
        $this->claim($code)->assertOk();
        $this->key = self::key('b');

        $answer = $this->withToken($this->key)->postJson(self::CONNECTION, self::COMPUTER)->assertServiceUnavailable();
        $this->assertDescribed($answer, 'post', self::CONNECTION);
    }

    private static function key(string $letter): string
    {
        return 'rsc_'.str_repeat($letter, 43);
    }

    private function start(): string
    {
        return $this->withToken($this->key)->postJson(self::CONNECTION, self::COMPUTER)->assertCreated()->json('data.code');
    }

    private function claim(string $code)
    {
        return $this->asPerson()->postJson('/api/v1/connections/claim', ['code' => $code]);
    }

    private function asPerson(): static
    {
        return $this->withoutToken()->actingAs($this->person);
    }

    private function assertComputerSees(string $status, ?string $owner): void
    {
        $answer = $this->withToken($this->key)->getJson(self::CONNECTION)->assertOk();
        $this->assertDescribed($answer, 'get', self::CONNECTION);
        $this->assertSame([$status, $owner], [$answer->json('data.status'), $answer->json('data.owner.email')]);
    }
}
