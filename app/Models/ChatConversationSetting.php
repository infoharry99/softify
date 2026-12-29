<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ChatConversationSetting extends Model
{
    use HasFactory;

    protected $table = 'chat_conversation_settings';

    protected $fillable = [
        'conversation_id',
        'user_id',
        'is_pinned',
        'pinned_at',
        'is_archived',
        'is_muted',
        'muted_until',
        'is_deleted',
    ];

    protected $casts = [
        'is_pinned' => 'boolean',
        'pinned_at' => 'datetime',
        'is_archived' => 'boolean',
        'is_muted' => 'boolean',
        'muted_until' => 'datetime',
        'is_deleted' => 'boolean',
    ];

    public function conversation()
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
