<?php

namespace App\Invitations\Content;

use Carbon\CarbonImmutable;

/**
 * How dates read to a recipient: Danish, in the schedule's zone, whatever
 * the request's locale (docs/invitations-plan.md, decision 40).
 */
final class DanishDates
{
    /** "20. januar kl. 23:59" */
    public static function deadline(CarbonImmutable $time, string $timezone): string
    {
        return $time->setTimezone($timezone)->locale('da')->isoFormat('D. MMMM [kl.] HH:mm');
    }

    /** "tirsdag 12. januar kl. 10:00" */
    public static function visit(CarbonImmutable $time, string $timezone): string
    {
        return $time->setTimezone($timezone)->locale('da')->isoFormat('dddd D. MMMM [kl.] HH:mm');
    }
}
