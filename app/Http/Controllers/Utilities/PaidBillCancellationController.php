<?php

namespace App\Http\Controllers\Utilities;

use App\Http\Controllers\Controller;
use App\Models\PaidUtilityBill;
use App\Services\Utilities\PaidBillCancellations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** „Отмени внесената сметка“ (10.12.2026): потвърждение с причина; само администраторът на фирмата. */
class PaidBillCancellationController extends Controller
{
    public function show(PaidUtilityBill $bill, PaidBillCancellations $cancellations): View
    {
        abort_unless((bool) auth()->user()?->is_company_admin, 403, __('utilities.cancel_bill.forbidden'));
        $bill->load(['account' => fn ($q) => $q->withoutGlobalScopes()->with('provider')]);

        return view('utilities.cancel-bill', [
            'bill' => $bill,
            'blocker' => $cancellations->blocker($bill),
            'exported' => $cancellations->isExported($bill),
        ]);
    }

    public function store(Request $request, PaidUtilityBill $bill, PaidBillCancellations $cancellations): RedirectResponse
    {
        abort_unless((bool) $request->user()?->is_company_admin, 403, __('utilities.cancel_bill.forbidden'));
        $cancellations->cancel($bill, $request->string('reason')->toString());

        return redirect("/utility-accounts/{$bill->utility_account_id}")->with('status', __('utilities.cancel_bill.done'));
    }
}
