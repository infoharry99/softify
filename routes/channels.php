<?php

use App\Models\ChatConversation;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
*/

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('chat.user.{userId}', function ($user, $userId) {
    return (int) $user->id === (int) $userId;
});

Broadcast::channel('chat.conversation.{conversationId}', function ($user, $conversationId) {
    $conversation = ChatConversation::find($conversationId);
    if (!$conversation) {
        return false;
    }

    return $conversation->hasActiveParticipant($user->id);
});

Broadcast::channel('chat.presence', function ($user) {
    if ($user && $user->status === 'active') {
        return [
            'id' => $user->id,
            'name' => $user->name,
        ];
    }

    return false;
});
