<?php

namespace App\Console\Commands;

use App\Models\User;
use App\People\RoleRefused;
use App\People\Roles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** The first manager can't be chosen in the console, because nobody there may. Also the way back when none is left. */
#[Signature('people:manager {email? : Who becomes a manager. Without it, lists the managers}')]
#[Description('Make someone who has signed in a manager, or list the managers')]
final class MakeManager extends Command
{
    public function handle(Roles $roles): int
    {
        if ($this->argument('email') === null) {
            $managers = User::where('is_manager', true)->orderBy('id')->get();
            $managers->each(fn (User $person) => $this->line("$person->name <$person->email>"));
            if ($managers->isEmpty()) {
                $this->line('There is no manager yet.');
            }

            return self::SUCCESS;
        }

        $people = User::whereRaw('lower(email) = ?', [strtolower($this->argument('email'))])->get();
        if ($people->count() !== 1) {
            $this->error($people->isEmpty() ? 'Nobody here has this address. They have to sign in once first.' : 'More than one person here has this address.');

            return self::FAILURE;
        }

        $person = $people->sole();
        try {
            $roles->change(null, $person->id, true, $roles->looksAfter($person));
        } catch (RoleRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }
        $this->info("$person->name is a manager now, and can see everyone’s computers.");

        return self::SUCCESS;
    }
}
