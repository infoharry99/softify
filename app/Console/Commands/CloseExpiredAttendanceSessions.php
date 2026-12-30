<?php

namespace App\Console\Commands;

use App\Services\AttendanceService;
use Illuminate\Console\Command;

class CloseExpiredAttendanceSessions extends Command
{
    protected $signature = 'attendance:close-expired';
    protected $description = 'Automatically end all active attendance sessions after configured office end time';

    public function handle(): int
    {
        $closed = AttendanceService::autoCloseExpiredOfficeSessions();
        $this->info("Closed {$closed} expired attendance session(s).");

        return self::SUCCESS;
    }
}
