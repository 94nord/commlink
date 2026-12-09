<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A recipient's time with one staff member. A booking holds real times,
     * never a slot: when the rules change, bookings stay where they are.
     *
     * A cancelled booking is kept as history (cancelled_at) and ignored by
     * everything that decides what is free. booked_by_user_id is null when
     * the recipient booked through their link.
     */
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('corporation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invitation_recipient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->foreignId('booked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['staff_id', 'starts_at']);
        });

        // One live booking per recipient (identical syntax on PostgreSQL and
        // SQLite); a cancelled one releases the claim.
        DB::statement(
            'create unique index bookings_invitation_recipient_id_live_unique
             on bookings (invitation_recipient_id) where cancelled_at is null'
        );

        // The backstop against double booking: no two live bookings of one
        // staff member may overlap, across every invitation. The actions
        // already serialize per staff member with a row lock; this is what
        // makes a bug there an error instead of two people at one door.
        // PostgreSQL only — SQLite (PHPUnit) has no exclusion constraints.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('create extension if not exists btree_gist');
            DB::statement(
                'alter table bookings add constraint bookings_staff_no_overlap
                 exclude using gist (staff_id with =, tsrange(starts_at, ends_at) with &&)
                 where (cancelled_at is null)'
            );
        }
    }

    public function down(): void
    {
        Schema::drop('bookings');
    }
};
