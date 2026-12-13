<?php

namespace App\Console\Commands;

use App\Invitations\Managing\InvitationClosing;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Closes invitations whose last visit day is over (decision 22). Scheduled
 * hourly in routes/console.php; safe to run any time.
 */
class CloseFinishedInvitations extends Command
{
    protected $signature = 'app:close-finished-invitations';

    protected $description = 'Close sent invitations whose last visit day is over';

    public function handle(InvitationClosing $closing): int
    {
        $closed = $closing->closeFinished(CarbonImmutable::now());

        $this->info("Closed {$closed} invitation(s).");

        return self::SUCCESS;
    }
}
