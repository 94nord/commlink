<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Support\EventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Projekter: named groups of tags that can be archived (docs/cases-plan.md,
 * decision 6). The tag pool itself is listed by TagController::index.
 */
class ProjectController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $corporation = $request->user()->corporation;

        $project = DB::transaction(function () use ($corporation, $validated) {
            $project = $corporation->projects()->create(['name' => trim($validated['name'])]);
            EventRecorder::record($corporation, 'project.created', subject: $project);

            return $project;
        });

        return response()->json(['project' => $this->present($project)], 201);
    }

    public function update(Request $request, int $project): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $project = $this->find($request, $project);

        DB::transaction(function () use ($project, $validated) {
            $project->update(['name' => trim($validated['name'])]);
            EventRecorder::record($project->corporation, 'project.renamed', subject: $project);
        });

        return response()->json(['project' => $this->present($project)]);
    }

    public function archive(Request $request, int $project): JsonResponse
    {
        $project = $this->find($request, $project);

        if (! $project->isArchived()) {
            DB::transaction(function () use ($project) {
                $project->update(['archived_at' => now()]);
                EventRecorder::record($project->corporation, 'project.archived', subject: $project);
            });
        }

        return response()->json(['project' => $this->present($project)]);
    }

    public function reopen(Request $request, int $project): JsonResponse
    {
        $project = $this->find($request, $project);

        if ($project->isArchived()) {
            DB::transaction(function () use ($project) {
                $project->update(['archived_at' => null]);
                EventRecorder::record($project->corporation, 'project.reopened', subject: $project);
            });
        }

        return response()->json(['project' => $this->present($project)]);
    }

    /**
     * Deletes the projekt with its tags, and so takes them off everything
     * that carries them. Archiving is the way to keep them as history.
     */
    public function destroy(Request $request, int $project): Response
    {
        $project = $this->find($request, $project);

        DB::transaction(function () use ($project) {
            EventRecorder::record($project->corporation, 'project.deleted', subject: $project, payload: ['name' => $project->name]);
            $project->delete();
        });

        return response()->noContent();
    }

    private function find(Request $request, int $id): Project
    {
        return $request->user()->corporation->projects()->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Project $project): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'archivedAt' => $project->archived_at?->toIso8601String(),
        ];
    }
}
