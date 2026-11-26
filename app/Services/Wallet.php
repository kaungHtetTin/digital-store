<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Wallet
{
    // Called inside an IMMEDIATE transaction. No network calls occur in this service.
    public function post(User $user, string $key, string $type, int $amount, string $reference, string $description, int $balanceDelta, int $reservedDelta, string $debit, string $credit): void
    {
        if ($existing = DB::table('journals')->where('event_key', $key)->first()) {
            $entries = DB::table('journal_entries')->where('journal_id', $existing->id)->get();
            abort_unless($existing->user_id === $user->id && $existing->type === $type && $existing->amount === $amount && $existing->reference === $reference && $entries->contains(fn ($e) => $e->account === $debit && $e->debit === $amount) && $entries->contains(fn ($e) => $e->account === $credit && $e->credit === $amount), 409, 'Transaction key already belongs to a different operation.');

            return;
        }
        if ($amount <= 0 || $amount > 100000000000) {
            throw ValidationException::withMessages(['amount' => 'Invalid transaction amount.']);
        }
        $user->refresh();
        $balance = $user->balance + $balanceDelta;
        $reserved = $user->reserved + $reservedDelta;
        if ($balance < 0 || $reserved < 0 || $reserved > $balance) {
            throw ValidationException::withMessages(['balance' => 'Insufficient available wallet balance. Please top up first.']);
        }
        $updated = DB::table('users')->where('id', $user->id)->where('balance', $user->balance)->where('reserved', $user->reserved)->update(['balance' => $balance, 'reserved' => $reserved]);
        abort_unless($updated === 1, 409, 'Wallet changed; please retry.');
        $id = DB::table('journals')->insertGetId(['event_key' => $key, 'user_id' => $user->id, 'actor_id' => auth()->id(), 'type' => $type, 'reference' => $reference, 'description' => $description, 'amount' => $amount, 'balance_after' => $balance, 'reserved_after' => $reserved, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('journal_entries')->insert([['journal_id' => $id, 'account' => $debit, 'debit' => $amount, 'credit' => 0], ['journal_id' => $id, 'account' => $credit, 'debit' => 0, 'credit' => $amount]]);
        $user->refresh();
    }

    public function accounting(string $key, string $type, int $amount, string $reference, string $debit, string $credit): void
    {
        if ($amount <= 0 || DB::table('journals')->where('event_key', $key)->exists()) {
            return;
        }
        $id = DB::table('journals')->insertGetId(['event_key' => $key, 'type' => $type, 'reference' => $reference, 'description' => $type, 'amount' => $amount, 'actor_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('journal_entries')->insert([['journal_id' => $id, 'account' => $debit, 'debit' => $amount, 'credit' => 0], ['journal_id' => $id, 'account' => $credit, 'debit' => 0, 'credit' => $amount]]);
    }
}
