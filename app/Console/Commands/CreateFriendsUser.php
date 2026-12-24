<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class CreateFriendsUser extends Command
{
    protected $signature = 'friends:create-user {email} {--admin : Grant administrator access}';

    protected $description = 'Create a private Friends library account';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->components->error('Enter a valid email address.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->components->error('An account with that email already exists.');

            return self::FAILURE;
        }

        if ($this->option('admin') && User::query()->where('is_admin', true)->exists()) {
            $this->components->error('Only the main administrator account can be created with administrator access.');

            return self::FAILURE;
        }

        $name = trim($this->ask('Name', str($email)->before('@')->replace(['.', '_', '-'], ' ')->title()->toString()));
        $password = $this->secret('Password');
        $confirmation = $this->secret('Confirm password');

        if ($name === '' || mb_strlen($password) < 6 || $password !== $confirmation) {
            $this->components->error('Enter a name and a matching password of at least 6 characters.');

            return self::FAILURE;
        }

        User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'is_admin' => (bool) $this->option('admin'),
            'password_change_required' => true,
        ]);

        $role = $this->option('admin') ? 'administrator' : 'member';
        $this->components->info("Created {$role} account for {$email}.");

        return self::SUCCESS;
    }
}
