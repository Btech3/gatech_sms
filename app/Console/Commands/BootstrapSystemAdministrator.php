<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Here we have a command class called BootstrapSystemAdministrator that is responsible for granting the reserved System Administrator role to an existing verified user in the application. The command takes an email address as an argument and performs several checks to ensure that the user exists, is active, and has a verified email before assigning the role. It also logs the action using the AuditLogger.
#[Signature('app:bootstrap-system-administrator {email : Email of an existing active, verified user}')]
#[Description('Grant the reserved System Administrator role to one existing verified user')]
class BootstrapSystemAdministrator extends Command
{
    public function handle(RolePermissionSeeder $seeder, AuditLogger $auditLogger): int
    {
        $existingBootstrapRole = Role::query()
            ->where('is_bootstrap', true)
            ->first();

        if ($existingBootstrapRole?->users()->exists()) {
            $this->error('A System Administrator has already been bootstrapped.');

            return self::FAILURE;
        }

        $seeder->run();
        $email = Str::lower(trim((string) $this->argument('email')));

        //       $this->info("Bootstrapping System Administrator role to user with email: {$email}"); in simple words this code is a command that grants the reserved System Administrator role to an existing verified user in the application. It checks if a System Administrator has already been bootstrapped, and if not, it runs the RolePermissionSeeder to create the necessary roles and permissions. Then, it looks for an existing user with the provided email address, ensuring that the user is active and has a verified email. If all conditions are met, it assigns the System Administrator role to that user and logs the action using the AuditLogger. Each conditonal statement is used to check for specific conditions and handle errors or success messages accordingly. In realtime, this command can be executed from the command line to perform the role assignment operation.
        return DB::transaction(function () use ($email, $auditLogger): int {
            $role = Role::query()
                ->where('is_bootstrap', true)
                ->lockForUpdate()
                ->firstOrFail();

            if ($role->users()->exists()) {
                $this->error('A System Administrator has already been bootstrapped.');

                return self::FAILURE;
            }

            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->lockForUpdate()
                ->first();

            if ($user === null) {
                $this->error('No existing account with that email was found.');

                return self::FAILURE;
            }

            if (! $user->is_active || ! $user->hasVerifiedEmail()) {
                $this->error('The account must be active and email-verified before bootstrap.');

                return self::FAILURE;
            }

            $role->users()->attach($user);
            $auditLogger->record(
                null,
                'Authorization',
                'system_administrator_bootstrapped',
                'user',
                $user->id,
                afterValues: ['role' => $role->name],
            );

            $this->info('System Administrator access has been assigned.');

            return self::SUCCESS;
        });
    }
}
