<?php

namespace App\Models;

use App\Models\Concerns\StoresDatesInUtc;
use Database\Factories\InvitationRecipientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One customer at one address on one invitation. The address is a snapshot
 * for this invitation; the customer's own record is never changed through it.
 *
 * On a draft, a new person is not a customer yet: customer_id is null and
 * name/email hold what the customer will be created from when the
 * invitation is sent (see the migration adding them).
 */
class InvitationRecipient extends Model
{
    /** @use HasFactory<InvitationRecipientFactory> */
    use HasFactory, StoresDatesInUtc;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'corporation_id',
        'invitation_id',
        'customer_id',
        'identity_id',
        'name',
        'email',
        'address',
        'token_hash',
        'token',
        'token_expires_at',
        'status',
        'message_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'token_hash',
        'token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
        ];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * The recipient's current booking, if they have one.
     */
    public function liveBooking(): HasOne
    {
        return $this->hasOne(Booking::class)->whereNull('cancelled_at');
    }
}
