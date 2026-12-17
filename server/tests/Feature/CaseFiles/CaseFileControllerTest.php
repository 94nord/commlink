<?php

namespace Tests\Feature\CaseFiles;

use App\Enums\CaseFileStatus;
use App\Models\CaseFile;
use App\Models\Customer;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CaseFileControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_lists_open_sager_of_the_users_own_corporation()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->create();
        CaseFile::factory()->for($customer)->count(2)->create();
        CaseFile::factory()->for($customer)->closed()->create();
        CaseFile::factory()->create(); // another corporation

        $this->actingAs($user)
            ->getJson('/api/cases')
            ->assertOk()
            ->assertJsonCount(2, 'caseFiles');
    }

    public function test_index_filters_by_status_and_customer()
    {
        $user = User::factory()->create();
        $anna = Customer::factory()->for($user->corporation)->create();
        $bo = Customer::factory()->for($user->corporation)->create();
        CaseFile::factory()->for($anna)->create();
        CaseFile::factory()->for($anna)->closed()->create();
        CaseFile::factory()->for($bo)->create();

        $this->actingAs($user)->getJson('/api/cases?status=closed')->assertJsonCount(1, 'caseFiles');
        $this->actingAs($user)->getJson('/api/cases?status=all')->assertJsonCount(3, 'caseFiles');
        $this->actingAs($user)->getJson("/api/cases?status=all&customer_id={$anna->id}")->assertJsonCount(2, 'caseFiles');
    }

    public function test_store_opens_a_sag_for_a_customer_and_records_an_event()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->create(['name' => 'Anna Larsen']);

        $this->actingAs($user)->postJson('/api/cases', [
            'customer_id' => $customer->id,
            'title' => '1-års gennemgang',
            'reference' => '1042',
            'address' => 'Nørrebrogade 12, 2. th',
        ])
            ->assertCreated()
            ->assertJsonPath('caseFile.title', '1-års gennemgang')
            ->assertJsonPath('caseFile.reference', '1042')
            ->assertJsonPath('caseFile.status', 'open')
            ->assertJsonPath('caseFile.customer.name', 'Anna Larsen');

        $caseFile = CaseFile::sole();
        $this->assertTrue($caseFile->corporation->is($user->corporation));
        $this->assertTrue(Event::where('type', 'case_file.created')->sole()->subject->is($caseFile));
    }

    public function test_store_refuses_a_customer_from_another_corporation()
    {
        $user = User::factory()->create();
        $stranger = Customer::factory()->create();

        $this->actingAs($user)->postJson('/api/cases', [
            'customer_id' => $stranger->id,
            'title' => 'Nope',
        ])->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        $this->assertSame(0, CaseFile::count());
    }

    public function test_store_needs_only_a_customer_and_a_title()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->create();

        $this->actingAs($user)->postJson('/api/cases', ['customer_id' => $customer->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('title');

        $this->actingAs($user)->postJson('/api/cases', ['customer_id' => $customer->id, 'title' => 'Vandskade'])
            ->assertCreated()
            ->assertJsonPath('caseFile.reference', null)
            ->assertJsonPath('caseFile.address', null);
    }

    public function test_show_is_tenant_scoped()
    {
        $user = User::factory()->create();
        $mine = CaseFile::factory()->for(Customer::factory()->for($user->corporation))->create();
        $theirs = CaseFile::factory()->create();

        $this->actingAs($user)->getJson("/api/cases/{$mine->id}")->assertOk()->assertJsonPath('caseFile.id', $mine->id);
        $this->actingAs($user)->getJson("/api/cases/{$theirs->id}")->assertNotFound();
    }

    public function test_update_changes_the_details_but_not_the_customer()
    {
        $user = User::factory()->create();
        $caseFile = CaseFile::factory()->for(Customer::factory()->for($user->corporation))->create();
        $other = Customer::factory()->for($user->corporation)->create();

        $this->actingAs($user)->patchJson("/api/cases/{$caseFile->id}", [
            'title' => 'Ny titel',
            'reference' => 'A-7',
            'address' => null,
            'customer_id' => $other->id,
        ])->assertOk()->assertJsonPath('caseFile.title', 'Ny titel');

        $caseFile->refresh();
        $this->assertSame('A-7', $caseFile->reference);
        $this->assertNull($caseFile->address);
        $this->assertNotSame($other->id, $caseFile->customer_id);
        $this->assertSame(1, Event::where('type', 'case_file.updated')->count());
    }

    public function test_a_sag_can_be_closed_and_reopened()
    {
        $user = User::factory()->create();
        $caseFile = CaseFile::factory()->for(Customer::factory()->for($user->corporation))->create();

        $this->actingAs($user)->postJson("/api/cases/{$caseFile->id}/close")->assertOk()->assertJsonPath('caseFile.status', 'closed');
        $this->assertNotNull($caseFile->fresh()->closed_at);

        // Closing twice changes nothing and records nothing more.
        $this->actingAs($user)->postJson("/api/cases/{$caseFile->id}/close")->assertOk();
        $this->assertSame(1, Event::where('type', 'case_file.closed')->count());

        $this->actingAs($user)->postJson("/api/cases/{$caseFile->id}/reopen")->assertOk()->assertJsonPath('caseFile.status', 'open');
        $this->assertNull($caseFile->fresh()->closed_at);
        $this->assertSame(1, Event::where('type', 'case_file.reopened')->count());
    }

    public function test_a_sag_can_be_deleted()
    {
        $user = User::factory()->create();
        $caseFile = CaseFile::factory()->for(Customer::factory()->for($user->corporation))->create();

        $this->actingAs($user)->deleteJson("/api/cases/{$caseFile->id}")->assertNoContent();

        $this->assertNull($caseFile->fresh());
        $this->assertSame(1, Event::where('type', 'case_file.deleted')->count());
    }

    public function test_erasing_a_customer_scrubs_and_closes_their_sager()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->create();
        $caseFile = CaseFile::factory()->for($customer)->create([
            'title' => 'Vandskade hos Anna, Nørrebrogade 12',
            'reference' => '1042',
            'address' => 'Nørrebrogade 12',
        ]);

        $this->actingAs($user)->deleteJson("/api/customers/{$customer->id}")->assertNoContent();

        $caseFile->refresh();
        $this->assertSame('Erased case', $caseFile->title);
        $this->assertNull($caseFile->reference);
        $this->assertNull($caseFile->address);
        $this->assertSame(CaseFileStatus::Closed, $caseFile->status);

        // Gone from the lists and unreachable, like the customer.
        $this->actingAs($user)->getJson('/api/cases?status=all')->assertJsonCount(0, 'caseFiles');
        $this->actingAs($user)->getJson("/api/cases/{$caseFile->id}")->assertNotFound();
    }
}
