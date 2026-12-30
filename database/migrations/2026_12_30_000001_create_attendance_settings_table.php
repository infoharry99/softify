<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('attendance_settings', function (Blueprint $table) {
            $table->id();
            $table->string('office_start_time', 10)->default('10:00');
            $table->string('office_end_time', 10)->default('19:00');
            $table->boolean('auto_expire_on_tab_switch')->default(true);
            $table->boolean('auto_end_at_office_close')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamps();
        });

        DB::table('attendance_settings')->insert([
            'office_start_time' => '10:00',
            'office_end_time' => '19:00',
            'auto_expire_on_tab_switch' => true,
            'auto_end_at_office_close' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_settings');
    }
};
