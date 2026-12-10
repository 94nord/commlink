<?php

namespace App\Http\Controllers;

use App\Invitations\Booking\Availability;
use App\Invitations\Booking\RecipientBooking;
use App\Models\BookingSchedule;
use App\Models\InvitationRecipient;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The recipient's booking page, behind the link in their invitation (slice 5
 * of docs/invitations-plan.md). No account and no session: the token is the
 * whole authority, as with an upload link.
 *
 * So the page is told only what its holder needs to book: the firm, the
 * address of the visit, the times, and their own booking. Not their name and
 * not the invitation's title — that one is the firm's own label.
 */
class BookingPageController extends Controller
{
    public function __construct(
        private readonly RecipientBooking $booking,
        private readonly Availability $availability,
    ) {}

    public function show(InvitationRecipient $bookingLink): JsonResponse
    {
        return response()->json($this->state($bookingLink));
    }

    /**
     * Books a time, or moves the booking to it. The time is the exact
     * instant the list offered (decision 37); a time that has gone since is
     * refused, and the page fetches the list again.
     */
    public function book(Request $request, InvitationRecipient $bookingLink): JsonResponse
    {
        $validated = $request->validate(['starts_at' => ['required', 'date']]);

        $this->booking->book($bookingLink, CarbonImmutable::parse($validated['starts_at']));

        return response()->json($this->state($bookingLink->refresh()));
    }

    public function cancel(InvitationRecipient $bookingLink): JsonResponse
    {
        $this->booking->cancel($bookingLink);

        return response()->json($this->state($bookingLink->refresh()));
    }

    public function logo(InvitationRecipient $bookingLink): StreamedResponse
    {
        $path = $bookingLink->invitation->corporation->logo_path;

        abort_if($path === null || ! Storage::exists($path), 404);

        return Storage::response($path);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(InvitationRecipient $recipient): array
    {
        $invitation = $recipient->invitation;
        $schedule = $invitation->bookingSchedule;
        $timezone = $schedule->timezone;
        $state = $this->booking->state($recipient);
        $booking = $recipient->liveBooking()->first();
        $notBefore = CarbonImmutable::now()->addHours($schedule->notice_hours);

        return [
            'corporation' => [
                'name' => $invitation->corporation->name,
                'has_logo' => $invitation->corporation->logo_path !== null,
            ],
            'address' => $recipient->address,
            'timezone' => $timezone,
            'visit_minutes' => $schedule->visit_minutes,
            'notice_hours' => $schedule->notice_hours,
            'deadline_at' => $invitation->deadline_at?->setTimezone($timezone)->toIso8601String(),
            'state' => $state,
            'booking' => $booking === null ? null : [
                'starts_at' => $booking->starts_at->setTimezone($timezone)->toIso8601String(),
                'ends_at' => $booking->ends_at->setTimezone($timezone)->toIso8601String(),
                // Within the notice it is fixed; the page says to get in touch.
                'can_change' => $state === RecipientBooking::OPEN && $booking->starts_at->gte($notBefore),
            ],
            // Only while the link can still book: a closed or expired page
            // shows the booking and nothing to choose from.
            'days' => $state === RecipientBooking::OPEN ? $this->days($schedule, $notBefore, $booking?->id, $timezone) : [],
        ];
    }

    /**
     * Free starts grouped by local day, as ISO times with the zone's offset.
     * The recipient's own booking counts as free, so it is in the list.
     *
     * @return list<array{date: string, times: list<string>}>
     */
    private function days(BookingSchedule $schedule, CarbonImmutable $notBefore, ?int $ignore, string $timezone): array
    {
        $days = [];

        foreach ($this->availability->for($schedule, $notBefore, $ignore)->pooled() as $time) {
            $local = $time->setTimezone($timezone);
            $days[$local->format('Y-m-d')][] = $local->toIso8601String();
        }

        return array_map(fn (string $date, array $times) => ['date' => $date, 'times' => $times], array_keys($days), $days);
    }
}
