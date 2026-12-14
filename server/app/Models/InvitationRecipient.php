<?php

namespace App\Models;

use App\Enums\InvitationRecipientStatus;
use App\Enums\InvitationStatus;
use App\Enums\Module;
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
        'sent_at',
        'failure',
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
            'status' => InvitationRecipientStatus::class,
            'sent_at' => 'immutable_datetime',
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

    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    /**
     * A fresh link token — the upload link's recipe, since holding it is the
     * whole of the access it gives.
     */
    public static function newToken(): string
    {
        return UploadLink::newToken();
    }

    public static function hash(string $token): string
    {
        return UploadLink::hash($token);
    }

    /**
     * The recipient this link belongs to, if it still opens anything: not
     * expired, on an invitation that went out, at a firm that still has
     * invitations switched on. Everything else is the same "nobody" — a
     * page cannot tell an unknown link from an old one, and should not.
     */
    public static function findByToken(string $token): ?self
    {
        $recipient = static::query()
            ->where('token_hash', static::hash($token))
            ->where('token_expires_at', '>', now())
            ->where('status', '!=', InvitationRecipientStatus::Removed)
            ->whereHas('invitation', fn ($query) => $query->where('status', '!=', InvitationStatus::Draft))
            ->with(['invitation.corporation', 'invitation.bookingSchedule'])
            ->first();

        return $recipient?->invitation->corporation->hasModule(Module::Invitations) ? $recipient : null;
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

    /**
     * Where their booking stands, read from their bookings: `booked` with a
     * live one, `cancelled` when every booking they had was cancelled, else
     * `not_answered`. Loaded with `has_cancelled` (withExists) when listing
     * many; asked of the database otherwise.
     */
    public function bookingState(): string
    {
        $cancelled = $this->has_cancelled
            ?? $this->bookings()->whereNotNull('cancelled_at')->exists();

        return match (true) {
            $this->liveBooking !== null => 'booked',
            (bool) $cancelled => 'cancelled',
            default => 'not_answered',
        };
    }
}
