<?php

namespace App\Http\Controllers;

use App\Enums\TagColor;
use App\Models\Project;
use App\Models\Tag;
use App\Support\EventRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The corporation's shared pool of tags (docs/cases-plan.md, slice 2): the
 * pool itself, and putting tags on and taking them off customers and sager.
 */
class TagController extends Controller
{
    /**
     * Every projekt with its tags, then the standalone tags — archived
     * projekter included, so the management page can show them. Pickers
     * leave those out themselves.
     */
    public function index(Request $request): JsonResponse
    {
        $corporation = $request->user()->corporation;

        $usage = DB::table('taggables')
            ->join('tags', 'tags.id', '=', 'taggables.tag_id')
            ->where('tags.corporation_id', $corporation->id)
            ->groupBy('taggables.tag_id')
            // Aliased: PostgreSQL names a bare count(*) column "count", so
            // plucking it by its expression finds nothing there.
            ->selectRaw('taggables.tag_id as tag_id, count(*) as uses')
            ->pluck('uses', 'tag_id');

        $tags = $corporation->tags()->orderBy('name')->get();
        $present = fn (Tag $tag) => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color->value, 'usage' => (int) ($usage[$tag->id] ?? 0)];

        $projects = $corporation->projects()->orderBy('name')->get()->map(fn (Project $project) => [
            'id' => $project->id,
            'name' => $project->name,
            'archivedAt' => $project->archived_at?->toIso8601String(),
            'tags' => $tags->where('project_id', $project->id)->map($present)->values(),
        ]);

        return response()->json([
            'projects' => $projects,
            'tags' => $tags->whereNull('project_id')->map($present)->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('corporation_id', $corporation->id)],
            // Picked by the server when left out: the least-used colour.
            'color' => ['nullable', Rule::enum(TagColor::class)],
        ]);

        $projectId = $validated['project_id'] ?? null;
        $this->ensureNameFree($corporation->id, $projectId, $validated['name']);

        $tag = DB::transaction(function () use ($corporation, $projectId, $validated) {
            $tag = $corporation->tags()->create([
                'project_id' => $projectId,
                'name' => trim($validated['name']),
                'color' => $validated['color'] ?? TagColor::nextFor($corporation),
            ]);
            EventRecorder::record($corporation, 'tag.created', subject: $tag);

            return $tag;
        });

        return response()->json(['tag' => $this->present($tag)], 201);
    }

    /**
     * Rename, recolour, or move to another projekt (or out of one).
     */
    public function update(Request $request, int $tag): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $tag = $this->find($request, $tag);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('corporation_id', $corporation->id)],
            'color' => ['sometimes', Rule::enum(TagColor::class)],
        ]);

        $projectId = array_key_exists('project_id', $validated) ? $validated['project_id'] : $tag->project_id;
        $this->ensureNameFree($corporation->id, $projectId, $validated['name'], $tag->id);

        DB::transaction(function () use ($tag, $projectId, $validated) {
            $tag->update(['name' => trim($validated['name']), 'project_id' => $projectId, 'color' => $validated['color'] ?? $tag->color]);
            EventRecorder::record($tag->corporation, 'tag.renamed', subject: $tag);
        });

        return response()->json(['tag' => $this->present($tag->fresh())]);
    }

    public function destroy(Request $request, int $tag): Response
    {
        $tag = $this->find($request, $tag);

        DB::transaction(function () use ($tag) {
            EventRecorder::record($tag->corporation, 'tag.deleted', subject: $tag, payload: ['name' => $tag->name]);
            $tag->delete();
        });

        return response()->noContent();
    }

    /**
     * Fold this tag into another: everything carrying it carries the other
     * instead, and this one goes. The usual repair for a duplicate.
     */
    public function merge(Request $request, int $tag): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $tag = $this->find($request, $tag);
        $validated = $request->validate([
            'into' => ['required', 'integer', Rule::exists('tags', 'id')->where('corporation_id', $corporation->id), Rule::notIn([$tag->id])],
        ]);
        $into = $this->find($request, $validated['into']);

        DB::transaction(function () use ($tag, $into) {
            // Move every use the target does not already have; the rest
            // are duplicates and go with the tag.
            DB::table('taggables')
                ->where('tag_id', $tag->id)
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                    ->from('taggables as existing')
                    ->where('existing.tag_id', $into->id)
                    ->whereColumn('existing.taggable_type', 'taggables.taggable_type')
                    ->whereColumn('existing.taggable_id', 'taggables.taggable_id'))
                ->update(['tag_id' => $into->id]);

            EventRecorder::record($into->corporation, 'tag.merged', subject: $into, payload: ['merged' => $tag->name]);
            $tag->delete();
        });

        return response()->json(['tag' => $this->present($into->fresh())]);
    }

    /**
     * Put a tag on one or many records of one type. Only a usable tag: an
     * archived projekt's tags stay where they are but go on nothing new.
     */
    public function attach(Request $request, int $tag): JsonResponse
    {
        $tag = $this->find($request, $tag);

        if ($tag->project?->isArchived()) {
            throw ValidationException::withMessages(['tag' => __('The tag belongs to an archived project.')]);
        }

        $records = $this->records($request);
        $already = DB::table('taggables')
            ->where('tag_id', $tag->id)
            ->where('taggable_type', $records->first()?->getMorphClass())
            ->whereIn('taggable_id', $records->modelKeys())
            ->pluck('taggable_id');

        DB::transaction(function () use ($tag, $records, $already, $request) {
            foreach ($records->reject(fn (Model $record) => $already->contains($record->getKey())) as $record) {
                $record->tags()->attach($tag->id, ['created_by' => $request->user()->id, 'created_at' => now()]);
                EventRecorder::record($tag->corporation, 'tag.attached', subject: $record, payload: ['tag_id' => $tag->id, 'tag' => $tag->name]);
            }
        });

        return response()->json(['attached' => $records->count() - $already->count()]);
    }

    public function detach(Request $request, int $tag): JsonResponse
    {
        $tag = $this->find($request, $tag);
        $records = $this->records($request);

        $detached = 0;
        DB::transaction(function () use ($tag, $records, &$detached) {
            foreach ($records as $record) {
                if ($record->tags()->detach($tag->id) > 0) {
                    $detached++;
                    EventRecorder::record($tag->corporation, 'tag.detached', subject: $record, payload: ['tag_id' => $tag->id, 'tag' => $tag->name]);
                }
            }
        });

        return response()->json(['detached' => $detached]);
    }

    /**
     * The records an attach or detach names, all of one type and all the
     * corporation's own. One stranger refuses the whole request.
     *
     * @return Collection<int, Model>
     */
    private function records(Request $request): Collection
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(Tag::TAGGABLE_TYPES))],
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $corporation = $request->user()->corporation;
        $query = match ($validated['type']) {
            'customer' => $corporation->customers(),
            'case_file' => $corporation->caseFiles()->whereHas('customer'),
        };
        $records = $query->whereKey($validated['ids'])->get();

        if ($records->count() !== count($validated['ids'])) {
            throw ValidationException::withMessages(['ids' => __('Some of the records were not found.')]);
        }

        return $records;
    }

    private function ensureNameFree(int $corporationId, ?int $projectId, string $name, ?int $ignoreId = null): void
    {
        if (Tag::nameTaken($corporationId, $projectId, $name, $ignoreId)) {
            throw ValidationException::withMessages([
                'name' => __($projectId === null ? 'A tag with that name already exists.' : 'The project already has a tag with that name.'),
            ]);
        }
    }

    private function find(Request $request, int $id): Tag
    {
        return $request->user()->corporation->tags()->with('project')->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Tag $tag): array
    {
        return [
            'id' => $tag->id,
            'name' => $tag->name,
            'color' => $tag->color->value,
            'projectId' => $tag->project_id,
            'projectName' => $tag->project?->name,
        ];
    }
}
