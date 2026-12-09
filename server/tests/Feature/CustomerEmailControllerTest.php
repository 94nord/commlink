<?php

namespace Tests\Feature;

use App\Enums\AddressType;
use App\Models\Customer;
use App\Models\Identity;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerEmailControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_mailbox_can_be_added_to_a_customer()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->create();

        $this->actingAs($user)
            ->postJson("/api/customers/{$customer->id}/emails", ['email' => 'ny@example.com'])
            ->assertCreated()
            ->assertJsonPath('email.value', 'ny@example.com');

        $this->assertSame('ny@example.com', $customer->fresh()->email);
    }

    public function test_a_customer_can_hold_more_than_one_mailbox()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->withEmail('first@example.com')->create();

        $this->actingAs($user)
            ->postJson("/api/customers/{$customer->id}/emails", ['email' => 'second@example.com'])
            ->assertCreated();

        // Adding is adding, not replacing — the form that replaced the one
        // mailbox is gone.
        $this->assertSame(2, $customer->identities()->where('address_type', AddressType::Email)->count());
    }

    public function test_adding_the_same_mailbox_twice_is_not_an_error()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->withEmail('same@example.com')->create();

        $this->actingAs($user)
            ->postJson("/api/customers/{$customer->id}/emails", ['email' => 'same@example.com'])
            ->assertCreated();

        $this->assertSame(1, $customer->identities()->where('address_type', AddressType::Email)->count());
    }

    public function test_a_mailbox_another_named_customer_holds_is_refused()
    {
        $user = User::factory()->create();
        Customer::factory()->for($user->corporation)->withEmail('taken@example.com')->create(['name' => 'Anna Larsen']);
        $customer = Customer::factory()->for($user->corporation)->withEmail('mine@example.com')->create();

        // Named holders keep what is theirs. An unnamed one would be folded
        // in instead — that is the whole point of putting uniqueness in the
        // action rather than a validation rule.
        $this->actingAs($user)
            ->postJson("/api/customers/{$customer->id}/emails", ['email' => 'taken@example.com'])
            ->assertJsonValidationErrors('email');

        $this->assertSame('mine@example.com', $customer->fresh()->email);
    }

    public function test_a_mailbox_is_required_and_must_look_like_one()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->create();

        $this->actingAs($user)
            ->postJson("/api/customers/{$customer->id}/emails", [])
            ->assertJsonValidationErrors('email');

        $this->actingAs($user)
            ->postJson("/api/customers/{$customer->id}/emails", ['email' => 'not-an-email'])
            ->assertJsonValidationErrors('email');
    }

    public function test_a_quiet_mailbox_is_simply_removed()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->withEmail('quiet@example.com')->create();
        $identity = $customer->identities()->where('address_type', AddressType::Email)->firstOrFail();

        $this->actingAs($user)
            ->deleteJson("/api/customers/{$customer->id}/emails/{$identity->id}")
            ->assertNoContent();

        $this->assertNull($customer->fresh()->email);
        $this->assertSoftDeleted($identity);
    }

    public function test_a_mailbox_that_carried_messages_is_unlinked_and_its_history_survives()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->withEmail('busy@example.com')->create(['name' => 'Bo']);
        $identity = $customer->identities()->where('address_type', AddressType::Email)->firstOrFail();
        $thread = Thread::factory()->create([
            'corporation_id' => $user->corporation_id,
            'identity_id' => $identity->id,
        ]);
        $message = Message::factory()->create([
            'corporation_id' => $user->corporation_id,
            'thread_id' => $thread->id,
        ]);

        $this->actingAs($user)
            ->deleteJson("/api/customers/{$customer->id}/emails/{$identity->id}")
            ->assertNoContent();

        // The address moves to a fresh unnamed person, taking what was said
        // on it. Nothing is destroyed — those messages happened.
        $identity->refresh();
        $this->assertNull($identity->deleted_at);
        $this->assertNotSame($customer->id, $identity->customer_id);
        $this->assertFalse($identity->customer->isNamed());
        $this->assertDatabaseHas('messages', ['id' => $message->id]);
        $this->assertNull($customer->fresh()->email);
    }

    public function test_another_corporations_customer_is_not_found()
    {
        $user = User::factory()->create();
        $other = Customer::factory()->create();

        $this->actingAs($user)
            ->postJson("/api/customers/{$other->id}/emails", ['email' => 'ny@example.com'])
            ->assertNotFound();
    }

    public function test_a_mailbox_on_somebody_else_cannot_be_removed_through_this_customer()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->create();
        $someoneElse = Customer::factory()->for($user->corporation)->withEmail('theirs@example.com')->create();
        $identity = $someoneElse->identities()->where('address_type', AddressType::Email)->firstOrFail();

        $this->actingAs($user)
            ->deleteJson("/api/customers/{$customer->id}/emails/{$identity->id}")
            ->assertNotFound();

        $this->assertSame('theirs@example.com', $someoneElse->fresh()->email);
    }

    public function test_a_mailbox_shows_up_in_the_customers_emails_but_not_their_phones()
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->for($user->corporation)->create();
        Identity::factory()->create([
            'corporation_id' => $user->corporation_id,
            'customer_id' => $customer->id,
            'address_type' => AddressType::Phone,
            'value' => '+4520123456',
        ]);

        $this->actingAs($user)
            ->postJson("/api/customers/{$customer->id}/emails", ['email' => 'both@example.com'])
            ->assertCreated();

        $this->actingAs($user)
            ->getJson("/api/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('customer.emails.0.value', 'both@example.com')
            ->assertJsonCount(1, 'customer.emails')
            ->assertJsonPath('customer.phones.0.value', '+4520123456')
            ->assertJsonCount(1, 'customer.phones');
    }
}
