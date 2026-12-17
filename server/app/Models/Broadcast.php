<?php

namespace App\Models;

use App\Enums\BroadcastAudience;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An udsendelse: one email to everybody — or every sag — carrying a tag
 * (docs/cases-plan.md, decisions 16–22). A draft until sent.
 */
class Broadcast extends Model
{
    protected $fillable = [
        'user_id',
        'audience',
        'tag_id',
        'tag_name',
        'subject',
        'body_html',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'audience' => BroadcastAudience::class,
            'sent_at' => 'datetime',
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

    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(BroadcastRecipient::class);
    }

    /**
     * Name the rows for lists: all about sager, none, or some of each.
     */
    public function syncAudience(): void
    {
        $withCase = $this->recipients()->whereNotNull('case_file_id')->count();
        $total = $this->recipients()->count();

        $this->update(['audience' => match (true) {
            $total > 0 && $withCase === $total => BroadcastAudience::CaseFiles,
            $withCase === 0 => BroadcastAudience::Customers,
            default => BroadcastAudience::Mixed,
        }]);
    }

    public function isSent(): bool
    {
        return $this->sent_at !== null;
    }
}
