<?php

namespace App\Models;

use App\Enums\CaseFileStatus;
use App\Models\Concerns\HasExternalReference;
use App\Models\Concerns\HasTags;
use Database\Factories\CaseFileFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sag: one piece of work for one customer (docs/cases-plan.md). `Case` is
 * reserved in PHP, hence the name; the UI says "Sag".
 *
 * Open or closed and nothing else — no phases, dates or owner, so no
 * workflow is built in. A sag is never required: everything that works
 * without one keeps doing so.
 */
class CaseFile extends Model
{
    /** @use HasFactory<CaseFileFactory> */
    use HasExternalReference, HasFactory, HasTags;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'corporation_id',
        'customer_id',
        'project_id',
        'title',
        'reference',
        'address',
        'status',
        'closed_at',
        'external_ref',
    ];

    /**
     * `taggables` is polymorphic and so has no foreign key to cascade:
     * a deleted sag takes its tags off itself.
     */
    protected static function booted(): void
    {
        static::deleting(fn (CaseFile $caseFile) => $caseFile->tags()->detach());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CaseFileStatus::class,
            'closed_at' => 'datetime',
        ];
    }

    public function corporation(): BelongsTo
    {
        return $this->belongsTo(Corporation::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The projekt the sag belongs to, if any — directly, whatever its tags.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The messages that are about this sag, across every channel.
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', CaseFileStatus::Open);
    }

    public function isOpen(): bool
    {
        return $this->status === CaseFileStatus::Open;
    }
}
