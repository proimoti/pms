<?php

namespace App\Http\Controllers\Payments;

use App\Enums\ManualAccount;
use App\Http\Controllers\Controller;
use App\Models\Fund;
use App\Models\LeaseContract;
use App\Models\ManualOperation;
use App\Models\OwnerContract;
use App\Models\PaidUtilityBill;
use App\Models\Property;
use App\Models\UtilityAccount;
use App\Services\Payments\ManualOperationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Ръчна операция (PROJECT.md, т. 8, 05.12.2026), стъпка 3: екранът.
 * Само администраторът на фирмата; операция на друга фирма е 404.
 *
 * Формата идва от менюто (празна) или от бутон в картата (попълнена едната
 * страна). „Преглед“ показва салдата преди и след, без запис; „Запиши“ записва.
 */
class ManualOperationController extends Controller
{
    public function __construct(private readonly ManualOperationService $operations) {}

    private function adminOnly(Request $request): void
    {
        abort_unless($request->user()?->is_company_admin, 403);
    }

    public function index(Request $request): View
    {
        $this->adminOnly($request);

        return view('manual.index', [
            'operations' => ManualOperation::query()->with(['reversal', 'reversalOf'])->orderByDesc('number')->paginate(50),
            'service' => $this->operations,
        ]);
    }

    public function create(Request $request): View
    {
        $this->adminOnly($request);
        $form = $request->session()->getOldInput() ?: $request->query();

        return $this->form($form);
    }

    public function store(Request $request): View|RedirectResponse
    {
        $this->adminOnly($request);
        $form = $request->except(['_token', 'preview', 'confirm']);

        if ($request->boolean('confirm')) {
            $operation = $this->operations->record($form);

            return redirect('/manual-operations/'.$operation->id)->with('status', __('manual.screen.saved'));
        }

        $valid = $this->operations->validate($form);

        return $this->form($form, $this->operations->balances($valid));
    }

    public function show(Request $request, ManualOperation $operation): View
    {
        $this->adminOnly($request);
        $operation->load(['reversal', 'reversalOf']);

        return view('manual.show', ['operation' => $operation, 'service' => $this->operations]);
    }

    public function reverse(Request $request, ManualOperation $operation): RedirectResponse
    {
        $this->adminOnly($request);
        $this->operations->reverse($operation, $request->input('reason'));

        return redirect('/manual-operations/'.$operation->id)->with('status', __('manual.screen.reversed'));
    }

    /** @param  list<array{side: string, account: ManualAccount, before: int, after: int}>|null  $preview */
    private function form(array $form, ?array $preview = null): View
    {
        $sides = [];
        foreach (['debit', 'credit'] as $side) {
            $input = (array) ($form[$side] ?? []);
            $sides[$side] = ['input' => $input, 'properties' => $this->properties($input), 'bills' => $this->bills($input)];
        }
        $accounts = fn (string $side) => (string) ($sides[$side]['input']['account'] ?? '');
        $inExport = array_key_exists('in_export', $form) && $form['in_export'] !== null && $form['in_export'] !== ''
            ? filter_var($form['in_export'], FILTER_VALIDATE_BOOLEAN)
            : ManualOperationService::defaultInExport($accounts('debit'), $accounts('credit'));

        return view('manual.create', [
            'form' => $form,
            'sides' => $sides,
            'inExport' => $inExport,
            'portalNote' => collect([$accounts('debit'), $accounts('credit')])->contains(fn ($a) => ManualAccount::tryFrom($a)?->shownInPortal()),
            'preview' => $preview,
            'accounts' => ManualAccount::cases(),
            'leases' => LeaseContract::query()->with('tenant')->orderBy('number')->get(),
            'ownerContracts' => OwnerContract::query()->with('owner')->orderBy('number')->get(),
            'meters' => UtilityAccount::query()->with('provider')->whereNull('archived_at')->whereNull('fund_id')->orderBy('number')->get(),
            'funds' => Fund::query()->whereNull('archived_at')->orderBy('name')->get(),
            'earliest' => $this->operations->earliestDate(),
        ]);
    }

    /** Имотите за избор: тези от избрания договор или абонат; иначе всички. */
    private function properties(array $input): Collection
    {
        $id = fn (string $key) => is_numeric($input[$key] ?? null) ? (int) $input[$key] : null;
        $ids = match (ManualAccount::tryFrom((string) ($input['account'] ?? ''))) {
            ManualAccount::Tenant, ManualAccount::Deposit => $id('lease_contract_id') === null ? null
                : LeaseContract::query()->find($id('lease_contract_id'))?->lines()->pluck('property_id'),
            ManualAccount::Owner => $id('owner_contract_id') === null ? null
                : OwnerContract::query()->find($id('owner_contract_id'))?->lines()->pluck('property_id'),
            ManualAccount::Utility => $id('utility_account_id') === null ? null
                : UtilityAccount::query()->find($id('utility_account_id'))?->properties()->pluck('property_id'),
            default => null,
        };

        return Property::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('number')->get(['id', 'number']);
    }

    /** Платените сметки на избрания абонат (най-новите първи), без отменените (10.12.2026). */
    private function bills(array $input): Collection
    {
        $meter = is_numeric($input['utility_account_id'] ?? null) ? (int) $input['utility_account_id'] : null;

        return $meter === null ? collect() : PaidUtilityBill::query()->active()->where('utility_account_id', $meter)
            ->orderByDesc('paid_at')->limit(100)->get(['id', 'paid_at', 'amount', 'reference']);
    }
}
