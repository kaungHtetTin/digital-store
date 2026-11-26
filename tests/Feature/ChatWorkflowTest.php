<?php

namespace Tests\Feature;

use App\Events\ChatChanged;
use App\Jobs\SendShopEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function conversation(User $customer): int
    {
        return DB::table('conversations')->insertGetId(['user_id' => $customer->id, 'subject' => 'Support test', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function linkedRecords(User $customer): array
    {
        config(['shop.demo' => true]);
        $this->seed();
        $order = DB::table('orders')->insertGetId(['reference' => 'ORDER-CONTEXT-REF', 'user_id' => $customer->id, 'product_id' => 1, 'product_name' => 'Context product', 'quantity' => 1, 'total' => 28000, 'provider_key' => (string) Str::uuid(), 'client_key' => (string) Str::uuid(), 'request_payload' => Crypt::encryptString('Sensitive purchase input'), 'delivery' => Crypt::encryptString('Sensitive delivered credentials'), 'native_cost' => '50000', 'cost_mmk' => 9000, 'created_at' => now(), 'updated_at' => now()]);
        $topup = DB::table('topups')->insertGetId(['reference' => 'TOPUP-CONTEXT-REF', 'user_id' => $customer->id, 'payment_method_id' => 1, 'amount' => 50000, 'method_snapshot' => '{}', 'transfer_reference' => 'Private transfer identifier', 'payer' => 'Private payer', 'transferred_at' => now(), 'proof_path' => 'private/proof.webp', 'proof_hash' => hash('sha256', 'proof'), 'client_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $subscription = DB::table('subscriptions')->insertGetId(['reference' => 'SUB-CONTEXT-REF', 'user_id' => $customer->id, 'product_id' => 1, 'authorized_amount' => 28000, 'inputs' => Crypt::encryptString('Sensitive subscription input'), 'consented_at' => now(), 'anchor_day' => 23, 'created_at' => now(), 'updated_at' => now()]);

        return ['order' => [$order, 'ORDER-CONTEXT-REF'], 'topup' => [$topup, 'TOPUP-CONTEXT-REF'], 'subscription' => [$subscription, 'SUB-CONTEXT-REF']];
    }

    public function test_context_conversation_is_reused_and_cannot_reference_another_customer_order(): void
    {
        config(['shop.demo' => true]);
        $this->seed();
        $customer = User::where('email', 'alex@nexa.test')->firstOrFail();
        $subscription = DB::table('subscriptions')->insertGetId(['reference' => 'SUB-CONTEXT', 'user_id' => $customer->id, 'product_id' => 1, 'authorized_amount' => 28000, 'inputs' => Crypt::encryptString('[]'), 'consented_at' => now(), 'anchor_day' => 23, 'created_at' => now(), 'updated_at' => now()]);
        $payload = ['subject' => 'Subscription support', 'context_type' => 'subscription', 'context_id' => $subscription];

        $one = $this->actingAs($customer)->postJson('/api/v1/conversations', $payload)->assertOk();
        $two = $this->postJson('/api/v1/conversations', $payload)->assertOk();

        $this->assertSame($one->json('id'), $two->json('id'));
        $this->assertDatabaseCount('conversations', 1);
        $this->actingAs(User::factory()->create())->postJson('/api/v1/conversations', $payload)->assertForbidden();
    }

    public function test_message_history_paginates_both_directions_without_skipping_new_messages(): void
    {
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $ids = [];
        for ($number = 1; $number <= 65; $number++) {
            $ids[] = DB::table('messages')->insertGetId(['conversation_id' => $id, 'sender_id' => $customer->id, 'body' => 'Message '.$number, 'client_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        }

        $recent = $this->actingAs($customer)->getJson('/api/v1/conversations/'.$id.'/messages')->assertOk();

        $recent->assertJsonCount(50, 'messages')->assertJsonPath('messages.0.body', 'Message 16')->assertJsonPath('has_more', true);
        $this->getJson('/api/v1/conversations/'.$id.'/messages?before='.$ids[15])->assertOk()->assertJsonCount(15, 'messages')->assertJsonPath('messages.0.body', 'Message 1')->assertJsonPath('has_more', false);
        $this->getJson('/api/v1/conversations/'.$id.'/messages?after='.$ids[0])->assertOk()->assertJsonPath('messages.0.body', 'Message 2')->assertJsonPath('messages.49.body', 'Message 51')->assertJsonPath('has_more', true);
    }

    public function test_cursor_inbox_and_suspended_staff_are_scoped_to_authorized_conversations(): void
    {
        $customer = User::factory()->create();
        for ($i = 0; $i < 28; $i++) {
            $this->conversation($customer);
        }
        $suspended = User::factory()->create(['role' => 'support', 'status' => 'suspended']);
        $own = $this->conversation($suspended);

        $first = $this->actingAs($customer)->getJson('/api/v1/conversations')->assertOk()->assertJsonCount(25, 'data');
        $cursor = $first->json('next_cursor');

        $this->getJson('/api/v1/conversations?cursor='.urlencode($cursor))->assertOk()->assertJsonCount(3, 'data');
        $this->actingAs($suspended)->getJson('/api/v1/conversations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own);
    }

    public function test_unchanged_message_retries_are_idempotent_and_changed_attachments_conflict(): void
    {
        Storage::fake('local');
        Event::fake([ChatChanged::class]);
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $key = (string) Str::uuid();
        $image = UploadedFile::fake()->image('one.png');
        $payload = ['body' => 'Here is my screenshot', 'client_key' => $key, 'images' => [$image]];

        $first = $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertOk();
        $second = $this->postJson('/api/v1/conversations/'.$id.'/messages', $payload)->assertOk();

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertDatabaseCount('messages', 1);
        Event::assertDispatchedTimes(ChatChanged::class, 1);
        $this->postJson('/api/v1/conversations/'.$id.'/messages', [...$payload, 'images' => [UploadedFile::fake()->image('two.png', 20, 20)]])->assertConflict();
        $this->assertDatabaseCount('messages', 1);
    }

    public function test_redaction_preserves_encrypted_evidence_and_removes_customer_attachment_access(): void
    {
        Storage::fake('local');
        Event::fake([ChatChanged::class]);
        Queue::fake([SendShopEmail::class]);
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $id = $this->conversation($customer);
        $sent = $this->actingAs($support)->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'Sensitive original', 'client_key' => (string) Str::uuid(), 'images' => [UploadedFile::fake()->image('evidence.png')]])->assertOk();
        $message = $sent->json('id');
        $this->actingAs($customer)->postJson('/api/v1/messages/'.$message.'/redact', ['reason' => 'Customer cannot moderate staff'])->assertForbidden();

        $this->actingAs($support)->postJson('/api/v1/messages/'.$message.'/redact', ['reason' => 'Remove accidental sensitive content'])->assertOk();

        $response = $this->actingAs($customer)->getJson('/api/v1/conversations/'.$id.'/messages');
        $response->assertOk()->assertJsonPath('messages.0.body', 'Message redacted by support')->assertJsonCount(0, 'messages.0.attachments')->assertJsonMissingPath('messages.0.redacted_body')->assertJsonMissingPath('messages.0.request_fingerprint');
        $this->get('/api/v1/messages/'.$message.'/attachments/0')->assertNotFound();
        $encrypted = DB::table('messages')->where('id', $message)->value('redacted_body');
        $this->assertStringNotContainsString('Sensitive original', $encrypted);
        $this->assertSame('Sensitive original', json_decode(Crypt::decryptString($encrypted), true)['body']);
        Event::assertDispatched(ChatChanged::class, fn (ChatChanged $event) => $event->messageId === $message);
        Queue::assertPushed(SendShopEmail::class, 1);
    }

    public function test_private_notes_never_increase_customer_unread_counts_and_archived_threads_are_read_only(): void
    {
        Event::fake([ChatChanged::class]);
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $id = $this->conversation($customer);
        $this->actingAs($support)->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'Staff only', 'private' => true, 'client_key' => (string) Str::uuid()])->assertOk();

        $this->actingAs($customer)->getJson('/api/v1/account')->assertOk()->assertJsonPath('chat_unread', 0);
        $this->getJson('/api/v1/conversations')->assertOk()->assertJsonPath('data.0.unread', 0);
        $this->actingAs($support)->patchJson('/api/v1/conversations/'.$id, ['status' => 'archived'])->assertOk();
        $this->actingAs($customer)->postJson('/api/v1/conversations/'.$id.'/messages', ['body' => 'Cannot send', 'client_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('messages', 1);
        Event::assertDispatched(ChatChanged::class, fn (ChatChanged $event) => $event->staffOnly);

    }

    public function test_customer_redaction_refresh_is_bounded_paginated_and_excludes_private_notes(): void
    {
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $ids = [];
        for ($number = 0; $number < 53; $number++) {
            $ids[] = DB::table('messages')->insertGetId(['conversation_id' => $id, 'sender_id' => $customer->id, 'body' => 'Message redacted by support', 'private' => false, 'redacted_at' => now(), 'redacted_body' => Crypt::encryptString('Sensitive retained evidence'), 'client_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('messages')->insert(['conversation_id' => $id, 'sender_id' => $customer->id, 'body' => 'Private redacted note', 'private' => true, 'redacted_at' => now(), 'client_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);

        $first = $this->actingAs($customer)->getJson('/api/v1/conversations/'.$id.'/redactions?after_id=0&through_id='.$ids[52]);

        $first->assertOk()->assertExactJson(['ids' => array_slice($ids, 0, 50), 'next_after_id' => $ids[49]]);
        $this->getJson('/api/v1/conversations/'.$id.'/redactions?after_id='.$ids[49].'&through_id='.$ids[52])->assertOk()->assertExactJson(['ids' => array_slice($ids, 50), 'next_after_id' => null]);
        $this->getJson('/api/v1/conversations/'.$id.'/redactions?after_id=0&through_id='.$ids[1])->assertOk()->assertExactJson(['ids' => array_slice($ids, 0, 2), 'next_after_id' => null]);
        $this->getJson('/api/v1/conversations/'.$id.'/messages?after='.$ids[52])->assertOk()->assertJsonPath('redaction_count', 53)->assertJsonCount(0, 'messages');
    }

    public function test_staff_can_refresh_private_redactions_without_receiving_original_content(): void
    {
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $id = $this->conversation($customer);
        $message = DB::table('messages')->insertGetId(['conversation_id' => $id, 'sender_id' => $support->id, 'body' => 'Message redacted by support', 'private' => true, 'redacted_at' => now(), 'redacted_body' => Crypt::encryptString('Secret staff original'), 'client_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($support)->getJson('/api/v1/conversations/'.$id.'/redactions?after_id=0&through_id='.$message)->assertOk()->assertExactJson(['ids' => [$message], 'next_after_id' => null]);

        $this->getJson('/api/v1/conversations/'.$id.'/messages')->assertOk()->assertJsonPath('redaction_count', 1)->assertJsonMissingPath('messages.0.redacted_body');
        $this->actingAs($customer)->getJson('/api/v1/conversations/'.$id.'/redactions?after_id=0&through_id='.$message)->assertOk()->assertExactJson(['ids' => [], 'next_after_id' => null]);
    }

    public function test_redaction_refresh_requires_authentication_ownership_and_valid_cursors(): void
    {
        $customer = User::factory()->create();
        $id = $this->conversation($customer);
        $url = '/api/v1/conversations/'.$id.'/redactions';

        $this->getJson($url.'?after_id=0&through_id=1')->assertUnauthorized();

        $this->actingAs(User::factory()->create())->getJson($url.'?after_id=0&through_id=1')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'finance']))->getJson($url.'?after_id=0&through_id=1')->assertForbidden();
        $this->actingAs($customer)->getJson($url)->assertUnprocessable()->assertJsonValidationErrors(['after_id', 'through_id']);
        $this->getJson($url.'?after_id=-1&through_id=wrong')->assertUnprocessable()->assertJsonValidationErrors(['after_id', 'through_id']);
        $this->getJson('/api/v1/conversations/999999/redactions?after_id=0&through_id=1')->assertNotFound();
    }

    public function test_inbox_refreshes_older_pages_using_the_current_status_and_assignment_filters(): void
    {
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $oldest = $this->conversation($customer);
        DB::table('conversations')->where('id', $oldest)->update(['assigned_to' => $support->id]);
        for ($number = 0; $number < 27; $number++) {
            $this->conversation($customer);
        }

        $this->actingAs($support)->getJson('/api/v1/conversations?status=open&refresh_ids[]='.$oldest)->assertOk()->assertJsonCount(25, 'data')->assertJsonPath('refreshed.0.id', $oldest);

        $this->getJson('/api/v1/conversations?unassigned=1&refresh_ids[]='.$oldest)->assertOk()->assertJsonCount(0, 'refreshed');
        $this->getJson('/api/v1/conversations?mine=1&refresh_ids[]='.$oldest)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $oldest);
        $this->patchJson('/api/v1/conversations/'.$oldest, ['status' => 'resolved'])->assertOk();
        $this->getJson('/api/v1/conversations?status=open&refresh_ids[]='.$oldest)->assertOk()->assertJsonCount(0, 'refreshed');
        $this->getJson('/api/v1/conversations?status=resolved&refresh_ids[]='.$oldest)->assertOk()->assertJsonPath('refreshed.0.status', 'resolved');
        $this->assertDatabaseHas('conversations', ['id' => $oldest, 'status' => 'resolved', 'assigned_to' => $support->id]);
    }

    public function test_inbox_refresh_cannot_expose_another_customer_and_rejects_unbounded_or_invalid_ids(): void
    {
        $customer = User::factory()->create();
        $own = $this->conversation($customer);
        $other = $this->conversation(User::factory()->create());

        $this->actingAs($customer)->getJson('/api/v1/conversations?refresh_ids[]='.$own.'&refresh_ids[]='.$other)->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(1, 'refreshed')->assertJsonPath('refreshed.0.id', $own);

        $this->getJson('/api/v1/conversations?'.http_build_query(['refresh_ids' => range(1, 101)]))->assertUnprocessable()->assertJsonValidationErrors('refresh_ids');
        $this->getJson('/api/v1/conversations?refresh_ids[]=wrong&unassigned=wrong')->assertUnprocessable()->assertJsonValidationErrors(['refresh_ids.0', 'unassigned']);
        $this->getJson('/api/v1/conversations?refresh_ids[]='.$own.'&refresh_ids[]='.$own)->assertUnprocessable()->assertJsonValidationErrors(['refresh_ids.0', 'refresh_ids.1']);
    }

    public function test_inbox_search_finds_owned_context_references_without_exposing_other_customer_requests(): void
    {
        $customer = User::factory()->create();
        $records = $this->linkedRecords($customer);
        $support = User::factory()->create(['role' => 'support']);
        foreach ($records as $type => [$record, $reference]) {
            $conversation = $this->conversation($customer);
            DB::table('conversations')->where('id', $conversation)->update(['context_type' => $type, 'context_id' => $record]);

            $this->actingAs($support)->getJson('/api/v1/conversations?search='.$reference)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $conversation);
            $this->actingAs(User::factory()->create())->getJson('/api/v1/conversations?search='.$reference.'&refresh_ids[]='.$conversation)->assertOk()->assertJsonCount(0, 'data')->assertJsonCount(0, 'refreshed');
        }
    }

    public function test_staff_context_exposes_only_summary_fields_and_permission_appropriate_workspaces(): void
    {
        $customer = User::factory()->create();
        $records = $this->linkedRecords($customer);
        $support = User::factory()->create(['role' => 'support']);
        $finance = User::factory()->create(['role' => 'finance']);
        $suspended = User::factory()->create(['role' => 'support', 'status' => 'suspended']);
        $allowedColumns = ['order' => ['id', 'reference', 'product_name', 'quantity', 'total', 'status', 'payment_status', 'fulfillment_status', 'created_at'], 'topup' => ['id', 'reference', 'amount', 'status', 'created_at'], 'subscription' => ['id', 'reference', 'authorized_amount', 'billing_status', 'entitlement_status', 'period_end', 'next_due_at']];
        foreach ($records as $type => [$record, $reference]) {
            $conversation = $this->conversation($customer);
            DB::table('conversations')->where('id', $conversation)->update(['context_type' => $type, 'context_id' => $record]);

            $response = $this->actingAs($support)->getJson('/api/v1/conversations/'.$conversation.'/context')->assertOk()->assertJsonPath('customer.email', $customer->email)->assertJsonPath('linked.record.reference', $reference);

            $this->assertSame($allowedColumns[$type], array_keys($response->json('linked.record')));
            $this->assertSame(['id', 'name', 'email', 'status'], array_keys($response->json('customer')));
            $staff = collect($response->json('staff'));
            $this->assertContains($support->id, $staff->pluck('id'));
            $this->assertNotContains($finance->id, $staff->pluck('id'));
            $this->assertNotContains($suspended->id, $staff->pluck('id'));
            $this->assertSame(['id', 'name', 'role'], array_keys($staff->first()));
            $response->assertJsonPath('linked.url', $type === 'topup' ? null : '/admin/'.($type === 'order' ? 'orders' : 'subscriptions').'?search='.$reference);
        }
    }

    public function test_staff_context_requires_authorized_active_staff_and_checks_context_ownership(): void
    {
        $customer = User::factory()->create();
        $records = $this->linkedRecords($customer);
        $conversation = $this->conversation(User::factory()->create());
        DB::table('conversations')->where('id', $conversation)->update(['context_type' => 'order', 'context_id' => $records['order'][0]]);
        $url = '/api/v1/conversations/'.$conversation.'/context';

        $this->getJson($url)->assertUnauthorized();

        $this->actingAs($customer)->getJson($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'finance']))->getJson($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'support', 'status' => 'suspended']))->getJson($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'support']))->getJson($url)->assertOk()->assertJsonPath('linked', null);
        $this->getJson('/api/v1/conversations/999999/context')->assertNotFound();
        $this->getJson('/api/v1/conversations?search=ORDER-CONTEXT-REF')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_reassignment_accepts_active_support_staff_and_unassignment_but_rejects_other_accounts(): void
    {
        Event::fake([ChatChanged::class]);
        $customer = User::factory()->create();
        $conversation = $this->conversation($customer);
        $support = User::factory()->create(['role' => 'support']);
        $replacement = User::factory()->create(['role' => 'admin']);

        $this->actingAs($support)->patchJson('/api/v1/conversations/'.$conversation, ['assigned_to' => $replacement->id])->assertOk();

        $this->assertDatabaseHas('conversations', ['id' => $conversation, 'assigned_to' => $replacement->id]);
        $this->patchJson('/api/v1/conversations/'.$conversation, ['assigned_to' => $customer->id])->assertUnprocessable();
        $this->patchJson('/api/v1/conversations/'.$conversation, ['assigned_to' => User::factory()->create(['role' => 'support', 'status' => 'suspended'])->id])->assertUnprocessable();
        $this->assertDatabaseHas('conversations', ['id' => $conversation, 'assigned_to' => $replacement->id]);
        $this->patchJson('/api/v1/conversations/'.$conversation, ['assigned_to' => null])->assertOk();
        $this->assertDatabaseHas('conversations', ['id' => $conversation, 'assigned_to' => null]);
        $this->assertDatabaseCount('audit_logs', 2);
        Event::assertDispatchedTimes(ChatChanged::class, 2);
    }

    public function test_private_notes_do_not_reopen_customer_threads_or_expose_private_read_metadata(): void
    {
        Event::fake([ChatChanged::class]);
        $this->travelTo(now()->startOfSecond());
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $conversation = $this->conversation($customer);
        $public = DB::table('messages')->insertGetId(['conversation_id' => $conversation, 'sender_id' => $customer->id, 'body' => 'Visible public message', 'client_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('conversations')->where('id', $conversation)->update(['status' => 'resolved']);
        $this->actingAs($support)->postJson('/api/v1/conversations/'.$conversation.'/read', ['last_message_id' => $public])->assertOk();
        $publicUpdated = DB::table('conversations')->where('id', $conversation)->value('updated_at');
        $this->travel(1)->minute();

        $note = $this->actingAs($support)->postJson('/api/v1/conversations/'.$conversation.'/messages', ['body' => 'Internal discussion', 'private' => true, 'client_key' => (string) Str::uuid()])->assertOk()->json('id');

        $this->assertDatabaseHas('conversations', ['id' => $conversation, 'status' => 'resolved', 'updated_at' => $publicUpdated]);
        $this->postJson('/api/v1/conversations/'.$conversation.'/read', ['last_message_id' => $note])->assertOk();
        $customerView = $this->actingAs($customer)->getJson('/api/v1/conversations/'.$conversation.'/messages')->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('conversation.status', 'resolved');
        $customerView->assertJsonPath('read_cursors.0.last_message_id', $public)->assertJsonMissingPath('read_cursors.0.updated_at')->assertJsonMissingPath('read_cursors.0.created_at');
        $this->actingAs($support)->getJson('/api/v1/conversations/'.$conversation.'/messages')->assertOk()->assertJsonPath('read_cursors.0.last_message_id', $note);
        Event::assertDispatched(ChatChanged::class, fn (ChatChanged $event) => $event->staffOnly);
        Event::assertDispatchedTimes(ChatChanged::class, 3);
        $this->assertCount(1, Event::dispatched(ChatChanged::class, fn (ChatChanged $event) => ! $event->staffOnly));
    }

    public function test_private_only_notes_and_reads_leave_the_customer_response_unchanged(): void
    {
        $this->freezeTime();
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $conversation = $this->conversation($customer);
        $before = $this->actingAs($customer)->getJson('/api/v1/conversations/'.$conversation.'/messages')->assertOk()->json();
        $this->travel(1)->minute();
        Event::fake([ChatChanged::class]);
        $note = $this->actingAs($support)->postJson('/api/v1/conversations/'.$conversation.'/messages', ['body' => 'Internal-only fixture', 'private' => true, 'client_key' => (string) Str::uuid()])->assertOk()->json('id');
        $this->postJson('/api/v1/conversations/'.$conversation.'/read', ['last_message_id' => $note])->assertOk();
        $this->actingAs($customer)->getJson('/api/v1/conversations/'.$conversation.'/messages')->assertOk()->assertExactJson($before);
        $this->actingAs($support)->getJson('/api/v1/conversations/'.$conversation.'/messages')->assertOk()->assertJsonPath('read_cursors.0.last_message_id', $note)->assertJsonCount(1, 'messages');
        Event::assertDispatchedTimes(ChatChanged::class, 2);
        Event::assertNotDispatched(ChatChanged::class, fn (ChatChanged $event): bool => ! $event->staffOnly);
    }

    public function test_public_messages_in_another_conversation_cannot_expose_private_only_readers(): void
    {
        $customer = User::factory()->create();
        $other = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $conversation = $this->conversation($customer);
        $unrelated = $this->conversation($other);
        Event::fake([ChatChanged::class]);
        $this->actingAs($other)->postJson('/api/v1/conversations/'.$unrelated.'/messages', ['body' => 'Unrelated public message', 'client_key' => (string) Str::uuid()])->assertOk();
        $note = $this->actingAs($support)->postJson('/api/v1/conversations/'.$conversation.'/messages', ['body' => 'Private cursor fixture', 'private' => true, 'client_key' => (string) Str::uuid()])->assertOk()->json('id');
        $this->postJson('/api/v1/conversations/'.$conversation.'/read', ['last_message_id' => $note])->assertOk();
        $this->actingAs($customer)->getJson('/api/v1/conversations/'.$conversation.'/messages')->assertOk()->assertJsonCount(0, 'messages')->assertJsonCount(0, 'read_cursors');
        Event::assertDispatchedTimes(ChatChanged::class, 3);
    }

    public function test_public_receipts_appear_only_after_an_actual_public_message_acknowledgement(): void
    {
        $customer = User::factory()->create();
        $support = User::factory()->create(['role' => 'support']);
        $conversation = $this->conversation($customer);
        Event::fake([ChatChanged::class]);
        $this->actingAs($customer)->postJson('/api/v1/conversations/'.$conversation.'/read', ['last_message_id' => 0])->assertOk();
        $note = $this->actingAs($support)->postJson('/api/v1/conversations/'.$conversation.'/messages', ['body' => 'Earlier private note', 'private' => true, 'client_key' => (string) Str::uuid()])->assertOk()->json('id');
        $this->postJson('/api/v1/conversations/'.$conversation.'/read', ['last_message_id' => $note])->assertOk();
        $public = $this->actingAs($customer)->postJson('/api/v1/conversations/'.$conversation.'/messages', ['body' => 'Later public message', 'client_key' => (string) Str::uuid()])->assertOk()->json('id');
        $this->getJson('/api/v1/conversations/'.$conversation.'/messages')->assertOk()->assertJsonCount(1, 'messages')->assertJsonCount(0, 'read_cursors');
        $this->actingAs($support)->postJson('/api/v1/conversations/'.$conversation.'/read', ['last_message_id' => $public])->assertOk();
        $this->actingAs($customer)->getJson('/api/v1/conversations/'.$conversation.'/messages')->assertOk()->assertJsonCount(1, 'read_cursors')->assertJsonPath('read_cursors.0.user_id', $support->id)->assertJsonPath('read_cursors.0.last_message_id', $public)->assertJsonMissingPath('read_cursors.0.created_at')->assertJsonMissingPath('read_cursors.0.updated_at');
        Event::assertDispatchedTimes(ChatChanged::class, 4);
    }
}
