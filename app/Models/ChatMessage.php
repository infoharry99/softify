<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ChatMessage extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'chat_messages';

    protected $fillable = [
        'conversation_id',
        'sender_id',
        'message_type',
        'message',
        'reply_to_message_id',
        'forwarded_from_message_id',
        'is_edited',
        'edited_at',
        'deleted_for_everyone',
        'deleted_for_users',
    ];

    protected $casts = [
        'is_edited' => 'boolean',
        'edited_at' => 'datetime',
        'deleted_for_everyone' => 'boolean',
        'deleted_for_users' => 'array',
    ];

    public function conversation()
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function replyTo()
    {
        return $this->belongsTo(ChatMessage::class, 'reply_to_message_id');
    }

    public function forwardedFrom()
    {
        return $this->belongsTo(ChatMessage::class, 'forwarded_from_message_id');
    }

    public function attachments()
    {
        return $this->hasMany(ChatAttachment::class, 'message_id');
    }

    public function reads()
    {
        return $this->hasMany(ChatMessageRead::class, 'message_id');
    }

    public function reactions()
    {
        return $this->hasMany(ChatMessageReaction::class, 'message_id');
    }

    public function isDeletedForUser(int $userId): bool
    {
        $deletedFor = $this->deleted_for_users ?? [];
        return in_array($userId, $deletedFor);
    }
}
