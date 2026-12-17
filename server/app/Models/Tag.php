<?php

namespace App\Models;

use App\Enums\TagColor;
use App\Tags\TagPalette;
use Database\Factories\TagFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Facades\DB;

/**
 * A tag from the corporation's shared pool, alone or in a projekt. It means
 * whatever the firm says it means: nothing in the system behaves
 * differently because of a tag (docs/cases-plan.md, decision 8).
 *
 * Tags go on customers and sager. They are never inherited between the two.
 */
class Tag extends Model
{
    /** @use HasFactory<TagFactory> */
    use HasFactory;

    /**
     * The types a tag can be put on, by the name the API uses for them.
     *
     * @var array<string, class-string<Model>>
     */
    public const TAGGABLE_TYPES = [
        'customer' => Customer::class,
        'case_file' => CaseFile::class,
        'conversation' => Conversation::class,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'corporation_id',
        'project_id',
        'name',
    ];

    /**
     * Follows from the name by a rule — never stored, never picked — kept
     * apart from the firm's other tags' (App\Tags\TagPalette).
     */
    protected function color(): Attribute
    {
        return Attribute::get(fn (): TagColor => app(TagPalette::class)->colorFor($this));
    }

    public function corporation(): BelongsTo
    {
        return $this->belongsTo(Corporation::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function customers(): MorphToMany
    {
        return $this->morphedByMany(Customer::class, 'taggable');
    }

    public function caseFiles(): MorphToMany
    {
        return $this->morphedByMany(CaseFile::class, 'taggable');
    }

    /**
     * Tags that can be picked: standalone, or in a projekt that is not
     * archived.
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where(fn ($query) => $query
            ->whereNull('project_id')
            ->orWhereHas('project', fn ($project) => $project->whereNull('archived_at')));
    }

    /**
     * Is a name already taken where this tag would live? Names are unique
     * within a projekt and among standalone tags, ignoring case.
     */
    public static function nameTaken(int $corporationId, ?int $projectId, string $name, ?int $ignoreId = null): bool
    {
        return self::query()
            ->where('corporation_id', $corporationId)
            ->when($projectId === null, fn ($query) => $query->whereNull('project_id'), fn ($query) => $query->where('project_id', $projectId))
            ->where(DB::raw('lower(name)'), mb_strtolower(trim($name)))
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    /**
     * How many records carry this tag.
     */
    public function usageCount(): int
    {
        return DB::table('taggables')->where('tag_id', $this->id)->count();
    }
}
