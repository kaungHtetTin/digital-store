<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('role')->default('customer');
            $t->string('status')->default('active');
            $t->string('phone')->nullable();
            $t->string('locale')->default('en');
            $t->bigInteger('balance')->default(0);
            $t->bigInteger('reserved')->default(0);
            $t->text('two_factor_secret')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
        });
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('provider_id')->unique();
            $t->string('slug')->unique();
            $t->string('name');
            $t->string('brand');
            $t->string('category');
            $t->text('description');
            $t->string('type')->default('account');
            $t->string('native_amount')->default('0');
            $t->string('native_currency')->default('VND');
            $t->bigInteger('price')->default(0);
            $t->integer('stock')->nullable();
            $t->string('color')->default('#6366f1');
            $t->string('duration')->default('1 month');
            $t->json('requirements')->nullable();
            $t->boolean('published')->default(false);
            $t->boolean('featured')->default(false);
            $t->boolean('subscribable')->default(false);
            $t->string('renewal_method')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
        });
        Schema::create('payment_methods', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('holder');
            $t->string('account');
            $t->text('instructions')->nullable();
            $t->string('qr_path')->nullable();
            $t->integer('minimum')->default(1000);
            $t->integer('maximum')->default(10000000);
            $t->boolean('active')->default(true);
            $t->boolean('archived')->default(false);
            $t->timestamps();
        });
        Schema::create('topups', function (Blueprint $t) {
            $t->id();
            $t->string('reference')->unique();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('payment_method_id')->constrained();
            $t->bigInteger('amount');
            $t->json('method_snapshot');
            $t->string('transfer_reference');
            $t->string('payer');
            $t->timestamp('transferred_at');
            $t->string('proof_path');
            $t->string('proof_hash')->index();
            $t->string('status')->default('pending')->index();
            $t->text('reason')->nullable();
            $t->foreignId('reviewer_id')->nullable()->constrained('users');
            $t->timestamp('reviewed_at')->nullable();
            $t->string('client_key');
            $t->timestamps();
            $t->unique(['user_id', 'client_key']);
        });
        Schema::create('journals', function (Blueprint $t) {
            $t->id();
            $t->string('event_key')->unique();
            $t->foreignId('user_id')->nullable()->constrained();
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->string('type');
            $t->string('reference');
            $t->text('description');
            $t->bigInteger('amount');
            $t->bigInteger('balance_after')->nullable();
            $t->bigInteger('reserved_after')->nullable();
            $t->timestamps();
        });
        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_id')->constrained();
            $t->string('account')->index();
            $t->bigInteger('debit')->default(0);
            $t->bigInteger('credit')->default(0);
        });
        Schema::create('quotes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->integer('quantity');
            $t->bigInteger('total');
            $t->text('inputs');
            $t->timestamp('expires_at');
            $t->timestamps();
        });
        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->string('reference')->unique();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->uuid('quote_id')->nullable()->unique();
            $t->string('product_name');
            $t->integer('quantity');
            $t->bigInteger('total');
            $t->string('status')->default('queued')->index();
            $t->string('payment_status')->default('reserved');
            $t->string('fulfillment_status')->default('not_started');
            $t->string('provider_code')->nullable()->unique();
            $t->string('provider_key')->unique();
            $t->text('request_payload');
            $t->text('delivery')->nullable();
            $t->string('native_cost')->nullable();
            $t->string('native_currency')->nullable();
            $t->string('fx_rate')->nullable();
            $t->bigInteger('cost_mmk')->nullable();
            $t->bigInteger('refunded')->default(0);
            $t->text('error')->nullable();
            $t->integer('attempts')->default(0);
            $t->timestamp('last_attempt_at')->nullable();
            $t->string('client_key');
            $t->timestamps();
            $t->unique(['user_id', 'client_key']);
        });
        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->string('reference')->unique();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->boolean('auto_renew')->default(true);
            $t->string('billing_status')->default('renewal_pending');
            $t->string('entitlement_status')->default('pending_activation');
            $t->bigInteger('authorized_amount');
            $t->text('inputs');
            $t->timestamp('consented_at');
            $t->string('terms_version')->default('1');
            $t->integer('anchor_day');
            $t->timestamp('period_start')->nullable();
            $t->timestamp('period_end')->nullable();
            $t->timestamp('next_due_at')->nullable()->index();
            $t->timestamps();
        });
        Schema::create('subscription_cycles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('subscription_id')->constrained();
            $t->string('cycle_key');
            $t->foreignId('order_id')->nullable()->unique()->constrained();
            $t->timestamp('due_at');
            $t->string('status')->default('pending');
            $t->timestamps();
            $t->unique(['subscription_id', 'cycle_key']);
        });
        Schema::create('conversations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->string('subject');
            $t->string('status')->default('open');
            $t->string('context_type')->nullable();
            $t->unsignedBigInteger('context_id')->nullable();
            $t->foreignId('assigned_to')->nullable()->constrained('users');
            $t->timestamps();
        });
        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->constrained();
            $t->foreignId('sender_id')->constrained('users');
            $t->text('body');
            $t->boolean('private')->default(false);
            $t->json('attachments')->nullable();
            $t->string('client_key');
            $t->timestamp('redacted_at')->nullable();
            $t->timestamps();
            $t->unique(['conversation_id', 'sender_id', 'client_key']);
        });
        Schema::create('conversation_reads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->unsignedBigInteger('last_message_id')->default(0);
            $t->timestamps();
            $t->unique(['conversation_id', 'user_id']);
        });
        Schema::create('shop_notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->string('title');
            $t->text('body');
            $t->string('link');
            $t->string('event_key')->unique();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
        Schema::create('settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->text('value')->nullable();
            $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->string('action');
            $t->string('target');
            $t->json('details')->nullable();
            $t->timestamps();
        });
        Schema::create('provider_fundings', function (Blueprint $t) {
            $t->id();
            $t->string('reference')->unique();
            $t->string('currency');
            $t->string('native_amount');
            $t->bigInteger('mmk_amount');
            $t->text('notes');
            $t->foreignId('actor_id')->constrained('users');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['provider_fundings', 'audit_logs', 'settings', 'shop_notifications', 'conversation_reads', 'messages', 'conversations', 'subscription_cycles', 'subscriptions', 'orders', 'quotes', 'journal_entries', 'journals', 'topups', 'payment_methods', 'products'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['role', 'status', 'phone', 'locale', 'balance', 'reserved', 'two_factor_secret', 'two_factor_confirmed_at']));
    }
};
