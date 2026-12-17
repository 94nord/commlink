<?php

namespace App\Enums;

/**
 * Who an udsendelse goes to (docs/cases-plan.md, decision 17): one message
 * per customer carrying the tag, or one per sag carrying it — so a customer
 * with two such sager gets two, each linked to its sag.
 */
enum BroadcastAudience: string
{
    case Customers = 'customers';
    case CaseFiles = 'case_files';

    public function other(): self
    {
        return $this === self::Customers ? self::CaseFiles : self::Customers;
    }
}
