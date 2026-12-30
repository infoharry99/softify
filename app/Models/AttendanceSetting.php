<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceSetting extends Model
{
    use HasFactory;

    protected $table = 'attendance_settings';

    protected $fillable = [
        'office_start_time',
        'office_end_time',
        'auto_expire_on_tab_switch',
        'auto_end_at_office_close',
        'updated_by',
    ];

    protected $casts = [
        'auto_expire_on_tab_switch' => 'boolean',
        'auto_end_at_office_close' => 'boolean',
    ];

    public static function current(): self
    {
        $setting = static::first();
        if (!$setting) {
            $setting = static::create([
                'office_start_time' => '10:00',
                'office_end_time' => '19:00',
                'auto_expire_on_tab_switch' => true,
                'auto_end_at_office_close' => true,
            ]);
        }

        return $setting;
    }
}
