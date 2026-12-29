<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\ChatAttachment;
use App\Models\ChatBlockedUser;
use App\Models\ChatConversation;
use App\Models\ChatConversationSetting;
use App\Models\ChatMessage;
use App\Models\ChatParticipant;
use App\Models\ChatSystemSetting;
use App\Models\ChatUserStatus;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ChatService
{
    /**
     * Safely broadcast an event without breaking the HTTP request if Reverb/Pusher is offline.
     */
    public function safeBroadcast(object $event): void
    {
        try {
            broadcast($event)->toOthers();
        } catch (\Throwable $e) {
            Log::warning('Chat broadcast failed: ' . $e->getMessage());
        }
    }

    /**
     * Check if user is restricted from chat by admin.
     */
    public function isUserRestricted(int $userId): bool
    {
        $status = ChatUserStatus::where('user_id', $userId)->first();
        return $status ? (bool) $status->is_chat_restricted : false;
    }

    /**
     * Check if a private conversation has a block between two users.
     */
    public function isBlockedBetween(int $userA, int $userB): bool
    {
        return ChatBlockedUser::where(function ($q) use ($userA, $userB) {
            $q->where('blocker_id', $userA)->where('blocked_id', $userB);
        })->orWhere(function ($q) use ($userA, $userB) {
            $q->where('blocker_id', $userB)->where('blocked_id', $userA);
        })->exists();
    }

    /**
     * Get upload limits from chat_system_settings.
     */
    public function getUploadLimits(): array
    {
        return [
            'max_image_mb' => (int) ChatSystemSetting::getValue('max_image_size_mb', 10),
            'max_video_mb' => (int) ChatSystemSetting::getValue('max_video_size_mb', 50),
            'max_document_mb' => (int) ChatSystemSetting::getValue('max_document_size_mb', 25),
            'max_audio_mb' => (int) ChatSystemSetting::getValue('max_audio_size_mb', 15),
            'max_files_per_message' => (int) ChatSystemSetting::getValue('max_files_per_message', 5),
            'delete_for_everyone_minutes' => (int) ChatSystemSetting::getValue('delete_for_everyone_minutes', 60),
        ];
    }

    /**
     * Format a single message for JSON API responses.
     */
    public function formatMessage(ChatMessage $message, int $currentUserId, int $activeParticipantCount = 2): array
    {
        $message->loadMissing([
            'sender:id,name,profile_photo,department,designation',
            'attachments',
            'reactions.user:id,name',
            'reads',
            'replyTo.sender:id,name',
            'replyTo.attachments',
            'forwardedFrom.sender:id,name',
        ]);

        // Compute delivery/read receipt status for sender's own messages
        $receiptStatus = 'sent';
        if ((int) $message->sender_id === $currentUserId && $message->message_type !== 'system') {
            $otherReads = $message->reads->where('user_id', '!=', $currentUserId);
            $requiredReaders = max(1, $activeParticipantCount - 1);
            $readCount = $otherReads->whereNotNull('read_at')->count();
            $deliveredCount = $otherReads->whereNotNull('delivered_at')->count();

            if ($readCount >= $requiredReaders) {
                $receiptStatus = 'read';
            } elseif ($readCount > 0 || $deliveredCount > 0) {
                $receiptStatus = 'delivered';
            }
        }

        // Group reactions by emoji
        $groupedReactions = [];
        foreach ($message->reactions as $reaction) {
            $emoji = $reaction->emoji;
            if (!isset($groupedReactions[$emoji])) {
                $groupedReactions[$emoji] = [
                    'emoji' => $emoji,
                    'count' => 0,
                    'user_ids' => [],
                    'users' => [],
                    'reacted_by_me' => false,
                ];
            }
            $groupedReactions[$emoji]['count']++;
            $groupedReactions[$emoji]['user_ids'][] = $reaction->user_id;
            $groupedReactions[$emoji]['users'][] = $reaction->user->name ?? 'User';
            if ((int) $reaction->user_id === $currentUserId) {
                $groupedReactions[$emoji]['reacted_by_me'] = true;
            }
        }

        // Format attachments
        $attachments = $message->deleted_for_everyone ? [] : $message->attachments->map(function (ChatAttachment $att) {
            return [
                'id' => $att->id,
                'original_name' => $att->original_name,
                'mime_type' => $att->mime_type,
                'file_size' => $att->file_size,
                'human_size' => $att->human_size,
                'attachment_type' => $att->attachment_type,
                'duration_seconds' => $att->duration_seconds,
                'preview_url' => route('chat.attachments.preview', $att->id),
                'thumbnail_url' => $att->thumbnail_path ? route('chat.attachments.thumbnail', $att->id) : null,
                'download_url' => route('chat.attachments.download', $att->id),
            ];
        })->values()->toArray();

        $replyData = null;
        if ($message->replyTo && !$message->deleted_for_everyone) {
            $replySnippet = $message->replyTo->deleted_for_everyone
                ? 'This message was deleted'
                : ($message->replyTo->message ?: ($message->replyTo->attachments->first()?->original_name ?? ucfirst($message->replyTo->message_type)));

            $replyData = [
                'id' => $message->replyTo->id,
                'sender_id' => $message->replyTo->sender_id,
                'sender_name' => $message->replyTo->sender->name ?? 'Unknown',
                'message_type' => $message->replyTo->message_type,
                'snippet' => mb_strimwidth((string) $replySnippet, 0, 90, '...'),
            ];
        }

        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'sender_id' => $message->sender_id,
            'sender' => [
                'id' => $message->sender->id ?? 0,
                'name' => $message->sender->name ?? 'Unknown',
                'avatar_url' => $message->sender && $message->sender->profile_photo
                    ? asset('storage/' . $message->sender->profile_photo)
                    : null,
                'initials' => $message->sender ? strtoupper(substr($message->sender->name, 0, 1)) : 'U',
            ],
            'message_type' => $message->message_type,
            'message' => $message->deleted_for_everyone ? null : $message->message,
            'is_edited' => (bool) $message->is_edited,
            'edited_at' => $message->edited_at?->toIso8601String(),
            'deleted_for_everyone' => (bool) $message->deleted_for_everyone,
            'is_forwarded' => (bool) $message->forwarded_from_message_id,
            'reply_to' => $replyData,
            'attachments' => $attachments,
            'reactions' => array_values($groupedReactions),
            'receipt_status' => $receiptStatus,
            'created_at' => $message->created_at->toIso8601String(),
            'time_formatted' => $message->created_at->format('h:i A'),
            'date_key' => $message->created_at->format('Y-m-d'),
            'date_label' => $this->formatDateLabel($message->created_at),
        ];
    }

    /**
     * Format date separator label (Today, Yesterday, or formatted date).
     */
    public function formatDateLabel($carbonDate): string
    {
        if ($carbonDate->isToday()) {
            return 'Today';
        }
        if ($carbonDate->isYesterday()) {
            return 'Yesterday';
        }
        return $carbonDate->format('d M Y');
    }

    /**
     * Format conversation summary for sidebar list.
     */
    public function formatConversationSummary(ChatConversation $conversation, int $currentUserId): array
    {
        $conversation->loadMissing([
            'activeParticipants.user.chatStatus',
            'lastMessage.sender:id,name',
            'lastMessage.attachments',
            'groupSettings',
        ]);

        $userSetting = ChatConversationSetting::where('conversation_id', $conversation->id)
            ->where('user_id', $currentUserId)
            ->first();

        $myParticipant = $conversation->participants->where('user_id', $currentUserId)->first();

        $otherUser = null;
        $isOnline = false;
        $lastSeenText = null;
        $isBlocked = false;
        $blockedByMe = false;

        if ($conversation->type === 'private') {
            $otherParticipant = $conversation->participants->where('user_id', '!=', $currentUserId)->first();
            $otherUser = $otherParticipant?->user;
            if ($otherUser) {
                $status = $otherUser->chatStatus;
                $isOnline = $status && $status->is_online && $status->last_seen_at && $status->last_seen_at->gt(now()->subMinutes(2));
                $lastSeenText = $isOnline
                    ? 'Online'
                    : ($status && $status->last_seen_at ? 'Last seen ' . $status->last_seen_at->diffForHumans() : 'Offline');

                $blockedByMe = ChatBlockedUser::where('blocker_id', $currentUserId)->where('blocked_id', $otherUser->id)->exists();
                $isBlocked = $blockedByMe || ChatBlockedUser::where('blocker_id', $otherUser->id)->where('blocked_id', $currentUserId)->exists();
            }
        }

        // Unread count
        $unreadQuery = ChatMessage::where('conversation_id', $conversation->id)
            ->where('sender_id', '!=', $currentUserId)
            ->where('deleted_for_everyone', false)
            ->whereDoesntHave('reads', function ($q) use ($currentUserId) {
                $q->where('user_id', $currentUserId)->whereNotNull('read_at');
            });

        if ($myParticipant && $myParticipant->cleared_at) {
            $unreadQuery->where('created_at', '>', $myParticipant->cleared_at);
        }
        $unreadCount = $unreadQuery->count();

        // Last message preview
        $lastMsg = $conversation->lastMessage;
        $lastPreview = 'No messages yet';
        $lastMsgTime = $conversation->last_message_at?->format('h:i A') ?? '';

        if ($lastMsg) {
            if ($myParticipant && $myParticipant->cleared_at && $lastMsg->created_at->lte($myParticipant->cleared_at)) {
                $lastPreview = 'Chat cleared';
            } elseif ($lastMsg->deleted_for_everyone) {
                $lastPreview = 'This message was deleted';
            } elseif ($lastMsg->isDeletedForUser($currentUserId)) {
                $lastPreview = 'Message deleted';
            } elseif ($lastMsg->message) {
                $prefix = ($conversation->type === 'group' && $lastMsg->message_type !== 'system')
                    ? (($lastMsg->sender_id === $currentUserId ? 'You' : ($lastMsg->sender->name ?? 'User')) . ': ')
                    : '';
                $lastPreview = $prefix . mb_strimwidth($lastMsg->message, 0, 45, '...');
            } elseif ($lastMsg->attachments->isNotEmpty()) {
                $attType = $lastMsg->attachments->first()->attachment_type;
                $icons = [
                    'image' => '📷 Photo',
                    'video' => '🎥 Video',
                    'audio' => '🎵 Audio',
                    'voice' => '🎤 Voice message',
                    'document' => '📄 Document',
                ];
                $lastPreview = $icons[$attType] ?? '📎 Attachment';
            }
        }

        $displayName = $conversation->type === 'group'
            ? ($conversation->name ?? 'Unnamed Group')
            : ($otherUser->name ?? 'Unknown User');

        $avatarUrl = null;
        if ($conversation->type === 'group' && $conversation->avatar) {
            $avatarUrl = asset('storage/' . $conversation->avatar);
        } elseif ($conversation->type === 'private' && $otherUser && $otherUser->profile_photo) {
            $avatarUrl = asset('storage/' . $otherUser->profile_photo);
        }

        return [
            'id' => $conversation->id,
            'type' => $conversation->type,
            'name' => $displayName,
            'description' => $conversation->description,
            'avatar_url' => $avatarUrl,
            'initials' => strtoupper(substr($displayName, 0, 1)),
            'other_user_id' => $otherUser?->id,
            'other_user_designation' => $otherUser?->designation ?? $otherUser?->department,
            'is_online' => $isOnline,
            'last_seen_text' => $lastSeenText,
            'is_blocked' => $isBlocked,
            'blocked_by_me' => $blockedByMe,
            'my_role' => $myParticipant?->role ?? 'member',
            'participant_count' => $conversation->activeParticipants->count(),
            'group_settings' => $conversation->groupSettings ? [
                'only_admins_can_send' => (bool) $conversation->groupSettings->only_admins_can_send,
                'only_admins_can_edit_info' => (bool) $conversation->groupSettings->only_admins_can_edit_info,
                'only_admins_can_add_members' => (bool) $conversation->groupSettings->only_admins_can_add_members,
            ] : null,
            'unread_count' => $unreadCount,
            'last_message_preview' => $lastPreview,
            'last_message_time' => $lastMsgTime,
            'last_message_at_iso' => $conversation->last_message_at?->toIso8601String(),
            'is_pinned' => (bool) ($userSetting?->is_pinned ?? false),
            'is_archived' => (bool) ($userSetting?->is_archived ?? false),
            'is_muted' => (bool) ($userSetting?->is_muted ?? false),
        ];
    }

    /**
     * Create an AppNotification for chat events (new message, reply, group invite, etc.).
     */
    public function notifyUser(int $userId, string $type, string $title, string $message, array $data = []): void
    {
        try {
            AppNotification::create([
                'user_id' => $userId,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'is_read' => false,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Chat AppNotification failed: ' . $e->getMessage());
        }
    }

    /**
     * Generate a thumbnail for an image file using GD if available.
     */
    public function createImageThumbnail(string $sourceFullPath, string $thumbRelativePath): ?string
    {
        if (!function_exists('imagecreatefromstring') || !file_exists($sourceFullPath)) {
            return null;
        }

        try {
            $raw = file_get_contents($sourceFullPath);
            $img = @imagecreatefromstring($raw);
            if (!$img) {
                return null;
            }

            $width = imagesx($img);
            $height = imagesy($img);
            $maxDim = 320;

            if ($width <= $maxDim && $height <= $maxDim) {
                imagedestroy($img);
                return null;
            }

            $ratio = min($maxDim / $width, $maxDim / $height);
            $newW = max(1, (int) round($width * $ratio));
            $newH = max(1, (int) round($height * $ratio));

            $thumb = imagecreatetruecolor($newW, $newH);
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
            imagecopyresampled($thumb, $img, 0, 0, 0, 0, $newW, $newH, $width, $height);

            $thumbFullPath = Storage::disk('local')->path($thumbRelativePath);
            $dir = dirname($thumbFullPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            imagejpeg($thumb, $thumbFullPath, 80);
            imagedestroy($img);
            imagedestroy($thumb);

            return $thumbRelativePath;
        } catch (\Throwable $e) {
            Log::warning('Thumbnail generation skipped: ' . $e->getMessage());
            return null;
        }
    }
}
