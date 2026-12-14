<?php

namespace App\Http\Controllers;

use App\Inbox\Support\HtmlSanitizer;
use App\Support\EventRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The corporation's own settings — its logo and its email footer. The name is set
 * once, at `app:create-corporation`, and has no edit endpoint: it is what
 * identifies the firm in every text and email, so changing it is not a
 * self-service form action.
 */
class CorporationController extends Controller
{
    public function edit(Request $request): JsonResponse
    {
        $corporation = $request->user()->corporation;

        return response()->json([
            'corporation' => [
                'name' => $corporation->name,
                'hasLogo' => $corporation->logo_path !== null,
                'emailFooterHtml' => $corporation->email_footer_html,
            ],
        ]);
    }

    /**
     * The footer under every email the firm sends. Sanitized like any email
     * body, so it can hold what the composer can write and nothing more.
     */
    public function updateEmailFooter(Request $request, HtmlSanitizer $sanitizer): JsonResponse
    {
        $corporation = $request->user()->corporation;
        $validated = $request->validate(['emailFooterHtml' => ['nullable', 'string', 'max:10000']]);

        $html = filled($validated['emailFooterHtml'] ?? null) ? $sanitizer->sanitize($validated['emailFooterHtml']) : null;
        // An editor left with one empty paragraph has no footer.
        if ($html !== null && trim($sanitizer->toPlainText($html)) === '') {
            $html = null;
        }

        $corporation->update(['email_footer_html' => $html]);

        EventRecorder::record($corporation, 'corporation.email_footer_updated', subject: $corporation, actor: $request->user());

        return response()->json(['emailFooterHtml' => $html]);
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $corporation = $request->user()->corporation;

        $validated = $request->validate([
            'logo' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        // Replace any previous logo so old objects don't accumulate.
        if ($corporation->logo_path !== null) {
            Storage::delete($corporation->logo_path);
        }

        $path = $validated['logo']->store("logos/{$corporation->id}");

        $corporation->update(['logo_path' => $path]);

        EventRecorder::record($corporation, 'corporation.updated', subject: $corporation);

        return response()->json(['hasLogo' => true]);
    }

    public function deleteLogo(Request $request): Response
    {
        $corporation = $request->user()->corporation;

        if ($corporation->logo_path !== null) {
            Storage::delete($corporation->logo_path);
            $corporation->update(['logo_path' => null]);

            EventRecorder::record($corporation, 'corporation.updated', subject: $corporation);
        }

        return response()->noContent();
    }

    /**
     * Stream the stored logo. Serving it through the app keeps it
     * env-independent — the S3/MinIO object never needs to be publicly
     * reachable from the browser (it isn't in dev).
     */
    public function logo(Request $request): StreamedResponse
    {
        $corporation = $request->user()->corporation;

        abort_if($corporation->logo_path === null || ! Storage::exists($corporation->logo_path), 404);

        return Storage::response($corporation->logo_path);
    }
}
