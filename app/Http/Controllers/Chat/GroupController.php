<?php

namespace App\Http\Controllers\Chat;

use App\Events\Chat\ConversationUpdated;
use App\Events\Chat\MessageSent;
use App\Http\Controllers\Controller;
use App\Models\ChatConversation;
use App\Models\ChatGroupSetting;
use App\Models\ChatMessage;
use App\Models\ChatParticipant;
use App\Models\User;
use App\Services\ChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class GroupController extends Controller
{
    protected ChatService $chatService;

    public function __construct(ChatService $chatService)
    {
        $this->chatService = $chatService;
    }

    /**
     * Create a new group conversation.
     */
    public function store(Request $request)
    {
        $user = Auth::user();
        if ($this->chatService->isUserRestricted($user->id)) {
            return response()->json(['message' => 'Your chat access is restricted.'], 403);
        }

        $request->validate([
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:500',
            'member_ids' => 'required|array|min:1',
            'member_ids.*' => 'integer|exists:users,id',
            'avatar' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'only_admins_can_send' => 'nullable|boolean',
        ]);

        $avatarPath = null;
        if ($request->hasFile('avatar')) {
            $avatarPath = $request->file('avatar')->store('chat_group_avatars', 'public');
        }

        $memberIds = collect($request->input('member_ids'))
            ->map(fn($id) => (int) $id)
            ->reject(fn($id) => $id === $user->id)
            ->unique()
            ->values();

        $conversation = DB::transaction(function () use ($request, $user, $avatarPath, $memberIds) {
            $conv = ChatConversation::create([
                'type' => 'group',
                'name' => trim($request->input('name')),
                'description' => trim((string) $request->input('description', '')),
                'avatar' => $avatarPath,
                'created_by' => $user->id,
                'last_message_at' => now(),
            ]);

            ChatGroupSetting::create([
                'conversation_id' => $conv->id,
                'only_admins_can_send' => $request->boolean('only_admins_can_send', false),
                'only_admins_can_edit_info' => true,
                'only_admins_can_add_members' => true,
            ]);

            ChatParticipant::create([
                'conversation_id' => $conv->id,
                'user_id' => $user->id,
                'role' => 'admin',
                'joined_at' => now(),
            ]);

            foreach ($memberIds as $mid) {
                ChatParticipant::create([
                    'conversation_id' => $conv->id,
                    'user_id' => $mid,
                    'role' => 'member',
                    'joined_at' => now(),
                ]);
            }

            $sysMsg = ChatMessage::create([
                'conversation_id' => $conv->id,
                'sender_id' => $user->id,
                'message_type' => 'system',
                'message' => "{$user->name} created group \"{$conv->name}\"",
            ]);

            $conv->update([
                'last_message_id' => $sysMsg->id,
                'last_message_at' => $sysMsg->created_at,
            ]);

            return $conv;
        });

        // Notify added members
        foreach ($memberIds as $mid) {
            $this->chatService->notifyUser(
                $mid,
                'chat_group_invite',
                "Added to group \"{$conversation->name}\"",
                "{$user->name} added you to the group {$conversation->name}.",
                ['conversation_id' => $conversation->id]
            );
        }

        $this->chatService->safeBroadcast(new ConversationUpdated(
            $conversation->id,
            'group_created',
            ['name' => $conversation->name],
            $memberIds->toArray()
        ));

        return response()->json([
            'conversation' => $this->chatService->formatConversationSummary($conversation, $user->id),
        ], 201);
    }

    /**
     * Get group info and members list.
     */
    public function show(ChatConversation $conversation)
    {
        $userId = Auth::id();
        if ($conversation->type !== 'group' || !$conversation->hasActiveParticipant($userId)) {
            return response()->json(['message' => 'Unauthorized or not a group.'], 403);
        }

        $conversation->load(['activeParticipants.user.chatStatus', 'groupSettings']);

        $members = $conversation->activeParticipants->map(function (ChatParticipant $p) {
            $u = $p->user;
            $status = $u?->chatStatus;
            $isOnline = $status && $status->is_online && $status->last_seen_at && $status->last_seen_at->gt(now()->subMinutes(2));

            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'designation' => $u->designation ?? $u->department,
                'role' => $p->role,
                'avatar_url' => $u->profile_photo ? asset('storage/' . $u->profile_photo) : null,
                'initials' => strtoupper(substr($u->name, 0, 1)),
                'is_online' => $isOnline,
                'joined_at' => $p->joined_at?->format('d M Y'),
            ];
        })->sortByDesc(fn($m) => $m['role'] === 'admin' ? 1 : 0)->values();

        return response()->json([
            'group' => $this->chatService->formatConversationSummary($conversation, $userId),
            'members' => $members,
        ]);
    }

    /**
     * Update group name, description, avatar, or settings.
     */
    public function update(Request $request, ChatConversation $conversation)
    {
        $user = Auth::user();
        if ($conversation->type !== 'group' || !$conversation->hasActiveParticipant($user->id)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $settings = $conversation->groupSettings;
        $isAdmin = $conversation->isAdmin($user->id);

        if (($settings?->only_admins_can_edit_info ?? true) && !$isAdmin) {
            return response()->json(['message' => 'Only group administrators can update group settings.'], 403);
        }

        $request->validate([
            'name' => 'sometimes|required|string|max:120',
            'description' => 'nullable|string|max:500',
            'avatar' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'only_admins_can_send' => 'nullable|boolean',
            'only_admins_can_edit_info' => 'nullable|boolean',
            'only_admins_can_add_members' => 'nullable|boolean',
        ]);

        if ($request->has('name')) {
            $conversation->name = trim($request->input('name'));
        }
        if ($request->has('description')) {
            $conversation->description = trim((string) $request->input('description', ''));
        }
        if ($request->hasFile('avatar')) {
            if ($conversation->avatar) {
                Storage::disk('public')->delete($conversation->avatar);
            }
            $conversation->avatar = $request->file('avatar')->store('chat_group_avatars', 'public');
        }
        $conversation->save();

        if ($isAdmin && $settings) {
            if ($request->has('only_admins_can_send')) {
                $settings->only_admins_can_send = $request->boolean('only_admins_can_send');
            }
            if ($request->has('only_admins_can_edit_info')) {
                $settings->only_admins_can_edit_info = $request->boolean('only_admins_can_edit_info');
            }
            if ($request->has('only_admins_can_add_members')) {
                $settings->only_admins_can_add_members = $request->boolean('only_admins_can_add_members');
            }
            $settings->save();
        }

        $sysMsg = $this->createSystemMessage($conversation, $user->id, "{$user->name} updated the group info");

        $recipientIds = $conversation->activeParticipants()->pluck('user_id')->toArray();
        $this->chatService->safeBroadcast(new ConversationUpdated($conversation->id, 'group_updated', [], $recipientIds));

        return response()->json([
            'group' => $this->chatService->formatConversationSummary($conversation->fresh(), $user->id),
            'system_message' => $this->chatService->formatMessage($sysMsg, $user->id, count($recipientIds)),
        ]);
    }

    /**
     * Add new members to a group.
     */
    public function addMembers(Request $request, ChatConversation $conversation)
    {
        $user = Auth::user();
        if ($conversation->type !== 'group' || !$conversation->hasActiveParticipant($user->id)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $settings = $conversation->groupSettings;
        if (($settings?->only_admins_can_add_members ?? true) && !$conversation->isAdmin($user->id)) {
            return response()->json(['message' => 'Only group administrators can add members.'], 403);
        }

        $request->validate([
            'member_ids' => 'required|array|min:1',
            'member_ids.*' => 'integer|exists:users,id',
        ]);

        $addedNames = [];
        $addedIds = [];

        foreach ($request->input('member_ids') as $mid) {
            $mid = (int) $mid;
            $participant = ChatParticipant::where('conversation_id', $conversation->id)
                ->where('user_id', $mid)
                ->first();

            if ($participant && is_null($participant->left_at)) {
                continue;
            }

            if ($participant) {
                $participant->update(['left_at' => null, 'joined_at' => now(), 'role' => 'member']);
            } else {
                ChatParticipant::create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $mid,
                    'role' => 'member',
                    'joined_at' => now(),
                ]);
            }

            $targetUser = User::find($mid);
            if ($targetUser) {
                $addedNames[] = $targetUser->name;
                $addedIds[] = $mid;
                $this->chatService->notifyUser(
                    $mid,
                    'chat_group_invite',
                    "Added to group \"{$conversation->name}\"",
                    "{$user->name} added you to {$conversation->name}.",
                    ['conversation_id' => $conversation->id]
                );
            }
        }

        if (!empty($addedNames)) {
            $this->createSystemMessage($conversation, $user->id, "{$user->name} added " . implode(', ', $addedNames));
            $allRecipients = $conversation->activeParticipants()->pluck('user_id')->toArray();
            $this->chatService->safeBroadcast(new ConversationUpdated($conversation->id, 'members_added', ['added_ids' => $addedIds], $allRecipients));
        }

        return response()->json(['added_count' => count($addedIds)]);
    }

    /**
     * Remove a member from a group (Admin only).
     */
    public function removeMember(ChatConversation $conversation, User $member)
    {
        $user = Auth::user();
        if ($conversation->type !== 'group' || !$conversation->isAdmin($user->id)) {
            return response()->json(['message' => 'Only group administrators can remove members.'], 403);
        }

        if ($member->id === $user->id) {
            return response()->json(['message' => 'Use Leave Group to exit the group yourself.'], 422);
        }

        $participant = $conversation->activeParticipants()->where('user_id', $member->id)->first();
        if (!$participant) {
            return response()->json(['message' => 'User is not an active member.'], 404);
        }

        $participant->update(['left_at' => now()]);
        $this->createSystemMessage($conversation, $user->id, "{$user->name} removed {$member->name}");

        $this->chatService->notifyUser(
            $member->id,
            'chat_group_removed',
            "Removed from \"{$conversation->name}\"",
            "You were removed from the group {$conversation->name} by {$user->name}.",
            ['conversation_id' => $conversation->id]
        );

        $recipients = array_merge($conversation->activeParticipants()->pluck('user_id')->toArray(), [$member->id]);
        $this->chatService->safeBroadcast(new ConversationUpdated($conversation->id, 'member_removed', ['user_id' => $member->id], $recipients));

        return response()->json(['status' => 'removed']);
    }

    /**
     * Promote or demote a member's admin role (Admin only).
     */
    public function toggleMemberRole(ChatConversation $conversation, User $member)
    {
        $user = Auth::user();
        if ($conversation->type !== 'group' || !$conversation->isAdmin($user->id)) {
            return response()->json(['message' => 'Only group administrators can change member roles.'], 403);
        }

        $participant = $conversation->activeParticipants()->where('user_id', $member->id)->first();
        if (!$participant) {
            return response()->json(['message' => 'Member not found.'], 404);
        }

        $newRole = $participant->role === 'admin' ? 'member' : 'admin';
        $participant->update(['role' => $newRole]);

        $actionText = $newRole === 'admin' ? "made {$member->name} an admin" : "dismissed {$member->name} as admin";
        $this->createSystemMessage($conversation, $user->id, "{$user->name} {$actionText}");

        $recipients = $conversation->activeParticipants()->pluck('user_id')->toArray();
        $this->chatService->safeBroadcast(new ConversationUpdated($conversation->id, 'role_updated', ['user_id' => $member->id, 'role' => $newRole], $recipients));

        return response()->json(['role' => $newRole]);
    }

    /**
     * Leave a group.
     */
    public function leave(ChatConversation $conversation)
    {
        $user = Auth::user();
        if ($conversation->type !== 'group') {
            return response()->json(['message' => 'Cannot leave a private chat.'], 422);
        }

        $participant = $conversation->activeParticipants()->where('user_id', $user->id)->first();
        if (!$participant) {
            return response()->json(['message' => 'You are not in this group.'], 404);
        }

        $wasAdmin = $participant->role === 'admin';
        $participant->update(['left_at' => now()]);

        // If the last admin left, promote the oldest active member
        if ($wasAdmin && $conversation->activeParticipants()->where('role', 'admin')->count() === 0) {
            $nextAdmin = $conversation->activeParticipants()->orderBy('joined_at', 'asc')->first();
            if ($nextAdmin) {
                $nextAdmin->update(['role' => 'admin']);
            }
        }

        $this->createSystemMessage($conversation, $user->id, "{$user->name} left the group");

        $recipients = $conversation->activeParticipants()->pluck('user_id')->toArray();
        $this->chatService->safeBroadcast(new ConversationUpdated($conversation->id, 'member_left', ['user_id' => $user->id], $recipients));

        return response()->json(['status' => 'left']);
    }

    protected function createSystemMessage(ChatConversation $conversation, int $actorId, string $text): ChatMessage
    {
        $msg = ChatMessage::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $actorId,
            'message_type' => 'system',
            'message' => $text,
        ]);

        $conversation->update([
            'last_message_id' => $msg->id,
            'last_message_at' => $msg->created_at,
        ]);

        $activeCount = $conversation->activeParticipants()->count();
        $payload = $this->chatService->formatMessage($msg, $actorId, $activeCount);
        $recipients = $conversation->activeParticipants()->pluck('user_id')->toArray();
        $this->chatService->safeBroadcast(new MessageSent($conversation->id, $payload, $recipients));

        return $msg;
    }
}
