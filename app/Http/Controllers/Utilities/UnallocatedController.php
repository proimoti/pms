<?php

namespace App\Http\Controllers\Utilities;

use App\Http\Controllers\Controller;
use App\Models\LeaseContract;
use App\Models\PaidUtilityBill;
use App\Models\Scopes\RegistryVisibilityScope;
use App\Models\UtilityDecision;
use App\Services\Utilities\UtilityDecisions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Решенията за неразпределените битови сметки (PROJECT.md, част 5, 23.11.2026):
 * „за сметка на управителя“, „към следващия наемател“ и отмяната. Решава само
 * „четене и запис“ + „всички имоти“. Списъкът е в таба „Искат решение“ на
 * „За решение“ (11.12.2026).
 */
class UnallocatedController extends Controller
{
    public function __construct(private readonly UtilityDecisions $decisions) {}

    public function toManager(Request $request): RedirectResponse
    {
        $this->decisions->toManager($this->bill($request), (int) $request->input('property'), $request->input('reason'));

        return redirect('/utility-decide?tab=decide')->with('status', __('utilities.unallocated.decided'));
    }

    public function toNextTenant(Request $request): RedirectResponse
    {
        $lease = LeaseContract::query()->find((int) $request->input('lease_contract_id'))
            ?? throw ValidationException::withMessages(['lease_contract_id' => __('utilities.unallocated.errors.not_next_lease')]);
        $this->decisions->toNextTenant($this->bill($request), (int) $request->input('property'), $lease, $request->input('reason'));

        return redirect('/utility-decide?tab=decide')->with('status', __('utilities.unallocated.decided'));
    }

    public function cancel(Request $request, UtilityDecision $decision): RedirectResponse
    {
        $this->decisions->cancel($decision, $request->input('reason'));

        return redirect('/utility-decide?tab=decide')->with('status', __('utilities.unallocated.cancelled'));
    }

    /** Сметката от формата; чужда или непозната — „не иска решение“. */
    private function bill(Request $request): PaidUtilityBill
    {
        return PaidUtilityBill::query()->withoutGlobalScope(RegistryVisibilityScope::class)->find((int) $request->input('bill'))
            ?? throw ValidationException::withMessages(['decision' => __('utilities.unallocated.errors.not_for_decision')]);
    }
}
