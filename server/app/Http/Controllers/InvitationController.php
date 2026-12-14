<?php

namespace App\Http\Controllers;

use App\Enums\AddressType;
use App\Enums\InvitationRecipientStatus;
use App\Enums\InvitationStatus;
use App\Http\Requests\InvitationDraftRequest;
use App\Http\Requests\InvitationScheduleRequest;
use App\Invitations\Actions\BookingAction;
use App\Invitations\Booking\Availability;
use App\Invitations\Content\InvitationRenderer;
use App\Invitations\Drafts\DraftPreview;
use App\Invitations\Drafts\SaveDraft;
use App\Invitations\Managing\AddRecipients;
use App\Invitations\Managing\AdminBooking;
use App\Invitations\Managing\EditSchedule;
use App\Invitations\Managing\InvitationCalendar;
use App\Invitations\Managing\InvitationClosing;
use App\Invitations\Managing\RemoveRecipient;
use App\Invitations\Sending\SendInvitation;
use App\Models\BookingScheduleBreak;
use App\Models\BookingScheduleDay;
use App\Models\Invitation;
use App\Models\InvitationRecipient;
use App\Models\Staff;
use App\Support\EventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Invitationer — see docs/invitations-plan.md. Every route here sits behind
 * `module:invitations`.
 *
 * A draft is drafted, saved, previewed, sent or deleted (slices 3–4); it is
 * saved whole: the form sends everything every time. A sent invitation is
 * managed from its own page (slice 6): closed, reopened, recipients added
 * and removed, booked by hand from its calendar, and its rules edited.
 */
class InvitationController extends Controller
{
    public function __construct(
        private readonly Availability $availability,
        private readonly EditSchedule $editSchedule,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::enum(InvitationStatus::class)],
        ]);

        $invitations = $request->user()->corporation->invitations()
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->with('bookingSchedule:id,invitation_id,timezone')
            ->withCount([
                'recipients as recipients_count' => fn ($query) => $query->where('status', '!=', InvitationRecipientStatus::Removed),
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

    public function close(Request $request, int $invitation, InvitationClosing $closing): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);

        $closing->close($invitation, $request->user());

        return response()->json(['invitation' => $this->present($invitation->refresh())]);
    }

    public function reopen(Request $request, int $invitation, InvitationClosing $closing): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);

        $closing->reopen($invitation, $request->user());

        return response()->json(['invitation' => $this->present($invitation->refresh())]);
    }

    /**
     * Recipients added after sending get the invitation at once. The rows
     * are the form's: a customer from the list, or a new person.
     */
    public function addRecipients(Request $request, int $invitation, AddRecipients $add): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $invitation = $corporation->invitations()->findOrFail($invitation);

        $validated = $request->validate([
            'recipients' => ['required', 'array', 'min:1', 'max:1000'],
            'recipients.*.customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('corporation_id', $corporation->id)->whereNull('deleted_at')],
            'recipients.*.email' => ['required_without:recipients.*.customer_id', 'nullable', 'string', 'email', 'max:255'],
            'recipients.*.name' => ['required_without:recipients.*.customer_id', 'nullable', 'string', 'max:200'],
            'recipients.*.address' => ['nullable', 'string', 'max:255'],
        ]);

        $result = $add->handle($invitation, $validated['recipients'], $request->user());

        return response()->json($result + ['invitation' => $this->present($invitation->refresh())]);
    }

    public function removeRecipient(Request $request, int $invitation, int $recipient, RemoveRecipient $remove): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);

        $remove->handle($invitation->recipients()->findOrFail($recipient), $request->user());

        return response()->json(['invitation' => $this->present($invitation->refresh())]);
    }

    /**
     * Saves a sent invitation's rules and deadline. Bookings stay where they
     * are; the answer lists the ones now outside the window.
     */
    public function updateSchedule(InvitationScheduleRequest $request, int $invitation): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);

        $invitation = $this->editSchedule->handle($invitation, $request->validated(), $request->user());

        return response()->json(['invitation' => $this->present($invitation)]);
    }

    /**
     * What saving these rules would do. Nothing is written.
     */
    public function previewSchedule(InvitationScheduleRequest $request, int $invitation): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);

        return response()->json($this->editSchedule->preview($invitation, $request->validated()));
    }

    /**
     * One day of the calendar; the first visit day from today when no date
     * is asked for.
     */
    public function calendar(Request $request, int $invitation, InvitationCalendar $calendar): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);
        $validated = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        if ($invitation->status === InvitationStatus::Draft || $invitation->bookingSchedule === null) {
            throw ValidationException::withMessages(['invitation' => __('invitations.not_sent')]);
        }

        return response()->json(['calendar' => $calendar->day($invitation, $validated['date'] ?? null)]);
    }

    /**
     * Books a recipient by hand, or moves the booking they have. The time is
     * a local date and time, read in the schedule's zone (decision 37).
     */
    public function book(Request $request, int $invitation, AdminBooking $admin): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);
        $validated = $this->validateBooking($request, $invitation, withRecipient: true);

        $recipient = $invitation->recipients()->findOrFail($validated['recipient_id']);
        $booking = $admin->book(
            $recipient,
            $this->localTime($invitation, $validated),
            $request->user(),
            $request->boolean('notify', true),
            $validated['minutes'] ?? null,
            $this->staffOf($request, $validated),
        );

        return response()->json(['booking_id' => $booking->id, 'invitation' => $this->present($invitation->refresh())], 201);
    }

    /**
     * Moves a booking — to another time, another length, another inspector.
     */
    public function moveBooking(Request $request, int $invitation, int $booking, AdminBooking $admin): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);
        $booking = $invitation->bookings()->live()->findOrFail($booking);
        $validated = $this->validateBooking($request, $invitation, withRecipient: false);

        $admin->book(
            $booking->recipient,
            $this->localTime($invitation, $validated),
            $request->user(),
            $request->boolean('notify', true),
            $validated['minutes'] ?? (int) round(($booking->ends_at->getTimestamp() - $booking->starts_at->getTimestamp()) / 60),
            $this->staffOf($request, $validated) ?? $booking->staff,
        );

        return response()->json(['invitation' => $this->present($invitation->refresh())]);
    }

    public function cancelBooking(Request $request, int $invitation, int $booking, AdminBooking $admin): JsonResponse
    {
        $invitation = $request->user()->corporation->invitations()->findOrFail($invitation);
        $booking = $invitation->bookings()->findOrFail($booking);
        $request->validate(['notify' => ['sometimes', 'boolean']]);

        $admin->cancel($booking, $request->user(), $request->boolean('notify', true));

        return response()->json(['invitation' => $this->present($invitation->refresh())]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateBooking(Request $request, Invitation $invitation, bool $withRecipient): array
    {
        return $request->validate([
            ...($withRecipient ? ['recipient_id' => ['required', 'integer']] : []),
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'minutes' => ['nullable', 'integer', 'min:5', 'max:720'],
            'staff_id' => ['nullable', 'integer', Rule::exists('staff', 'id')->where('corporation_id', $invitation->corporation_id)],
            'notify' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function localTime(Invitation $invitation, array $validated): CarbonImmutable
    {
        $timezone = $invitation->bookingSchedule?->timezone ?? $invitation->corporation->timezone;

        return CarbonImmutable::createFromFormat('Y-m-d H:i', $validated['date'].' '.$validated['time'], $timezone);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function staffOf(Request $request, array $validated): ?Staff
    {
        return isset($validated['staff_id'])
            ? $request->user()->corporation->staff()->findOrFail($validated['staff_id'])
            : null;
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
        $invitation->load([
            'bookingSchedule.staff',
            'bookingSchedule.days',
            'bookingSchedule.breaks',
            'recipients' => fn ($query) => $query->withExists(['bookings as has_cancelled' => fn ($q) => $q->whereNotNull('cancelled_at')]),
            'recipients.customer.conversation:id,customer_id',
            'recipients.liveBooking.staff:id,name',
        ]);
        $schedule = $invitation->bookingSchedule;
        $timezone = $schedule?->timezone ?? $invitation->corporation->timezone;
        $active = $invitation->recipients->where('status', '!=', InvitationRecipientStatus::Removed);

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
            'sent_at' => $invitation->sent_at?->toIso8601String(),
            'closed_at' => $invitation->closed_at?->toIso8601String(),
            // What the invitation page's header shows. Removed recipients
            // are not counted; free times are what recipients can still
            // book (decision 18).
            'counts' => $invitation->status === InvitationStatus::Draft || $schedule === null ? null : [
                'recipients' => $active->count(),
                'booked' => $active->filter(fn (InvitationRecipient $r) => $r->bookingState() === 'booked')->count(),
                'not_answered' => $active->filter(fn (InvitationRecipient $r) => $r->bookingState() === 'not_answered')->count(),
                'cancelled' => $active->filter(fn (InvitationRecipient $r) => $r->bookingState() === 'cancelled')->count(),
                'failed' => $active->where('status', InvitationRecipientStatus::Failed)->count(),
                'free' => $this->availability->for($schedule, CarbonImmutable::now()->addHours($schedule->notice_hours))->count(),
            ],
            // Upcoming bookings the rules no longer cover, for the banner
            // (decision 15).
            'outside_bookings' => $this->editSchedule->outside($invitation),
            'recipients' => $invitation->recipients->map(fn (InvitationRecipient $recipient) => [
                'id' => $recipient->id,
                'customer_id' => $recipient->customer_id,
                'name' => $recipient->customer?->name ?? $recipient->name,
                'email' => $recipient->customer?->email ?? $recipient->email,
                'address' => $recipient->address,
                'status' => $recipient->status,
                'failure' => $recipient->failure,
                'booking_state' => $recipient->bookingState(),
                'booking' => $recipient->liveBooking === null ? null : [
                    'starts_at' => $recipient->liveBooking->starts_at->setTimezone($timezone)->toIso8601String(),
                    'ends_at' => $recipient->liveBooking->ends_at->setTimezone($timezone)->toIso8601String(),
                    'staff' => $recipient->liveBooking->staff?->name,
                ],
                'conversation_id' => $recipient->customer?->conversation?->id,
            ])->values(),
        ];
    }

    private function timezoneOf(Invitation $invitation, Request $request): string
    {
        return $invitation->bookingSchedule?->timezone ?? $request->user()->corporation->timezone;
    }
}
