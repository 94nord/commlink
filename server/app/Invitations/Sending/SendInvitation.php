<?php

namespace App\Invitations\Sending;

use App\Enums\AddressType;
use App\Enums\ChannelStatus;
use App\Enums\CustomerKind;
use App\Enums\InvitationRecipientStatus;
use App\Enums\InvitationStatus;
use App\Inbox\ChannelAvailability;
use App\Invitations\Content\InvitationRenderer;
use App\Jobs\SendInvitationToRecipient;
use App\Models\Corporation;
use App\Models\Customer;
use App\Models\Identity;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use App\Models\User;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a draft into a sent invitation (slice 4 of docs/invitations-plan.md).
 *
 * Everything that would make a recipient's email wrong or impossible is
 * refused here, before anything changes: a send that half happens is worse
 * than one that does not. Then, in one transaction, new people become
 * customers and the invitation is marked sent; the emails themselves go out
 * one job per recipient once that has committed, so one bad address cannot
 * hold up the other 79.
 */
class SendInvitation
{
    public function __construct(
        private readonly ChannelAvailability $availability,
        private readonly InvitationRenderer $renderer,
    ) {}

    public function handle(Invitation $invitation, User $user): Invitation
    {
        $sent = DB::transaction(function () use ($invitation, $user): Invitation {
            // Locked, so a double click sends once: the second waits here,
            // then finds a sent invitation and is refused.
            $invitation = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);
            $invitation->load(['corporation', 'recipients.customer.identities']);

            $this->refuseUnsendable($invitation);

            foreach ($invitation->recipients as $recipient) {
                $this->resolveCustomer($invitation, $recipient);
            }

            $invitation->update([
                'status' => InvitationStatus::Sent,
                'sent_at' => CarbonImmutable::now(),
            ]);

            EventRecorder::record($invitation->corporation, 'invitation.sent', subject: $invitation, actor: $user, payload: [
                'recipients' => $invitation->recipients->count(),
            ]);

            return $invitation;
        });

        foreach ($sent->recipients as $recipient) {
            self::dispatchFor($recipient);
        }

        return $sent;
    }

    /**
     * Queues one recipient's email. Also the way in for a recipient added
     * after the invitation went out, who is sent on add.
     */
    public static function dispatchFor(InvitationRecipient $recipient): void
    {
        SendInvitationToRecipient::dispatch($recipient->id)->afterCommit();
    }

    private function refuseUnsendable(Invitation $invitation): void
    {
        if ($invitation->status !== InvitationStatus::Draft) {
            throw ValidationException::withMessages(['invitation' => __('invitations.already_sent')]);
        }

        $this->refuseWithoutEmail($invitation->corporation);

        $errors = [];
        $recipients = $invitation->recipients;

        if ($recipients->isEmpty()) {
            $errors['recipients'][] = __('invitations.no_recipients');
        }

        $errors = array_merge_recursive($errors, $this->recipientProblems($recipients));

        // A placeholder that cannot be filled would reach every recipient as
        // literal braces.
        $used = $this->renderer->used($invitation->subject.' '.$invitation->body_html);
        $allowed = $this->renderer->placeholders($invitation->action, $invitation->deadline_at !== null);

        if (in_array('deadline', $used, true) && $invitation->deadline_at === null) {
            $errors['body_html'][] = __('invitations.deadline_placeholder_without_deadline');
        }

        $unknown = array_values(array_diff($used, $allowed, ['deadline']));
        if ($unknown !== []) {
            $errors['body_html'][] = __('invitations.unknown_placeholders', [
                'placeholders' => implode(', ', array_map(fn ($p) => '{'.$p.'}', $unknown)),
            ]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Sending needs a working email channel (decision 30). Also checked when
     * recipients are added to an invitation already out.
     */
    public function refuseWithoutEmail(Corporation $corporation): void
    {
        if ($this->availability->forCorporation($corporation, AddressType::Email) !== ChannelStatus::Active) {
            throw ValidationException::withMessages([
                'invitation' => $corporation->primaryAddress(AddressType::Email) === null
                    ? __('invitations.no_email_address')
                    : __('invitations.email_not_available'),
            ]);
        }
    }

    /**
     * Recipients nobody could send to: no visit address, or a customer from
     * the list with no email.
     *
     * @param  iterable<InvitationRecipient>  $recipients
     * @return array<string, list<string>>
     */
    public function recipientProblems(iterable $recipients): array
    {
        $recipients = collect($recipients);
        $errors = [];

        $withoutAddress = $recipients->filter(fn (InvitationRecipient $r) => blank($r->address))->count();
        if ($withoutAddress > 0) {
            $errors['recipients'][] = trans_choice('invitations.recipients_missing_address', $withoutAddress, ['count' => $withoutAddress]);
        }

        $withoutEmail = $recipients->filter(fn (InvitationRecipient $r) => $r->customer_id !== null
            && $r->identity_id === null
            && $r->customer?->email === null)->count();
        if ($withoutEmail > 0) {
            $errors['recipients'][] = trans_choice('invitations.recipients_missing_email', $withoutEmail, ['count' => $withoutEmail]);
        }

        return $errors;
    }

    /**
     * Every recipient leaves here as a named customer with the identity the
     * email goes to (decision 8). A new person is created now and not at
     * draft time, so a draft that is deleted leaves nothing behind.
     */
    public function resolveCustomer(Invitation $invitation, InvitationRecipient $recipient): void
    {
        if ($recipient->customer_id !== null) {
            if ($recipient->identity_id === null) {
                $recipient->update([
                    'identity_id' => $recipient->customer->identities->firstWhere('address_type', AddressType::Email)?->id,
                    'status' => InvitationRecipientStatus::Pending,
                ]);
            }

            return;
        }

        $corporation = $invitation->corporation;
        $owner = Customer::findByEmail($corporation, (string) $recipient->email);

        if ($owner === null) {
            $owner = $corporation->customers()->create([
                'kind' => CustomerKind::Person,
                'name' => $recipient->name,
                'address' => $recipient->address,
            ]);

            $owner->identities()->create([
                'corporation_id' => $corporation->id,
                'address_type' => AddressType::Email,
                'value' => $recipient->email,
            ]);

            EventRecorder::record($corporation, 'customer.created', subject: $owner);
        } elseif (! $owner->isNamed()) {
            // Somebody who wrote in and was never named — the same person,
            // so they are named now and keep the conversation they started.
            $owner->update([
                'name' => $recipient->name,
                'address' => $owner->address ?? $recipient->address,
            ]);

            EventRecorder::record($corporation, 'customer.updated', subject: $owner);
        }
        // A named owner who appeared after the draft was saved is used as
        // they are, exactly like a match at draft time.

        $identity = Identity::query()
            ->where('customer_id', $owner->id)
            ->where('address_type', AddressType::Email)
            ->where('value', $recipient->email)
            ->first();

        $recipient->update([
            'customer_id' => $owner->id,
            'identity_id' => $identity?->id,
        ]);
    }
}
