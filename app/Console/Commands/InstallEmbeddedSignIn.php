<?php

namespace App\Console\Commands;

use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\PassportClient;
use BWH\AuthManager\Models\RegisteredApplication;
use BWH\AuthManager\Models\User;
use BWH\AuthManager\Services\ApplicationRegistryService;
use BWH\AuthManager\Services\OAuthClientGrantService;
use BWH\AuthManager\Services\RecoveryHighWater;
use BWH\AuthManager\Support\Mount;
use Dotenv\Dotenv;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use ErrorException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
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

        // Provider tables, keys and mail settings are only in place inside its context.
        return app(EmbeddedContext::class)->run(function () use ($address, $current): int {
            if ($current['client_id'] && $current['base_url'] !== $address && ! $this->isOurs((string) $current['client_id'])
                && ! $this->confirm("People sign in through {$current['base_url']} now. Accounts made that way do not carry over. Switch to {$address}?")) {
                $this->components->error('Nothing changed. To switch without this question, empty OAUTH_CLIENT_ID in .env first.');

                return self::FAILURE;
            }

            return $this->install($address, $current);
        });
    }

    /** @param array<string, mixed> $current */
    private function install(string $address, array $current): int
    {
        if ($this->call('auth-manager:migrate', ['--force' => true]) !== self::SUCCESS || ! $this->ensureKeys()) {
            return self::FAILURE;
        }
        if (! app(RecoveryHighWater::class)->current()) {
            $this->components->error('auth-manager found fewer sign-in records than it had before, or can\'t check them, so it won\'t confirm that people are still signed in. '
                .'If you restored or reset the database, set AUTH_MANAGER_RECOVERY_EPOCH='.(app(RecoveryHighWater::class)->epoch() + 1).' in .env, or higher if you raised it before, and run this again. That ends everyone\'s session. If not, see the log.');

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
            $account = User::firstHoldingEmail(User::query(), $manager['email']);
            if ($account !== null) {
                $this->components->error($account->canLogin()
                    ? "{$account->email} already has an account, but it can't manage others. To make it a manager, run \"php artisan auth-manager:user-roles {$account->email} --add=admin\", then run this again."
                    : "{$account->email} already has an account, but it is switched off. Run this again with another address, and switch it on at /auth afterwards.");

                return self::FAILURE;
            }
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
        if ($this->callSilently('auth-manager:application-invitations', ['key' => self::APPLICATION, '--allow-client-credentials' => true]) !== self::SUCCESS) {
            $this->components->warn('Sign-in works, but inviting people from the console could not be switched on.');
        }

        return $this->save([
            'OAUTH_PROVIDER_URL' => $address,
            'OAUTH_CLIENT_ID' => (string) $client->getKey(),
            'OAUTH_CLIENT_SECRET' => $secret,
        ]);
    }

    private function ensureKeys(): bool
    {
        try {
            $this->ensureInvitationKeys();
        } catch (ErrorException|FileNotFoundException) {
            $this->components->warn('The keys for inviting people could not be written to '.config('auth-manager-embedded.keys_path').'. Signing in works without them.');
        }
        $found = array_filter(['oauth-private.key', 'oauth-public.key'], fn (string $key): bool => File::exists(Passport::keyPath($key)));
        if (count($found) === 2) {
            return true;
        }
        File::ensureDirectoryExists(dirname(Passport::keyPath('oauth-private.key')), 0700);

        // One without the other is useless: an earlier run stopped between the two.
        return $this->call('passport:keys', ['--force' => $found !== []]) === self::SUCCESS;
    }

    /** The console signs with these when it asks to invite someone, so that auth-manager knows it is the console. */
    private function ensureInvitationKeys(): void
    {
        $folder = (string) config('auth-manager-embedded.keys_path');
        File::ensureDirectoryExists($folder, 0700);
        $private = File::exists($folder.'/invitations-private.pem') ? openssl_pkey_get_private(File::get($folder.'/invitations-private.pem')) : false;
        if ($private === false) {
            $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
            openssl_pkey_export($private, $pem);
            File::put($folder.'/invitations-private.pem', '');
            File::chmod($folder.'/invitations-private.pem', 0600);
            File::put($folder.'/invitations-private.pem', $pem);
        }
        // Always the one that belongs to it, also after an earlier run stopped in between.
        $public = openssl_pkey_get_details($private)['key'];
        if (! File::exists($folder.'/invitations-public.pem') || File::get($folder.'/invitations-public.pem') !== $public) {
            File::put($folder.'/invitations-public.pem', $public);
        }
    }

    /** Whether the console already uses this auth-manager, perhaps at an earlier APP_URL. */
    private function isOurs(string $client): bool
    {
        return Schema::connection((new PassportClient)->getConnectionName())->hasTable((new PassportClient)->getTable())
            && PassportClient::query()->whereKey($client)->exists();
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
            if (! $this->isRead($settings, $file)) {
                $this->components->error('.env sets one of these more than once, and the last one counts. Keep only these lines, then run this again:');
                $this->show($settings);

                return self::FAILURE;
            }
            $this->components->info('Sign-in is set up, and .env has its settings.');
        } else {
            $this->components->warn('Sign-in is set up, but .env can\'t be changed from here. Put these lines where this app gets its settings:');
            $this->show($settings);
        }
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            $this->components->warn('Mail is not set up yet, so sign-in codes reach nobody. They are in the log until you set MAIL_MAILER.');
        }
        if ($this->laravel->isLocal() && (int) env('PHP_CLI_SERVER_WORKERS') < 2) {
            $this->components->warn('For "php artisan serve", set PHP_CLI_SERVER_WORKERS=4 in .env. With only one, sign-in waits for itself until it fails.');
        }
        $this->line('  Open '.config('app.url').' to sign in. Managers add people at '.$settings['OAUTH_PROVIDER_URL'].'.');

        return self::SUCCESS;
    }

    /**
     * Whether the app reads these from the file when it starts next.
     *
     * @param  array<string, string>  $settings
     */
    private function isRead(array $settings, string $file): bool
    {
        $read = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->immutable()->make();
        Dotenv::create($read, dirname($file), basename($file))->load();

        return array_all($settings, fn (string $value, string $name): bool => $read->get($name) === $value);
    }

    /** @param array<string, string> $settings */
    private function show(array $settings): void
    {
        foreach ($settings as $name => $value) {
            $this->line("{$name}={$value}");
        }
    }
}
