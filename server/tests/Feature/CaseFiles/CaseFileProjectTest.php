<?php

namespace Tests\Feature\CaseFiles;

use App\Models\CaseFile;
use App\Models\Customer;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A sag belongs to a projekt directly (docs/cases-plan.md, decision 4).
 */
class CaseFileProjectTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->customer = Customer::factory()->for($this->user->corporation)->create();
    }

    public function test_a_sag_is_opened_in_a_projekt_and_moved_out_of_it()
    {
        $project = Project::factory()->for($this->user->corporation)->create(['name' => 'Skolen']);

        $id = $this->actingAs($this->user)->postJson('/api/cases', [
            'customer_id' => $this->customer->id,
            'title' => 'Tag',
            'project_id' => $project->id,
        ])->assertCreated()
            ->assertJsonPath('caseFile.project.name', 'Skolen')
            ->json('caseFile.id');

        $this->actingAs($this->user)->patchJson("/api/cases/{$id}", ['title' => 'Tag', 'project_id' => null])
            ->assertOk()
            ->assertJsonPath('caseFile.project', null);
    }

    public function test_only_an_open_projekt_of_the_firm_can_be_picked()
    {
        $foreign = Project::factory()->create();
        $archived = Project::factory()->for($this->user->corporation)->archived()->create();

        foreach ([$foreign, $archived] as $project) {
            $this->actingAs($this->user)->postJson('/api/cases', [
                'customer_id' => $this->customer->id,
                'title' => 'Tag',
                'project_id' => $project->id,
            ])->assertJsonValidationErrors('project_id');
        }
    }

    public function test_a_sag_keeps_its_archived_projekt_when_edited()
    {
        $project = Project::factory()->for($this->user->corporation)->archived()->create();
        $caseFile = CaseFile::factory()->for($this->customer)->create(['project_id' => $project->id]);

        $this->actingAs($this->user)->patchJson("/api/cases/{$caseFile->id}", ['title' => 'Nyt navn', 'project_id' => $project->id])
            ->assertOk()
            ->assertJsonPath('caseFile.project.id', $project->id);
    }

    public function test_the_list_filters_by_projekt_and_the_pool_counts_its_sager()
    {
        $project = Project::factory()->for($this->user->corporation)->create();
        CaseFile::factory()->for($this->customer)->count(2)->create(['project_id' => $project->id]);
        CaseFile::factory()->for($this->customer)->create();

        $this->actingAs($this->user)->getJson("/api/cases?project={$project->id}")->assertJsonCount(2, 'caseFiles');
        $this->actingAs($this->user)->getJson('/api/tags')->assertJsonPath('projects.0.caseFileCount', 2);
    }

    public function test_deleting_a_projekt_keeps_its_sager()
    {
        $project = Project::factory()->for($this->user->corporation)->create();
        $caseFile = CaseFile::factory()->for($this->customer)->create(['project_id' => $project->id]);

        $this->actingAs($this->user)->deleteJson("/api/projects/{$project->id}")->assertNoContent();

        $this->assertNull($caseFile->fresh()->project_id);
    }
}
