<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One break row of a booking schedule — shared when staff_id is null, one
 * staff member's own otherwise. Times are wall-clock times in the
 * schedule's timezone (see the booking_schedules migration).
 */
class BookingScheduleBreak extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'booking_schedule_id',
        'staff_id',
        'date',
        'starts_at',
        'ends_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'immutable_date',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(BookingSchedule::class, 'booking_schedule_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}
