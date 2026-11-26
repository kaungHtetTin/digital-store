<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class ChatChanged implements ShouldBroadcast
{
    use Dispatchable;

    public int $tries = 5;

    /** The database queue row is the outbox and shares the message transaction. */
    public string $connection = 'database';

    public bool $afterCommit = false;

    public array $backoff = [5, 30, 120, 300];

    public function __construct(public int $conversationId, public bool $staffOnly = false, public ?int $messageId = null) {}

    public function broadcastOn(): array
    {
        return $this->staffOnly ? [new PrivateChannel('support')] : [new PrivateChannel('support'), new PrivateChannel('chat.'.$this->conversationId)];
    }

    public function broadcastAs(): string
    {
        return 'chat.updated';
    }

    public function broadcastWith(): array
    {
        return ['conversation_id' => $this->conversationId, 'message_id' => $this->messageId];
    }
}
