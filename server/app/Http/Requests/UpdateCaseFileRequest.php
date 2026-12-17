<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCaseFileRequest extends FormRequest
{
    /**
     * The sag's own details. The customer is not among them: a sag belongs
     * to the person it was opened for, and moving it would move its history
     * with it.
     *
     * The projekt is one of the firm's open projekter. An archived one is
     * accepted only where the sag already sits in it, so editing an old sag
     * never forces it out of its projekt.
     *
     * @return array<string, list<mixed>>
     */
    public static function detailRules(int $corporationId, ?int $currentProjectId = null): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            // The firm's own case number, free text (docs/cases-plan.md,
            // open question 5): not unique, since nothing yet says it must be.
            'reference' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'project_id' => [
                'nullable',
                'integer',
                Rule::exists('projects', 'id')
                    ->where('corporation_id', $corporationId)
                    ->where(fn ($query) => $query->whereNull('archived_at')->when(
                        $currentProjectId !== null,
                        fn ($query) => $query->orWhere('id', $currentProjectId),
                    )),
            ],
        ];
    }

    public function rules(): array
    {
        $corporation = $this->user()->corporation;
        $current = $corporation->caseFiles()->whereKey((int) $this->route('caseFile'))->value('project_id');

        return self::detailRules($corporation->id, $current);
    }
}
