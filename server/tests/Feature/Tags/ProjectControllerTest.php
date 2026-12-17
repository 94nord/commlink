<?php

namespace Tests\Feature\Tags;

use App\Models\Customer;
use App\Models\Event;
use App\Models\Project;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProjectControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_projekt_is_created_and_renamed()
    {
        $user = User::factory()->create();

        $id = $this->actingAs($user)->postJson('/api/projects', ['name' => 'Boligforening X'])
            ->assertCreated()
            ->json('project.id');

        $this->actingAs($user)->patchJson("/api/projects/{$id}", ['name' => 'Boligforening Y'])
            ->assertOk()
            ->assertJsonPath('project.name', 'Boligforening Y');

        $this->assertSame(1, Event::where('type', 'project.created')->count());
        $this->assertSame(1, Event::where('type', 'project.renamed')->count());
    }

    public function test_archiving_keeps_the_tags_on_records_but_out_of_use()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->corporation)->create();
        $tag = Tag::factory()->for($user->corporation)->create(['project_id' => $project->id]);
        $customer = Customer::factory()->for($user->corporation)->create();
        $customer->tags()->attach($tag);

        $this->actingAs($user)->postJson("/api/projects/{$project->id}/archive")
            ->assertOk()
            ->assertJsonPath('project.archivedAt', fn ($value) => $value !== null);

        $this->assertTrue($customer->fresh()->tags->contains($tag));
        $this->assertFalse(Tag::usable()->whereKey($tag->id)->exists());

        $this->actingAs($user)->postJson("/api/projects/{$project->id}/reopen")
            ->assertOk()
            ->assertJsonPath('project.archivedAt', null);
        $this->assertTrue(Tag::usable()->whereKey($tag->id)->exists());
    }

    public function test_deleting_a_projekt_deletes_its_tags_and_their_uses()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->corporation)->create();
        $tag = Tag::factory()->for($user->corporation)->create(['project_id' => $project->id]);
        Customer::factory()->for($user->corporation)->create()->tags()->attach($tag);

        $this->actingAs($user)->deleteJson("/api/projects/{$project->id}")->assertNoContent();

        $this->assertNull($tag->fresh());
        $this->assertSame(0, DB::table('taggables')->count());
        $this->assertSame(1, Event::where('type', 'project.deleted')->count());
    }

    public function test_projekter_are_tenant_scoped()
    {
        $user = User::factory()->create();
        $foreign = Project::factory()->create();

        $this->actingAs($user)->patchJson("/api/projects/{$foreign->id}", ['name' => 'Mine'])->assertNotFound();
        $this->actingAs($user)->postJson("/api/projects/{$foreign->id}/archive")->assertNotFound();
    }
}
