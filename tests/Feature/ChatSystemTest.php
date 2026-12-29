<?php

namespace Tests\Feature;

use App\Models\ChatAttachment;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ChatSystemTest extends TestCase
{
    use RefreshDatabase;

    protected function createActiveUser(string $name, string $email, ?string $roleSlug = null): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);

        if ($roleSlug) {
            $role = Role::firstOrCreate(
                ['slug' => $roleSlug],
                ['name' => ucfirst($roleSlug), 'status' => 'active']
            );
            $user->roles()->attach($role->id);
        }

        return $user;
    }

    public function test_unauthenticated_users_cannot_access_chat(): void
    {
        $this->get('/chat')->assertRedirect('/login');
        $this->getJson('/chat/conversations')->assertStatus(401);
    }

    public function test_private_chat_lifecycle_and_authorization(): void
    {
        $alice = $this->createActiveUser('Alice', 'alice@example.com');
        $bob = $this->createActiveUser('Bob', 'bob@example.com');
        $eve = $this->createActiveUser('Eve', 'eve@example.com');

        // Alice starts private chat with Bob
        $res = $this->actingAs($alice)->postJson('/chat/private/start', ['user_id' => $bob->id]);
        $res->assertStatus(201);
        $convId = $res->json('conversation.id');

        // Alice sends a message
        $msgRes = $this->actingAs($alice)->postJson("/chat/conversations/{$convId}/messages", [
            'message' => 'Hello Bob!',
        ]);
        $msgRes->assertStatus(201);
        $msgId = $msgRes->json('message.id');

        // Eve cannot view or send messages in Alice & Bob's chat
        $this->actingAs($eve)->getJson("/chat/conversations/{$convId}/messages")->assertStatus(403);
        $this->actingAs($eve)->postJson("/chat/conversations/{$convId}/messages", ['message' => 'Intruder'])->assertStatus(403);

        // Bob reads messages -> read receipt recorded
        $readRes = $this->actingAs($bob)->getJson("/chat/conversations/{$convId}/messages");
        $readRes->assertStatus(200);
        $this->assertCount(1, $readRes->json('messages'));

        // Alice edits her message
        $editRes = $this->actingAs($alice)->putJson("/chat/messages/{$msgId}", ['message' => 'Hello Bob (edited)!']);
        $editRes->assertStatus(200)->assertJsonPath('message.is_edited', true);

        // Bob reacts with emoji
        $reactRes = $this->actingAs($bob)->postJson("/chat/messages/{$msgId}/react", ['emoji' => '👍']);
        $reactRes->assertStatus(200);
        $this->assertEquals('👍', $reactRes->json('reactions.0.emoji'));

        // Bob replies to Alice's message
        $replyRes = $this->actingAs($bob)->postJson("/chat/conversations/{$convId}/messages", [
            'message' => 'Hi Alice!',
            'reply_to_message_id' => $msgId,
        ]);
        $replyRes->assertStatus(201)->assertJsonPath('message.reply_to.id', $msgId);

        // Alice deletes her message for everyone
        $delRes = $this->actingAs($alice)->deleteJson("/chat/messages/{$msgId}", ['scope' => 'everyone']);
        $delRes->assertStatus(200)->assertJsonPath('message.deleted_for_everyone', true);
    }

    public function test_group_creation_admin_only_messaging_and_member_management(): void
    {
        $admin = $this->createActiveUser('AdminUser', 'gadmin@example.com');
        $member = $this->createActiveUser('MemberUser', 'gmember@example.com');
        $outsider = $this->createActiveUser('Outsider', 'goutsider@example.com');

        // Create group with admin-only messaging enabled
        $res = $this->actingAs($admin)->postJson('/chat/groups', [
            'name' => 'Engineering Team',
            'description' => 'Core dev group',
            'member_ids' => [$member->id],
            'only_admins_can_send' => true,
        ]);
        $res->assertStatus(201);
        $convId = $res->json('conversation.id');

        // Regular member cannot send when only_admins_can_send is true
        $this->actingAs($member)->postJson("/chat/conversations/{$convId}/messages", [
            'message' => 'Can I post?',
        ])->assertStatus(403);

        // Admin can send
        $this->actingAs($admin)->postJson("/chat/conversations/{$convId}/messages", [
            'message' => 'Announcement from admin',
        ])->assertStatus(201);

        // Regular member cannot add members
        $this->actingAs($member)->postJson("/chat/groups/{$convId}/members", [
            'member_ids' => [$outsider->id],
        ])->assertStatus(403);

        // Admin adds outsider
        $this->actingAs($admin)->postJson("/chat/groups/{$convId}/members", [
            'member_ids' => [$outsider->id],
        ])->assertStatus(200)->assertJsonPath('added_count', 1);

        // Member leaves group
        $this->actingAs($member)->postJson("/chat/groups/{$convId}/leave")->assertStatus(200);
    }

    public function test_attachment_upload_validation_and_authorization(): void
    {
        Storage::fake('local');

        $alice = $this->createActiveUser('Alice2', 'alice2@example.com');
        $bob = $this->createActiveUser('Bob2', 'bob2@example.com');
        $eve = $this->createActiveUser('Eve2', 'eve2@example.com');

        $convRes = $this->actingAs($alice)->postJson('/chat/private/start', ['user_id' => $bob->id]);
        $convId = $convRes->json('conversation.id');

        // Dangerous file (.php) must be rejected
        $badFile = UploadedFile::fake()->create('exploit.php', 10, 'application/x-php');
        $this->actingAs($alice)->post("/chat/conversations/{$convId}/messages", [
            'files' => [$badFile],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // Valid PDF document upload
        $pdf = UploadedFile::fake()->create('report.pdf', 100, 'application/pdf');
        $uploadRes = $this->actingAs($alice)->post("/chat/conversations/{$convId}/messages", [
            'message' => 'Here is the PDF',
            'files' => [$pdf],
        ], ['Accept' => 'application/json']);
        $uploadRes->assertStatus(201);
        $attId = $uploadRes->json('message.attachments.0.id');

        // Bob (participant) can download; Eve (non-participant) gets 403
        $this->actingAs($bob)->get("/chat/attachments/{$attId}/download")->assertStatus(200);
        $this->actingAs($eve)->get("/chat/attachments/{$attId}/download")->assertStatus(403);
    }

    public function test_admin_chat_management_and_user_restriction(): void
    {
        $superAdmin = $this->createActiveUser('SuperAdmin', 'sa@example.com', 'super-admin');
        $staff = $this->createActiveUser('Staff', 'staff@example.com');
        $peer = $this->createActiveUser('Peer', 'peer@example.com');

        // Admin can view chat management dashboard
        $this->actingAs($superAdmin)->get('/admin/chat')->assertStatus(200);

        // Non-admin cannot view admin chat management
        $this->actingAs($staff)->get('/admin/chat')->assertStatus(403);

        // Admin restricts staff user
        $this->actingAs($superAdmin)->post("/admin/chat/users/{$staff->id}/restrict", [
            'reason' => 'Policy violation',
        ])->assertRedirect();

        // Restricted staff cannot send messages
        $convRes = $this->actingAs($peer)->postJson('/chat/private/start', ['user_id' => $staff->id]);
        $convId = $convRes->json('conversation.id');
        $this->actingAs($staff)->postJson("/chat/conversations/{$convId}/messages", [
            'message' => 'Blocked attempt',
        ])->assertStatus(403);

        // Admin updates attachment settings
        $this->actingAs($superAdmin)->post('/admin/chat/settings', [
            'max_image_size_mb' => 15,
            'max_video_size_mb' => 60,
            'max_document_size_mb' => 30,
            'max_audio_size_mb' => 20,
            'max_files_per_message' => 6,
            'delete_for_everyone_minutes' => 120,
        ])->assertRedirect();
    }
}
