<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ChatGroupSetting extends Model
{
    use HasFactory;

    protected $table = 'chat_group_settings';

    protected $fillable = [
        'conversation_id',
        'only_admins_can_send',
        'only_admins_can_edit_info',
        'only_admins_can_add_members',
    ];

    protected $casts = [
        'only_admins_can_send' => 'boolean',
        'only_admins_can_edit_info' => 'boolean',
        'only_admins_can_add_members' => 'boolean',
    ];

    public function conversation()
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id');
    }
}
