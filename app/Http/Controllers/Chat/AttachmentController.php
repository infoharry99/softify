<?php

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Models\ChatAttachment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class AttachmentController extends Controller
{
    /**
     * Authorize that current user is an active participant of the attachment's conversation.
     */
    protected function authorizeAttachment(ChatAttachment $attachment): void
    {
        $userId = Auth::id();
        $conversation = $attachment->conversation;

        if (!$conversation || !$conversation->hasActiveParticipant($userId)) {
            abort(403, 'Unauthorized access to attachment.');
        }

        if ($attachment->message && $attachment->message->deleted_for_everyone) {
            abort(404, 'Attachment no longer available.');
        }
    }

    /**
     * Stream attachment inline for preview (images, videos, audio, voice).
     */
    public function preview(ChatAttachment $attachment)
    {
        $this->authorizeAttachment($attachment);

        if (!Storage::disk('local')->exists($attachment->file_path)) {
            abort(404, 'File not found.');
        }

        $path = Storage::disk('local')->path($attachment->file_path);

        return response()->file($path, [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => 'inline; filename="' . addslashes($attachment->original_name) . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Stream thumbnail image inline.
     */
    public function thumbnail(ChatAttachment $attachment)
    {
        $this->authorizeAttachment($attachment);

        $pathToUse = ($attachment->thumbnail_path && Storage::disk('local')->exists($attachment->thumbnail_path))
            ? $attachment->thumbnail_path
            : $attachment->file_path;

        if (!Storage::disk('local')->exists($pathToUse)) {
            abort(404, 'Thumbnail not found.');
        }

        return response()->file(Storage::disk('local')->path($pathToUse), [
            'Content-Type' => $attachment->thumbnail_path ? 'image/jpeg' : $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Download attachment securely with original filename.
     */
    public function download(ChatAttachment $attachment)
    {
        $this->authorizeAttachment($attachment);

        if (!Storage::disk('local')->exists($attachment->file_path)) {
            abort(404, 'File not found.');
        }

        return Storage::disk('local')->download($attachment->file_path, $attachment->original_name);
    }
}
