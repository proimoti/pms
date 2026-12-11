<?php

namespace App\Http\Controllers\Utilities;

use App\Http\Controllers\Controller;
use App\Models\PaidUtilityBill;
use App\Services\Charges\Cents;
use App\Services\Utilities\AmountSplits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Общ абонат „по суми“, стъпка 3 (08.12.2026): „Разпредели“ със сума за всеки
 * имот, попълване от Excel (нищо не записва) и „Отмени разбивката“.
 */
class AmountSplitController extends Controller
{
    public function __construct(private readonly AmountSplits $splits) {}

    public function show(PaidUtilityBill $bill): View|RedirectResponse
    {
        $blocker = $this->splits->splitBlocker($bill);
        if ($blocker !== null) {
            return redirect('/utility-decide?tab=awaiting')->withErrors(['bill' => $blocker]);
        }
        $bill->load(['account' => fn ($q) => $q->withoutGlobalScopes()->with('provider')]);

        return view('utilities.split', [
            'bill' => $bill,
            'properties' => $this->splits->properties($bill),
            'awaiting' => Cents::format($this->splits->awaitingCents($bill)),
            'notes' => (array) session('excel_notes', []),
        ]);
    }

    public function store(Request $request, PaidUtilityBill $bill): RedirectResponse
    {
        $this->splits->split($bill, (array) $request->input('amounts', []));

        return redirect('/utility-decide?tab=awaiting')->with('status', __('utilities.split.done'));
    }

    /** Excel само попълва формата: сумите се връщат като въведени, нищо не се записва. */
    public function excel(Request $request, PaidUtilityBill $bill): RedirectResponse
    {
        $blocker = $this->splits->splitBlocker($bill);
        if ($blocker !== null) {
            return redirect('/utility-decide?tab=awaiting')->withErrors(['bill' => $blocker]);
        }
        $request->validate(['file' => ['required', 'file', 'max:10240']], [], ['file' => __('utilities.split.excel.file')]);

        $result = $this->splits->fromExcel($bill, $request->file('file')->getRealPath());

        return redirect("/utility-bills/{$bill->id}/split")
            ->withInput(['amounts' => $result['amounts']])
            ->with('excel_notes', $result['notes'])
            ->with('status', __('utilities.split.excel.filled'));
    }

    public function cancel(PaidUtilityBill $bill): RedirectResponse
    {
        $this->splits->cancelSplit($bill);

        return redirect("/utility-accounts/{$bill->utility_account_id}")->with('status', __('utilities.split.cancelled'));
    }
}
