<?php

namespace Database\Seeders;

use App\Models\User;
use App\Rules\AccountPassword;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class InitialAdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (User::where('role', 'super_admin')->exists()) {
            return;
        }
        $configuration = config('shop.initial_admin', []);
        $email = strtolower(trim((string) ($configuration['email'] ?? '')));
        $password = $configuration['password'] ?? '';
        if ($email === '' && $password === '') {
            return;
        }
        $data = ['name' => trim((string) ($configuration['name'] ?? 'Store Administrator')), 'email' => $email, 'password' => $password];
        $validation = Validator::make($data, [
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:254',
            'password' => AccountPassword::creation(12, false),
        ]);
        if ($validation->fails()) {
            throw new RuntimeException('Check INITIAL_ADMIN_NAME, INITIAL_ADMIN_EMAIL and INITIAL_ADMIN_PASSWORD. '.$validation->errors()->first());
        }
        DB::transaction(function () use ($data): void {
            if (User::where('role', 'super_admin')->exists()) {
                return;
            }
            if (User::where('email', $data['email'])->exists()) {
                throw new RuntimeException('INITIAL_ADMIN_EMAIL is already registered. An existing account cannot be promoted through initial seeding.');
            }
            User::create([...$data, 'role' => 'super_admin', 'status' => 'active', 'email_verified_at' => now()]);
        });
    }
}
