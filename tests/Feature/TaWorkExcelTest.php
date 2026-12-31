<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TaWork;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TaWorkExcelTest extends TestCase
{
    use RefreshDatabase;

    protected function createUserWithRole(string $name, string $email, string $roleSlug): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);

        $role = Role::firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => ucwords(str_replace('-', ' ', $roleSlug)), 'status' => 'active']
        );
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_ta_excel_upload_listing_view_download_edit_and_delete(): void
    {
        Storage::fake('public');

        $taUser = $this->createUserWithRole('TA User', 'ta1@example.com', 'talent-acquisition');
        $otherTa = $this->createUserWithRole('Other TA', 'ta2@example.com', 'talent-acquisition');
        $superAdmin = $this->createUserWithRole('Super Admin', 'sa@example.com', 'super-admin');

        // 1. TA user can view listing & create page
        $this->actingAs($taUser)->get('/ta-excel')->assertStatus(200);
        $this->actingAs($taUser)->get('/ta-excel/create')->assertStatus(200);

        // 2. Upload Excel file + Google Sheet URL
        $excel = UploadedFile::fake()->create('requisitions.xlsx', 50, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $res = $this->actingAs($taUser)->post('/ta-excel', [
            'title' => 'TCS Java Hiring',
            'description' => 'Urgent backend positions',
            'file_url' => 'https://docs.google.com/spreadsheets/d/example123/edit',
            'excel_file' => $excel,
        ]);
        $res->assertRedirect('/ta-excel');

        $work = TaWork::first();
        $this->assertNotNull($work);
        $this->assertEquals('TCS Java Hiring', $work->title);

        // 3. Listing shows uploaded record
        $this->actingAs($taUser)->get('/ta-excel')->assertStatus(200)->assertSee('TCS Java Hiring');

        // 4. Show, stream, download work for owner and super-admin
        $this->actingAs($taUser)->get("/ta-excel/{$work->id}")->assertStatus(200);
        $this->actingAs($taUser)->get("/ta-excel/{$work->id}/download")->assertStatus(200);
        $this->actingAs($taUser)->get("/ta-excel/{$work->id}/stream")->assertStatus(200);
        $this->actingAs($superAdmin)->get('/ta-excel')->assertStatus(200)->assertSee('TCS Java Hiring');

        // 5. Other standard TA user cannot view someone else's upload
        $this->actingAs($otherTa)->get("/ta-excel/{$work->id}")->assertStatus(403);

        // 6. Edit & update
        $this->actingAs($taUser)->put("/ta-excel/{$work->id}", [
            'title' => 'TCS Java Hiring Updated',
            'description' => 'Updated notes',
            'file_url' => 'https://docs.google.com/spreadsheets/d/example123/edit',
        ])->assertRedirect('/ta-excel');
        $this->assertEquals('TCS Java Hiring Updated', $work->fresh()->title);

        // 7. Delete
        $this->actingAs($taUser)->delete("/ta-excel/{$work->id}")->assertRedirect('/ta-excel');
        $this->assertDatabaseCount('ta_works', 0);
    }
}
