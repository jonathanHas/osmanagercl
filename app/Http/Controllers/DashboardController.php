<?php

namespace App\Http\Controllers;

use App\Models\AmazonInvoicePending;
use App\Repositories\ProductRepository;
use App\Services\Cash\TillCloseCheckService;
use App\Services\CustomerRequestService;
use Illuminate\View\View;

/**
 * Office mode home screen.
 */
class DashboardController extends Controller
{
    public function index(): View
    {
        $productRepository = new ProductRepository;
        $statistics = $productRepository->getStatistics();

        // Add Amazon pending count for dashboard widget
        $amazonPendingCount = AmazonInvoicePending::pending()->count();

        // Customer requests due today / overdue and items put aside awaiting collection
        $customerRequestCounts = app(CustomerRequestService::class)->dashboardCounts();

        // Till closes that went wrong (admins only; they are the ones who can fix them)
        $tillCloseProblems = 0;
        if (auth()->user()?->isAdmin()) {
            try {
                $tillCloseProblems = app(TillCloseCheckService::class)->open()->count();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return view('dashboard', compact('statistics', 'amazonPendingCount', 'customerRequestCounts', 'tillCloseProblems'));
    }
}
