@extends('layouts.employee')

@section('title', 'My Attendance Logs')
@section('page_title', 'My Daily Attendance & Session History')

@section('content')
<!-- Monthly Summary Cards -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-label"><i class="fa-solid fa-calendar-days" style="color: #0284c7;"></i> Total Days Logged</div>
        <div class="stat-value">{{ $totalWorkingDays }}</div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><i class="fa-solid fa-user-check" style="color: #10b981;"></i> Days Present</div>
        <div class="stat-value" style="color: var(--success);">{{ $presentDays }}</div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><i class="fa-solid fa-plane-departure" style="color: #f59e0b;"></i> Days On Leave</div>
        <div class="stat-value" style="color: var(--warning);">{{ $leaveDays }}</div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><i class="fa-solid fa-clock-rotate-left" style="color: #ef4444;"></i> Late Logins</div>
        <div class="stat-value" style="color: var(--danger);">{{ $lateDays }}</div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><i class="fa-solid fa-business-time" style="color: #0284c7;"></i> Effective Hours</div>
        <div class="stat-value" style="color: #0284c7;">{{ floor($totalWorkingMins / 60) }}h {{ $totalWorkingMins % 60 }}m</div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h3 class="card-title" style="display: flex; align-items: center; gap: 8px;">
            <i class="fa-solid fa-list-check" style="color: #0284c7;"></i> Attendance Logbook
        </h3>
        <form action="{{ route('employee.attendance') }}" method="GET" style="display: flex; gap: 10px;">
            <input type="month" name="month" class="form-control" value="{{ $month }}" onchange="this.form.submit()" style="padding: 6px 12px; font-weight: 500;">
        </form>
    </div>

    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Clock In</th>
                    <th>Clock Out</th>
                    <th>Breaks Duration</th>
                    <th>Effective Hours</th>
                    <th>Sessions & Closed Time</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($attendances as $att)
                @php $sSum = \App\Services\AttendanceService::summarizeSessions($att->sessions); @endphp
                <tr>
                    <td><strong>{{ $att->date->format('M d, Y') }}</strong> <small style="color: var(--text-muted);">({{ $att->date->format('l') }})</small></td>
                    <td>{{ $att->first_login_at ? $att->first_login_at->timezone('Asia/Kolkata')->format('h:i A') : '--:--' }}</td>
                    <td>{{ $att->last_logout_at ? $att->last_logout_at->timezone('Asia/Kolkata')->format('h:i A') : '--:--' }}</td>
                    <td>{{ $att->total_break_minutes }} mins</td>
                    <td><strong>{{ floor($att->effective_working_minutes / 60) }}h {{ $att->effective_working_minutes % 60 }}m</strong></td>
                    <td>
                        <div style="font-size: 0.8rem; font-weight: 700; color: #0f172a;">
                            {{ $sSum['ended_count'] }} ended
                            @if($sSum['auto_closed_count'] > 0)
                                <span style="color: #b45309;">({{ $sSum['auto_closed_count'] }} auto)</span>
                            @endif
                        </div>
                        <div style="font-size: 0.74rem; color: #64748b;">
                            {{ $sSum['total_inactive_minutes'] }} mins closed
                            @if($sSum['total_sessions'] > 0)
                                · <a href="javascript:void(0)" onclick="toggleDaySessionLog({{ $att->id }})" style="color: #00a884; font-weight: 700; text-decoration: none;">View Logs</a>
                            @endif
                        </div>
                    </td>
                    <td>
                        <span class="badge {{ $att->status === 'Present' ? 'badge-success' : ($att->status === 'Late' ? 'badge-warning' : 'badge-danger') }}">
                            {{ $att->status }}
                        </span>
                        @if($att->is_admin_adjusted)
                            <small style="color: var(--secondary); display: block;">(Admin Adjusted)</small>
                        @endif
                    </td>
                </tr>
                @if($sSum['total_sessions'] > 0)
                <tr id="session-log-row-{{ $att->id }}" style="display: none; background: #f8fafc;">
                    <td colspan="7" style="padding: 12px 20px;">
                        <div style="font-size: 0.8rem; font-weight: 700; color: #334155; margin-bottom: 8px;">
                            Session Breakdown for {{ $att->date->format('M d, Y') }}
                        </div>
                        <div style="display: flex; flex-wrap: wrap; gap: 8px;">
                            @foreach($sSum['items'] as $sItem)
                            <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 12px; font-size: 0.78rem;">
                                <strong>#{{ $sItem['number'] }}</strong>: {{ $sItem['login_at'] }} → {{ $sItem['logout_at'] }}
                                (<span style="color: #00a884; font-weight: 700;">{{ $sItem['duration_minutes'] }}m</span>)
                                <span class="badge {{ $sItem['status'] === 'Active' ? 'badge-success' : ($sItem['status'] === 'Auto Closed' ? 'badge-warning' : 'badge-secondary') }}" style="margin-left: 4px; font-size: 0.68rem;">{{ $sItem['status'] }}</span>
                                @if($sItem['gap_before_minutes'] !== null)
                                    <div style="color: #b45309; font-size: 0.72rem; margin-top: 2px;">Closed for {{ $sItem['gap_before_minutes'] }} mins before resuming</div>
                                @endif
                            </div>
                            @endforeach
                        </div>
                    </td>
                </tr>
                @endif
                @empty
                <tr>
                    <td colspan="7" style="text-align: center; color: var(--text-muted); padding: 35px;">
                        No attendance records found for {{ $month }}.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="pagination-footer">
        {{ $attendances->withQueryString()->links() }}
    </div>
</div>
@endsection

@section('scripts')
<script>
function toggleDaySessionLog(id) {
    var row = document.getElementById('session-log-row-' + id);
    if (row) {
        row.style.display = row.style.display === 'none' ? 'table-row' : 'none';
    }
}
</script>
@endsection
