<?php

namespace App\Http\Controllers;

use App\Models\Qdn;
use App\Models\QdnDetailsEdit;
use App\Support\CurrentEmployee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Edit "Details of Non-Conformity / Failure Mode" (qdns.details) while the
 * QDN is still open.
 *
 *   GET  /qdn/{qdn}/details-edit  -> { can_edit, reason, history[] }  (JSON, any signed-in user)
 *   POST /qdn/{qdn}/details       -> saves, then redirects back       (any signed-in user, QDN open)
 *
 * Open = any status except Closed, Invalid (PE marked the QDN invalid) and
 * Invalid Disposition. Who may edit: anyone signed in who can open the
 * QDN (leigh's choice, Dec 10). Every save adds a
 * qdn_details_edits row with the text before and after (audit trail).
 */
class QdnDetailsController extends Controller
{
    public const LOCKED_STATUSES = [
        Qdn::STATUS_CLOSED,
        Qdn::STATUS_INVALID,
        Qdn::STATUS_INVALID_DISPOSITION,
    ];

    // Tags the rich-text editor (TipTap StarterKit + Underline + TextAlign) produces.
    private const ALLOWED_TAGS = '<p><br><strong><b><em><i><u><s><strike><ul><ol><li><h1><h2><h3><h4><blockquote><code><pre><hr>';

    public static function isOpen(Qdn $qdn): bool
    {
        return !in_array($qdn->status, self::LOCKED_STATUSES, true);
    }

    public static function isIssuer(Qdn $qdn): bool
    {
        $me = trim((string) CurrentEmployee::employId());
        if ($me !== '' && filled($qdn->issued_by_employee_id)) {
            return trim((string) $qdn->issued_by_employee_id) === $me;
        }

        // Older QDNs saved before issued_by_employee_id existed: match by name.
        $name = trim((string) CurrentEmployee::name());

        return $name !== '' && filled($qdn->issued_by)
            && strcasecmp(trim((string) $qdn->issued_by), $name) === 0;
    }

    /** Null when the current user may edit, else the reason they can't. */
    public static function denialReason(Qdn $qdn): ?string
    {
        if (!self::isOpen($qdn)) {
            return 'This QDN is ' . $qdn->statusLabel() . ', so its details can no longer be edited.';
        }
        if (trim((string) CurrentEmployee::employId()) === '') {
            return 'Sign in again to edit these details.';
        }

        return null;
    }

    public function show(Qdn $qdn): JsonResponse
    {
        $reason = self::denialReason($qdn);

        $history = rescue(fn () => Schema::hasTable('qdn_details_edits')
            ? QdnDetailsEdit::where('qdn_id', $qdn->id)
                ->latest('id')
                ->get(['id', 'old_details', 'new_details', 'edited_by', 'created_at'])
            : collect(), collect(), report: true);

        return response()->json([
            'can_edit' => $reason === null,
            'open' => self::isOpen($qdn),
            'reason' => $reason,
            'history' => $history->values(),
        ]);
    }

    public function update(Request $request, Qdn $qdn): RedirectResponse
    {
        if ($reason = self::denialReason($qdn)) {
            throw new HttpException(403, $reason);
        }

        $data = $request->validate([
            'details' => ['required', 'string', 'max:65000'],
        ]);

        $new = self::clean($data['details']);
        if (trim(html_entity_decode(strip_tags($new))) === '') {
            throw ValidationException::withMessages([
                'details' => 'Details of Non-Conformity / Failure Mode is required.',
            ]);
        }

        $old = (string) $qdn->details;
        if ($new === $old) {
            return back()->with('success', 'No changes to save.');
        }

        DB::transaction(function () use ($qdn, $old, $new) {
            $qdn->forceFill(['details' => $new])->save();

            QdnDetailsEdit::create([
                'qdn_id' => $qdn->id,
                'old_details' => $old,
                'new_details' => $new,
                'status_at_edit' => $qdn->status,
                'edited_by' => CurrentEmployee::name(),
                'edited_by_employee_id' => CurrentEmployee::employId(),
            ]);
        });

        return back()->with('success', 'Details of Non-Conformity / Failure Mode updated.');
    }

    /**
     * Keep only the editor's formatting tags, and on them only a
     * style="text-align: ..." (alignment). Scripts, event handlers and
     * links are dropped, since the text is shown as HTML on every QDN view.
     */
    public static function clean(string $html): string
    {
        $html = preg_replace('#<(script|style|iframe|object|embed)\b[^>]*>.*?</\1>#is', '', $html) ?? '';
        $html = strip_tags($html, self::ALLOWED_TAGS);

        return preg_replace_callback('#<([a-z][a-z0-9]*)\b([^>]*)>#i', function ($m) {
            $tag = strtolower($m[1]);
            $align = '';
            if (preg_match('#text-align\s*:\s*(left|center|right|justify)#i', $m[2], $a)) {
                $align = ' style="text-align: ' . strtolower($a[1]) . '"';
            }

            return '<' . $tag . $align . (str_ends_with(trim($m[2]), '/') ? ' /' : '') . '>';
        }, $html) ?? '';
    }
}
