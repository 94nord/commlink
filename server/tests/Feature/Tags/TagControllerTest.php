<?php

namespace Tests\Feature\Tags;

use App\Enums\TagColor;
use App\Models\CaseFile;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Project;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TagControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_groups_tags_by_projekt_with_usage()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->corporation)->create(['name' => 'Boligforening X']);
        $inProject = Tag::factory()->for($user->corporation)->create(['project_id' => $project->id, 'name' => 'Afd. 12']);
        Tag::factory()->for($user->corporation)->create(['name' => 'Erhverv']);
        Tag::factory()->create(); // another corporation
        Customer::factory()->for($user->corporation)->create()->tags()->attach($inProject);

        $this->actingAs($user)->getJson('/api/tags')
            ->assertOk()
            ->assertJsonPath('projects.0.name', 'Boligforening X')
            ->assertJsonPath('projects.0.tags.0.name', 'Afd. 12')
            ->assertJsonPath('projects.0.tags.0.usage', 1)
            ->assertJsonCount(1, 'tags')
            ->assertJsonPath('tags.0.name', 'Erhverv');
    }

    public function test_a_tag_is_created_standalone_or_in_a_projekt()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->corporation)->create();

        $this->actingAs($user)->postJson('/api/tags', ['name' => 'Akut'])
            ->assertCreated()
            ->assertJsonPath('tag.projectId', null);
        $this->actingAs($user)->postJson('/api/tags', ['name' => 'Afd. 12', 'project_id' => $project->id])
            ->assertCreated()
            ->assertJsonPath('tag.projectName', $project->name);

        $this->assertSame(2, Event::where('type', 'tag.created')->count());
    }

    public function test_a_tags_colour_follows_its_name_and_stays_apart_from_the_firms_others()
    {
        $user = User::factory()->create();

        // Same name, same colour, whatever the case or spacing.
        $this->assertSame(TagColor::forName('Akut'), TagColor::forName(' AKUT '));

        // Two names that prefer the same colour: the newer moves on.
        [$first, $second] = $this->namesSharingAColour();
        $older = $this->actingAs($user)->postJson('/api/tags', ['name' => $first])->json('tag.color');
        $newer = $this->actingAs($user)->postJson('/api/tags', ['name' => $second])->json('tag.color');

        $this->assertSame(TagColor::forName($first)->value, $older);
        $this->assertNotSame($older, $newer);

        // As many tags as colours: every one different.
        for ($i = 0; count(Tag::where('corporation_id', $user->corporation_id)->get()) < count(TagColor::cases()); $i++) {
            Tag::factory()->for($user->corporation)->create(['name' => "Tag {$i}"]);
        }
        $colours = collect($this->actingAs($user)->getJson('/api/tags')->json('tags'))->pluck('color');
        $this->assertCount(count(TagColor::cases()), $colours->unique());
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function namesSharingAColour(): array
    {
        $seen = [];
        for ($i = 0; ; $i++) {
            $colour = TagColor::forName("Navn {$i}")->value;
            if (isset($seen[$colour])) {
                return [$seen[$colour], "Navn {$i}"];
            }
            $seen[$colour] = "Navn {$i}";
        }
    }

    public function test_a_name_is_unique_within_its_projekt_and_among_standalone_tags_ignoring_case()
    {
        $user = User::factory()->create();
        $x = Project::factory()->for($user->corporation)->create();
        $y = Project::factory()->for($user->corporation)->create();
        Tag::factory()->for($user->corporation)->create(['project_id' => $x->id, 'name' => 'Afd. 12']);
        Tag::factory()->for($user->corporation)->create(['name' => 'Akut']);

        $this->actingAs($user)->postJson('/api/tags', ['name' => 'afd. 12', 'project_id' => $x->id])->assertJsonValidationErrors('name');
        $this->actingAs($user)->postJson('/api/tags', ['name' => 'AKUT'])->assertJsonValidationErrors('name');

        // The same name in another projekt, or standalone, is a different tag.
        $this->actingAs($user)->postJson('/api/tags', ['name' => 'Afd. 12', 'project_id' => $y->id])->assertCreated();
        $this->actingAs($user)->postJson('/api/tags', ['name' => 'Afd. 12'])->assertCreated();
    }

    public function test_a_projekt_from_another_corporation_is_refused()
    {
        $user = User::factory()->create();
        $foreign = Project::factory()->create();

        $this->actingAs($user)->postJson('/api/tags', ['name' => 'X', 'project_id' => $foreign->id])
            ->assertJsonValidationErrors('project_id');
    }

    public function test_a_tag_can_be_renamed_and_moved()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->corporation)->create();
        $tag = Tag::factory()->for($user->corporation)->create(['name' => 'Old']);

        $this->actingAs($user)->patchJson("/api/tags/{$tag->id}", ['name' => 'New', 'project_id' => $project->id])
            ->assertOk()
            ->assertJsonPath('tag.name', 'New')
            ->assertJsonPath('tag.projectId', $project->id);

        $this->assertSame(1, Event::where('type', 'tag.renamed')->count());
    }

    public function test_tags_are_put_on_customers_and_sager_in_bulk_and_taken_off()
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user->corporation)->create();
        [$anna, $bo] = Customer::factory()->for($user->corporation)->count(2)->create();
        $caseFile = CaseFile::factory()->for($anna)->create();

        $this->actingAs($user)->postJson("/api/tags/{$tag->id}/attach", ['type' => 'customer', 'ids' => [$anna->id, $bo->id]])
            ->assertOk()
            ->assertJsonPath('attached', 2);
        $this->actingAs($user)->postJson("/api/tags/{$tag->id}/attach", ['type' => 'case_file', 'ids' => [$caseFile->id]])
            ->assertOk();

        // Again: nothing new, nothing recorded twice.
        $this->actingAs($user)->postJson("/api/tags/{$tag->id}/attach", ['type' => 'customer', 'ids' => [$anna->id]])
            ->assertJsonPath('attached', 0);

        $this->assertTrue($anna->tags->contains($tag));
        $this->assertTrue($caseFile->tags->contains($tag));
        $this->assertSame(3, Event::where('type', 'tag.attached')->count());
        $this->assertSame($user->id, DB::table('taggables')->where('taggable_id', $bo->id)->value('created_by'));

        $this->actingAs($user)->postJson("/api/tags/{$tag->id}/detach", ['type' => 'customer', 'ids' => [$anna->id]])
            ->assertJsonPath('detached', 1);
        $this->assertFalse($anna->fresh()->tags->contains($tag));
        $this->assertSame(1, Event::where('type', 'tag.detached')->count());
    }

    public function test_attaching_refuses_records_of_another_corporation()
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user->corporation)->create();
        $mine = Customer::factory()->for($user->corporation)->create();
        $stranger = Customer::factory()->create();

        $this->actingAs($user)->postJson("/api/tags/{$tag->id}/attach", ['type' => 'customer', 'ids' => [$mine->id, $stranger->id]])
            ->assertJsonValidationErrors('ids');

        $this->assertSame(0, DB::table('taggables')->count());
    }

    public function test_an_archived_projekts_tag_goes_on_nothing_new()
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user->corporation)->archived()->create();
        $tag = Tag::factory()->for($user->corporation)->create(['project_id' => $project->id]);
        $customer = Customer::factory()->for($user->corporation)->create();

        $this->actingAs($user)->postJson("/api/tags/{$tag->id}/attach", ['type' => 'customer', 'ids' => [$customer->id]])
            ->assertJsonValidationErrors('tag');
    }

    public function test_merging_moves_every_use_onto_the_other_tag()
    {
        $user = User::factory()->create();
        $keep = Tag::factory()->for($user->corporation)->create(['name' => 'Afd. 12']);
        $duplicate = Tag::factory()->for($user->corporation)->create(['name' => 'Afdeling 12']);
        [$both, $onlyDuplicate] = Customer::factory()->for($user->corporation)->count(2)->create();
        $both->tags()->attach([$keep->id, $duplicate->id]);
        $onlyDuplicate->tags()->attach($duplicate->id);

        $this->actingAs($user)->postJson("/api/tags/{$duplicate->id}/merge", ['into' => $keep->id])
            ->assertOk()
            ->assertJsonPath('tag.id', $keep->id);

        $this->assertNull($duplicate->fresh());
        $this->assertSame(2, DB::table('taggables')->where('tag_id', $keep->id)->count());
        $this->assertSame(1, Event::where('type', 'tag.merged')->count());
    }

    public function test_a_tag_cannot_be_merged_into_itself()
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user->corporation)->create();

        $this->actingAs($user)->postJson("/api/tags/{$tag->id}/merge", ['into' => $tag->id])
            ->assertJsonValidationErrors('into');
    }

    public function test_deleting_a_tag_takes_it_off_everything()
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user->corporation)->create();
        Customer::factory()->for($user->corporation)->create()->tags()->attach($tag);

        $this->actingAs($user)->deleteJson("/api/tags/{$tag->id}")->assertNoContent();

        $this->assertSame(0, DB::table('taggables')->count());
    }

    public function test_customers_and_sager_carry_their_tags_and_filter_by_them()
    {
        $user = User::factory()->create();
        $a = Tag::factory()->for($user->corporation)->create(['name' => 'A']);
        $b = Tag::factory()->for($user->corporation)->create(['name' => 'B']);
        $both = Customer::factory()->for($user->corporation)->create(['name' => 'Both']);
        $onlyA = Customer::factory()->for($user->corporation)->create(['name' => 'Only A']);
        $both->tags()->attach([$a->id, $b->id]);
        $onlyA->tags()->attach($a->id);
        $caseFile = CaseFile::factory()->for($onlyA)->create();
        $caseFile->tags()->attach($b->id);

        $this->actingAs($user)->getJson("/api/customers?tag[]={$a->id}")->assertJsonCount(2, 'customers');
        $this->actingAs($user)->getJson("/api/customers?tag[]={$a->id}&tag[]={$b->id}")
            ->assertJsonCount(1, 'customers')
            ->assertJsonPath('customers.0.name', 'Both');

        // A sag's tag is not its customer's, nor the other way round.
        $this->actingAs($user)->getJson("/api/cases?tag[]={$b->id}")->assertJsonCount(1, 'caseFiles');
        $this->actingAs($user)->getJson("/api/cases?tag[]={$a->id}")->assertJsonCount(0, 'caseFiles');

        $this->actingAs($user)->getJson("/api/customers/{$both->id}")->assertJsonCount(2, 'customer.tags');
        $this->actingAs($user)->getJson("/api/cases/{$caseFile->id}")->assertJsonPath('caseFile.tags.0.name', 'B');
    }

    public function test_erasing_a_customer_takes_the_tags_off_them_and_their_sager()
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user->corporation)->create();
        $customer = Customer::factory()->for($user->corporation)->create();
        $customer->tags()->attach($tag);
        CaseFile::factory()->for($customer)->create()->tags()->attach($tag);

        $this->actingAs($user)->deleteJson("/api/customers/{$customer->id}")->assertNoContent();

        $this->assertSame(0, DB::table('taggables')->count());
    }

    public function test_deleting_a_sag_takes_its_tags_off()
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user->corporation)->create();
        $caseFile = CaseFile::factory()->for(Customer::factory()->for($user->corporation))->create();
        $caseFile->tags()->attach($tag);

        $this->actingAs($user)->deleteJson("/api/cases/{$caseFile->id}")->assertNoContent();

        $this->assertSame(0, DB::table('taggables')->count());
    }
}
