<?php

namespace App\Http\Controllers\Chat;

use App\Events\Chat\ConversationUpdated;
use App\Events\Chat\MessageReactionUpdated;
use App\Events\Chat\MessageReadReceipt;
use App\Events\Chat\MessageSent;
use App\Events\Chat\MessageUpdated;
use App\Events\Chat\UserPresenceUpdated;
use App\Events\Chat\UserTypingStatus;
use App\Http\Controllers\Controller;
use App\Models\ChatAttachment;
use App\Models\ChatBlockedUser;
use App\Models\ChatConversation;
use App\Models\ChatConversationSetting;
use App\Models\ChatMessage;
use App\Models\ChatMessageReaction;
use App\Models\ChatMessageRead;
use App\Models\ChatParticipant;
use App\Models\ChatReport;
use App\Models\ChatSystemSetting;
use App\Models\ChatUserStatus;
use App\Models\User;
use App\Services\ChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ChatController extends Controller
{
    protected ChatService $chatService;

    // Strict whitelist of safe MIME types & extensions
    protected array $allowedExtensions = [
        'image' => ['jpg', 'jpeg', 'png', 'webp'],
        'video' => ['mp4'],
        'audio' => ['mp3', 'wav', 'ogg', 'webm', 'm4a', 'aac'],
        'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'zip'],
    ];

    protected array $dangerousExtensions = [
        'php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'bat', 'cmd',
        'sh', 'bash', 'js', 'msi', 'vbs', 'ps1', 'cgi', 'pl', 'py', 'rb', 'jar', 'html', 'htm', 'svg',
    ];

    public function __construct(ChatService $chatService)
    {
        $this->chatService = $chatService;
    }

    /**
     * Render the WhatsApp-like Chat UI.
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        ChatUserStatus::updateOrCreate(
            ['user_id' => $user->id],
            ['is_online' => true, 'last_seen_at' => now()]
        );

        $limits = $this->chatService->getUploadLimits();
        $isRestricted = $this->chatService->isUserRestricted($user->id);
        $initialConversationId = $request->query('conversation');

        return view('chat.index', compact('user', 'limits', 'isRestricted', 'initialConversationId'));
    }

    /**
     * List user's conversations (pinned first, then recent).
     */
    public function conversations(Request $request)
    {
        $userId = Auth::id();
        $showArchived = $request->boolean('archived', false);
        $search = trim((string) $request->query('search', ''));

        $conversationIds = ChatParticipant::where('user_id', $userId)
            ->whereNull('left_at')
            ->pluck('conversation_id');

        $conversations = ChatConversation::whereIn('id', $conversationIds)
            ->with(['activeParticipants.user.chatStatus', 'lastMessage.sender:id,name', 'lastMessage.attachments', 'groupSettings'])
            ->get();

        $formatted = [];
        foreach ($conversations as $conv) {
            $setting = ChatConversationSetting::where('conversation_id', $conv->id)
                ->where('user_id', $userId)
                ->first();

            if ($setting && $setting->is_deleted) {
                continue;
            }

            $isArchived = (bool) ($setting?->is_archived ?? false);
            if ($isArchived !== $showArchived) {
                continue;
            }

            $summary = $this->chatService->formatConversationSummary($conv, $userId);

            if ($search !== '') {
                $haystack = strtolower($summary['name'] . ' ' . $summary['last_message_preview']);
                if (!str_contains($haystack, strtolower($search))) {
                    continue;
                }
            }

            $formatted[] = $summary;
        }

        // Sort: pinned first, then by last_message_at desc
        usort($formatted, function ($a, $b) {
            if ($a['is_pinned'] !== $b['is_pinned']) {
                return $b['is_pinned'] <=> $a['is_pinned'];
            }
            $timeA = $a['last_message_at_iso'] ?? '';
            $timeB = $b['last_message_at_iso'] ?? '';
            return strcmp($timeB, $timeA);
        });

        $totalUnread = array_sum(array_column($formatted, 'unread_count'));

        return response()->json([
            'conversations' => $formatted,
            'total_unread' => $totalUnread,
        ]);
    }

    /**
     * Search active registered users to start a chat or add to group.
     */
    public function searchUsers(Request $request)
    {
        $userId = Auth::id();
        $q = trim((string) $request->query('q', ''));

        $users = User::where('id', '!=', $userId)
            ->where('status', 'active')
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%")
                        ->orWhere('department', 'like', "%{$q}%")
                        ->orWhere('designation', 'like', "%{$q}%");
                });
            })
            ->with('chatStatus')
            ->orderBy('name')
            ->limit(40)
            ->get()
            ->map(function (User $u) {
                $status = $u->chatStatus;
                $isOnline = $status && $status->is_online && $status->last_seen_at && $status->last_seen_at->gt(now()->subMinutes(2));

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'department' => $u->department,
                    'designation' => $u->designation,
                    'avatar_url' => $u->profile_photo ? asset('storage/' . $u->profile_photo) : null,
                    'initials' => strtoupper(substr($u->name, 0, 1)),
                    'is_online' => $isOnline,
                    'last_seen_text' => $isOnline ? 'Online' : ($status && $status->last_seen_at ? 'Last seen ' . $status->last_seen_at->diffForHumans() : 'Offline'),
                ];
            });

        return response()->json(['users' => $users]);
    }

    /**
     * Start or retrieve a 1-on-1 private conversation with a target user.
     */
    public function startPrivate(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $currentUserId = Auth::id();
        $targetUserId = (int) $request->user_id;

        if ($currentUserId === $targetUserId) {
            return response()->json(['message' => 'Cannot start a conversation with yourself.'], 422);
        }

        // Find existing private conversation between these two users
        $existing = ChatConversation::where('type', 'private')
            ->whereHas('participants', fn($q) => $q->where('user_id', $currentUserId))
            ->whereHas('participants', fn($q) => $q->where('user_id', $targetUserId))
            ->first();

        if ($existing) {
            // Ensure neither participant is marked as deleted/left
            ChatParticipant::where('conversation_id', $existing->id)
                ->where('user_id', $currentUserId)
                ->update(['left_at' => null]);

            ChatConversationSetting::updateOrCreate(
                ['conversation_id' => $existing->id, 'user_id' => $currentUserId],
                ['is_deleted' => false]
            );

            return response()->json([
                'conversation' => $this->chatService->formatConversationSummary($existing, $currentUserId),
            ]);
        }

        $conversation = DB::transaction(function () use ($currentUserId, $targetUserId) {
            $conv = ChatConversation::create([
                'type' => 'private',
                'created_by' => $currentUserId,
                'last_message_at' => now(),
            ]);

            ChatParticipant::create([
                'conversation_id' => $conv->id,
                'user_id' => $currentUserId,
                'role' => 'member',
                'joined_at' => now(),
            ]);

            ChatParticipant::create([
                'conversation_id' => $conv->id,
                'user_id' => $targetUserId,
                'role' => 'member',
                'joined_at' => now(),
            ]);

            return $conv;
        });

        return response()->json([
            'conversation' => $this->chatService->formatConversationSummary($conversation, $currentUserId),
        ], 201);
    }

    /**
     * Fetch paginated messages for a conversation.
     */
    public function messages(Request $request, ChatConversation $conversation)
    {
        $userId = Auth::id();
        $participant = $conversation->activeParticipants()->where('user_id', $userId)->first();

        if (!$participant) {
            return response()->json(['message' => 'Unauthorized access to conversation.'], 403);
        }

        $beforeId = $request->query('before_id');
        $afterId = $request->query('after_id');
        $search = trim((string) $request->query('search', ''));
        $limit = min(50, max(10, (int) $request->query('limit', 30)));

        $query = ChatMessage::where('conversation_id', $conversation->id)
            ->with([
                'sender:id,name,profile_photo,department,designation',
                'attachments',
                'reactions.user:id,name',
                'reads',
                'replyTo.sender:id,name',
                'replyTo.attachments',
                'forwardedFrom.sender:id,name',
            ]);

        if ($participant->cleared_at) {
            $query->where('created_at', '>', $participant->cleared_at);
        }

        if ($beforeId) {
            $query->where('id', '<', (int) $beforeId);
        }

        if ($afterId) {
            $query->where('id', '>', (int) $afterId);
        }

        if ($search !== '') {
            $query->where('message', 'like', "%{$search}%")
                ->where('deleted_for_everyone', false);
        }

        if ($afterId) {
            $messages = $query->orderBy('id', 'asc')->limit($limit)->get();
            $hasMore = false;
        } else {
            $messages = $query->orderBy('id', 'desc')->limit($limit + 1)->get();
            $hasMore = $messages->count() > $limit;
            if ($hasMore) {
                $messages = $messages->take($limit);
            }
            $messages = $messages->reverse()->values();
        }

        // Filter out messages deleted for this user
        $messages = $messages->reject(fn(ChatMessage $m) => $m->isDeletedForUser($userId))->values();

        $activeCount = $conversation->activeParticipants()->count();

        // Mark fetched incoming messages as delivered & read
        $newlyReadIds = [];
        $now = now();
        foreach ($messages as $msg) {
            if ((int) $msg->sender_id !== $userId && $msg->message_type !== 'system') {
                $readRecord = ChatMessageRead::firstOrNew([
                    'message_id' => $msg->id,
                    'user_id' => $userId,
                ]);
                if (!$readRecord->read_at) {
                    $readRecord->delivered_at = $readRecord->delivered_at ?? $now;
                    $readRecord->read_at = $now;
                    $readRecord->save();
                    $newlyReadIds[] = $msg->id;
                }
            }
        }

        if (!empty($newlyReadIds)) {
            $this->chatService->safeBroadcast(new MessageReadReceipt($conversation->id, $userId, $newlyReadIds, 'read'));
        }

        $formattedMessages = $messages->map(fn(ChatMessage $m) => $this->chatService->formatMessage($m, $userId, $activeCount))->values();

        return response()->json([
            'conversation' => $this->chatService->formatConversationSummary($conversation, $userId),
            'messages' => $formattedMessages,
            'has_more' => $hasMore,
        ]);
    }

    /**
     * Send a text message and/or file attachments.
     */
    public function sendMessage(Request $request, ChatConversation $conversation)
    {
        $user = Auth::user();
        $userId = $user->id;

        if ($this->chatService->isUserRestricted($userId)) {
            return response()->json(['message' => 'Your chat access has been restricted by an administrator.'], 403);
        }

        $participant = $conversation->activeParticipants()->where('user_id', $userId)->first();
        if (!$participant) {
            return response()->json(['message' => 'You are not a member of this conversation.'], 403);
        }

        // Group admin-only messaging check
        if ($conversation->type === 'group') {
            $settings = $conversation->groupSettings;
            if ($settings && $settings->only_admins_can_send && $participant->role !== 'admin') {
                return response()->json(['message' => 'Only group administrators can send messages in this group.'], 403);
            }
        } else {
            // Check 1-on-1 block
            $other = $conversation->participants()->where('user_id', '!=', $userId)->first();
            if ($other && $this->chatService->isBlockedBetween($userId, $other->user_id)) {
                return response()->json(['message' => 'Cannot send message. User is blocked.'], 403);
            }
        }

        $limits = $this->chatService->getUploadLimits();
        $maxFiles = $limits['max_files_per_message'];

        $request->validate([
            'message' => 'nullable|string|max:5000',
            'reply_to_message_id' => 'nullable|integer|exists:chat_messages,id',
            'files' => "nullable|array|max:{$maxFiles}",
            'files.*' => 'file',
            'is_voice' => 'nullable|boolean',
            'duration_seconds' => 'nullable|integer|min:0|max:3600',
        ]);

        $text = trim((string) $request->input('message', ''));
        $files = $request->file('files', []);

        if ($text === '' && empty($files)) {
            return response()->json(['message' => 'Please enter a message or attach a file.'], 422);
        }

        // Validate reply_to belongs to the same conversation
        $replyToId = $request->input('reply_to_message_id');
        if ($replyToId) {
            $replyExists = ChatMessage::where('id', $replyToId)
                ->where('conversation_id', $conversation->id)
                ->exists();
            if (!$replyExists) {
                return response()->json(['message' => 'Invalid reply message reference.'], 422);
            }
        }

        // Validate all uploaded files before storing
        $validatedFiles = [];
        foreach ($files as $file) {
            $ext = strtolower($file->getClientOriginalExtension());
            $mime = strtolower((string) $file->getMimeType());
            $sizeBytes = (int) $file->getSize();

            if (in_array($ext, $this->dangerousExtensions, true)) {
                return response()->json(['message' => "File type .{$ext} is blocked for security reasons."], 422);
            }

            $attachmentType = $this->resolveAttachmentType($ext, $mime, $request->boolean('is_voice'));
            if (!$attachmentType) {
                return response()->json(['message' => "Unsupported file format: .{$ext}"], 422);
            }

            $maxMb = match ($attachmentType) {
                'image' => $limits['max_image_mb'],
                'video' => $limits['max_video_mb'],
                'audio', 'voice' => $limits['max_audio_mb'],
                default => $limits['max_document_mb'],
            };

            if ($sizeBytes > ($maxMb * 1024 * 1024)) {
                return response()->json(['message' => "File {$file->getClientOriginalName()} exceeds the {$maxMb} MB limit."], 422);
            }

            $validatedFiles[] = [
                'file' => $file,
                'type' => $attachmentType,
                'ext' => $ext,
                'mime' => $mime,
                'size' => $sizeBytes,
            ];
        }

        $messageType = 'text';
        if (!empty($validatedFiles)) {
            $messageType = $validatedFiles[0]['type'];
        }

        $createdMessage = DB::transaction(function () use ($conversation, $userId, $messageType, $text, $replyToId, $validatedFiles, $request) {
            $msg = ChatMessage::create([
                'conversation_id' => $conversation->id,
                'sender_id' => $userId,
                'message_type' => $messageType,
                'message' => $text !== '' ? $text : null,
                'reply_to_message_id' => $replyToId,
            ]);

            foreach ($validatedFiles as $item) {
                $file = $item['file'];
                $storedName = Str::uuid()->toString() . '.' . $item['ext'];
                $relativeDir = 'chat_attachments/' . $conversation->id;
                $filePath = $file->storeAs($relativeDir, $storedName, 'local');

                $thumbPath = null;
                if ($item['type'] === 'image') {
                    $fullPath = Storage::disk('local')->path($filePath);
                    $thumbCandidate = $relativeDir . '/thumbs/' . pathinfo($storedName, PATHINFO_FILENAME) . '_thumb.jpg';
                    $thumbPath = $this->chatService->createImageThumbnail($fullPath, $thumbCandidate);
                }

                ChatAttachment::create([
                    'message_id' => $msg->id,
                    'conversation_id' => $conversation->id,
                    'uploader_id' => $userId,
                    'file_name' => $storedName,
                    'original_name' => $file->getClientOriginalName(),
                    'file_path' => $filePath,
                    'thumbnail_path' => $thumbPath,
                    'mime_type' => $item['mime'],
                    'file_size' => $item['size'],
                    'attachment_type' => $item['type'],
                    'duration_seconds' => $request->input('duration_seconds'),
                ]);
            }

            $conversation->update([
                'last_message_id' => $msg->id,
                'last_message_at' => $msg->created_at,
            ]);

            // Restore conversation visibility if any participant had deleted it
            ChatConversationSetting::where('conversation_id', $conversation->id)
                ->where('is_deleted', true)
                ->update(['is_deleted' => false]);

            // Create delivery records for active recipients
            $recipientIds = $conversation->activeParticipants()
                ->where('user_id', '!=', $userId)
                ->pluck('user_id');

            foreach ($recipientIds as $rid) {
                ChatMessageRead::create([
                    'message_id' => $msg->id,
                    'user_id' => $rid,
                    'delivered_at' => now(),
                ]);
            }

            return $msg;
        });

        // Clear typing indicator
        ChatUserStatus::where('user_id', $userId)->update([
            'typing_in_conversation_id' => null,
            'typing_updated_at' => null,
        ]);

        $activeParticipants = $conversation->activeParticipants()->get();
        $activeCount = $activeParticipants->count();
        $payload = $this->chatService->formatMessage($createdMessage, $userId, $activeCount);

        $recipientIds = $activeParticipants->where('user_id', '!=', $userId)->pluck('user_id')->values()->toArray();
        $this->chatService->safeBroadcast(new MessageSent($conversation->id, $payload, $recipientIds));

        // Send AppNotifications to unmuted recipients
        $mutedUserIds = ChatConversationSetting::where('conversation_id', $conversation->id)
            ->where('is_muted', true)
            ->pluck('user_id')
            ->toArray();

        $replyTargetUserId = $createdMessage->replyTo?->sender_id;

        foreach ($recipientIds as $rid) {
            if (in_array($rid, $mutedUserIds)) {
                continue;
            }
            $isReplyToRecipient = $replyTargetUserId && (int) $replyTargetUserId === (int) $rid;
            $notifTitle = $isReplyToRecipient
                ? "{$user->name} replied to your message"
                : ($conversation->type === 'group' ? "{$user->name} in {$conversation->name}" : "New message from {$user->name}");
            $notifBody = $text !== '' ? mb_strimwidth($text, 0, 100, '...') : 'Sent an attachment';

            $this->chatService->notifyUser($rid, $isReplyToRecipient ? 'chat_reply' : 'chat_message', $notifTitle, $notifBody, [
                'conversation_id' => $conversation->id,
                'message_id' => $createdMessage->id,
            ]);
        }

        return response()->json(['message' => $payload], 201);
    }

    /**
     * Edit a sent text message.
     */
    public function editMessage(Request $request, ChatMessage $message)
    {
        $userId = Auth::id();
        if ((int) $message->sender_id !== $userId) {
            return response()->json(['message' => 'You can only edit your own messages.'], 403);
        }

        if ($message->deleted_for_everyone) {
            return response()->json(['message' => 'Deleted messages cannot be edited.'], 422);
        }

        $request->validate([
            'message' => 'required|string|max:5000',
        ]);

        $message->update([
            'message' => trim($request->input('message')),
            'is_edited' => true,
            'edited_at' => now(),
        ]);

        $activeCount = $message->conversation->activeParticipants()->count();
        $payload = $this->chatService->formatMessage($message->fresh(), $userId, $activeCount);

        $this->chatService->safeBroadcast(new MessageUpdated($message->conversation_id, $payload, 'edited'));

        return response()->json(['message' => $payload]);
    }

    /**
     * Delete a message for self or for everyone.
     */
    public function deleteMessage(Request $request, ChatMessage $message)
    {
        $userId = Auth::id();
        $scope = $request->input('scope', 'me'); // 'me' or 'everyone'

        $conversation = $message->conversation;
        if (!$conversation->hasActiveParticipant($userId)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        if ($scope === 'everyone') {
            $isGroupAdmin = $conversation->type === 'group' && $conversation->isAdmin($userId);
            if ((int) $message->sender_id !== $userId && !$isGroupAdmin) {
                return response()->json(['message' => 'You can only delete your own messages for everyone.'], 403);
            }

            $windowMinutes = (int) ChatSystemSetting::getValue('delete_for_everyone_minutes', 60);
            if ((int) $message->sender_id === $userId && !$isGroupAdmin && $message->created_at->lt(now()->subMinutes($windowMinutes))) {
                return response()->json(['message' => "Delete for everyone is only allowed within {$windowMinutes} minutes of sending."], 422);
            }

            $message->update([
                'deleted_for_everyone' => true,
                'message' => null,
            ]);

            $activeCount = $conversation->activeParticipants()->count();
            $payload = $this->chatService->formatMessage($message->fresh(), $userId, $activeCount);
            $this->chatService->safeBroadcast(new MessageUpdated($conversation->id, $payload, 'deleted_for_everyone'));

            return response()->json(['message' => $payload]);
        }

        // Delete for me
        $deletedFor = $message->deleted_for_users ?? [];
        if (!in_array($userId, $deletedFor)) {
            $deletedFor[] = $userId;
            $message->update(['deleted_for_users' => $deletedFor]);
        }

        return response()->json(['status' => 'deleted_for_me', 'message_id' => $message->id]);
    }

    /**
     * Forward a message to one or more conversations or users.
     */
    public function forwardMessage(Request $request, ChatMessage $message)
    {
        $userId = Auth::id();
        if (!$message->conversation->hasActiveParticipant($userId) || $message->deleted_for_everyone) {
            return response()->json(['message' => 'Cannot forward this message.'], 403);
        }

        $request->validate([
            'conversation_ids' => 'nullable|array',
            'conversation_ids.*' => 'integer|exists:chat_conversations,id',
            'user_ids' => 'nullable|array',
            'user_ids.*' => 'integer|exists:users,id',
        ]);

        $targetConvIds = collect($request->input('conversation_ids', []))->map(fn($id) => (int) $id);

        // Also resolve any selected user_ids into private conversations
        foreach ($request->input('user_ids', []) as $targetUserId) {
            $targetUserId = (int) $targetUserId;
            if ($targetUserId === $userId) {
                continue;
            }
            $privateConv = ChatConversation::where('type', 'private')
                ->whereHas('participants', fn($q) => $q->where('user_id', $userId))
                ->whereHas('participants', fn($q) => $q->where('user_id', $targetUserId))
                ->first();

            if (!$privateConv) {
                $privateConv = ChatConversation::create([
                    'type' => 'private',
                    'created_by' => $userId,
                    'last_message_at' => now(),
                ]);
                ChatParticipant::create(['conversation_id' => $privateConv->id, 'user_id' => $userId, 'role' => 'member', 'joined_at' => now()]);
                ChatParticipant::create(['conversation_id' => $privateConv->id, 'user_id' => $targetUserId, 'role' => 'member', 'joined_at' => now()]);
            }
            $targetConvIds->push($privateConv->id);
        }

        $targetConvIds = $targetConvIds->unique()->values();
        if ($targetConvIds->isEmpty()) {
            return response()->json(['message' => 'Select at least one recipient or group.'], 422);
        }

        $message->loadMissing('attachments');
        $forwardedCount = 0;

        foreach ($targetConvIds as $convId) {
            $conv = ChatConversation::find($convId);
            if (!$conv || !$conv->hasActiveParticipant($userId)) {
                continue;
            }

            if ($conv->type === 'group' && $conv->groupSettings?->only_admins_can_send && !$conv->isAdmin($userId)) {
                continue;
            }

            $newMsg = DB::transaction(function () use ($conv, $userId, $message) {
                $m = ChatMessage::create([
                    'conversation_id' => $conv->id,
                    'sender_id' => $userId,
                    'message_type' => $message->message_type,
                    'message' => $message->message,
                    'forwarded_from_message_id' => $message->id,
                ]);

                foreach ($message->attachments as $att) {
                    ChatAttachment::create([
                        'message_id' => $m->id,
                        'conversation_id' => $conv->id,
                        'uploader_id' => $userId,
                        'file_name' => $att->file_name,
                        'original_name' => $att->original_name,
                        'file_path' => $att->file_path,
                        'thumbnail_path' => $att->thumbnail_path,
                        'mime_type' => $att->mime_type,
                        'file_size' => $att->file_size,
                        'attachment_type' => $att->attachment_type,
                        'duration_seconds' => $att->duration_seconds,
                    ]);
                }

                $conv->update([
                    'last_message_id' => $m->id,
                    'last_message_at' => $m->created_at,
                ]);

                return $m;
            });

            $activeParticipants = $conv->activeParticipants()->get();
            $payload = $this->chatService->formatMessage($newMsg, $userId, $activeParticipants->count());
            $recipientIds = $activeParticipants->where('user_id', '!=', $userId)->pluck('user_id')->toArray();
            $this->chatService->safeBroadcast(new MessageSent($conv->id, $payload, $recipientIds));
            $forwardedCount++;
        }

        return response()->json(['forwarded_count' => $forwardedCount]);
    }

    /**
     * Toggle emoji reaction on a message.
     */
    public function reactMessage(Request $request, ChatMessage $message)
    {
        $userId = Auth::id();
        if (!$message->conversation->hasActiveParticipant($userId)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $request->validate([
            'emoji' => 'required|string|max:16',
        ]);

        $emoji = $request->input('emoji');
        $existing = ChatMessageReaction::where('message_id', $message->id)
            ->where('user_id', $userId)
            ->where('emoji', $emoji)
            ->first();

        if ($existing) {
            $existing->delete();
        } else {
            ChatMessageReaction::create([
                'message_id' => $message->id,
                'user_id' => $userId,
                'emoji' => $emoji,
            ]);
        }

        $activeCount = $message->conversation->activeParticipants()->count();
        $formatted = $this->chatService->formatMessage($message->fresh(), $userId, $activeCount);

        $this->chatService->safeBroadcast(new MessageReactionUpdated($message->conversation_id, $message->id, $formatted['reactions']));

        return response()->json(['reactions' => $formatted['reactions']]);
    }

    /**
     * Mark messages in a conversation as read.
     */
    public function markRead(ChatConversation $conversation)
    {
        $userId = Auth::id();
        if (!$conversation->hasActiveParticipant($userId)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $unreadIds = ChatMessage::where('conversation_id', $conversation->id)
            ->where('sender_id', '!=', $userId)
            ->where('deleted_for_everyone', false)
            ->whereDoesntHave('reads', fn($q) => $q->where('user_id', $userId)->whereNotNull('read_at'))
            ->pluck('id')
            ->toArray();

        $now = now();
        foreach ($unreadIds as $msgId) {
            ChatMessageRead::updateOrCreate(
                ['message_id' => $msgId, 'user_id' => $userId],
                ['delivered_at' => $now, 'read_at' => $now]
            );
        }

        if (!empty($unreadIds)) {
            $this->chatService->safeBroadcast(new MessageReadReceipt($conversation->id, $userId, $unreadIds, 'read'));
        }

        return response()->json(['read_count' => count($unreadIds)]);
    }

    /**
     * Update typing indicator in a conversation.
     */
    public function typing(Request $request, ChatConversation $conversation)
    {
        $user = Auth::user();
        if (!$conversation->hasActiveParticipant($user->id)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $isTyping = $request->boolean('is_typing', true);

        ChatUserStatus::updateOrCreate(
            ['user_id' => $user->id],
            [
                'is_online' => true,
                'last_seen_at' => now(),
                'typing_in_conversation_id' => $isTyping ? $conversation->id : null,
                'typing_updated_at' => $isTyping ? now() : null,
            ]
        );

        $this->chatService->safeBroadcast(new UserTypingStatus($conversation->id, $user->id, $user->name, $isTyping));

        return response()->json(['status' => 'ok']);
    }

    /**
     * Presence heartbeat & polling fallback for real-time updates.
     */
    public function heartbeat(Request $request)
    {
        $userId = Auth::id();
        $activeConvId = $request->query('conversation_id');

        ChatUserStatus::updateOrCreate(
            ['user_id' => $userId],
            ['is_online' => true, 'last_seen_at' => now()]
        );

        $typingUsers = [];
        if ($activeConvId) {
            $conv = ChatConversation::find($activeConvId);
            if ($conv && $conv->hasActiveParticipant($userId)) {
                $typingUsers = ChatUserStatus::where('typing_in_conversation_id', $conv->id)
                    ->where('user_id', '!=', $userId)
                    ->where('typing_updated_at', '>=', now()->subSeconds(5))
                    ->with('user:id,name')
                    ->get()
                    ->map(fn($s) => ['id' => $s->user_id, 'name' => $s->user->name ?? 'Someone'])
                    ->values()
                    ->toArray();
            }
        }

        return response()->json([
            'status' => 'online',
            'typing_users' => $typingUsers,
        ]);
    }

    public function togglePin(ChatConversation $conversation)
    {
        $userId = Auth::id();
        if (!$conversation->hasActiveParticipant($userId)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $setting = ChatConversationSetting::firstOrNew(['conversation_id' => $conversation->id, 'user_id' => $userId]);
        $setting->is_pinned = !$setting->is_pinned;
        $setting->pinned_at = $setting->is_pinned ? now() : null;
        $setting->save();

        return response()->json(['is_pinned' => $setting->is_pinned]);
    }

    public function toggleArchive(ChatConversation $conversation)
    {
        $userId = Auth::id();
        if (!$conversation->hasActiveParticipant($userId)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $setting = ChatConversationSetting::firstOrNew(['conversation_id' => $conversation->id, 'user_id' => $userId]);
        $setting->is_archived = !$setting->is_archived;
        $setting->save();

        return response()->json(['is_archived' => $setting->is_archived]);
    }

    public function toggleMute(ChatConversation $conversation)
    {
        $userId = Auth::id();
        if (!$conversation->hasActiveParticipant($userId)) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $setting = ChatConversationSetting::firstOrNew(['conversation_id' => $conversation->id, 'user_id' => $userId]);
        $setting->is_muted = !$setting->is_muted;
        $setting->save();

        return response()->json(['is_muted' => $setting->is_muted]);
    }

    public function clearChat(ChatConversation $conversation)
    {
        $userId = Auth::id();
        $participant = $conversation->activeParticipants()->where('user_id', $userId)->first();
        if (!$participant) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $participant->update(['cleared_at' => now()]);

        return response()->json(['status' => 'cleared']);
    }

    public function deleteConversation(ChatConversation $conversation)
    {
        $userId = Auth::id();
        $participant = $conversation->activeParticipants()->where('user_id', $userId)->first();
        if (!$participant) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $participant->update(['cleared_at' => now()]);
        ChatConversationSetting::updateOrCreate(
            ['conversation_id' => $conversation->id, 'user_id' => $userId],
            ['is_deleted' => true, 'is_pinned' => false]
        );

        return response()->json(['status' => 'deleted']);
    }

    public function blockUser(Request $request)
    {
        $request->validate(['user_id' => 'required|integer|exists:users,id']);
        $currentUserId = Auth::id();
        $targetId = (int) $request->user_id;

        if ($currentUserId === $targetId) {
            return response()->json(['message' => 'Cannot block yourself.'], 422);
        }

        ChatBlockedUser::firstOrCreate([
            'blocker_id' => $currentUserId,
            'blocked_id' => $targetId,
        ], ['reason' => $request->input('reason')]);

        return response()->json(['is_blocked' => true]);
    }

    public function unblockUser(Request $request)
    {
        $request->validate(['user_id' => 'required|integer|exists:users,id']);
        ChatBlockedUser::where('blocker_id', Auth::id())
            ->where('blocked_id', (int) $request->user_id)
            ->delete();

        return response()->json(['is_blocked' => false]);
    }

    /**
     * Media, documents, and shared links gallery for a conversation.
     */
    public function mediaGallery(ChatConversation $conversation)
    {
        $userId = Auth::id();
        $participant = $conversation->activeParticipants()->where('user_id', $userId)->first();
        if (!$participant) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $attachmentsQuery = ChatAttachment::where('conversation_id', $conversation->id)
            ->whereHas('message', function ($q) use ($participant) {
                $q->where('deleted_for_everyone', false);
                if ($participant->cleared_at) {
                    $q->where('created_at', '>', $participant->cleared_at);
                }
            })
            ->latest()
            ->limit(100)
            ->get();

        $media = $attachmentsQuery->whereIn('attachment_type', ['image', 'video'])->map(fn(ChatAttachment $a) => [
            'id' => $a->id,
            'type' => $a->attachment_type,
            'original_name' => $a->original_name,
            'human_size' => $a->human_size,
            'preview_url' => route('chat.attachments.preview', $a->id),
            'thumbnail_url' => $a->thumbnail_path ? route('chat.attachments.thumbnail', $a->id) : null,
            'download_url' => route('chat.attachments.download', $a->id),
            'created_at' => $a->created_at->format('d M Y'),
        ])->values();

        $documents = $attachmentsQuery->whereIn('attachment_type', ['document', 'audio', 'voice'])->map(fn(ChatAttachment $a) => [
            'id' => $a->id,
            'type' => $a->attachment_type,
            'original_name' => $a->original_name,
            'human_size' => $a->human_size,
            'download_url' => route('chat.attachments.download', $a->id),
            'created_at' => $a->created_at->format('d M Y'),
        ])->values();

        $linkMessages = ChatMessage::where('conversation_id', $conversation->id)
            ->where('deleted_for_everyone', false)
            ->when($participant->cleared_at, fn($q) => $q->where('created_at', '>', $participant->cleared_at))
            ->where(function ($q) {
                $q->where('message', 'like', '%http://%')->orWhere('message', 'like', '%https://%');
            })
            ->latest()
            ->limit(50)
            ->get();

        $links = [];
        foreach ($linkMessages as $m) {
            if ($m->isDeletedForUser($userId)) {
                continue;
            }
            preg_match_all('/https?:\/\/[^\s<>"\']+/i', (string) $m->message, $matches);
            foreach ($matches[0] ?? [] as $url) {
                $links[] = [
                    'url' => $url,
                    'message_id' => $m->id,
                    'created_at' => $m->created_at->format('d M Y'),
                ];
            }
        }

        return response()->json([
            'media' => $media,
            'documents' => $documents,
            'links' => $links,
        ]);
    }

    /**
     * Report a user or message to Admin moderation.
     */
    public function reportContent(Request $request)
    {
        $request->validate([
            'reason' => 'required|string|max:255',
            'details' => 'nullable|string|max:2000',
            'reported_user_id' => 'nullable|integer|exists:users,id',
            'message_id' => 'nullable|integer|exists:chat_messages,id',
            'conversation_id' => 'nullable|integer|exists:chat_conversations,id',
        ]);

        ChatReport::create([
            'reporter_id' => Auth::id(),
            'reported_user_id' => $request->input('reported_user_id'),
            'message_id' => $request->input('message_id'),
            'conversation_id' => $request->input('conversation_id'),
            'reason' => $request->input('reason'),
            'details' => $request->input('details'),
            'status' => 'pending',
        ]);

        return response()->json(['status' => 'reported', 'message' => 'Report submitted to administrators.']);
    }

    /**
     * Resolve attachment type from extension and MIME type.
     */
    protected function resolveAttachmentType(string $ext, string $mime, bool $isVoice = false): ?string
    {
        if (in_array($ext, $this->allowedExtensions['image'], true) && str_starts_with($mime, 'image/')) {
            return 'image';
        }
        if (in_array($ext, $this->allowedExtensions['video'], true) && str_starts_with($mime, 'video/')) {
            return 'video';
        }
        if (in_array($ext, $this->allowedExtensions['audio'], true)) {
            return $isVoice ? 'voice' : 'audio';
        }
        if (in_array($ext, $this->allowedExtensions['document'], true)) {
            return 'document';
        }

        return null;
    }
}
