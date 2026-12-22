<?php

namespace App\Enums;

/**
 * What an udsendelse's rows turned out to be — said in lists, never asked
 * for: a recipient is always a person, optionally about one of their sager
 * (one message per sag, so a customer with two picked sager gets two).
 * Kept in step with the rows by Broadcast::syncAudience().
 */
enum BroadcastAudience: string
{
    case Customers = 'customers';
    case CaseFiles = 'case_files';
    case Mixed = 'mixed';

    public static function ofRows(int $total, int $withCase): self
    {
        return match (true) {
            $total > 0 && $withCase === $total => self::CaseFiles,
            $withCase === 0 => self::Customers,
            default => self::Mixed,
        };
    }
}
