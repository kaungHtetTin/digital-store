<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Rules\AccountPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CreateShopAdmin extends Command
{
    protected $signature = 'shop:admin {email} {--name=Store Administrator}';

    protected $description = 'Create the initial super administrator without placing a password in command arguments';

    public function handle(): int
    {
        $email = strtolower(trim($this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || User::where('email', $email)->exists()) {
            $this->error('Use a valid email that is not already registered.');

            return self::FAILURE;
        }
        $password = $this->secret('Choose a password (at least 12 characters)');
        $validation = Validator::make(['password' => $password], ['password' => AccountPassword::creation(12, false)]);
        if ($validation->fails()) {
            $this->error($validation->errors()->first('password'));

            return self::FAILURE;
        }
        DB::transaction(function () use ($email, $password): void {
            $user = User::create(['name' => $this->option('name'), 'email' => $email, 'password' => $password, 'role' => 'super_admin']);
            $user->sendEmailVerificationNotification();
        });
        $this->info('Administrator created. Verify email and sign in. Staff sign in with their email and password.');

        return self::SUCCESS;
    }
}
