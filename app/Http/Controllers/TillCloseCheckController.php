<?php

namespace App\Http\Controllers;

use App\Models\POS\ClosedCash;
use App\Models\Till;
use App\Models\TillCloseFix;
use App\Services\Cash\TillCloseCheckService;
use App\Services\Cash\TillCloseFixService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Admin tool: till closes that went wrong, and the fix for each. The checking
 * is TillCloseCheckService; every write is TillCloseFixService.
 */
class TillCloseCheckController extends Controller
{
    public function index(Request $request, TillCloseCheckService $check): View
    {
        $problems = collect();
        $tills = collect();
        $error = null;
        $diagnostics = null;

        try {
            $until = $request->filled('until') ? Carbon::parse($request->query('until')) : Carbon::today();
        } catch (\Throwable $e) {
            $until = Carbon::today();
        }

        try {
            // Always read the till afresh here; the cache is for the till count warning.
            $problems = $check->open(fresh: true);

            $tills = Till::active()->get()->map(fn (Till $till) => [
                'till' => $till,
                'open' => ClosedCash::where('HOST', $till->pos_host)->whereNull('DATEEND')->orderByDesc('DATESTART')->first(),
                'problems' => $problems->where('host', $till->pos_host)->count(),
                'recent' => $check->recentCloses($till),
            ]);

            $diagnostics = $check->diagnostics($until);
        } catch (\Throwable $e) {
            report($e);
            $error = 'The till database could not be read just now. Try again in a minute.';
        }

        return view('tools.till-close-check', [
            'problems' => $problems,
            'tills' => $tills,
            'error' => $error,
            'diagnostics' => $diagnostics,
            'log' => TillCloseFix::with(['user', 'undoneBy'])->latest('id')->limit(30)->get(),
            'thresholds' => [
                'day' => TillCloseCheckService::DAY_RECEIPTS,
                'stale' => TillCloseCheckService::STALE_RECEIPTS,
                'years' => TillCloseCheckService::LOOKBACK_YEARS,
            ],
        ]);
    }

    public function apply(Request $request, TillCloseFixService $fixes): RedirectResponse
    {
        $data = $request->validate(['signature' => 'required|string|max:255']);

        return $this->attempt(function () use ($fixes, $data, $request) {
            $fix = $fixes->apply($data['signature'], $request->user());

            return "Fixed: {$fix->title}. It can be undone from the list at the bottom.";
        });
    }

    public function check(Request $request, TillCloseFixService $fixes): RedirectResponse
    {
        $data = $request->validate(['signature' => 'required|string|max:255']);

        return $this->attempt(function () use ($fixes, $data, $request) {
            $fixes->markChecked($data['signature'], $request->user());

            return 'Marked as checked. It stays off the list.';
        });
    }

    public function undo(Request $request, TillCloseFix $fix, TillCloseFixService $fixes): RedirectResponse
    {
        return $this->attempt(function () use ($fixes, $fix, $request) {
            $fixes->undo($fix, $request->user());

            return $fix->action === TillCloseFix::ACTION_FIX
                ? 'The fix was undone. The till rows are as they were before it.'
                : 'Put back on the list.';
        });
    }

    private function attempt(callable $action): RedirectResponse
    {
        try {
            return redirect()->route('tools.till-close-check')->with('success', $action());
        } catch (\RuntimeException $e) {
            return redirect()->route('tools.till-close-check')->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('tools.till-close-check')->with('error', 'That did not work and nothing was changed. The till database may be busy; try again.');
        }
    }
}
