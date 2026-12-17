<?php

namespace App\Enums;

/**
 * Where a sag is: still being worked on, or done. Deliberately nothing in
 * between — phases are a workflow, and the firm's workflow lives in its tags
 * (docs/cases-plan.md, decision 2).
 */
enum CaseFileStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
