<?php

namespace App\Http\Controllers\Utilities;

use App\Http\Controllers\Controller;
use App\Models\Concerns\WorksheetRules;
use App\Models\LeaseContract;
use App\Models\Property;
use App\Models\Provider;
use App\Models\UtilityDecision;
use App\Models\UtilityImportIssue;
use App\Services\Utilities\AmountSplits;
use App\Services\Utilities\UnallocatedUtilities;
use App\Services\Utilities\UtilityDecisions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * „За решение“ под „Битови сметки“ (решено 11.12.2026): една страница с табове
 * и броя в скоби, като в „Начисления“:
 *
 * - „Внос“: редовете „за решение“ от вноса (само за „четене и запис“ и „всички
 *   имоти“, както досега), с „Игнорирани“ и „Внесени“;
 * - „Чакат разбивка“: сметките на абонат „по суми“;
 * - „Искат решение“: неразпределените суми и взетите решения;
 * - „Чакат месеца“: само за сведение.
 *
 * Отваря се табът от адреса (?tab=), иначе първият, в който има нещо; „Чакат
 * месеца“ не се брои. Само екран: сметките и книгата не се пипат.
 */
class UtilityDecideController extends Controller
{
    public const TABS = ['import', 'awaiting', 'decide', 'waiting'];

    public function __construct(
        private readonly UnallocatedUtilities $unallocated,
        private readonly UtilityDecisions $decisions,
    ) {}

    public function index(Request $request): View
    {
        $canManage = WorksheetRules::canManage($request->user());

        $items = $this->unallocated->items();
        $all = array_merge($items['decide'], $items['waiting']);
        $leaseIds = array_merge([], ...array_map(fn ($item) => $item->nextLeases, $all));
        $awaiting = app(AmountSplits::class)->awaitingRows();
        $decisions = UtilityDecision::query()->whereNull('cancelled_at')
            ->with(['bill', 'property', 'leaseContract.tenant', 'decidedBy'])->orderByDesc('id')->limit(100)->get();

        $counts = [
            'import' => $canManage ? UtilityImportIssue::query()->where('status', UtilityImportIssue::OPEN)->count() : null,
            'awaiting' => count($awaiting),
            'decide' => count($items['decide']),
            'waiting' => count($items['waiting']),
        ];
        $counts = array_filter($counts, fn ($count) => $count !== null);

        $tab = in_array($request->query('tab'), array_keys($counts), true) ? $request->query('tab') : null;
        // Първият таб, в който има нещо; „Чакат месеца“ е само за сведение.
        $tab ??= collect($counts)->except('waiting')->filter()->keys()->first() ?? array_key_first($counts);

        $status = in_array($request->query('status'), [UtilityImportIssue::IGNORED, UtilityImportIssue::IMPORTED], true)
            ? $request->query('status') : UtilityImportIssue::OPEN;

        return view('utilities.decide.index', [
            'tab' => $tab,
            'counts' => $counts,
            'canManage' => $canManage,
            // „Внос“
            'status' => $status,
            'issues' => $canManage ? UtilityImportIssue::query()->with(['provider', 'batch', 'decidedBy'])
                ->where('status', $status)->orderBy('paid_at')->orderBy('id')->paginate(100)->withQueryString() : null,
            'providers' => $canManage ? Provider::query()->active()->orderBy('name')->get() : collect(),
            // Битовите сметки
            'awaiting' => $awaiting,
            'decide' => $items['decide'],
            'waiting' => $items['waiting'],
            'decisions' => $decisions,
            'cancellable' => $decisions->mapWithKeys(fn ($d) => [$d->id => $this->decisions->cancellable($d)]),
            'properties' => Property::query()->whereIn('id', array_map(fn ($item) => $item->propertyId, $all))->get()->keyBy('id'),
            'leases' => LeaseContract::query()->with('tenant')->whereIn('id', $leaseIds)->get()->keyBy('id'),
        ]);
    }

    /** Старият адрес „За решение (внос)“. */
    public function oldIssues(Request $request): RedirectResponse
    {
        return redirect('/utility-decide?'.http_build_query(['tab' => 'import'] + array_filter(['status' => $request->query('status')])));
    }

    /** Старият адрес „Неразпределени сметки“. */
    public function oldUnallocated(): RedirectResponse
    {
        return redirect('/utility-decide?tab=decide');
    }
}
