<?php

namespace App\Events\Chat;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $conversationId;
    public array $messagePayload;
    public array $recipientIds;

    public function __construct(int $conversationId, array $messagePayload, array $recipientIds = [])
    {
        $this->conversationId = $conversationId;
        $this->messagePayload = $messagePayload;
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
        return 'chat.message.sent';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'message' => $this->messagePayload,
        ];
    }
}
