<?php

namespace App\Models;

use App\Enums\InvitationStatus;
use App\Models\Concerns\StoresDatesInUtc;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Content sent to one or more recipients, each answering through a personal
 * link. See docs/invitations-plan.md.
 */
class Invitation extends Model
{
    /** @use HasFactory<InvitationFactory> */
    use HasFactory, StoresDatesInUtc;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'corporation_id',
        'user_id',
        'title',
        'status',
        'action',
        'subject',
        'body_html',
        'deadline_at',
        'sent_at',
        'closed_at',
        'reopened_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvitationStatus::class,
            'deadline_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'reopened_at' => 'immutable_datetime',
        ];
    }

    public function corporation(): BelongsTo
    {
        return $this->belongsTo(Corporation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(InvitationRecipient::class);
    }

    /**
     * Every booking on the invitation, cancelled ones included.
     */
    public function bookings(): HasManyThrough
    {
        return $this->hasManyThrough(Booking::class, BookingSchedule::class);
    }

    public function bookingSchedule(): HasOne
    {
        return $this->hasOne(BookingSchedule::class);
    }
}
