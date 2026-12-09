<?php

namespace App\Enums;

/**
 * Where an invitation is in its life. Only a draft can be deleted; a closed
 * invitation can be reopened (docs/invitations-plan.md, decisions 22–23).
 */
enum InvitationStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Closed = 'closed';
}
