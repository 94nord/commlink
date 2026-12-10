<?php

namespace Tests\Feature\Invitations;

use App\Enums\InvitationStatus;
use App\Enums\Module;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Slice 3 of docs/invitations-plan.md: drafting an invitation — saved whole,
 * previewed from the form as it is, deleted only while a draft.
 *
 * Visit day: Tuesday 2027-01-12, 10:00–12:00 Copenhagen time, one-hour
 * visits. "Now" is a week earlier.
 */
class InvitationDraftTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Staff $mads;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-05 09:00', 'Europe/Copenhagen')->utc());

        $this->user = User::factory()->admin()->create();
        $this->user->corporation->modules()->create(['module' => Module::Invitations]);
        $this->mads = Staff::factory()->for($this->user->corporation)->create(['name' => 'Mads']);
    }

    public function test_a_draft_is_created_with_its_schedule_and_recipients()
    {
        $customer = Customer::factory()->for($this->user->corporation)->create(['name' => 'Jensen', 'address' => 'Vestergade 4, 2. tv']);

        $response = $this->actingAs($this->user)->postJson('/api/invitations', $this->draft([
            'recipients' => [
                ['customer_id' => $customer->id, 'address' => 'Vestergade 4, 2. tv'],
                ['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4, 3. th'],
            ],
        ]))->assertCreated();

        $response
            ->assertJsonPath('invitation.status', 'draft')
            ->assertJsonPath('invitation.title', 'Inspektion, Vestergade 4')
            ->assertJsonPath('invitation.timezone', 'Europe/Copenhagen')
            ->assertJsonPath('invitation.schedule.visit_minutes', 60)
            ->assertJsonPath('invitation.schedule.staff_ids', [$this->mads->id])
            ->assertJsonPath('invitation.schedule.days.0.starts_at', '10:00')
            ->assertJsonPath('invitation.recipients.0.name', 'Jensen')
            ->assertJsonPath('invitation.recipients.1.name', 'Ole Madsen')
            ->assertJsonPath('invitation.recipients.1.customer_id', null);

        $this->assertTrue(Event::where('type', 'invitation.created')->exists());
    }

    public function test_a_new_person_is_not_a_customer_until_the_invitation_is_sent()
    {
        $before = Customer::count();

        $this->actingAs($this->user)->postJson('/api/invitations', $this->draft([
            'recipients' => [['email' => 'ole@example.com', 'name' => 'Ole Madsen', 'address' => 'Vestergade 4']],
        ]))->assertCreated();

        $this->assertSame($before, Customer::count());
    }

    public function test_an_email_that_belongs_to_a_customer_links_to_them_without_changing_them()
    {
        $customer = Customer::factory()->for($this->user->corporation)->withEmail('jens@example.com')
            ->create(['name' => 'Jens Hansen', 'address' => 'Nørregade 1']);

        $this->actingAs($this->user)->postJson('/api/invitations', $this->draft([
            'recipients' => [['email' => 'JENS@example.com', 'name' => 'J. Hansen', 'address' => 'Vestergade 4, 1. th']],
        ]))
            ->assertCreated()
            ->assertJsonPath('invitation.recipients.0.customer_id', $customer->id)
            ->assertJsonPath('invitation.recipients.0.name', 'Jens Hansen')
            ->assertJsonPath('invitation.recipients.0.address', 'Vestergade 4, 1. th');

        $this->assertSame('Jens Hansen', $customer->fresh()->name);
        $this->assertSame('Nørregade 1', $customer->fresh()->address);
    }

    public function test_the_same_customer_at_the_same_address_is_saved_once()
    {
        $customer = Customer::factory()->for($this->user->corporation)->create();

        $this->actingAs($this->user)->postJson('/api/invitations', $this->draft([
            'recipients' => [
                ['customer_id' => $customer->id, 'address' => 'Vestergade 4, 2. tv'],
                ['customer_id' => $customer->id, 'address' => 'vestergade 4,  2. TV'],
                ['customer_id' => $customer->id, 'address' => 'Vestergade 4, 3. th'],
            ],
        ]))
            ->assertCreated()
            ->assertJsonCount(2, 'invitation.recipients');
    }

    public function test_a_new_row_needs_email_name_and_address()
    {
        $this->actingAs($this->user)->postJson('/api/invitations', $this->draft([
            'recipients' => [['email' => 'ole@example.com']],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['recipients.0.name', 'recipients.0.address']);
    }

    public function test_a_customer_from_the_list_may_lack_an_address_on_a_draft()
    {
        $customer = Customer::factory()->for($this->user->corporation)->create(['address' => null]);

        $this->actingAs($this->user)->postJson('/api/invitations', $this->draft([
            'recipients' => [['customer_id' => $customer->id, 'address' => null]],
        ]))->assertCreated();
    }

    public function test_another_firms_customer_or_staff_is_refused()
    {
        $outsider = Customer::factory()->create();
        $foreignStaff = Staff::factory()->create();

        $this->actingAs($this->user)->postJson('/api/invitations', $this->draft([
            'schedule' => ['staff_ids' => [$foreignStaff->id]] + $this->draft()['schedule'],
            'recipients' => [['customer_id' => $outsider->id, 'address' => 'X']],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['schedule.staff_ids.0', 'recipients.0.customer_id']);
    }

    public function test_a_window_must_end_after_it_starts()
    {
        $draft = $this->draft();
        $draft['schedule']['days'][0]['ends_at'] = '09:00';

        $this->actingAs($this->user)->postJson('/api/invitations', $draft)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('schedule.days.0.ends_at');
    }

    public function test_the_deadline_is_local_time_and_may_not_be_after_the_last_visit_day()
    {
        $this->actingAs($this->user)->postJson('/api/invitations', $this->draft(['deadline' => '2027-01-13T08:00']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('deadline');

        $response = $this->actingAs($this->user)
            ->postJson('/api/invitations', $this->draft(['deadline' => '2027-01-11T23:59']))
            ->assertCreated()
            ->assertJsonPath('invitation.deadline', '2027-01-11T23:59');

        $invitation = Invitation::find($response->json('invitation.id'));
        $this->assertSame('2027-01-11 22:59:00', $invitation->deadline_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_saving_replaces_the_draft_whole()
    {
        $id = $this->actingAs($this->user)->postJson('/api/invitations', $this->draft([
            'recipients' => [['email' => 'ole@example.com', 'name' => 'Ole', 'address' => 'A']],
        ]))->json('invitation.id');

        $draft = $this->draft(['title' => 'Ny titel', 'recipients' => []]);
        $draft['schedule']['days'][] = ['date' => '2027-01-13', 'starts_at' => '09:00', 'ends_at' => '10:00'];

        $this->actingAs($this->user)->putJson("/api/invitations/{$id}", $draft)
            ->assertOk()
            ->assertJsonPath('invitation.title', 'Ny titel')
            ->assertJsonCount(2, 'invitation.schedule.days')
            ->assertJsonCount(0, 'invitation.recipients');

        $this->assertTrue(Event::where('type', 'invitation.updated')->exists());
    }

    public function test_only_a_draft_can_be_saved_or_deleted()
    {
        $invitation = Invitation::factory()->sent()->for($this->user->corporation)->create();

        $this->actingAs($this->user)->putJson("/api/invitations/{$invitation->id}", $this->draft())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->actingAs($this->user)->deleteJson("/api/invitations/{$invitation->id}")
            ->assertUnprocessable();

        $this->assertNotNull($invitation->fresh());
    }

    public function test_a_draft_can_be_deleted()
    {
        $id = $this->actingAs($this->user)->postJson('/api/invitations', $this->draft())->json('invitation.id');

        $this->actingAs($this->user)->deleteJson("/api/invitations/{$id}")->assertNoContent();

        $this->assertNull(Invitation::find($id));
        $this->assertTrue(Event::where('type', 'invitation.deleted')->exists());
    }

    public function test_another_firms_draft_is_not_found()
    {
        $other = Invitation::factory()->create();

        $this->actingAs($this->user)->getJson("/api/invitations/{$other->id}")->assertNotFound();
        $this->actingAs($this->user)->putJson("/api/invitations/{$other->id}", $this->draft())->assertNotFound();
        $this->actingAs($this->user)->deleteJson("/api/invitations/{$other->id}")->assertNotFound();
    }

    public function test_the_list_filters_by_status_and_counts_recipients()
    {
        $this->actingAs($this->user)->postJson('/api/invitations', $this->draft([
            'recipients' => [['email' => 'ole@example.com', 'name' => 'Ole', 'address' => 'A']],
        ]));
        Invitation::factory()->sent()->for($this->user->corporation)->create();

        $this->actingAs($this->user)->getJson('/api/invitations?status=draft')
            ->assertOk()
            ->assertJsonCount(1, 'invitations')
            ->assertJsonPath('invitations.0.recipients_count', 1)
            ->assertJsonPath('invitations.0.booked_count', 0);

        $this->actingAs($this->user)->getJson('/api/invitations')->assertJsonCount(2, 'invitations');
    }

    public function test_the_preview_counts_times_against_recipients_without_saving()
    {
        $before = Invitation::count();

        $this->actingAs($this->user)->postJson('/api/invitations/preview', $this->draft([
            'title' => null,
            'recipients' => [
                ['email' => 'a@example.com', 'name' => 'A', 'address' => 'A'],
                ['email' => 'b@example.com', 'name' => 'B', 'address' => 'B'],
                ['email' => 'c@example.com', 'name' => 'C', 'address' => 'C'],
            ],
        ]))
            ->assertOk()
            ->assertJsonPath('counts', ['staff' => 1, 'free' => 2, 'recipients' => 3, 'enough' => false])
            ->assertJsonPath('days.0.date', '2027-01-12')
            ->assertJsonPath('days.0.times', [['time' => '10:00', 'free' => 1], ['time' => '11:00', 'free' => 1]])
            ->assertJsonPath('default_deadline', '2027-01-11T23:59')
            ->assertJsonPath('warnings.0.code', 'too_few_times');

        $this->assertSame($before, Invitation::count());
    }

    public function test_the_preview_marks_each_recipient_row()
    {
        $known = Customer::factory()->for($this->user->corporation)->withEmail('jens@example.com')->create(['name' => 'Jens Hansen']);

        $this->actingAs($this->user)->postJson('/api/invitations/preview', $this->draft([
            'recipients' => [
                ['email' => 'jens@example.com', 'name' => 'J', 'address' => 'A'],
                ['email' => 'ny@example.com', 'name' => 'Ny', 'address' => 'B'],
                ['email' => 'ny@example.com', 'name' => 'Ny', 'address' => 'b'],
                ['email' => 'ikke-en-mail', 'name' => 'X', 'address' => 'C'],
            ],
        ]))
            ->assertOk()
            ->assertJsonPath('recipients.0.status', 'existing')
            ->assertJsonPath('recipients.0.customer', ['id' => $known->id, 'name' => 'Jens Hansen'])
            ->assertJsonPath('recipients.1.status', 'new')
            ->assertJsonPath('recipients.2.status', 'duplicate')
            ->assertJsonPath('recipients.3.status', 'invalid')
            ->assertJsonPath('recipients.3.errors', ['email'])
            ->assertJsonPath('counts.recipients', 2);
    }

    public function test_the_preview_renders_the_email_for_the_first_recipient()
    {
        $html = $this->actingAs($this->user)->postJson('/api/invitations/preview', $this->draft([
            'subject' => 'Inspektion af {adresse}',
            'body_html' => '<p>Kære {navn}</p><p>{link}</p><p>Svar senest {deadline}.</p>',
            'deadline' => '2027-01-11T23:59',
            'recipients' => [['email' => 'ole@example.com', 'name' => 'Ole <Madsen>', 'address' => 'Vestergade 4']],
        ]))->assertOk()->assertJsonPath('email.subject', 'Inspektion af Vestergade 4')->json('email.html');

        $this->assertStringContainsString('Kære Ole &lt;Madsen&gt;', $html);
        $this->assertStringContainsString('Book en tid</a>', $html);
        $this->assertStringContainsString('/b/eksempel', $html);
        $this->assertStringContainsString('11. januar kl. 23:59', $html);
    }

    public function test_the_preview_warns_about_a_deadline_placeholder_without_a_deadline()
    {
        $this->actingAs($this->user)->postJson('/api/invitations/preview', $this->draft([
            'body_html' => '<p>Svar senest {deadline}. {ukendt}</p>',
        ]))
            ->assertOk()
            ->assertJsonFragment(['code' => 'deadline_placeholder_without_deadline'])
            ->assertJsonFragment(['code' => 'unknown_placeholders', 'placeholders' => ['ukendt']])
            ->assertJsonFragment(['code' => 'no_email_address']);
    }

    public function test_the_options_list_staff_and_placeholders()
    {
        $this->actingAs($this->user)->getJson('/api/invitations/options')
            ->assertOk()
            ->assertJsonPath('timezone', 'Europe/Copenhagen')
            ->assertJsonPath('placeholders', ['navn', 'adresse', 'link'])
            ->assertJsonPath('has_email_address', false)
            ->assertJsonFragment(['id' => $this->mads->id, 'name' => 'Mads']);
    }

    public function test_none_of_it_is_reachable_without_the_module()
    {
        $this->user->corporation->modules()->delete();

        $this->actingAs($this->user)->postJson('/api/invitations', $this->draft())->assertNotFound();
        $this->actingAs($this->user)->postJson('/api/invitations/preview', $this->draft())->assertNotFound();
        $this->actingAs($this->user)->getJson('/api/invitations/options')->assertNotFound();
    }

    public function test_a_draft_starts_as_a_draft_and_keeps_its_status()
    {
        $id = $this->actingAs($this->user)->postJson('/api/invitations', $this->draft(['status' => 'sent']))->json('invitation.id');

        $this->assertSame(InvitationStatus::Draft, Invitation::find($id)->status);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function draft(array $overrides = []): array
    {
        return array_replace([
            'title' => 'Inspektion, Vestergade 4',
            'subject' => 'Inspektion af din lejlighed',
            'body_html' => '<p>Kære {navn}</p><p>{link}</p>',
            'deadline' => null,
            'schedule' => [
                'visit_minutes' => 60,
                'gap_minutes' => 0,
                'rounding_minutes' => 60,
                'notice_hours' => 24,
                'staff_ids' => [$this->mads->id],
                'days' => [['date' => '2027-01-12', 'starts_at' => '10:00', 'ends_at' => '12:00']],
                'breaks' => [],
            ],
            'recipients' => [],
        ], $overrides);
    }
}
