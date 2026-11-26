<?php

namespace App\Services;

use App\Models\User;
use App\Rules\AccountPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountSecurity
{
    public function reauthenticate(User $user, #[\SensitiveParameter] string $password): User
    {
        return DB::transaction(function () use ($user, $password): User {
            $user->refresh();
            if (! AccountPassword::matches($password, $user->password)) {
                throw ValidationException::withMessages(['password' => 'Enter your current password to authorize this action.']);
            }
            abort_if($user->status === 'closed', 403, 'This account is closed. Contact support.');

            return $user;
        });
    }
}
