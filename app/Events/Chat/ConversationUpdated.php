<?php

namespace App\Events\Chat;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ConversationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $conversationId;
    public string $event;
    public array $data;
    public array $recipientIds;

    public function __construct(int $conversationId, string $event, array $data = [], array $recipientIds = [])
    {
        $this->conversationId = $conversationId;
        $this->event = $event;
        $this->data = $data;
        $this->recipientIds = $recipientIds;
    }

    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('chat.conversation.' . $this->conversationId),
        ];

        foreach ($this->recipientIds as $userId) {
            $channels[] = new PrivateChannel('chat.user.' . $userId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'chat.conversation.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'event' => $this->event,
            'data' => $this->data,
        ];
    }
}
