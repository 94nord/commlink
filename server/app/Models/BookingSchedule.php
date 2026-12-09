<?php

namespace App\Models;

use App\Invitations\Booking\ScheduleRules;
use Database\Factories\BookingScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The rules a booking invitation offers times by — see the migration. Free
 * times are never stored; rules() hands them to the calculator.
 */
class BookingSchedule extends Model
{
    /** @use HasFactory<BookingScheduleFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'invitation_id',
        'visit_minutes',
        'gap_minutes',
        'rounding_minutes',
        'notice_hours',
        'timezone',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visit_minutes' => 'integer',
            'gap_minutes' => 'integer',
            'rounding_minutes' => 'integer',
            'notice_hours' => 'integer',
        ];
    }

    /**
     * A schedule takes its firm's timezone when created, unless given one,
     * and keeps it: changing the firm's zone later never moves the times of
     * an invitation already out.
     */
    protected static function booted(): void
    {
        static::creating(function (BookingSchedule $schedule) {
            $schedule->timezone ??= $schedule->invitation->corporation->timezone;
        });
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    /**
     * The staff who can be booked, in tie-break order.
     */
    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(Staff::class, 'booking_schedule_staff')
            ->withPivot('position')
            ->withTimestamps()
            ->orderByPivot('position')
            ->orderBy('staff.id');
    }

    public function days(): HasMany
    {
        return $this->hasMany(BookingScheduleDay::class);
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(BookingScheduleBreak::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * The rules as the pure value the calculator takes.
     */
    public function rules(): ScheduleRules
    {
        $this->loadMissing(['staff', 'days', 'breaks']);

        return new ScheduleRules(
            visitMinutes: $this->visit_minutes,
            gapMinutes: $this->gap_minutes,
            roundingMinutes: $this->rounding_minutes,
            timezone: $this->timezone,
            staffIds: $this->staff->pluck('id')->all(),
            days: $this->days->map(fn (BookingScheduleDay $day) => [
                'staff_id' => $day->staff_id,
                'date' => $day->date->format('Y-m-d'),
                'starts_at' => substr($day->starts_at, 0, 5),
                'ends_at' => substr($day->ends_at, 0, 5),
            ])->all(),
            breaks: $this->breaks->map(fn (BookingScheduleBreak $break) => [
                'staff_id' => $break->staff_id,
                'date' => $break->date?->format('Y-m-d'),
                'starts_at' => substr($break->starts_at, 0, 5),
                'ends_at' => substr($break->ends_at, 0, 5),
            ])->all(),
        );
    }
}
