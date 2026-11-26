<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ChatActivity
{
    /**
     * Activity is an expiring hint, never a read receipt or a message.
     *
     * @param  array{client_key:string,sequence:int,active:bool,typing:bool,private_note?:bool}  $data
     */
    public function heartbeat(object $conversation, User $viewer, array $data): array
    {
        $empty = ['available' => true, 'support_typing' => false, 'customer_typing' => false, 'staff' => []];
        if ($conversation->status === 'archived') {
            return $empty;
        }
        $key = 'chat-activity:v1:'.$conversation->id;
        try {
            $lock = Cache::lock($key.':lock', 5);
            if (! $lock->get()) {
                return [...$empty, 'available' => false];
            }
            try {
                $time = now()->getTimestamp();
                $entries = array_filter(Cache::get($key, []), fn (array $entry): bool => $entry['expires'] > $time);
                $identity = $viewer->id.':'.$data['client_key'];
                $existing = $entries[$identity] ?? null;
                if ((! $existing || $data['sequence'] > $existing['sequence']) && (isset($entries[$identity]) || count($entries) < 100)) {
                    $entries[$identity] = [
                        'user_id' => $viewer->id, 'sequence' => $data['sequence'],
                        'visible_until' => $data['active'] ? $time + 20 : 0,
                        'typing_until' => $data['active'] && $data['typing'] ? $time + 6 : 0,
                        'private_note' => (bool) ($data['private_note'] ?? false),
                        'was_staff' => ConversationAccess::staff($viewer), 'expires' => $time + 30,
                    ];
                }
                Cache::put($key, $entries, 35);
            } finally {
                $lock->release();
            }
        } catch (Throwable) {
            return [...$empty, 'available' => false];
        }

        $staffViewer = ConversationAccess::staff($viewer);
        $actors = User::whereIn('id', array_unique(array_column($entries, 'user_id')))->get()->keyBy('id');
        $people = [];
        foreach ($entries as $entry) {
            $actor = $actors->get($entry['user_id']);
            if (! $actor || $actor->id === $viewer->id || $actor->status === 'closed' || $entry['visible_until'] <= $time) {
                continue;
            }
            $typing = $entry['typing_until'] > $time;
            if (ConversationAccess::staff($actor) && $entry['was_staff']) {
                if ($typing && ! $entry['private_note']) {
                    $empty['support_typing'] = true;
                }
                if ($staffViewer) {
                    $state = $typing ? ($entry['private_note'] ? 'note' : 'reply') : 'viewing';
                    $priority = ['viewing' => 0, 'reply' => 1, 'note' => 2];
                    if (! isset($people[$actor->id]) || $priority[$state] > $priority[$people[$actor->id]['state']]) {
                        $people[$actor->id] = ['id' => $actor->id, 'name' => $actor->name, 'state' => $state];
                    }
                }
            } elseif (! $entry['was_staff'] && $actor->id === $conversation->user_id && $typing && $staffViewer) {
                $empty['customer_typing'] = true;
            }
        }
        $empty['staff'] = array_values($people);

        return $empty;
    }
}
