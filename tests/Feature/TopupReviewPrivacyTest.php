<?php

namespace Tests\Feature;

use App\Jobs\CheckRenewals;
use App\Jobs\SendShopEmail;
use App\Models\Topup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TopupReviewPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.demo' => true, 'mail.default' => 'array']);
        $this->seed();
        Storage::fake('local');
        Queue::fake([CheckRenewals::class, SendShopEmail::class]);
    }

    private function submit(User $user, array $extra = []): Topup
    {
        $id = $this->actingAs($user)->postJson('/api/v1/topups', [...['payment_method_id' => DB::table('payment_methods')->value('id'), 'amount' => 1000, 'transfer_reference' => 'REVIEW-TEST', 'payer' => 'Fixture payer', 'transferred_at' => now()->subMinute()->toIso8601String(), 'client_key' => (string) Str::uuid(), 'proof' => UploadedFile::fake()->image('proof.png')], ...$extra])->assertCreated()->assertJsonMissingPath('private_review_note')->json('id');

        return Topup::findOrFail($id);
    }

    private function admin(): User
    {
        return User::where('role', 'super_admin')->firstOrFail();
    }

    public function test_approved_private_note_is_encrypted_and_excluded_from_owner_apis_notifications_and_email(): void
    {
        $owner = User::factory()->create();
        $topup = $this->submit($owner);
        $private = "REVIEW-SECRET\n<b>Literal {count} note</b>";
        $public = 'Your receipt was verified.';
        $this->actingAs($this->admin())->postJson('/api/v1/admin/topups/'.$topup->id.'/review', ['status' => 'approved', 'reason' => $public, 'private_review_note' => $private])->assertOk()->assertJsonPath('private_review_note', $private);
        $this->assertSame($private, $topup->fresh()->private_review_note);
        $this->assertStringNotContainsString('REVIEW-SECRET', $topup->fresh()->getRawOriginal('private_review_note'));
        $this->assertArrayNotHasKey('private_review_note', $topup->fresh()->toArray());
        $this->assertSame(1000, $owner->fresh()->balance);
        $audit = DB::table('audit_logs')->where('action', 'topup.approved')->first();
        $this->assertSame(['private_note_recorded' => true], json_decode($audit->details, true));
        foreach (['account', 'account/history?type=topups', 'notifications'] as $endpoint) {
            $response = $this->actingAs($owner)->getJson('/api/v1/'.$endpoint)->assertOk();
            $this->assertStringNotContainsString('REVIEW-SECRET', $response->getContent());
            $this->assertStringNotContainsString('private_review_note', $response->getContent());
        }
        $this->getJson('/api/v1/account/history?type=topups')->assertJsonPath('data.0.reason', $public);
        $notification = DB::table('shop_notifications')->where('event_key', 'topup:'.$topup->id)->first();
        $this->assertStringContainsString($public, $notification->body);
        $this->assertStringNotContainsString('REVIEW-SECRET', $notification->body);
        (new SendShopEmail('topup:'.$topup->id))->handle();
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $mail = $messages->first()->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString($public, $mail);
        $this->assertStringNotContainsString('REVIEW-SECRET', $mail);
    }

    public function test_rejection_requires_customer_message_even_when_private_note_is_present(): void
    {
        $owner = User::factory()->create();
        $topup = $this->submit($owner);
        $path = '/api/v1/admin/topups/'.$topup->id.'/review';
        $this->actingAs($this->admin())->postJson($path, ['status' => 'rejected', 'private_review_note' => 'REVIEW-SECRET'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame('pending', $topup->fresh()->status);
        $this->assertNull($topup->fresh()->getRawOriginal('private_review_note'));
        $this->postJson($path, ['status' => 'rejected', 'reason' => 'No matching transfer was received.', 'private_review_note' => 'REVIEW-SECRET'])->assertOk();
        $this->actingAs($owner)->getJson('/api/v1/account/history?type=topups')->assertOk()->assertJsonPath('data.0.reason', 'No matching transfer was received.')->assertJsonMissingPath('data.0.private_review_note');
        $this->assertSame(0, $owner->fresh()->balance);
    }

    public static function paymentRoles(): array
    {
        return [['super_admin'], ['admin'], ['finance']];
    }

    #[DataProvider('paymentRoles')]
    public function test_only_payment_review_projections_reveal_the_note_to_authorized_staff(string $role): void
    {
        $owner = User::factory()->create();
        $topup = $this->submit($owner);
        $topup->update(['private_review_note' => 'REVIEW-SECRET']);
        $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/data?section=topups&search='.$topup->reference)->assertOk()->assertJsonPath('topups.0.private_review_note', 'REVIEW-SECRET');
    }

    public function test_other_staff_and_customer_surfaces_cannot_reveal_private_review_notes(): void
    {
        $owner = User::factory()->create(['role' => 'finance']);
        $topup = $this->submit($owner);
        $topup->update(['private_review_note' => 'REVIEW-SECRET']);
        $this->actingAs($owner)->getJson('/api/v1/account/history?type=topups')->assertOk()->assertJsonMissingPath('data.0.private_review_note');
        foreach (['customer', 'support', 'catalog'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/data?section=topups')->assertForbidden();
            $this->postJson('/api/v1/admin/topups/'.$topup->id.'/review', ['status' => 'approved', 'private_review_note' => 'Forged change'])->assertForbidden();
        }
        $safe = $this->actingAs($this->admin())->getJson('/api/v1/admin/users/'.$owner->id.'?section=topups')->assertOk();
        $this->assertStringNotContainsString('REVIEW-SECRET', $safe->getContent());
        $this->assertStringNotContainsString('private_review_note', $safe->getContent());
    }

    public function test_staff_chat_context_uses_safe_summary_without_payment_review_notes(): void
    {
        $owner = User::factory()->create();
        $topup = $this->submit($owner);
        $topup->update(['private_review_note' => 'REVIEW-SECRET']);
        $conversation = $this->postJson('/api/v1/conversations', ['subject' => 'Top-up question', 'context_type' => 'topup', 'context_id' => $topup->id])->assertOk()->json('id');
        $response = $this->actingAs(User::factory()->create(['role' => 'support']))->getJson('/api/v1/conversations/'.$conversation.'/context')->assertOk();
        $this->assertStringNotContainsString('REVIEW-SECRET', $response->getContent());
        $this->assertStringNotContainsString('private_review_note', $response->getContent());
    }

    public function test_matching_decision_retry_keeps_original_private_note_reviewer_and_single_posting(): void
    {
        $owner = User::factory()->create();
        $topup = $this->submit($owner);
        $path = '/api/v1/admin/topups/'.$topup->id.'/review';
        $this->actingAs($this->admin())->postJson($path, ['status' => 'approved', 'reason' => 'Original public message', 'private_review_note' => 'Original private note'])->assertOk();
        $before = $topup->fresh()->getRawOriginal();
        $this->actingAs(User::factory()->create(['role' => 'finance']))->postJson($path, ['status' => 'approved', 'reason' => 'Changed public message', 'private_review_note' => 'Changed private note'])->assertOk()->assertJsonPath('private_review_note', 'Original private note');
        $this->assertSame($before, $topup->fresh()->getRawOriginal());
        $this->assertSame(1000, $owner->fresh()->balance);
        $this->assertSame(1, DB::table('journals')->where('event_key', 'topup:'.$topup->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'topup.approved')->count());
        Queue::assertPushed(CheckRenewals::class, 1);
        Queue::assertPushed(SendShopEmail::class, 1);
    }

    public function test_invalid_private_notes_and_failed_audit_do_not_store_partial_decisions_or_credits(): void
    {
        $owner = User::factory()->create();
        $topup = $this->submit($owner);
        $path = '/api/v1/admin/topups/'.$topup->id.'/review';
        $this->actingAs($this->admin());
        foreach ([str_repeat('a', 2001), ['nested']] as $value) {
            $this->postJson($path, ['status' => 'approved', 'private_review_note' => $value])->assertUnprocessable()->assertJsonValidationErrors('private_review_note');
        }
        DB::unprepared("CREATE TRIGGER refuse_review_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'Fixture failure'); END");
        try {
            $this->postJson($path, ['status' => 'approved', 'reason' => 'Public message', 'private_review_note' => 'REVIEW-SECRET'])->assertServerError();
            $this->assertSame('pending', $topup->fresh()->status);
            $this->assertNull($topup->fresh()->getRawOriginal('private_review_note'));
            $this->assertSame(0, $owner->fresh()->balance);
            $this->assertDatabaseMissing('journals', ['event_key' => 'topup:'.$topup->id]);
            $this->assertDatabaseMissing('shop_notifications', ['event_key' => 'topup:'.$topup->id]);
        } finally {
            DB::unprepared('DROP TRIGGER refuse_review_audit');
        }
    }

    public function test_owner_cannot_inject_review_notes_and_hidden_corrupt_notes_do_not_break_owner_history(): void
    {
        $owner = User::factory()->create();
        $topup = $this->submit($owner, ['private_review_note' => 'OWNER-INJECTION']);
        $this->assertNull($topup->getRawOriginal('private_review_note'));
        DB::table('topups')->where('id', $topup->id)->update(['private_review_note' => 'CORRUPT-PRIVATE-CIPHERTEXT']);
        $this->getJson('/api/v1/account/history?type=topups')->assertOk()->assertJsonMissingPath('data.0.private_review_note');
    }

    public function test_zero_text_note_is_recorded_and_legacy_reviews_work_without_a_private_note(): void
    {
        $topup = $this->submit(User::factory()->create());
        $this->actingAs($this->admin())->postJson('/api/v1/admin/topups/'.$topup->id.'/review', ['status' => 'approved', 'private_review_note' => '0'])->assertOk()->assertJsonPath('private_review_note', '0');
        $details = json_decode(DB::table('audit_logs')->where('action', 'topup.approved')->value('details'), true);
        $this->assertTrue($details['private_note_recorded']);
        $other = $this->submit(User::factory()->create());
        $this->actingAs($this->admin())->postJson('/api/v1/admin/topups/'.$other->id.'/review', ['status' => 'approved'])->assertOk()->assertJsonPath('private_review_note', null);

    }
}
