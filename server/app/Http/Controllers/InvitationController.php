<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * Invitationer — see docs/invitations-plan.md.
 *
 * Every route here sits behind `module:invitations`. The list is empty until
 * slice 3 of the plan adds invitations to it; this slice only establishes the
 * gate and the page.
 */
class InvitationController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['invitations' => []]);
    }
}
