<?php

namespace Tests\Feature;

use App\Models\CaseFile;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Identity;
use App\Models\User;
use App\Support\TableQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The list endpoints behind the web's shared table (`App\Support\TableQuery`):
 * pages, sorting and search when the table asks with `page`, the whole list
 * as before when it does not.
 */
class ListTableTest extends TestCase
{
    use RefreshDatabase;

    private Corporation $corporation;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corporation = Corporation::factory()->create();
        $this->user = User::factory()->for($this->corporation)->create();
    }

    public function test_customers_come_a_page_at_a_time_when_the_table_asks()
    {
        Customer::factory()->for($this->corporation)->count(TableQuery::PER_PAGE + 2)->create();

        $this->actingAs($this->user)->getJson('/api/customers?page=2')
            ->assertOk()
            ->assertJsonPath('currentPage', 2)
            ->assertJsonPath('lastPage', 2)
            ->assertJsonPath('total', TableQuery::PER_PAGE + 2)
            ->assertJsonCount(2, 'data');

        // The pickers' whole list is untouched.
        $this->actingAs($this->user)->getJson('/api/customers')
            ->assertOk()
            ->assertJsonCount(TableQuery::PER_PAGE + 2, 'customers');
    }

    public function test_customers_are_searched_by_number_and_sorted_on_the_server()
    {
        $anna = Customer::factory()->for($this->corporation)->create(['name' => 'Anna']);
        Customer::factory()->for($this->corporation)->create(['name' => 'Bo']);
        Customer::factory()->for($this->corporation)->create(['name' => 'Carl']);
        Identity::factory()->create(['corporation_id' => $this->corporation->id, 'customer_id' => $anna->id, 'value' => '+4520123456']);

        $this->actingAs($this->user)->getJson('/api/customers?page=1&q=2012')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Anna');

        $this->actingAs($this->user)->getJson('/api/customers?page=1&sort=name&dir=desc')
            ->assertJsonPath('data.0.name', 'Carl')
            ->assertJsonPath('data.2.name', 'Anna');
    }

    public function test_a_column_that_cannot_be_sorted_is_refused()
    {
        $this->actingAs($this->user)->getJson('/api/customers?page=1&sort=password')
            ->assertJsonValidationErrors('sort');
    }

    public function test_sager_count_their_views_over_the_same_search()
    {
        $bo = Customer::factory()->for($this->corporation)->create(['name' => 'Bo']);
        $anna = Customer::factory()->for($this->corporation)->create(['name' => 'Anna']);
        CaseFile::factory()->for($bo)->create(['title' => 'Tag på carport']);
        CaseFile::factory()->for($anna)->create(['title' => 'Tag på hus']);
        CaseFile::factory()->for($anna)->closed()->create(['title' => 'Tag på skur']);
        CaseFile::factory()->for($anna)->create(['title' => 'Vinduer']);

        $this->actingAs($this->user)->getJson('/api/cases?page=1&q=tag&sort=customer')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.customer.name', 'Anna')
            ->assertJsonPath('counts', ['open' => 2, 'closed' => 1, 'all' => 3]);
    }

    public function test_staff_and_broadcasts_answer_the_table_too()
    {
        $this->corporation->staff()->create(['name' => 'Søren Smed', 'email' => 'soren@firma.dk']);

        $this->actingAs($this->user)->getJson('/api/staff?page=1&q=smed')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Søren Smed');

        $this->corporation->broadcasts()->create(['user_id' => $this->user->id, 'audience' => 'customers', 'subject' => 'Sendt', 'sent_at' => now()]);
        $this->corporation->broadcasts()->create(['user_id' => $this->user->id, 'audience' => 'customers', 'subject' => 'Kladde']);

        // Drafts first by default.
        $this->actingAs($this->user)->getJson('/api/broadcasts?page=1')
            ->assertJsonPath('data.0.subject', 'Kladde')
            ->assertJsonPath('data.1.subject', 'Sendt')
            ->assertJsonPath('counts', ['all' => 2, 'draft' => 1, 'sent' => 1]);

        // The tabs narrow to one side.
        $this->actingAs($this->user)->getJson('/api/broadcasts?page=1&status=sent')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject', 'Sendt');
        $this->actingAs($this->user)->getJson('/api/broadcasts?page=1&status=draft')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject', 'Kladde');
    }
}
