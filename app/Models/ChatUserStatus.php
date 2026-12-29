<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ChatUserStatus extends Model
{
    use HasFactory;

    protected $table = 'chat_user_status';

    protected $fillable = [
        'user_id',
        'is_online',
        'last_seen_at',
        'typing_in_conversation_id',
        'typing_updated_at',
        'is_chat_restricted',
        'restriction_reason',
    ];

    protected $casts = [
        'is_online' => 'boolean',
        'last_seen_at' => 'datetime',
        'typing_updated_at' => 'datetime',
        'is_chat_restricted' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
