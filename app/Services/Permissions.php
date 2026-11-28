<?php

namespace App\Services;

use App\Models\User;

class Permissions
{
    public static function sections(?User $user): array
    {
        if (! $user || $user->status !== 'active') {
            return [];
        }

        return match ($user->role) {
            'super_admin' => ['overview', 'topups', 'withdrawals', 'orders', 'products', 'categories', 'suppliers', 'subscriptions', 'funding', 'users', 'privacy', 'payments', 'ledger', 'reports', 'chat', 'settings', 'audit', 'notifications'],
            'admin' => ['overview', 'topups', 'withdrawals', 'orders', 'products', 'categories', 'suppliers', 'subscriptions', 'funding', 'users', 'privacy', 'payments', 'ledger', 'reports', 'chat', 'audit', 'notifications'],
            'finance' => ['overview', 'topups', 'withdrawals', 'orders', 'subscriptions', 'funding', 'payments', 'ledger', 'reports', 'suppliers', 'notifications'],
            'catalog' => ['products', 'categories', 'suppliers', 'notifications'],
            'support' => ['users', 'orders', 'subscriptions', 'chat', 'notifications'],
            default => [],
        };
    }

    public static function abilities(?User $user): array
    {
        if (! $user || $user->status !== 'active') {
            return [];
        }
        $roles = [
            'finance.read' => ['super_admin', 'admin', 'finance'],
            'orders.manage' => ['super_admin', 'admin', 'finance'],
            'orders.delivery_recover' => ['super_admin', 'admin'],
            'users.manage' => ['super_admin', 'admin'],
            'privacy.review' => ['super_admin', 'admin'],
            'privacy.anonymize' => ['super_admin'],
            'staff.manage' => ['super_admin'],
            'wallet.adjust' => ['super_admin'],
            'products.manage' => ['super_admin', 'admin', 'catalog'],
            'subscriptions.pause' => ['super_admin', 'admin'],
            'chat.manage' => ['super_admin', 'admin', 'support'],
            'settings.manage' => ['super_admin'],
            'suppliers.manage' => ['super_admin'],
            'suppliers.sync' => ['super_admin', 'admin', 'catalog'],
            'suppliers.balance' => ['super_admin', 'admin', 'finance'],
        ];

        return array_keys(array_filter($roles, fn (array $allowed): bool => in_array($user->role, $allowed, true)));
    }

    public static function allows(User $user, string $section): bool
    {
        return in_array($section, self::sections($user), true);
    }
}
