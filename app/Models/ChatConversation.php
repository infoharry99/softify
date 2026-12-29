<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ChatConversation extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'chat_conversations';

    protected $fillable = [
        'type',
        'name',
        'description',
        'avatar',
        'created_by',
        'last_message_id',
        'last_message_at',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function participants()
    {
        return $this->hasMany(ChatParticipant::class, 'conversation_id');
    }

    public function activeParticipants()
    {
        return $this->hasMany(ChatParticipant::class, 'conversation_id')->whereNull('left_at');
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'chat_participants', 'conversation_id', 'user_id')
            ->withPivot(['role', 'joined_at', 'left_at', 'last_read_message_id', 'cleared_at'])
            ->withTimestamps();
    }

    public function messages()
    {
        return $this->hasMany(ChatMessage::class, 'conversation_id');
    }

    public function lastMessage()
    {
        return $this->belongsTo(ChatMessage::class, 'last_message_id');
    }

    public function groupSettings()
    {
        return $this->hasOne(ChatGroupSetting::class, 'conversation_id');
    }

    public function userSettings()
    {
        return $this->hasMany(ChatConversationSetting::class, 'conversation_id');
    }

    public function attachments()
    {
        return $this->hasMany(ChatAttachment::class, 'conversation_id');
    }

    public function isAdmin(int $userId): bool
    {
        return $this->activeParticipants()
            ->where('user_id', $userId)
            ->where('role', 'admin')
            ->exists();
    }

    public function hasActiveParticipant(int $userId): bool
    {
        return $this->activeParticipants()
            ->where('user_id', $userId)
            ->exists();
    }
}
