<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The rules a booking invitation offers times by. Only rules and bookings
     * are stored; free times are computed from them on every read
     * (App\Invitations\Booking\AvailabilityCalculator).
     *
     * - days: the dates and the window on each, shared by everyone, unless a
     *   staff member has days of their own (then only those apply to them).
     * - breaks: shared, or for one staff member; every day, or one date.
     * - staff: who can be booked, in tie-break order.
     *
     * rounding_minutes 0 means flydende: free times start on any minute.
     * Window and break times are wall-clock times in `timezone`, which is
     * copied from the firm's when the schedule is created (BookingSchedule).
     */
    public function up(): void
    {
        Schema::create('booking_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invitation_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('visit_minutes');
            $table->unsignedSmallInteger('gap_minutes')->default(0);
            $table->unsignedSmallInteger('rounding_minutes')->default(15);
            $table->unsignedSmallInteger('notice_hours')->default(24);
            $table->string('timezone')->default('Europe/Copenhagen');
            $table->timestamps();
        });

        Schema::create('booking_schedule_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['booking_schedule_id', 'staff_id']);
        });

        Schema::create('booking_schedule_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->nullable()->constrained('staff')->cascadeOnDelete();
            $table->date('date');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->timestamps();

            $table->index(['booking_schedule_id', 'date']);
        });

        Schema::create('booking_schedule_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->nullable()->constrained('staff')->cascadeOnDelete();
            $table->date('date')->nullable();
            $table->time('starts_at');
            $table->time('ends_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::drop('booking_schedule_breaks');
        Schema::drop('booking_schedule_days');
        Schema::drop('booking_schedule_staff');
        Schema::drop('booking_schedules');
    }
};
