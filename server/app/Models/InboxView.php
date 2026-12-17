<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A visning: a saved set of inbox filters the whole firm shares
 * (docs/cases-plan.md, decision 23). `filters` is in
 * App\Inbox\ConversationFilters::normalize()'s shape.
 */
class InboxView extends Model
{
    protected $fillable = [
        'name',
        'filters',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'position' => 'integer',
        ];
    }

    public function corporation(): BelongsTo
    {
        return $this->belongsTo(Corporation::class);
    }
}
