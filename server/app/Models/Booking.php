<?php

namespace App\Models;

use App\Models\Concerns\StoresDatesInUtc;
use Database\Factories\BookingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recipient's time with one staff member. Real times, never a slot — see
 * the migration. Only BookTime and CancelBooking write these.
 */
class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory, StoresDatesInUtc;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'corporation_id',
        'booking_schedule_id',
        'invitation_recipient_id',
        'staff_id',
        'starts_at',
        'ends_at',
        'booked_by_user_id',
        'cancelled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /**
     * Bookings that still hold their time.
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(BookingSchedule::class, 'booking_schedule_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(InvitationRecipient::class, 'invitation_recipient_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function bookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by_user_id');
    }
}
