<?php

namespace Tests\Feature\Inbox;

use App\Enums\AddressType;
use App\Enums\Channel;
use App\Enums\MessageDirection;
use App\Models\CaseFile;
use App\Models\Conversation;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Identity;
use App\Models\InboxView;
use App\Models\Message;
use App\Models\Tag;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Filters, server-side search and visninger on the inbox list
 * (docs/cases-plan.md, slice 6).
 */
class ConversationFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Corporation $corporation;

    private User $user;

    private int $numbers = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->corporation = Corporation::factory()->create();
        $this->user = User::factory()->for($this->corporation)->create();
    }

    public function test_a_tag_matches_on_the_person_or_on_a_sag_their_messages_are_about()
    {
        $tag = $this->tag('Blok 12');
        $onPerson = $this->conversation('Anna');
        $onPerson->customer->tags()->attach($tag->id);
        $onSag = $this->conversation('Bo');
        $sag = CaseFile::factory()->for($onSag->customer)->create();
        $sag->tags()->attach($tag->id);
        $onSag->lastMessage->update(['case_file_id' => $sag->id]);
        $this->conversation('Carl');

        $this->assertNames(['Anna', 'Bo'], "?tag[]={$tag->id}");
    }

    public function test_several_tags_must_all_match()
    {
        $a = $this->tag('A');
        $b = $this->tag('B');
        $both = $this->conversation('Anna');
        $both->customer->tags()->attach([$a->id, $b->id]);
        $one = $this->conversation('Bo');
        $one->customer->tags()->attach($a->id);

        $this->assertNames(['Anna'], "?tag[]={$a->id}&tag[]={$b->id}");
    }

    public function test_channel_and_case_narrow_the_list()
    {
        $sms = $this->conversation('Anna', Channel::Sms);
        $email = $this->conversation('Bo', Channel::Email);
        $sag = CaseFile::factory()->for($email->customer)->create();
        $email->lastMessage->update(['case_file_id' => $sag->id]);

        $this->assertNames(['Bo'], '?channel=email');
        $this->assertNames(['Anna'], '?channel=sms');
        $this->assertNames(['Bo'], '?case=has');
        $this->assertNames(['Anna'], '?case=none');
    }

    public function test_search_finds_a_name_an_address_a_case_number_or_words_in_a_message()
    {
        $this->conversation('Anna Larsen', body: 'Radiatoren drypper');
        $bo = $this->conversation('Bo', body: 'Hej');
        CaseFile::factory()->for($bo->customer)->create(['reference' => 'SAG-1042']);
        $this->conversation('Carl', body: 'Hej');

        $this->assertNames(['Anna Larsen'], '?q=larsen');
        $this->assertNames(['Anna Larsen'], '?q=DRYPPER');
        $this->assertNames(['Bo'], '?q=1042');
        $this->assertNames(['Carl'], '?q=4520000003');
        // A wildcard typed in is a character, not a wildcard.
        $this->assertNames([], '?q=%25');
    }

    public function test_the_list_is_open_unless_the_archive_is_asked_for()
    {
        $this->conversation('Anna');
        $this->conversation('Bo')->update(['status' => 'archived']);

        $this->assertNames(['Anna'], '');
        $this->assertNames(['Bo'], '?status=archived');
    }

    public function test_a_view_saved_on_the_old_awaiting_status_now_shows_open()
    {
        $this->conversation('Anna');
        $view = $this->corporation->inboxViews()->create(['name' => 'Gammel', 'filters' => ['status' => 'awaiting'], 'position' => 0]);

        $this->actingAs($this->user)->getJson('/api/inbox-views')->assertJsonPath('views.0.filters.status', 'open');
        $this->actingAs($this->user)->getJson('/api/conversations/counts')->assertJsonPath("views.{$view->id}", 1);
    }

    public function test_a_view_is_saved_for_the_whole_firm_and_counted_in_the_sidebar()
    {
        $tag = $this->tag('VIP');
        $anna = $this->conversation('Anna');
        $anna->customer->tags()->attach($tag->id);
        $this->conversation('Bo');
        $foreignTag = Tag::factory()->create();

        $id = $this->actingAs($this->user)->postJson('/api/inbox-views', [
            'name' => 'VIP-kunder',
            'filters' => ['status' => 'open', 'tags' => [$tag->id, $foreignTag->id], 'q' => '  '],
        ])->assertCreated()
            ->assertJsonPath('view.filters', ['status' => 'open', 'tags' => [$tag->id], 'channel' => null, 'case' => null, 'q' => null])
            ->json('view.id');

        $colleague = User::factory()->for($this->corporation)->create();
        $this->actingAs($colleague)->getJson('/api/inbox-views')->assertJsonPath('views.0.name', 'VIP-kunder');
        $this->actingAs($colleague)->getJson('/api/conversations/counts')
            ->assertJsonPath('open', 2)
            ->assertJsonPath("views.{$id}", 1);

        $this->assertSame(1, Event::where('type', 'inbox_view.created')->count());
    }

    public function test_a_view_can_be_renamed_reordered_and_deleted_but_only_by_its_firm()
    {
        $first = $this->savedView('Første');
        $second = $this->savedView('Anden');

        $this->actingAs($this->user)->patchJson("/api/inbox-views/{$first->id}", ['name' => 'Omdøbt'])->assertOk()->assertJsonPath('view.name', 'Omdøbt');
        $this->actingAs($this->user)->postJson('/api/inbox-views/reorder', ['ids' => [$second->id, $first->id]])
            ->assertOk()
            ->assertJsonPath('views.0.id', $second->id);

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->patchJson("/api/inbox-views/{$first->id}", ['name' => 'Nej'])->assertNotFound();
        $this->actingAs($stranger)->deleteJson("/api/inbox-views/{$first->id}")->assertNotFound();
        $this->actingAs($stranger)->postJson('/api/inbox-views/reorder', ['ids' => [$first->id]])->assertJsonValidationErrors('ids.0');

        $this->actingAs($this->user)->deleteJson("/api/inbox-views/{$first->id}")->assertNoContent();
        $this->assertModelMissing($first);
    }

    /**
     * @param  list<string>  $expected
     */
    private function assertNames(array $expected, string $query): void
    {
        $names = collect($this->actingAs($this->user)->getJson('/api/conversations'.$query)->assertOk()->json('conversations'))
            ->pluck('displayName')->sort()->values()->all();

        $this->assertSame($expected, $names, "for {$query}");
    }

    private function tag(string $name): Tag
    {
        return Tag::factory()->create(['corporation_id' => $this->corporation->id, 'name' => $name]);
    }

    private function savedView(string $name): InboxView
    {
        return $this->corporation->inboxViews()->create(['name' => $name, 'filters' => ['status' => 'open'], 'position' => 0]);
    }

    private function conversation(string $name, Channel $channel = Channel::Sms, string $body = 'Hej'): Conversation
    {
        $this->numbers++;
        $customer = Customer::factory()->for($this->corporation)->create(['name' => $name]);
        $identity = Identity::factory()->create([
            'corporation_id' => $this->corporation->id,
            'customer_id' => $customer->id,
            'address_type' => $channel === Channel::Email ? AddressType::Email : AddressType::Phone,
            'value' => $channel === Channel::Email ? "person{$this->numbers}@example.com" : '+452000000'.$this->numbers,
        ]);
        $thread = Thread::factory()->create(['corporation_id' => $this->corporation->id, 'identity_id' => $identity->id]);
        $message = Message::factory()->create([
            'corporation_id' => $this->corporation->id,
            'thread_id' => $thread->id,
            'channel' => $channel,
            'direction' => MessageDirection::Inbound,
            'body' => $body,
            'sent_at' => now()->subHour(),
        ]);

        return Conversation::factory()->forCustomer($customer)->create([
            'last_message_id' => $message->id,
            'last_message_at' => $message->sent_at,
        ]);
    }
}
