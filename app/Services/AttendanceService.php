<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSetting;
use App\Models\AppNotification;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Request;

class AttendanceService
{
    /**
     * Default allowed break minutes.
     */
    protected const ALLOWED_BREAK_MINUTES = 30;

    /**
     * Check if office hours have ended for today according to Super Admin settings.
     */
    public static function isOfficeClosedNow(?AttendanceSetting $setting = null): bool
    {
        $setting = $setting ?? AttendanceSetting::current();
        if (!$setting->auto_end_at_office_close) {
            return false;
        }

        $now = Carbon::now('Asia/Kolkata');
        $today = $now->toDateString();
        $officeEnd = Carbon::parse($today . ' ' . $setting->office_end_time, 'Asia/Kolkata');

        return $now->gte($officeEnd);
    }

    /**
     * Record employee login and start work session.
     */
    public static function recordLogin(Employee $employee)
    {
        $today = Carbon::today('Asia/Kolkata')->toDateString();
        $now = Carbon::now('Asia/Kolkata');
        $setting = AttendanceSetting::current();

        if (self::isOfficeClosedNow($setting)) {
            $endFormatted = Carbon::parse($today . ' ' . $setting->office_end_time, 'Asia/Kolkata')->format('h:i A');
            return [
                'success' => false,
                'message' => "Office hours have ended ({$endFormatted}). You cannot start a new work session today.",
            ];
        }

        $attendance = Attendance::where('employee_id', $employee->id)->whereDate('date', $today)->first();
        if (!$attendance) {
            $attendance = Attendance::create([
                'employee_id' => $employee->id,
                'date' => $today,
                'status' => 'Present',
                'first_login_at' => $now,
            ]);
        } else {
            if (!$attendance->first_login_at) {
                $attendance->update([
                    'first_login_at' => $now,
                    'status' => 'Present',
                ]);
            }
        }

        // Check if late based on Super Admin configured office_start_time
        $standardStart = Carbon::parse($today . ' ' . $setting->office_start_time, 'Asia/Kolkata');
        if ($now->gt($standardStart) && $attendance->late_minutes === 0) {
            $lateMins = (int) $now->diffInMinutes($standardStart);
            $attendance->update([
                'status' => 'Late',
                'late_minutes' => $lateMins,
            ]);
        }

        // Close any orphaned active session
        AttendanceSession::where('employee_id', $employee->id)
            ->where('status', 'Active')
            ->update([
                'logout_at' => $now,
                'status' => 'Auto Closed',
            ]);

        // Start new active session
        $session = AttendanceSession::create([
            'attendance_id' => $attendance->id,
            'employee_id' => $employee->id,
            'login_at' => $now,
            'status' => 'Active',
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]);

        return ['success' => true, 'attendance' => $attendance, 'session' => $session];
    }

    /**
     * Start a break for an employee.
     */
    public static function startBreak(Employee $employee)
    {
        $today = Carbon::today('Asia/Kolkata')->toDateString();
        $now = Carbon::now('Asia/Kolkata');
        $attendance = Attendance::where('employee_id', $employee->id)->whereDate('date', $today)->first();

        if (!$attendance || !$attendance->first_login_at) {
            return ['success' => false, 'message' => 'You must log in before starting a break.'];
        }

        // Check if an active break already exists
        $activeBreak = AttendanceBreak::where('employee_id', $employee->id)
            ->where('status', 'Active')
            ->first();

        if ($activeBreak) {
            return ['success' => false, 'message' => 'You already have an active break running.'];
        }

        $break = AttendanceBreak::create([
            'attendance_id' => $attendance->id,
            'employee_id' => $employee->id,
            'started_at' => $now,
            'status' => 'Active',
        ]);

        return ['success' => true, 'break' => $break, 'message' => 'Break started successfully.'];
    }

    /**
     * End an active break.
     */
    public static function endBreak(Employee $employee)
    {
        $activeBreak = AttendanceBreak::where('employee_id', $employee->id)
            ->where('status', 'Active')
            ->first();

        if (!$activeBreak) {
            return ['success' => false, 'message' => 'No active break found to end.'];
        }

        $now = Carbon::now('Asia/Kolkata');
        $startedAt = Carbon::parse($activeBreak->started_at)->timezone('Asia/Kolkata');
        $durationMins = (int) round($now->diffInSeconds($startedAt) / 60);
        $isExceeded = $durationMins > self::ALLOWED_BREAK_MINUTES;
        $exceededMins = $isExceeded ? ($durationMins - self::ALLOWED_BREAK_MINUTES) : 0;

        $activeBreak->update([
            'ended_at' => $now,
            'duration_minutes' => $durationMins,
            'is_exceeded' => $isExceeded,
            'exceeded_minutes' => $exceededMins,
            'status' => 'Ended',
        ]);

        // Update attendance aggregate break minutes
        $attendance = $activeBreak->attendance;
        $totalBreakMins = AttendanceBreak::where('attendance_id', $attendance->id)->sum('duration_minutes');
        $attendance->update(['total_break_minutes' => $totalBreakMins]);

        // Send notifications if break exceeded
        if ($isExceeded) {
            $user = $employee->user;
            $msg = "Employee {$user->name} has exceeded the allowed break time by {$exceededMins} minutes.";

            // Notify Employee
            AppNotification::create([
                'user_id' => $user->id,
                'type' => 'break_exceeded',
                'title' => 'Break Time Exceeded',
                'message' => "Your break exceeded the allowed duration by {$exceededMins} minutes.",
            ]);

            // Notify Admins & HR
            $admins = User::whereHas('roles', function ($q) {
                $q->whereIn('slug', ['super-admin', 'admin', 'hr']);
            })->get();

            foreach ($admins as $admin) {
                AppNotification::create([
                    'user_id' => $admin->id,
                    'type' => 'break_exceeded',
                    'title' => 'Break Violation Alert',
                    'message' => $msg,
                ]);
            }
        }

        return ['success' => true, 'break' => $activeBreak, 'is_exceeded' => $isExceeded, 'message' => 'Break ended successfully.'];
    }

    /**
     * Record employee logout or auto-close.
     */
    public static function recordLogout(Employee $employee, string $sessionStatus = 'Logged Out')
    {
        $now = Carbon::now('Asia/Kolkata');
        $today = Carbon::today('Asia/Kolkata')->toDateString();

        // End any active break first
        self::endBreak($employee);

        // Close active session
        $activeSession = AttendanceSession::where('employee_id', $employee->id)
            ->where('status', 'Active')
            ->first();

        if ($activeSession) {
            $loginAt = Carbon::parse($activeSession->login_at)->timezone('Asia/Kolkata');
            $sessDuration = (int) round($now->diffInSeconds($loginAt) / 60);
            $activeSession->update([
                'logout_at' => $now,
                'duration_minutes' => $sessDuration,
                'status' => $sessionStatus,
            ]);
        }

        // Aggregate today's attendance stats
        $attendance = Attendance::where('employee_id', $employee->id)->whereDate('date', $today)->first();
        if ($attendance) {
            $totalSessMins = AttendanceSession::where('attendance_id', $attendance->id)->sum('duration_minutes');
            $totalBreakMins = AttendanceBreak::where('attendance_id', $attendance->id)->sum('duration_minutes');
            $effectiveMins = max(0, $totalSessMins - $totalBreakMins);

            $attendance->update([
                'last_logout_at' => $now,
                'total_working_minutes' => $totalSessMins,
                'total_break_minutes' => $totalBreakMins,
                'effective_working_minutes' => $effectiveMins,
            ]);
        }

        return $attendance;
    }

    /**
     * Auto-close all active sessions if office hours have ended (or stale sessions from previous days).
     */
    public static function autoCloseExpiredOfficeSessions(): int
    {
        $setting = AttendanceSetting::current();
        $now = Carbon::now('Asia/Kolkata');
        $today = $now->toDateString();
        $officeClosed = self::isOfficeClosedNow($setting);

        $query = AttendanceSession::where('status', 'Active')->with('employee.user');
        if (!$officeClosed) {
            // Only close stale sessions from previous days if office is still open today
            $query->where('login_at', '<', Carbon::today('Asia/Kolkata')->startOfDay());
        }

        $activeSessions = $query->get();
        $closedCount = 0;

        foreach ($activeSessions as $session) {
            $employee = $session->employee;
            if (!$employee) {
                $session->update(['logout_at' => $now, 'status' => 'Auto Closed']);
                continue;
            }

            self::recordLogout($employee, 'Auto Closed');
            $closedCount++;

            if ($employee->user) {
                $endFormatted = Carbon::parse($today . ' ' . $setting->office_end_time, 'Asia/Kolkata')->format('h:i A');
                AppNotification::create([
                    'user_id' => $employee->user->id,
                    'type' => 'attendance_auto_closed',
                    'title' => 'Work Session Auto-Ended',
                    'message' => $officeClosed
                        ? "Your attendance session was automatically ended because office hours ({$endFormatted}) have concluded."
                        : 'Your previous day attendance session was automatically closed.',
                ]);
            }
        }

        return $closedCount;
    }

    /**
     * Summarize a day's attendance sessions: how many times ended & how long closed between sessions.
     */
    public static function summarizeSessions($sessions): array
    {
        $sorted = collect($sessions)->sortBy('login_at')->values();
        $endedCount = 0;
        $autoClosedCount = 0;
        $totalInactiveMinutes = 0;
        $items = [];
        $prevLogout = null;

        foreach ($sorted as $idx => $sess) {
            $loginAt = Carbon::parse($sess->login_at)->timezone('Asia/Kolkata');
            $logoutAt = $sess->logout_at ? Carbon::parse($sess->logout_at)->timezone('Asia/Kolkata') : null;

            $gapMinutes = null;
            if ($prevLogout && $loginAt->gt($prevLogout)) {
                $gapMinutes = (int) round($loginAt->diffInSeconds($prevLogout) / 60);
                $totalInactiveMinutes += $gapMinutes;
            }

            if ($sess->status !== 'Active') {
                $endedCount++;
                if ($sess->status === 'Auto Closed') {
                    $autoClosedCount++;
                }
            }

            $durationMins = $sess->duration_minutes ?? 0;
            if ($sess->status === 'Active' && !$logoutAt) {
                $durationMins = (int) round(Carbon::now('Asia/Kolkata')->diffInSeconds($loginAt) / 60);
            }

            $items[] = [
                'number' => $idx + 1,
                'login_at' => $loginAt->format('h:i A'),
                'logout_at' => $logoutAt ? $logoutAt->format('h:i A') : 'Active Now',
                'duration_minutes' => $durationMins,
                'status' => $sess->status,
                'gap_before_minutes' => $gapMinutes,
            ];

            $prevLogout = $logoutAt;
        }

        return [
            'total_sessions' => $sorted->count(),
            'ended_count' => $endedCount,
            'auto_closed_count' => $autoClosedCount,
            'total_inactive_minutes' => $totalInactiveMinutes,
            'items' => $items,
        ];
    }
}
