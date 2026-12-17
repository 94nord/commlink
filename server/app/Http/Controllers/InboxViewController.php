<?php

namespace App\Http\Controllers;

use App\Inbox\ConversationFilters;
use App\Models\InboxView;
use App\Support\EventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Visninger: saved inbox filters, shared by the whole firm
 * (docs/cases-plan.md, decision 23 and slice 6).
 */
class InboxViewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'views' => $request->user()->corporation->inboxViews()->get()->map(fn (InboxView $view) => $this->present($view)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'filters' => ['required', 'array'],
            ...ConversationFilters::rules('filters.'),
        ]);

        $view = DB::transaction(function () use ($corporation, $validated, $request) {
            $view = $corporation->inboxViews()->create([
                'name' => trim($validated['name']),
                'filters' => $this->filters($request, $validated['filters']),
                // Last, after every view already there.
                'position' => (int) $corporation->inboxViews()->max('position') + 1,
            ]);

            EventRecorder::record($corporation, 'inbox_view.created', subject: $view, actor: $request->user());

            return $view;
        });

        return response()->json(['view' => $this->present($view)], 201);
    }

    public function update(Request $request, int $view): JsonResponse
    {
        $view = $this->find($request, $view);
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'filters' => ['sometimes', 'array'],
            ...ConversationFilters::rules('filters.'),
        ]);

        $changes = [];
        if (array_key_exists('name', $validated)) {
            $changes['name'] = trim($validated['name']);
        }
        if (array_key_exists('filters', $validated)) {
            $changes['filters'] = $this->filters($request, $validated['filters']);
        }

        DB::transaction(function () use ($view, $changes, $request) {
            $view->update($changes);
            EventRecorder::record($view->corporation, 'inbox_view.updated', subject: $view, actor: $request->user(), payload: [
                'changed' => array_keys($changes),
            ]);
        });

        return response()->json(['view' => $this->present($view)]);
    }

    /**
     * The whole order at once — what dragging, or a move up / down, ends in.
     */
    public function reorder(Request $request): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer', 'distinct', Rule::exists('inbox_views', 'id')->where('corporation_id', $corporation->id)],
        ]);

        DB::transaction(function () use ($corporation, $validated, $request) {
            foreach ($validated['ids'] as $position => $id) {
                $corporation->inboxViews()->whereKey($id)->update(['position' => $position + 1]);
            }

            EventRecorder::record($corporation, 'inbox_view.reordered', actor: $request->user(), payload: ['ids' => $validated['ids']]);
        });

        return $this->index($request);
    }

    public function destroy(Request $request, int $view): JsonResponse
    {
        $view = $this->find($request, $view);

        DB::transaction(function () use ($view, $request) {
            EventRecorder::record($view->corporation, 'inbox_view.deleted', subject: $view, actor: $request->user(), payload: ['name' => $view->name]);
            $view->delete();
        });

        return response()->json(null, 204);
    }

    private function find(Request $request, int $id): InboxView
    {
        return $request->user()->corporation->inboxViews()->findOrFail($id);
    }

    /**
     * The stored shape, with tags limited to the firm's own: a view must not
     * name another firm's tag, even one it could never match.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function filters(Request $request, array $filters): array
    {
        $filters = ConversationFilters::normalize($filters);
        $filters['tags'] = $request->user()->corporation->tags()->whereKey($filters['tags'])->pluck('id')->sort()->values()->all();

        return $filters;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(InboxView $view): array
    {
        return [
            'id' => $view->id,
            'name' => $view->name,
            'filters' => ConversationFilters::normalize($view->filters ?? []),
            'position' => $view->position,
        ];
    }
}
