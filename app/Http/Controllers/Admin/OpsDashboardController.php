<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;

/** Landing page of the operations portal: platform-wide Live totals, read-only. */
class OpsDashboardController extends Controller
{
    public function __invoke()
    {
        $live = fn () => Order::where('environment', Order::LIVE);
        $paidToday = fn () => $live()->where('status', Order::PAID)->where('paid_at', '>=', today());

        return view('admin.dashboard', [
            'merchants' => User::where('role', 'merchant')->count(),
            'activeMerchants' => User::where('role', 'merchant')->where('is_active', true)->count(),
            'paidToday' => $paidToday()->count(),
            'amountToday' => (float) $paidToday()->sum('amount'),
            'pending' => $live()->where('status', Order::PENDING)->count(),
            'review' => $live()->where('status', Order::REVIEW)->count(),
            'orders' => $live()->with('user', 'paymentAccount')->latest()->limit(8)->get(),
        ]);
    }
}
