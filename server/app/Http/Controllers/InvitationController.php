<?php

namespace App\Http\Controllers;

use App\Enums\AddressType;
use App\Enums\InvitationRecipientStatus;
use App\Enums\InvitationStatus;
use App\Http\Requests\InvitationDraftRequest;
use App\Invitations\Actions\BookingAction;
use App\Invitations\Content\InvitationRenderer;
use App\Invitations\Drafts\DraftPreview;
use App\Invitations\Drafts\SaveDraft;
use App\Invitations\Sending\SendInvitation;
use App\Models\BookingScheduleBreak;
use App\Models\BookingScheduleDay;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use App\Support\EventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Invitationer — see docs/invitations-plan.md. Every route here sits behind
 * `module:invitations`.
 *
 * So far an invitation can be drafted, saved, previewed and deleted (slice
 * 3). A draft is saved whole: the form sends everything every time.
 */
class InvitationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::enum(InvitationStatus::class)],
        ]);

        $invitations = $request->user()->corporation->invitations()
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->with('bookingSchedule:id,invitation_id,timezone')
            ->withCount([
                'recipients',
                'recipients as failed_count' => fn ($query) => $query->where('status', InvitationRecipientStatus::Failed),
                'bookings as booked_count' => fn ($query) => $query->whereNull('bookings.cancelled_at'),
            ])
            ->latest('updated_at')
            ->get();

        return response()->json([
            'invitations' => $invitations->map(fn (Invitation $invitation) => [
                'id' => $invitation->id,
                'title' => $invitation->title,
                'status' => $invitation->status,
                'deadline_at' => $invitation->deadline_at
                    ?->setTimezone($this->timezoneOf($invitation, $request))
                    ->toIso8601String(),
                'timezone' => $this->timezoneOf($invitation, $request),
                'recipients_count' => $invitation->recipients_count,
                'booked_count' => $invitation->booked_count,
                'failed_count' => $invitation->failed_count,
                'sent_at' => $invitation->sent_at?->toIso8601String(),
                'updated_at' => $invitation->updated_at->toIso8601String(),
            ]),
        ]);
    }

    /**
     * What the form needs to offer: the bookable staff, the placeholders,
     * the zone its times are in, and whether the firm can send at all.
     */
    public function options(Request $request, InvitationRenderer $renderer): JsonResponse
    {
        $corporation = $request->user()->corporation;

        return response()->json([
            'staff' => $corporation->staff()->orderBy('name')->get(['id', 'name']),
            'timezone' => $corporation->timezone,
            'placeholders' => $renderer->placeholders(BookingAction::KEY, false),
            'has_email_address' => $corporation->primaryAddress(AddressType::Email) !== null,
        ]);
    }

    public function store(InvitationDraftRequest $request, SaveDraft $save): JsonResponse
    {
        $invitation = $save->handle($request->user()->corporation, null, $request->validated(), $request->user());

        return response()->json(['invitation' => $this->present($invitation)], 201);
    }

    public function show(Request $request, int $invitation): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);

        return response()->json(['invitation' => $this->present($invitation)]);
    }

    public function update(InvitationDraftRequest $request, int $invitation, SaveDraft $save): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $invitation = $corporation->invitations()->findOrFail($invitation);

        $invitation = $save->handle($corporation, $invitation, $request->validated(), $request->user());

        return response()->json(['invitation' => $this->present($invitation)]);
    }

    /**
     * Computed from the form as sent, saved or not. Nothing is written.
     */
    public function preview(InvitationDraftRequest $request, DraftPreview $preview): JsonResponse
    {
        return response()->json($preview->build(
            $request->user()->corporation,
            $request->validated(),
            $request->timezone(),
        ));
    }

    /**
     * Sends a saved draft. The emails go out in the background, one job per
     * recipient; what this answers with is the invitation as sent, with each
     * recipient still pending until their job has run.
     */
    public function send(Request $request, int $invitation, SendInvitation $send): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);

        $invitation = $send->handle($invitation, $request->user());

        return response()->json(['invitation' => $this->present($invitation->refresh())]);
    }

    /**
     * Only a draft can be deleted (decision 23); a sent invitation is closed.
     */
    public function destroy(Request $request, int $invitation): Response
    {
        $corporation = $request->user()->corporation;
        $invitation = $corporation->invitations()->findOrFail($invitation);

        if ($invitation->status !== InvitationStatus::Draft) {
            throw ValidationException::withMessages(['status' => __('invitations.not_a_draft')]);
        }

        EventRecorder::record($corporation, 'invitation.deleted', subject: $invitation, payload: ['title' => $invitation->title]);

        $invitation->delete();

        return response()->noContent();
    }

    /**
     * The draft in the same shape the form sends it, so the form can load
     * what it saved — plus what the form shows about each recipient.
     *
     * @return array<string, mixed>
     */
    private function present(Invitation $invitation): array
    {
        $invitation->load(['bookingSchedule.staff', 'bookingSchedule.days', 'bookingSchedule.breaks', 'recipients.customer']);
        $schedule = $invitation->bookingSchedule;
        $timezone = $schedule?->timezone ?? $invitation->corporation->timezone;

        return [
            'id' => $invitation->id,
            'title' => $invitation->title,
            'status' => $invitation->status,
            'action' => $invitation->action,
            'subject' => $invitation->subject,
            'body_html' => $invitation->body_html,
            'timezone' => $timezone,
            'deadline' => $invitation->deadline_at?->setTimezone($timezone)->format('Y-m-d\TH:i'),
            'schedule' => $schedule === null ? null : [
                'visit_minutes' => $schedule->visit_minutes,
                'gap_minutes' => $schedule->gap_minutes,
                'rounding_minutes' => $schedule->rounding_minutes,
                'notice_hours' => $schedule->notice_hours,
                'staff_ids' => $schedule->staff->pluck('id')->values(),
                'days' => $schedule->days
                    ->sortBy(fn (BookingScheduleDay $day) => [$day->date->format('Y-m-d'), $day->staff_id ?? 0])
                    ->map(fn (BookingScheduleDay $day) => [
                        'date' => $day->date->format('Y-m-d'),
                        'starts_at' => substr($day->starts_at, 0, 5),
                        'ends_at' => substr($day->ends_at, 0, 5),
                        'staff_id' => $day->staff_id,
                    ])->values(),
                'breaks' => $schedule->breaks->map(fn (BookingScheduleBreak $break) => [
                    'date' => $break->date?->format('Y-m-d'),
                    'starts_at' => substr($break->starts_at, 0, 5),
                    'ends_at' => substr($break->ends_at, 0, 5),
                    'staff_id' => $break->staff_id,
                ])->values(),
            ],
            'recipients' => $invitation->recipients->map(fn (InvitationRecipient $recipient) => [
                'id' => $recipient->id,
                'customer_id' => $recipient->customer_id,
                'name' => $recipient->customer?->name ?? $recipient->name,
                'email' => $recipient->customer?->email ?? $recipient->email,
                'address' => $recipient->address,
                'status' => $recipient->status,
                'failure' => $recipient->failure,
            ])->values(),
        ];
    }

    private function timezoneOf(Invitation $invitation, Request $request): string
    {
        return $invitation->bookingSchedule?->timezone ?? $request->user()->corporation->timezone;
    }
}
