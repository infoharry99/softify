<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceAutoExpireTest extends TestCase
{
    use RefreshDatabase;

    protected function createEmployeeUser(string $name, string $email, ?string $roleSlug = null): array
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);

        if ($roleSlug) {
            $role = Role::firstOrCreate(['slug' => $roleSlug], ['name' => ucfirst($roleSlug), 'status' => 'active']);
            $user->roles()->attach($role->id);
        }

        $employee = Employee::create([
            'user_id' => $user->id,
            'employee_code' => 'EMP-' . str_pad($user->id, 4, '0', STR_PAD_LEFT),
        ]);

        return [$user, $employee];
    }

    public function test_auto_expire_on_tab_switch_ends_active_session(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 11, 0, 0, 'Asia/Kolkata'));
        AttendanceSetting::current()->update([
            'office_start_time' => '10:00',
            'office_end_time' => '19:00',
            'auto_expire_on_tab_switch' => true,
            'auto_end_at_office_close' => true,
        ]);

        [$user, $employee] = $this->createEmployeeUser('Staff1', 'staff1@example.com');

        $loginRes = AttendanceService::recordLogin($employee);
        $this->assertTrue($loginRes['success']);
        $this->assertEquals('Active', AttendanceSession::where('employee_id', $employee->id)->first()->status);

        // Simulate tab switch / site exit beacon
        $res = $this->actingAs($user)->postJson('/employee/attendance/auto-expire');
        $res->assertStatus(200)->assertJsonPath('expired', true);

        $session = AttendanceSession::where('employee_id', $employee->id)->first();
        $this->assertEquals('Auto Closed', $session->status);
        $this->assertNotNull($session->logout_at);

        Carbon::setTestNow();
    }

    public function test_super_admin_office_end_time_closes_all_active_sessions(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 10, 30, 0, 'Asia/Kolkata'));
        AttendanceSetting::current()->update([
            'office_start_time' => '10:00',
            'office_end_time' => '19:00',
            'auto_expire_on_tab_switch' => true,
            'auto_end_at_office_close' => true,
        ]);

        [$superAdmin] = $this->createEmployeeUser('SA', 'sa@example.com', 'super-admin');
        [$empUser1, $emp1] = $this->createEmployeeUser('Emp1', 'emp1@example.com');
        [$empUser2, $emp2] = $this->createEmployeeUser('Emp2', 'emp2@example.com');

        AttendanceService::recordLogin($emp1);
        AttendanceService::recordLogin($emp2);

        $this->assertEquals(2, AttendanceSession::where('status', 'Active')->count());

        // Advance time past 7:00 PM (19:00)
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 19, 5, 0, 'Asia/Kolkata'));

        $closed = AttendanceService::autoCloseExpiredOfficeSessions();
        $this->assertEquals(2, $closed);
        $this->assertEquals(0, AttendanceSession::where('status', 'Active')->count());
        $this->assertEquals(2, AttendanceSession::where('status', 'Auto Closed')->count());

        // Cannot clock in after office hours ended
        $lateClockIn = AttendanceService::recordLogin($emp1);
        $this->assertFalse($lateClockIn['success']);

        // Super Admin can update office hours, non-super-admin cannot
        $this->actingAs($empUser1)->post('/admin/attendance/office-settings', [
            'office_start_time' => '09:00',
            'office_end_time' => '18:00',
        ])->assertStatus(403);

        $this->actingAs($superAdmin)->post('/admin/attendance/office-settings', [
            'office_start_time' => '10:00',
            'office_end_time' => '20:00',
            'auto_expire_on_tab_switch' => '1',
            'auto_end_at_office_close' => '1',
        ])->assertRedirect();

        $this->assertEquals('20:00', AttendanceSetting::current()->office_end_time);

        Carbon::setTestNow();
    }

    public function test_summarize_sessions_calculates_ended_count_and_closed_duration(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 10, 0, 0, 'Asia/Kolkata'));
        AttendanceSetting::current()->update([
            'office_start_time' => '10:00',
            'office_end_time' => '19:00',
            'auto_end_at_office_close' => true,
        ]);

        [$user, $employee] = $this->createEmployeeUser('LogUser', 'loguser@example.com');

        // Session 1: 10:00 to 10:20 (20 mins)
        AttendanceService::recordLogin($employee);
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 10, 20, 0, 'Asia/Kolkata'));
        AttendanceService::recordLogout($employee, 'Auto Closed');

        // Closed for 15 mins -> Resume Session 2 at 10:35 to 11:00 (25 mins)
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 10, 35, 0, 'Asia/Kolkata'));
        AttendanceService::recordLogin($employee);
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 11, 0, 0, 'Asia/Kolkata'));
        AttendanceService::recordLogout($employee, 'Logged Out');

        $sessions = AttendanceSession::where('employee_id', $employee->id)->orderBy('login_at', 'asc')->get();
        $summary = AttendanceService::summarizeSessions($sessions);

        $this->assertEquals(2, $summary['total_sessions']);
        $this->assertEquals(2, $summary['ended_count']);
        $this->assertEquals(1, $summary['auto_closed_count']);
        $this->assertEquals(15, $summary['total_inactive_minutes']);
        $this->assertEquals(15, $summary['items'][1]['gap_before_minutes']);

        // Dashboard and Attendance logbook render cleanly
        $this->actingAs($user)->get('/employee/dashboard')->assertStatus(200)->assertSee("Today's Session Log", false);
        $this->actingAs($user)->get('/employee/attendance')->assertStatus(200)->assertSee('15 mins closed');

        Carbon::setTestNow();
    }
}
