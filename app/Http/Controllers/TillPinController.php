<?php

namespace App\Http\Controllers;

use App\Models\CustomerRequest;
use App\Models\TillPin;
use App\Services\Till\TillPinService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sending a hamper order or a sample hamper to the till's pinned tickets, and
 * updating or removing a ticket that is still there. Thin: see TillPinService.
 */
class TillPinController extends Controller
{
    public function __construct(private TillPinService $till) {}

    public function push(Request $request, CustomerRequest $order): RedirectResponse
    {
        abort_unless($order->isHamper(), 404);

        try {
            $pin = $this->till->push($order, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Sent to the till. Look for \"{$pin->name}\" in the pinned tickets.");
    }

    public function refresh(Request $request, TillPin $pin): RedirectResponse
    {
        try {
            $updated = $this->till->refresh($pin, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return $updated
            ? back()->with('success', 'The ticket on the till now matches the order.')
            : back()->with('error', 'A till has that ticket open, so it was not changed. Change it at the till instead.');
    }

    /** A ticket that left the pinned list and was lost at the till: send a new one. */
    public function resend(Request $request, TillPin $pin): RedirectResponse
    {
        try {
            $new = $this->till->resend($pin, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Sent to the till again. Look for \"{$new->name}\" in the pinned tickets.");
    }

    public function remove(Request $request, TillPin $pin): RedirectResponse
    {
        try {
            $deleted = $this->till->remove($pin, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $deleted
            ? 'Taken off the till\'s pinned tickets.'
            : 'It was no longer on the pinned list (opened or deleted at a till), so it is just no longer followed here.');
    }
}
