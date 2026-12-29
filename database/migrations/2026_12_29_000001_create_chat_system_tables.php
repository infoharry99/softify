<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. chat_conversations
        Schema::create('chat_conversations', function (Blueprint $table) {
            $table->id();
            $table->enum('type', ['private', 'group'])->default('private');
            $table->string('name', 150)->nullable();
            $table->text('description')->nullable();
            $table->string('avatar', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null');
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['type', 'last_message_at']);
        });

        // 2. chat_participants
        Schema::create('chat_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->enum('role', ['admin', 'member'])->default('member');
            $table->timestamp('joined_at')->useCurrent();
            $table->timestamp('left_at')->nullable();
            $table->unsignedBigInteger('last_read_message_id')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id']);
            $table->index(['user_id', 'left_at']);
        });

        // 3. chat_messages
        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->onDelete('cascade');
            $table->foreignId('sender_id')->constrained('users')->onDelete('cascade');
            $table->enum('message_type', ['text', 'image', 'video', 'audio', 'voice', 'document', 'system'])->default('text');
            $table->text('message')->nullable();
            $table->unsignedBigInteger('reply_to_message_id')->nullable();
            $table->unsignedBigInteger('forwarded_from_message_id')->nullable();
            $table->boolean('is_edited')->default(false);
            $table->timestamp('edited_at')->nullable();
            $table->boolean('deleted_for_everyone')->default(false);
            $table->json('deleted_for_users')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['conversation_id', 'created_at']);
            $table->index('sender_id');
            $table->foreign('reply_to_message_id')->references('id')->onDelete('set null')->on('chat_messages');
            $table->foreign('forwarded_from_message_id')->references('id')->onDelete('set null')->on('chat_messages');
        });

        // 4. chat_attachments
        Schema::create('chat_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('chat_messages')->onDelete('cascade');
            $table->foreignId('conversation_id')->constrained('chat_conversations')->onDelete('cascade');
            $table->foreignId('uploader_id')->constrained('users')->onDelete('cascade');
            $table->string('file_name', 255);
            $table->string('original_name', 255);
            $table->string('file_path', 500);
            $table->string('thumbnail_path', 500)->nullable();
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->enum('attachment_type', ['image', 'video', 'audio', 'voice', 'document'])->default('document');
            $table->integer('duration_seconds')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'attachment_type']);
            $table->index('message_id');
        });

        // 5. chat_message_reads
        Schema::create('chat_message_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('chat_messages')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['message_id', 'user_id']);
            $table->index(['user_id', 'read_at']);
        });

        // 6. chat_message_reactions
        Schema::create('chat_message_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('chat_messages')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('emoji', 32);
            $table->timestamps();

            $table->unique(['message_id', 'user_id', 'emoji']);
        });

        // 7. chat_user_status
        Schema::create('chat_user_status', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->onDelete('cascade');
            $table->boolean('is_online')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedBigInteger('typing_in_conversation_id')->nullable();
            $table->timestamp('typing_updated_at')->nullable();
            $table->boolean('is_chat_restricted')->default(false);
            $table->string('restriction_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['is_online', 'last_seen_at']);
        });

        // 8. chat_group_settings
        Schema::create('chat_group_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->unique()->constrained('chat_conversations')->onDelete('cascade');
            $table->boolean('only_admins_can_send')->default(false);
            $table->boolean('only_admins_can_edit_info')->default(true);
            $table->boolean('only_admins_can_add_members')->default(true);
            $table->timestamps();
        });

        // 9. chat_conversation_settings
        Schema::create('chat_conversation_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->boolean('is_pinned')->default(false);
            $table->timestamp('pinned_at')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->boolean('is_muted')->default(false);
            $table->timestamp('muted_until')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id']);
            $table->index(['user_id', 'is_archived', 'is_pinned']);
        });

        // 10. chat_blocked_users
        Schema::create('chat_blocked_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blocker_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('blocked_id')->constrained('users')->onDelete('cascade');
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['blocker_id', 'blocked_id']);
        });

        // 11. chat_reports (Admin moderation)
        Schema::create('chat_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('reported_user_id')->nullable()->constrained('users')->onDelete('set null');
            $table->foreignId('message_id')->nullable()->constrained('chat_messages')->onDelete('set null');
            $table->foreignId('conversation_id')->nullable()->constrained('chat_conversations')->onDelete('set null');
            $table->string('reason', 255);
            $table->text('details')->nullable();
            $table->enum('status', ['pending', 'reviewed', 'resolved', 'dismissed'])->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->onDelete('set null');
            $table->text('admin_notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        // 12. chat_system_settings (Admin configurable limits)
        Schema::create('chat_system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->text('value')->nullable();
            $table->string('description', 255)->nullable();
            $table->timestamps();
        });

        // Seed default chat system settings
        $now = now();
        DB::table('chat_system_settings')->insert([
            [
                'key' => 'max_image_size_mb',
                'value' => '10',
                'description' => 'Maximum image upload size in MB',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'max_video_size_mb',
                'value' => '50',
                'description' => 'Maximum video upload size in MB',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'max_document_size_mb',
                'value' => '25',
                'description' => 'Maximum document upload size in MB',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'max_audio_size_mb',
                'value' => '15',
                'description' => 'Maximum audio/voice upload size in MB',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'max_files_per_message',
                'value' => '5',
                'description' => 'Maximum number of files per message',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'delete_for_everyone_minutes',
                'value' => '60',
                'description' => 'Time window in minutes allowed to delete a message for everyone',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('chat_system_settings');
        Schema::dropIfExists('chat_reports');
        Schema::dropIfExists('chat_blocked_users');
        Schema::dropIfExists('chat_conversation_settings');
        Schema::dropIfExists('chat_group_settings');
        Schema::dropIfExists('chat_user_status');
        Schema::dropIfExists('chat_message_reactions');
        Schema::dropIfExists('chat_message_reads');
        Schema::dropIfExists('chat_attachments');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_participants');
        Schema::dropIfExists('chat_conversations');
    }
};
