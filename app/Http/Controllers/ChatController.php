<?php

namespace App\Http\Controllers;

use App\Events\ChatChanged;
use App\Services\ChatActivity;
use App\Services\ConversationAccess;
use App\Services\Permissions;
use App\Services\PrivateImages;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChatController extends Controller
{
    private function access(Request $request, int $id): object
    {
        $conversation = DB::table('conversations')->find($id);
        abort_unless($conversation, 404);
        if ($conversation->user_id !== $request->user()->id) {
            ShopController::permit($request, ['super_admin', 'admin', 'support']);
        }

        return $conversation;
    }

    public function activity(Request $request, int $id, ChatActivity $activity): array
    {
        $conversation = $this->access($request, $id);
        $data = $request->validate([
            'client_key' => 'required|uuid', 'sequence' => 'required|integer|min:1|max:2147483647',
            'active' => 'required|boolean', 'typing' => 'required|boolean', 'private_note' => 'sometimes|boolean',
        ]);
        abort_if(($data['private_note'] ?? false) && ! ConversationAccess::staff($request->user()), 403);

        return $activity->heartbeat($conversation, $request->user(), $data);
    }

    public function index(Request $request): array
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:open,waiting_for_customer,resolved,archived', 'mine' => 'sometimes|boolean', 'unread' => 'sometimes|boolean', 'unassigned' => 'sometimes|boolean', 'refresh_ids' => 'sometimes|array|max:100', 'refresh_ids.*' => 'integer|min:1|distinct']);
        $staff = ConversationAccess::staff($request->user());
        $query = DB::table('conversations')->select('conversations.*')->selectSub(DB::table('users')->select('name')->whereColumn('users.id', 'conversations.user_id'), 'customer_name');
        if (! $staff) {
            $query->where('user_id', $request->user()->id);
        }
        if (! empty($filters['search'])) {
            $query->where(function ($q) use ($filters): void {
                $q->where('subject', 'like', '%'.$filters['search'].'%')->orWhereIn('user_id', DB::table('users')->where('name', 'like', '%'.$filters['search'].'%')->select('id'));
                foreach (['order' => 'orders', 'topup' => 'topups', 'subscription' => 'subscriptions'] as $type => $table) {
                    $q->orWhere(function ($linked) use ($filters, $type, $table): void {
                        $linked->where('context_type', $type)->whereIn('context_id', DB::table($table)->whereColumn($table.'.user_id', 'conversations.user_id')->where('reference', 'like', '%'.$filters['search'].'%')->select('id'));
                    });
                }
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['mine'])) {
            $query->where('assigned_to', $request->user()->id);
        }
        if (! empty($filters['unassigned'])) {
            $query->whereNull('assigned_to');
        }
        $query->selectSub(DB::table('messages')->selectRaw('COUNT(*)')->whereColumn('conversation_id', 'conversations.id')->where('sender_id', '!=', $request->user()->id)->when(! $staff, fn ($q) => $q->where('private', false))->whereRaw('messages.id>COALESCE((SELECT last_message_id FROM conversation_reads WHERE conversation_id=conversations.id AND user_id=?),0)', [$request->user()->id]), 'unread');
        if (! empty($filters['unread'])) {
            $query->whereExists(function ($q) use ($request, $staff): void {
                $q->selectRaw('1')->from('messages')->whereColumn('messages.conversation_id', 'conversations.id')->where('sender_id', '!=', $request->user()->id)->when(! $staff, fn ($q) => $q->where('private', false))->whereRaw('messages.id>COALESCE((SELECT last_message_id FROM conversation_reads WHERE conversation_id=conversations.id AND user_id=?),0)', [$request->user()->id]);
            });
        }

        $query->selectSub(DB::table('messages')->select('body')->whereColumn('conversation_id', 'conversations.id')->when(! $staff, fn ($q) => $q->where('private', false))->orderByDesc('id')->limit(1), 'preview');
        $page = (clone $query)->orderByDesc('updated_at')->orderByDesc('id')->cursorPaginate(25);

        return [...$page->toArray(), 'refreshed' => empty($filters['refresh_ids']) ? [] : $query->whereIn('conversations.id', $filters['refresh_ids'])->get()->all()];
    }

    public function context(Request $request, int $id): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'support']);
        $conversation = $this->access($request, $id);
        $customer = DB::table('users')->where('id', $conversation->user_id)->first(['id', 'name', 'email', 'status']);
        $linked = null;
        $type = $conversation->context_type;
        $table = ['order' => 'orders', 'topup' => 'topups', 'subscription' => 'subscriptions'][$type] ?? null;
        if ($table) {
            $columns = match ($type) {
                'order' => ['id', 'reference', 'product_name', 'quantity', 'total', 'status', 'payment_status', 'fulfillment_status', 'created_at'],
                'topup' => ['id', 'reference', 'amount', 'status', 'created_at'],
                'subscription' => ['id', 'reference', 'authorized_amount', 'billing_status', 'entitlement_status', 'period_end', 'next_due_at'],
            };
            $record = DB::table($table)->where('id', $conversation->context_id)->where('user_id', $conversation->user_id)->first($columns);
            if ($record) {
                $section = ['order' => 'orders', 'topup' => 'topups', 'subscription' => 'subscriptions'][$type];
                $linked = ['type' => $type, 'record' => $record, 'url' => Permissions::allows($request->user(), $section) ? '/admin/'.$section.'?'.http_build_query(['search' => $record->reference]) : null];
            }
        }

        return ['conversation_id' => $id, 'customer' => $customer, 'linked' => $linked, 'staff' => DB::table('users')->where('status', 'active')->whereIn('role', ['super_admin', 'admin', 'support'])->orderBy('name')->get(['id', 'name', 'role'])];
    }

    public function create(Request $request): array
    {
        $data = $request->validate(['subject' => 'required|string|max:150', 'context_type' => 'nullable|required_with:context_id|in:order,topup,subscription', 'context_id' => 'nullable|required_with:context_type|integer', 'reuse_general' => 'sometimes|boolean']);
        $reuseGeneral = (bool) ($data['reuse_general'] ?? false);
        unset($data['reuse_general']);
        if (! empty($data['context_type'])) {
            $table = ['order' => 'orders', 'topup' => 'topups', 'subscription' => 'subscriptions'][$data['context_type']];
            abort_unless(DB::table($table)->where('id', $data['context_id'])->where('user_id', $request->user()->id)->exists(), 403);
        }

        return DB::transaction(function () use ($request, $data, $reuseGeneral): array {
            if ($reuseGeneral && empty($data['context_type'])) {
                $data['subject'] = 'General support';
                $existing = DB::table('conversations')->where('user_id', $request->user()->id)->whereNull('context_type')->whereNull('context_id')->where('subject', 'General support')->where('status', '!=', 'archived')->orderByDesc('updated_at')->orderByDesc('id')->first();
                if ($existing) {
                    return ['id' => $existing->id];
                }
            }
            if (! empty($data['context_type'])) {
                $existing = DB::table('conversations')->where('user_id', $request->user()->id)->where('context_type', $data['context_type'])->where('context_id', $data['context_id'])->where('status', '!=', 'archived')->first();
                if ($existing) {
                    return ['id' => $existing->id];
                }
            }
            $id = DB::table('conversations')->insertGetId([...$data, 'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

            return ['id' => $id];
        });
    }

    public function messages(Request $request, int $id): array
    {
        $conversation = $this->access($request, $id);
        $conversation->customer_name = DB::table('users')->where('id', $conversation->user_id)->value('name');
        $staff = ConversationAccess::staff($request->user());
        $filters = $request->validate(['after' => 'nullable|integer|min:0', 'before' => 'nullable|integer|min:1', 'message_id' => 'nullable|integer|min:1']);
        abort_if(! empty($filters['after']) && ! empty($filters['before']), 422, 'Use one message cursor at a time.');
        $query = DB::table('messages')->join('users', 'users.id', '=', 'messages.sender_id')->where('conversation_id', $id)->select('messages.*', 'users.name as sender_name', 'users.role as sender_role');
        if (! $staff) {
            $query->where('private', false);
        }
        if (! empty($filters['message_id'])) {
            $query->where('messages.id', $filters['message_id']);
        }
        if (! empty($filters['after'])) {
            $query->where('messages.id', '>', $filters['after'])->orderBy('messages.id');
        } else {
            if (! empty($filters['before'])) {
                $query->where('messages.id', '<', $filters['before']);
            }$query->orderByDesc('messages.id');
        }
        $rows = $query->limit(51)->get();
        $more = $rows->count() > 50;
        $rows = $rows->take(50);
        if (empty($filters['after'])) {
            $rows = $rows->reverse();
        }
        $messages = $rows->values()->map(function ($message): object {
            $attachments = $message->redacted_at ? [] : json_decode($message->attachments ?? '[]', true);
            $message->attachments = array_map(fn ($file) => collect($file)->except('path')->all(), $attachments);
            unset($message->redacted_body,$message->request_fingerprint);

            return $message;
        });

        $redactionCount = DB::table('messages')->where('conversation_id', $id)->whereNotNull('redacted_at')->when(! $staff, fn ($q) => $q->where('private', false))->count();
        $reads = DB::table('conversation_reads')->where('conversation_id', $id)->select('user_id');
        if ($staff) {
            $reads->addSelect('last_message_id');
        } else {
            $publicReads = DB::table('messages')->whereColumn('messages.conversation_id', 'conversation_reads.conversation_id')->where('private', false)->whereColumn('messages.id', '<=', 'conversation_reads.last_message_id');
            $reads->selectSub((clone $publicReads)->selectRaw('MAX(messages.id)'), 'last_message_id')->whereExists((clone $publicReads)->selectRaw('1'));
        }

        return ['conversation' => $conversation, 'messages' => $messages, 'has_more' => $more, 'redaction_count' => $redactionCount, 'read_cursors' => $reads->get()];
    }

    public function redactions(Request $request, int $id): array
    {
        $this->access($request, $id);
        $data = $request->validate(['after_id' => 'required|integer|min:0', 'through_id' => 'required|integer|min:0']);
        $ids = DB::table('messages')->where('conversation_id', $id)->whereNotNull('redacted_at')
            ->where('id', '>', $data['after_id'])->where('id', '<=', $data['through_id'])
            ->when(! ConversationAccess::staff($request->user()), fn ($q) => $q->where('private', false))
            ->orderBy('id')->limit(51)->pluck('id');
        $page = $ids->take(50)->values();

        return ['ids' => $page, 'next_after_id' => $ids->count() > 50 ? $page->last() : null];
    }

    private function fingerprint(Request $request, array $data): string
    {
        $hashes = array_map(fn ($image) => hash_file('sha256', $image->getRealPath()), $request->file('images', []));

        return hash('sha256', json_encode([$data['body'] ?? '', (bool) ($data['private'] ?? false), $hashes]));
    }

    public function send(Request $request, int $id): array
    {
        $this->access($request, $id);
        $data = $request->validate(['body' => 'nullable|string|max:4000', 'client_key' => 'required|uuid', 'private' => 'sometimes|boolean', 'images' => 'sometimes|array|max:3', 'images.*' => 'image|mimes:jpeg,png,webp|max:5120']);
        abort_unless(trim($data['body'] ?? '') !== '' || $request->hasFile('images'), 422, 'Enter a message or attach an image.');
        if ($data['private'] ?? false) {
            ShopController::permit($request, ['super_admin', 'admin', 'support']);
        }
        $fingerprint = $this->fingerprint($request, $data);
        $existing = DB::table('messages')->where('conversation_id', $id)->where('sender_id', $request->user()->id)->where('client_key', $data['client_key'])->first();
        if ($existing) {
            abort_unless($existing->request_fingerprint === $fingerprint || (! $existing->request_fingerprint && ! $request->hasFile('images') && $existing->body === ($data['body'] ?? '') && $existing->private === (int) ($data['private'] ?? false)), 409, 'This message key already belongs to different content.');

            return ['id' => $existing->id];
        }
        $attachments = [];
        try {
            foreach ($request->file('images', []) as $image) {
                $attachments[] = ['path' => PrivateImages::store($image, 'chat'), 'name' => 'Image', 'type' => 'image/webp'];
            }
            $result = DB::transaction(function () use ($request, $id, $data, $attachments, $fingerprint): array {
                $conversation = DB::table('conversations')->find($id);
                $existing = DB::table('messages')->where('conversation_id', $id)->where('sender_id', $request->user()->id)->where('client_key', $data['client_key'])->first();
                if ($existing) {
                    abort_unless($existing->request_fingerprint === $fingerprint, 409);

                    return ['id' => $existing->id, 'created' => false];
                }
                abort_if($conversation->status === 'archived', 422, 'This conversation is archived.');
                $message = DB::table('messages')->insertGetId(['conversation_id' => $id, 'sender_id' => $request->user()->id, 'body' => $data['body'] ?? '', 'private' => $data['private'] ?? false, 'client_key' => $data['client_key'], 'request_fingerprint' => $fingerprint, 'attachments' => json_encode($attachments), 'created_at' => now(), 'updated_at' => now()]);
                if (! ($data['private'] ?? false)) {
                    DB::table('conversations')->where('id', $id)->update(['status' => 'open', 'updated_at' => now()]);
                }
                ChatChanged::dispatch($id, (bool) ($data['private'] ?? false));
                if ($conversation->user_id !== $request->user()->id && ! ($data['private'] ?? false)) {
                    Settings::notify($conversation->user_id, 'chat:'.$message, 'Support replied', 'You have a new support message.', '/chat?conversation='.$id);
                }

                return ['id' => $message, 'created' => true];
            });
            if (! $result['created']) {
                foreach ($attachments as $file) {
                    Storage::disk('local')->delete($file['path']);
                }
            }

            return ['id' => $result['id']];
        } catch (\Throwable $exception) {
            foreach ($attachments as $file) {
                Storage::disk('local')->delete($file['path']);
            }throw $exception;
        }
    }

    public function read(Request $request, int $id): array
    {
        $this->access($request, $id);
        $data = $request->validate(['last_message_id' => 'required|integer|min:0']);
        $query = DB::table('messages')->where('conversation_id', $id)->where('id', '<=', $data['last_message_id']);
        if (! ConversationAccess::staff($request->user())) {
            $query->where('private', false);
        }$cursor = $query->max('id') ?? 0;
        DB::transaction(function () use ($request, $id, $cursor): void {
            $old = DB::table('conversation_reads')->where('conversation_id', $id)->where('user_id', $request->user()->id)->value('last_message_id') ?? 0;
            DB::table('conversation_reads')->updateOrInsert(['conversation_id' => $id, 'user_id' => $request->user()->id], ['last_message_id' => max($old, $cursor), 'created_at' => now(), 'updated_at' => now()]);
            if ($cursor > $old) {
                $publicAdvance = DB::table('messages')->where('conversation_id', $id)->where('private', false)->where('id', '>', $old)->where('id', '<=', $cursor)->exists();
                ChatChanged::dispatch($id, ! $publicAdvance);
            }
        });

        return ['ok' => true];
    }

    public function update(Request $request, int $id): array
    {
        $this->access($request, $id);
        ShopController::permit($request, ['super_admin', 'admin', 'support']);
        $data = $request->validate(['status' => 'sometimes|in:open,waiting_for_customer,resolved,archived', 'assigned_to' => 'sometimes|nullable|integer|exists:users,id']);
        if (! empty($data['assigned_to'])) {
            abort_unless(DB::table('users')->where('id', $data['assigned_to'])->where('status', 'active')->whereIn('role', ['super_admin', 'admin', 'support'])->exists(), 422);
        }
        DB::transaction(function () use ($id, $data): void {
            DB::table('conversations')->where('id', $id)->update([...$data, 'updated_at' => now()]);
            Settings::audit('chat.update', (string) $id, $data);
            ChatChanged::dispatch($id);
        });

        return ['ok' => true];
    }

    public function redact(Request $request, int $message): array
    {
        ShopController::permit($request, ['super_admin', 'admin', 'support']);
        $data = $request->validate(['reason' => 'required|string|max:1000']);
        DB::transaction(function () use ($message, $data): void {
            $record = DB::table('messages')->find($message);
            abort_unless($record, 404);
            if ($record->redacted_at) {
                return;
            }
            DB::table('messages')->where('id', $message)->update(['redacted_body' => Crypt::encryptString(json_encode(['body' => $record->body, 'attachments' => $record->attachments])), 'body' => 'Message redacted by support', 'redacted_at' => now(), 'updated_at' => now()]);
            Settings::audit('chat.redact', (string) $message, ['reason' => $data['reason']]);
            ChatChanged::dispatch($record->conversation_id, (bool) $record->private, $message);
        });

        return ['ok' => true];
    }

    public function attachment(Request $request, int $message, int $index): StreamedResponse
    {
        $record = DB::table('messages')->find($message);
        abort_unless($record && ! $record->redacted_at, 404);
        $this->access($request, $record->conversation_id);
        if ($record->private) {
            ShopController::permit($request, ['super_admin', 'admin', 'support']);
        }$files = json_decode($record->attachments ?? '[]', true);
        abort_unless(isset($files[$index]), 404);

        return Storage::disk('local')->response($files[$index]['path'], null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
