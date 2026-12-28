<?php

namespace Tests\Feature;

use App\Jobs\CheckRenewals;
use App\Jobs\SendShopEmail;
use App\Models\Topup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class TopupLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_transfer_reference_and_time_can_be_omitted_even_for_a_legacy_required_method(): void
    {
        $method = DB::table('payment_methods')->first();
        DB::table('payment_methods')->where('id', $method->id)->update(['reference_required' => true]);
        $this->actingAs(User::where('email', 'alex@nexa.test')->firstOrFail())->postJson('/api/v1/topups', [
            'payment_method_id' => $method->id,
            'amount' => 50000,
            'payer' => 'Reference validation customer',
            'client_key' => (string) Str::uuid(),
            'proof' => UploadedFile::fake()->image('proof.png'),
        ])->assertCreated()->assertJsonPath('transfer_reference', '')->assertJsonPath('transferred_at', null);
        $this->assertDatabaseCount('topups', 1);
        $this->assertSame('pending', Topup::sole()->status);
        Storage::disk('local')->assertExists(Topup::sole()->proof_path);
    }

    public function test_blank_optional_fields_preserve_idempotent_retries_without_inventing_a_transfer_time(): void
    {
        $customer = User::factory()->create();
        $payload = ['payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => 20000, 'payer' => 'Optional fields customer', 'transfer_reference' => '', 'transferred_at' => '', 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')];
        $id = $this->actingAs($customer)->postJson('/api/v1/topups', $payload)->assertCreated()->json('id');
        $this->travel(1)->minutes();
        $this->postJson('/api/v1/topups', $payload)->assertOk()->assertJsonPath('id', $id)->assertJsonPath('transferred_at', null);
        $this->postJson('/api/v1/topups', [...$payload, 'transfer_reference' => 'CHANGED-REFERENCE'])->assertConflict();
        $this->postJson('/api/v1/topups', [...$payload, 'transferred_at' => now()->subMinute()->toIso8601String()])->assertConflict();
        $this->assertDatabaseCount('topups', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles('proofs'));
        $this->assertNull(Topup::findOrFail($id)->transferred_at);
        $this->assertSame(0, $customer->fresh()->balance);
        $this->assertDatabaseMissing('journals', ['event_key' => 'topup:'.$id]);
    }

    public function test_optional_transfer_values_are_still_validated_when_provided(): void
    {
        $payload = ['payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => 20000, 'payer' => 'Optional fields customer', 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')];
        $this->actingAs(User::factory()->create());
        foreach (['not a date', now()->addDay()->toIso8601String()] as $time) {
            $this->postJson('/api/v1/topups', [...$payload, 'transferred_at' => $time])->assertUnprocessable()->assertJsonValidationErrors('transferred_at');
        }
        $this->postJson('/api/v1/topups', [...$payload, 'transfer_reference' => str_repeat('A', 101)])->assertUnprocessable()->assertJsonValidationErrors('transfer_reference');
        unset($payload['proof']);
        $this->postJson('/api/v1/topups', $payload)->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->assertDatabaseCount('topups', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('proofs'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true]);
        $this->seed();
        Storage::fake('local');
        Queue::fake([CheckRenewals::class, SendShopEmail::class]);
    }

    private function submit(User $customer): Topup
    {
        $id = $this->actingAs($customer)->postJson('/api/v1/topups', [
            'payment_method_id' => DB::table('payment_methods')->value('id'),
            'amount' => 20000,
            'transfer_reference' => 'SYNTHETIC-TRANSFER',
            'payer' => 'Synthetic payer',
            'transferred_at' => now()->subMinute()->toIso8601String(),
            'client_key' => (string) Str::uuid(),
            'proof' => UploadedFile::fake()->image('proof.png'),
        ])->assertCreated()->json('id');

        return Topup::findOrFail($id);
    }

    private function administrator(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    public function test_rejection_requires_a_reason_and_retries_preserve_the_original_decision_without_credit(): void
    {
        $customer = User::factory()->create();
        $topup = $this->submit($customer);
        $path = '/api/v1/admin/topups/'.$topup->id.'/review';
        $admin = $this->administrator();
        $this->actingAs($admin)->postJson($path, ['status' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame('pending', $topup->fresh()->status);

        $this->postJson($path, ['status' => 'rejected', 'reason' => 'Actual transfer not received'])->assertOk()->assertJsonPath('status', 'rejected');
        $decision = $topup->fresh()->only(['reason', 'reviewer_id', 'reviewed_at']);
        $this->actingAs(User::factory()->create(['role' => 'finance']))->postJson($path, ['status' => 'rejected', 'reason' => 'Changed retry note'])->assertOk();
        $this->postJson($path, ['status' => 'approved'])->assertConflict();
        $this->actingAs($customer)->postJson('/api/v1/topups/'.$topup->id.'/cancel')->assertConflict();

        $this->assertSame($decision, $topup->fresh()->only(['reason', 'reviewer_id', 'reviewed_at']));
        $this->assertSame(0, $customer->fresh()->balance);
        $this->assertDatabaseMissing('journals', ['event_key' => 'topup:'.$topup->id]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'topup.rejected')->where('target', $topup->reference)->count());
        $this->assertSame(1, DB::table('shop_notifications')->where('event_key', 'topup:'.$topup->id)->count());
        Queue::assertPushed(SendShopEmail::class, 1);
        Queue::assertNotPushed(CheckRenewals::class);
        $this->getJson('/api/v1/account/history?type=topups&status=rejected')->assertOk()->assertJsonPath('data.0.id', $topup->id)->assertJsonPath('data.0.reason', 'Actual transfer not received')->assertJsonMissingPath('data.0.proof_path');
    }

    public function test_canceled_topup_cannot_be_reviewed_or_credited_and_remains_in_owner_history(): void
    {
        $customer = User::factory()->create();
        $topup = $this->submit($customer);

        $this->postJson('/api/v1/topups/'.$topup->id.'/cancel')->assertOk();
        $this->postJson('/api/v1/topups/'.$topup->id.'/cancel')->assertConflict();
        $this->actingAs($this->administrator())->postJson('/api/v1/admin/topups/'.$topup->id.'/review', ['status' => 'approved'])->assertConflict();
        $this->postJson('/api/v1/admin/topups/'.$topup->id.'/review', ['status' => 'rejected', 'reason' => 'Late review'])->assertConflict();

        $this->assertSame('canceled', $topup->fresh()->status);
        $this->assertNull($topup->fresh()->reviewed_at);
        $this->assertSame(0, $customer->fresh()->balance);
        $this->assertDatabaseMissing('journals', ['event_key' => 'topup:'.$topup->id]);
        $this->assertDatabaseMissing('shop_notifications', ['event_key' => 'topup:'.$topup->id]);
        Queue::assertNothingPushed();
        Storage::disk('local')->assertExists($topup->proof_path);
        $this->actingAs($customer)->getJson('/api/v1/account/history?type=topups&status=canceled')->assertOk()->assertJsonPath('data.0.id', $topup->id)->assertJsonPath('data.0.amount', 20000);
    }

    public function test_corrected_approval_credits_once_and_preserves_the_original_submission(): void
    {
        $customer = User::factory()->create();
        $payload = ['payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => 20000, 'payer' => 'Top-up customer', 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')];
        $id = $this->actingAs($customer)->postJson('/api/v1/topups', $payload)->assertCreated()->json('id');
        $path = '/api/v1/admin/topups/'.$id.'/review';
        $this->postJson($path, ['status' => 'approved', 'amount' => 25000])->assertForbidden();
        $this->actingAs($this->administrator())->postJson($path, ['status' => 'approved', 'amount' => 25000])
            ->assertOk()->assertJsonPath('submitted_amount', 20000)->assertJsonPath('amount', 25000);
        $this->postJson($path, ['status' => 'approved', 'amount' => 30000])->assertOk()->assertJsonPath('amount', 25000);

        $this->assertSame(25000, $customer->fresh()->balance);
        $journal = DB::table('journals')->where('event_key', 'topup:'.$id)->sole();
        $this->assertSame(25000, $journal->amount);
        $this->assertDatabaseHas('journal_entries', ['journal_id' => $journal->id, 'credit' => 25000]);
        $this->assertDatabaseHas('journal_entries', ['journal_id' => $journal->id, 'debit' => 25000]);
        $audit = DB::table('audit_logs')->where('action', 'topup.approved')->sole();
        $this->assertSame(['private_note_recorded' => false, 'submitted_amount' => 20000, 'approved_amount' => 25000], json_decode($audit->details, true));
        $this->assertStringContainsString('25,000 MMK', DB::table('shop_notifications')->where('event_key', 'topup:'.$id)->value('body'));
        $this->actingAs($customer)->postJson('/api/v1/topups', $payload)->assertOk()->assertJsonPath('id', $id);
        $this->postJson('/api/v1/topups', [...$payload, 'amount' => 25000])->assertConflict();
        $this->getJson('/api/v1/account/history?type=topups')->assertJsonPath('data.0.amount', 25000)->assertJsonPath('data.0.submitted_amount', 20000)->assertJsonMissingPath('data.0.private_review_note');
        Queue::assertPushed(CheckRenewals::class, 1);
    }

    public function test_review_enforces_snapshot_limits_and_never_changes_amount_on_rejection(): void
    {
        $customer = User::factory()->create();
        DB::table('payment_methods')->update(['minimum' => 5000, 'maximum' => 40000]);
        $topup = $this->submit($customer);
        DB::table('payment_methods')->update(['minimum' => 1, 'maximum' => 10000000]);
        $path = '/api/v1/admin/topups/'.$topup->id.'/review';
        $this->actingAs($this->administrator());
        foreach ([null, '', true, 0, -1, 4999, 40001, 5000.5, 'invalid'] as $amount) {
            $this->postJson($path, ['status' => 'approved', 'amount' => $amount])->assertUnprocessable()->assertJsonValidationErrors('amount');
        }
        $this->assertSame('pending', $topup->fresh()->status);
        $this->postJson($path, ['status' => 'rejected', 'reason' => 'Not received', 'amount' => 10000])->assertOk()->assertJsonPath('amount', 20000);
        $this->assertNull($topup->fresh()->submitted_amount);
        $this->assertSame(0, $customer->fresh()->balance);
        $this->assertDatabaseMissing('journals', ['event_key' => 'topup:'.$topup->id]);
    }

    public function test_approved_amount_payment_snapshot_and_review_evidence_survive_archive_and_changed_retries(): void
    {
        $customer = User::factory()->create();
        $topup = $this->submit($customer);
        $snapshot = $topup->only(['amount', 'payment_method_id', 'method_snapshot', 'transfer_reference', 'payer', 'transferred_at', 'proof_path', 'proof_hash', 'client_key', 'reference', 'user_id']);
        $path = '/api/v1/admin/topups/'.$topup->id.'/review';
        $this->actingAs($this->administrator())->postJson($path, ['status' => 'approved', 'reason' => 'Verified actual receipt'])->assertOk();
        $decision = $topup->fresh()->only(['reason', 'reviewer_id', 'reviewed_at']);

        $this->postJson('/api/v1/admin/payment-methods/'.$topup->payment_method_id, ['name' => 'Changed destination', 'holder' => 'New holder', 'account' => '0999000000', 'instructions' => 'New instructions', 'minimum' => 1000, 'maximum' => 1000000, 'active' => true])->assertOk();
        $this->deleteJson('/api/v1/admin/payment-methods/'.$topup->payment_method_id)->assertOk();
        $this->postJson($path, ['status' => 'approved', 'reason' => 'Changed retry note', 'amount' => 999999, 'payer' => 'Different payer', 'method_snapshot' => ['name' => 'Forged destination']])->assertOk()->assertJsonPath('amount', 20000)->assertJsonPath('reason', 'Verified actual receipt');
        $this->postJson($path, ['status' => 'rejected', 'reason' => 'Change approved decision'])->assertConflict();
        $this->actingAs($customer)->postJson('/api/v1/topups/'.$topup->id.'/cancel')->assertConflict();

        $this->assertSame($snapshot, $topup->fresh()->only(array_keys($snapshot)));
        $this->assertSame($decision, $topup->fresh()->only(array_keys($decision)));
        $this->assertSame(20000, $customer->fresh()->balance);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'topup:'.$topup->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'topup.approved')->where('target', $topup->reference)->count());
        Queue::assertPushed(CheckRenewals::class, 1);
        Queue::assertPushed(SendShopEmail::class, 1);
        $this->getJson('/api/v1/account/history?type=topups&status=approved')->assertOk()->assertJsonPath('data.0.amount', 20000)->assertJsonPath('data.0.method_snapshot.name', $snapshot['method_snapshot']['name'])->assertJsonMissingPath('data.0.proof_path')->assertJsonMissingPath('data.0.proof_hash');
        $this->get('/api/v1/topups/'.$topup->id.'/proof')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_guest_and_foreign_customer_cannot_cancel_a_pending_topup(): void
    {
        $customer = User::factory()->create();
        $topup = $this->submit($customer);
        $path = '/api/v1/topups/'.$topup->id.'/cancel';
        $this->postJson('/api/v1/auth/logout')->assertOk();

        $this->postJson($path)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson($path)->assertForbidden();

        $this->assertSame('pending', $topup->fresh()->status);
        $this->assertSame(0, $customer->fresh()->balance);
        $this->assertDatabaseMissing('journals', ['event_key' => 'topup:'.$topup->id]);
        Queue::assertNothingPushed();
    }
}
