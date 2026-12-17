<?php

namespace App\Models;

use App\Enums\BroadcastRecipientStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of an udsendelse: who, about which sag if any, to which address,
 * and what became of it.
 */
class BroadcastRecipient extends Model
{
    protected $fillable = [
        'customer_id',
        'case_file_id',
        'identity_id',
        'message_id',
        'status',
        'failure',
        'sent_at',
        'replied_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => BroadcastRecipientStatus::class,
            'sent_at' => 'datetime',
            'replied_at' => 'datetime',
        ];
    }

    public function broadcast(): BelongsTo
    {
        return $this->belongsTo(Broadcast::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class);
    }

    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
