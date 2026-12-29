<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatAttachment;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatReport;
use App\Models\ChatSystemSetting;
use App\Models\ChatUserStatus;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AdminChatController extends Controller
{
    /**
     * Display Admin Chat Management Dashboard (stats, users, groups, reports, settings).
     * Private conversation contents are NOT exposed.
     */
    public function index(Request $request)
    {
        $stats = [
            'total_conversations' => ChatConversation::count(),
            'total_groups' => ChatConversation::where('type', 'group')->count(),
            'messages_today' => ChatMessage::whereDate('created_at', today())->count(),
            'total_messages' => ChatMessage::count(),
            'online_users' => ChatUserStatus::where('is_online', true)
                ->where('last_seen_at', '>=', now()->subMinutes(2))
                ->count(),
            'pending_reports' => ChatReport::where('status', 'pending')->count(),
            'total_storage_mb' => round((ChatAttachment::sum('file_size') ?? 0) / 1048576, 2),
        ];

        $users = User::where('status', 'active')
            ->with('chatStatus')
            ->withCount(['chatConversations as group_count' => function ($q) {
                $q->where('type', 'group')->whereNull('chat_participants.left_at');
            }])
            ->orderBy('name')
            ->paginate(15, ['*'], 'users_page');

        $groups = ChatConversation::where('type', 'group')
            ->with(['creator:id,name', 'groupSettings'])
            ->withCount(['activeParticipants as members_count'])
            ->latest('last_message_at')
            ->paginate(10, ['*'], 'groups_page');

        $reports = ChatReport::with([
            'reporter:id,name,email',
            'reportedUser:id,name,email',
            'message:id,message,message_type,created_at',
            'reviewer:id,name',
        ])
            ->latest()
            ->paginate(10, ['*'], 'reports_page');

        $settings = ChatSystemSetting::pluck('value', 'key')->toArray();

        return view('admin.chat.index', compact('stats', 'users', 'groups', 'reports', 'settings'));
    }

    /**
     * Restrict or unrestrict a user's chat access.
     */
    public function toggleRestrictUser(Request $request, User $user)
    {
        $request->validate([
            'reason' => 'nullable|string|max:255',
        ]);

        $status = ChatUserStatus::firstOrNew(['user_id' => $user->id]);
        $status->is_chat_restricted = !$status->is_chat_restricted;
        $status->restriction_reason = $status->is_chat_restricted
            ? ($request->input('reason') ?: 'Restricted by administrator')
            : null;
        $status->save();

        $action = $status->is_chat_restricted ? 'Restricted Chat Access' : 'Restored Chat Access';
        ActivityLogger::log($action, "{$action} for {$user->name}", User::class, $user->id);

        return back()->with('success', "{$action} for {$user->name}.");
    }

    /**
     * Update a chat report status and admin notes.
     */
    public function updateReport(Request $request, ChatReport $report)
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,reviewed,resolved,dismissed',
            'admin_notes' => 'nullable|string|max:1000',
        ]);

        $report->update([
            'status' => $validated['status'],
            'admin_notes' => $validated['admin_notes'] ?? $report->admin_notes,
            'reviewed_by' => Auth::id(),
        ]);

        ActivityLogger::log('Chat Report Updated', "Report #{$report->id} marked as {$validated['status']}", ChatReport::class, $report->id);

        return back()->with('success', 'Report status updated successfully.');
    }

    /**
     * Update global chat attachment limits & rules.
     */
    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'max_image_size_mb' => 'required|integer|min:1|max:100',
            'max_video_size_mb' => 'required|integer|min:1|max:500',
            'max_document_size_mb' => 'required|integer|min:1|max:200',
            'max_audio_size_mb' => 'required|integer|min:1|max:100',
            'max_files_per_message' => 'required|integer|min:1|max:20',
            'delete_for_everyone_minutes' => 'required|integer|min:1|max:10080',
        ]);

        foreach ($validated as $key => $value) {
            ChatSystemSetting::setValue($key, $value);
        }

        ActivityLogger::log('Chat Settings Updated', 'Updated global chat attachment limits and policies');

        return back()->with('success', 'Chat system settings updated successfully.');
    }
}
