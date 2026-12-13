<?php

namespace App\Invitations\Managing;

use App\Enums\InvitationRecipientStatus;
use App\Enums\InvitationStatus;
use App\Invitations\Drafts\RecipientRows;
use App\Invitations\Sending\SendInvitation;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use App\Models\User;
use App\Support\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds recipients to an invitation that has gone out (decision 33). They are
 * the same kind of rows the draft form takes, resolved the same way, and
 * each is sent the invitation at once, with the content as it stands.
 *
 * Someone already on the invitation at the same address is a duplicate and
 * is left out, as it would be in the form; so is a repeat within the rows
 * given. A removed recipient is not on it any more and can be added again.
 */
class AddRecipients
{
    public function __construct(
        private readonly RecipientRows $rows,
        private readonly SendInvitation $send,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{added: int, skipped: int}
     */
    public function handle(Invitation $invitation, array $rows, User $user): array
    {
        $added = DB::transaction(function () use ($invitation, $rows, $user) {
            $invitation = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);
            $invitation->load(['corporation', 'recipients']);

            if ($invitation->status !== InvitationStatus::Sent) {
                throw ValidationException::withMessages([
                    'invitation' => __($invitation->status === InvitationStatus::Closed ? 'invitations.closed_cannot_add' : 'invitations.not_sent'),
                ]);
            }

            $this->send->refuseWithoutEmail($invitation->corporation);

            $current = $invitation->recipients
                ->where('status', '!=', InvitationRecipientStatus::Removed)
                ->whereNotNull('customer_id')
                ->map(fn (InvitationRecipient $r) => ['customer_id' => $r->customer_id, 'address' => $r->address])
                ->values()
                ->all();

            $resolved = array_slice($this->rows->resolve($invitation->corporation, [...$current, ...$rows]), count($current));

            $errors = [];
            foreach ($resolved as $index => $result) {
                foreach ($result['errors'] as $field) {
                    $errors["recipients.{$index}.{$field}"][] = __('invitations.recipient_row_invalid');
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $added = collect($resolved)
                ->filter(fn (array $result) => in_array($result['status'], ['customer', 'existing', 'new'], true))
                ->map(fn (array $result) => $invitation->recipients()->create($result['row'] + [
                    'corporation_id' => $invitation->corporation_id,
                    'status' => InvitationRecipientStatus::Pending,
                ])->load('customer.identities'))
                ->values();

            $problems = $this->send->recipientProblems($added);
            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }

            foreach ($added as $recipient) {
                $this->send->resolveCustomer($invitation, $recipient);
            }

            if ($added->isNotEmpty()) {
                EventRecorder::record($invitation->corporation, 'invitation.recipients_added', subject: $invitation, actor: $user, payload: [
                    'recipients' => $added->count(),
                ]);
            }

            return $added;
        });

        foreach ($added as $recipient) {
            SendInvitation::dispatchFor($recipient);
        }

        return ['added' => $added->count(), 'skipped' => count($rows) - $added->count()];
    }
}
