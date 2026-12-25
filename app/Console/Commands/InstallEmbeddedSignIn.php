<?php

namespace App\Console\Commands;

use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\PassportClient;
use BWH\AuthManager\Models\RegisteredApplication;
use BWH\AuthManager\Models\User;
use BWH\AuthManager\Services\ApplicationRegistryService;
use BWH\AuthManager\Services\OAuthClientGrantService;
use BWH\AuthManager\Support\Mount;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

/**
 * Sets up auth-manager inside this app. Every step looks at what is already there, so it can run
 * again after it was interrupted, or after APP_URL changed.
 */
final class InstallEmbeddedSignIn extends Command
{
    /** The console's key in auth-manager's list of applications. */
    private const string APPLICATION = 'restic-station';

    protected $signature = 'sign-in:install
        {--name= : The first manager\'s name}
        {--email= : The first manager\'s email address, where sign-in codes go}';

    protected $description = 'Set up the sign-in that runs inside this app, with its first manager';

    public function handle(): int
    {
        if (! config('auth-manager-embedded.enabled')) {
            $this->components->error('Set AUTH_MANAGER_EMBEDDED=true in .env first. If you use an auth-manager somewhere else, you do not need this command.');

            return self::FAILURE;
        }
        if ($this->laravel->configurationIsCached()) {
            $this->components->error('Run "php artisan config:clear" first, so that this reads .env as it is now.');

            return self::FAILURE;
        }

        $address = rtrim((string) config('app.url'), '/').Mount::path();
        $current = config('bherila-auth.oauth_client');
        if ($current['client_id'] && $current['base_url'] !== $address
            && ! $this->confirm("People sign in through {$current['base_url']} now. Accounts made that way do not carry over. Switch to {$address}?")) {
            return self::FAILURE;
        }

        // Provider tables, keys and mail settings are only in place inside its context.
        return app(EmbeddedContext::class)->run(fn (): int => $this->install($address, $current));
    }

    /** @param array<string, mixed> $current */
    private function install(string $address, array $current): int
    {
        if ($this->call('auth-manager:migrate', ['--force' => true]) !== self::SUCCESS || ! $this->ensureKeys()) {
            return self::FAILURE;
        }

        $manager = null;
        if ($this->managers()->isEmpty()) {
            $answers = Validator::make([
                'name' => $this->option('name') ?? $this->ask('Name of the first manager'),
                'email' => $this->option('email') ?? $this->ask('Their email address (sign-in codes go there)'),
            ], ['name' => 'required|string|max:255', 'email' => 'required|email|max:254']);
            if ($answers->fails()) {
                $this->components->error(implode(' ', $answers->errors()->all()));

                return self::FAILURE;
            }
            $manager = $answers->validated();
        }

        // Together, so that an interruption never leaves a manager who can't open the console.
        [$client, $secret] = DB::transaction(function () use ($current, $manager): array {
            if ($manager !== null) {
                // Nobody knows this password. They sign in with a code sent to their address.
                User::query()->create([...$manager, 'password' => Str::random(64), 'user_role' => 'admin']);
            }

            [$client, $secret] = $this->ensureClient($current, giveManagersAccess: $manager !== null);
            $this->ensureApplication($client);

            return [$client, $secret];
        });

        return $this->save([
            'OAUTH_PROVIDER_URL' => $address,
            'OAUTH_CLIENT_ID' => (string) $client->getKey(),
            'OAUTH_CLIENT_SECRET' => $secret,
        ]);
    }

    private function ensureKeys(): bool
    {
        if (File::exists(Passport::keyPath('oauth-private.key')) && File::exists(Passport::keyPath('oauth-public.key'))) {
            return true;
        }
        File::ensureDirectoryExists(dirname(Passport::keyPath('oauth-private.key')), 0700);

        return $this->call('passport:keys') === self::SUCCESS;
    }

    /**
     * This app as a client of its own auth-manager, and the secret it uses there.
     *
     * @param  array<string, mixed>  $current
     * @return array{PassportClient, string}
     */
    private function ensureClient(array $current, bool $giveManagersAccess): array
    {
        $clients = app(ClientRepository::class);
        $secret = (string) $current['client_secret'];
        $redirects = [$current['redirect_uri']];
        $known = PassportClient::query()->where('revoked', false)->get();
        // Found by its redirect address when an earlier run stopped before it saved the id.
        $client = $known->find($current['client_id']) ?? $known->first(fn (PassportClient $client): bool => $client->redirect_uris === $redirects);

        if ($client === null) {
            $client = $clients->createAuthorizationCodeGrantClient((string) config('app.name'), $redirects);
            $secret = (string) $client->plain_secret;
            $giveManagersAccess = true;
        } else {
            $client->forceFill(['redirect_uris' => $redirects])->save();
            if ($secret === '' || ! Hash::check($secret, (string) $client->secret)) {
                $clients->regenerateSecret($client);
                $secret = (string) $client->plain_secret;
            }
        }

        if ($giveManagersAccess) {
            foreach ($this->managers() as $manager) {
                app(OAuthClientGrantService::class)->grant((string) $manager->getKey(), (string) $client->getKey());
            }
        }

        return [$client, $secret];
    }

    /** Lists the console among auth-manager's applications, where managers decide who may use it. */
    private function ensureApplication(PassportClient $client): void
    {
        $application = RegisteredApplication::query()->where('key', self::APPLICATION)->first();
        if ($application?->launch_url === config('app.url') && $application->clients()->whereKey($client->getKey())->exists()) {
            return;
        }

        app(ApplicationRegistryService::class)->save(null, [
            'key' => self::APPLICATION,
            'name' => $application->name ?? config('app.name'),
            'launch_url' => config('app.url'),
            'enabled' => $application->enabled ?? true,
            'client_ids' => [$client->getKey()],
        ], $application, 'console');
    }

    /** @return Collection<int, User> People who can sign in and manage others. */
    private function managers(): Collection
    {
        return User::query()->get()->filter(fn (User $user): bool => $user->hasRole('admin') && $user->canLogin());
    }

    /** @param array<string, string> $settings */
    private function save(array $settings): int
    {
        $file = $this->laravel->environmentFilePath();
        if (is_file($file) && is_writable($file)) {
            Env::writeVariables($settings, $file, overwrite: true);
            $this->components->info('Sign-in is set up, and .env has its settings.');
        } else {
            $this->components->warn('Sign-in is set up, but .env can\'t be changed from here. Put these lines where this app gets its settings:');
            foreach ($settings as $name => $value) {
                $this->line("{$name}={$value}");
            }
        }
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            $this->components->warn('Mail is not set up yet, so sign-in codes reach nobody. They are in the log until you set MAIL_MAILER.');
        }
        $this->line('  Open '.config('app.url').' to sign in. Managers add people at '.$settings['OAUTH_PROVIDER_URL'].'.');

        return self::SUCCESS;
    }
}
