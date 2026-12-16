<?php

namespace App\Console\Commands;

use App\Enums\RoleName;
use App\Models\User;
use App\Services\AuditLogger;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateAdminCommand extends Command
{
    protected $signature = 'hris:create-admin';

    protected $description = 'Create a Super Administrator account interactively';

    public function handle(AuditLogger $audit): int
    {
        $data = [
            'name' => (string) $this->ask('Full name'),
            'email' => mb_strtolower(trim((string) $this->ask('Email address'))),
            'password' => (string) $this->secret('Password (at least 10 characters, upper and lower case, and a number)'),
            'password_confirmation' => (string) $this->secret('Repeat password'),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $this->callSilently('db:seed', ['--class' => RolesAndPermissionsSeeder::class, '--force' => true]);

        DB::transaction(function () use ($data, $audit) {
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            $user->forceFill(['password_set_at' => now()])->save();
            $user->assignRole(RoleName::SuperAdministrator->value);
            $audit->record('user.created_from_console', $user, new: ['email' => $user->email]);
        });

        $this->info('Super Administrator created.');

        return self::SUCCESS;
    }
}
