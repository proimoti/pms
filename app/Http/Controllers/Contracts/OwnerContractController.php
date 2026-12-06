<?php

namespace App\Http\Controllers\Contracts;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Registry\RegistryController;
use App\Models\Beneficiary;
use App\Models\Owner;
use App\Models\OwnerContract;
use App\Models\Property;
use App\Models\Scopes\RegistryVisibilityScope;
use App\Rules\BgDateRule;
use App\Services\OwnerContractService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Екраните „Договори за управление“ (PROJECT.md, т. 2 „Договори“, „Поправки“).
 *
 * Правилата са в OwnerContractService и в модела; тук е само формата.
 * „Промени“: информационните полета и прекратяването (винаги). „Нов анекс“:
 * промени от дадена дата с история. „Поправка“: полетата, от които зависят
 * сумите, на място, само докато няма начисления.
 */
class OwnerContractController extends RegistryController
{
    use ContractForm, ContractList;

    /** Превключвателят над списъка; по подразбиране „Действащи“ (05.12.2026). */
    public const SHOWS = ['active', 'upcoming', 'terminated', 'all', 'archived'];

    /** Редове за имоти при отваряне на формата; бутонът „Добави още имоти“ добавя още. */
    private const EMPTY_LINES = 1;

    public function __construct(private readonly OwnerContractService $contracts) {}

    protected function section(): string
    {
        return 'owner-contracts';
    }

    protected function applySearch(Builder $query, string $term, string $likeTerm): void
    {
        if (ctype_digit($term)) {
            $query->orWhere('number', (int) $term)
                ->orWhereHas('lines.property', fn (Builder $q) => $q->where('number', (int) $term));
        }

        $query->orWhereHas('owner', fn (Builder $q) => $q->where('name', 'like', $likeTerm));
    }

    public function index(Request $request): View
    {
        $query = $this->listQuery($request, OwnerContract::query()
            ->with(['owner', 'lines' => fn ($q) => $q->orderBy('valid_from'), 'lines.property' => $this->anyProperty()])
            ->orderByDesc('number'));

        return view('contracts.owner.index', ['contracts' => $this->paginate($query)]);
    }

    public function create(Request $request): View
    {
        return view('contracts.owner.create', [
            'types' => OwnerContractType::cases(),
            'methods' => PaymentMethod::cases(),
            'owners' => Owner::query()->active()->orderBy('name')->get(['id', 'number', 'name']),
            'beneficiaries' => Beneficiary::query()->active()->orderBy('name')->get(['id', 'name', 'owner_id']),
            'properties' => Property::query()->active()->orderBy('number')->get(),
            'lineCount' => max(self::EMPTY_LINES, count((array) $request->old('lines', []))),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$data, $errors] = $this->formInput($request, [
            'type' => ['nullable', 'string'],
            'number' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
            'owner_id' => ['nullable', 'integer'],
            'signed_on' => ['nullable', new BgDateRule],
            'end_on' => ['nullable', new BgDateRule],
            'note' => ['nullable', 'string', 'max:5000'],
            'commission_percent' => ['nullable', 'string', 'max:10'],
            'payment_method' => ['nullable', 'string'],
            'beneficiary_id' => ['nullable', 'integer'],
            'lines' => ['nullable', 'array'],
            'lines.*.property_id' => ['nullable', 'integer'],
            'lines.*.start_on' => ['nullable', new BgDateRule],
            'lines.*.fixed_amount' => ['nullable', 'string', 'max:20'],
        ]);

        // Празните редове (без имот) се пропускат.
        $data['lines'] = array_values(array_filter($data['lines'] ?? [], fn ($line) => ($line['property_id'] ?? null) !== null));

        $contract = $this->submit($errors, fn () => $this->contracts->create($data));

        $redirect = redirect("/owner-contracts/{$contract->id}")->with('status', __('registry.saved'));

        return $this->withIbanWarning($redirect, $contract);
    }

    public function show(OwnerContract $contract): View
    {
        $contract->load([
            'owner',
            'annexes' => fn ($q) => $q->orderBy('number'),
            'lines' => fn ($q) => $q->orderBy('valid_from')->orderBy('id'),
            'lines.property' => $this->anyProperty(),
            'commissions' => fn ($q) => $q->orderBy('valid_from'),
            'payees' => fn ($q) => $q->orderBy('valid_from'),
            'payees.beneficiary',
            'extensions' => fn ($q) => $q->orderBy('end_on'),
        ]);

        return view('contracts.owner.show', [
            'contract' => $contract,
            'annexNumbers' => $contract->annexes->pluck('number', 'id'),
            'propertyGroups' => $this->propertyGroups($contract),
            'annexTerms' => $this->annexTerms($contract),
            'ownerEntries' => app(\App\Services\Dossiers\Dossier::class)->ownerEntries($contract),
            // Изплащания (26.11.2026): начислено, изплатено, остава и списъкът.
            'payoutState' => app(\App\Services\Payments\OwnerAllocation::class)->forContract((int) $contract->company_id, $contract->id),
            'payouts' => \App\Models\OwnerPayout::query()->with(['beneficiary', 'bankAccount', 'createdBy', 'reversal'])->where('owner_contract_id', $contract->id)
                ->whereNull('reversal_of_id')->orderByDesc('paid_on')->orderByDesc('id')->get(),
            'canPay' => \App\Models\Concerns\WorksheetRules::canManage(auth()->user()),
        ]);
    }

    /**
     * „Имоти“ в картата (05.12.2026): по един ред на имот. Текущият вариант е
     * този, който действа днес, иначе първият бъдещ; имот без такъв е махнат
     * и отива най-долу. Вътре – цялата история на имота.
     *
     * @return list<array{property: ?\App\Models\Property, current: ?\App\Models\OwnerContractLine, last: \App\Models\OwnerContractLine, versions: \Illuminate\Support\Collection}>
     */
    private function propertyGroups(OwnerContract $contract): array
    {
        $today = today();

        return $contract->lines->groupBy('property_id')
            ->map(function ($versions) use ($today) {
                $versions = $versions->sortBy(fn ($line) => $line->valid_from->toDateString().'|'.str_pad((string) $line->id, 12, '0', STR_PAD_LEFT))->values();

                return [
                    'property' => $versions->first()->property,
                    'current' => $versions->first(fn ($line) => $line->valid_from->lte($today) && ($line->valid_to === null || $line->valid_to->gt($today)))
                        ?? $versions->first(fn ($line) => $line->valid_from->gt($today)),
                    'last' => $versions->last(),
                    'versions' => $versions,
                ];
            })
            ->sortBy(fn ($group) => [$group['current'] === null ? 1 : 0, $group['property']?->number ?? PHP_INT_MAX])
            ->values()->all();
    }

    /**
     * Колоната „Сума / %“ в „Анекси“ (05.12.2026): при фиксиран и преотдаване
     * сборът на сумите към собственика по анекса, при „Представител, %“
     * процентът от анекса; иначе нищо („—“).
     *
     * @return array<int, array{0: 'percent'|'amount', 1: string}> id на анекса → стойност
     */
    private function annexTerms(OwnerContract $contract): array
    {
        $terms = [];
        foreach ($contract->annexes as $annex) {
            if ($contract->type->calculation() === \App\Enums\CalculationMethod::Percent) {
                $percent = $contract->commissions->firstWhere('annex_id', $annex->id)?->percent;
                if ($percent !== null) {
                    $terms[$annex->id] = ['percent', (string) $percent];
                }
            } elseif ($contract->type->calculation() === \App\Enums\CalculationMethod::Fixed) {
                $lines = $contract->lines->where('annex_id', $annex->id);
                if ($lines->isNotEmpty()) {
                    $terms[$annex->id] = ['amount', \App\Services\Charges\Cents::format(
                        $lines->sum(fn ($line) => \App\Services\Charges\Cents::from((string) ($line->fixed_amount ?? '0'))))];
                }
            }
        }

        return $terms;
    }

    public function edit(OwnerContract $contract): View
    {
        return view('contracts.owner.edit', [
            'contract' => $contract,
            'endLocked' => $contract->extensions()->exists(),
        ]);
    }

    /** Информационните полета и прекратяването (PROJECT.md, „Поправки“). */
    public function update(Request $request, OwnerContract $contract): RedirectResponse
    {
        [$data, $errors] = $this->formInput($request, [
            'number' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'signed_on' => ['required', new BgDateRule],
            'end_on' => ['nullable', new BgDateRule],
            'terminated_on' => ['nullable', new BgDateRule],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $this->submit($errors, fn () => $this->updateHeader($contract, $this->headerValues($request, $data)));

        return $this->withIssuedDifferences(redirect("/owner-contracts/{$contract->id}")->with('status', __('registry.saved')), $contract);
    }

    public function archive(OwnerContract $contract): RedirectResponse
    {
        return $this->archiveRecord($contract);
    }

    public function restore(OwnerContract $contract): RedirectResponse
    {
        return $this->restoreRecord($contract);
    }

    /** Нов анекс: няколко промени наведнъж, от обща дата. */
    public function createAnnex(Request $request, OwnerContract $contract): View
    {
        $contract->load(['lines' => fn ($q) => $q->whereNull('valid_to')->orderBy('valid_from'), 'lines.property' => $this->anyProperty()]);

        return view('contracts.owner.annex', [
            'contract' => $contract,
            'nextNumber' => $this->contracts->nextAnnexNumber($contract),
            'currentProperties' => $contract->lines->pluck('property')->filter()->sortBy('number'),
            'properties' => Property::query()->active()->orderBy('number')->get(),
            'beneficiaries' => Beneficiary::query()->active()->orderBy('name')->get(['id', 'name', 'owner_id']),
            'methods' => PaymentMethod::cases(),
            'lineCount' => max(1, count((array) $request->old('lines', []))),
        ]);
    }

    public function storeAnnex(Request $request, OwnerContract $contract): RedirectResponse
    {
        [$data, $errors] = $this->formInput($request, [
            'number' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
            'signed_on' => ['nullable', new BgDateRule],
            'note' => ['nullable', 'string', 'max:5000'],
            'from' => ['nullable', new BgDateRule],
            'commission_percent' => ['nullable', 'string', 'max:10'],
            'change_payee' => ['nullable', 'boolean'],
            'payee.beneficiary_id' => ['nullable', 'integer'],
            'payee.payment_method' => ['nullable', 'string'],
            'end_on' => ['nullable', new BgDateRule],
            'lines' => ['nullable', 'array'],
            'lines.*.action' => ['nullable', 'string'],
            'lines.*.property_id' => ['nullable', 'integer'],
            'lines.*.from' => ['nullable', new BgDateRule],
            'lines.*.fixed_amount' => ['nullable', 'string', 'max:20'],
        ]);

        // Бенефициентът се сменя само ако е отметнато; празните редове се пропускат.
        $data['payee'] = $request->boolean('change_payee') ? ($data['payee'] ?? []) : null;
        $data['lines'] = array_values(array_filter($data['lines'] ?? [], fn ($line) => ($line['property_id'] ?? null) !== null));

        $annex = $this->submit($errors, fn () => $this->contracts->applyAnnex($contract, $data));

        $redirect = redirect("/owner-contracts/{$contract->id}")
            ->with('status', __('contracts.screens.annex_saved', ['number' => $annex->number]));

        return $this->withIssuedDifferences($data['payee'] !== null ? $this->withIbanWarning($redirect, $contract) : $redirect, $contract);
    }

    /** Поправка на полетата, от които зависят сумите, докато няма начисления. */
    public function editCorrection(OwnerContract $contract): View
    {
        $contract->load([
            'lines' => fn ($q) => $q->orderBy('valid_from')->orderBy('id'),
            'lines.property' => $this->anyProperty(),
            'commissions' => fn ($q) => $q->orderBy('valid_from'),
            'payees' => fn ($q) => $q->orderBy('valid_from'),
            'payees.beneficiary',
            'annexes',
        ]);

        return view('contracts.owner.correct', [
            'contract' => $contract,
            'annexNumbers' => $contract->annexes->pluck('number', 'id'),
            'owners' => Owner::query()->active()->orderBy('name')->get(['id', 'number', 'name']),
            'properties' => Property::query()->active()->orderBy('number')->get(),
            'beneficiaries' => Beneficiary::query()->active()->orderBy('name')->get(['id', 'name', 'owner_id']),
            'methods' => PaymentMethod::cases(),
        ]);
    }

    public function updateCorrection(Request $request, OwnerContract $contract): RedirectResponse
    {
        [$data, $errors] = $this->formInput($request, [
            'owner_id' => ['nullable', 'integer'],
            'lines' => ['nullable', 'array'],
            'lines.*.property_id' => ['nullable', 'integer'],
            'lines.*.valid_from' => ['nullable', new BgDateRule],
            'lines.*.valid_to' => ['nullable', new BgDateRule],
            'lines.*.fixed_amount' => ['nullable', 'string', 'max:20'],
            'commissions' => ['nullable', 'array'],
            'commissions.*' => ['nullable', 'string', 'max:10'],
            'payees' => ['nullable', 'array'],
            'payees.*.beneficiary_id' => ['nullable', 'integer'],
            'payees.*.payment_method' => ['nullable', 'string'],
        ]);

        // Собственикът се пипа само ако е във формата.
        if (! $request->exists('owner_id')) {
            unset($data['owner_id']);
        } else {
            $data['owner_id'] ??= null;
        }

        $this->submit($errors, fn () => $this->contracts->correct($contract, $data));

        return $this->withIbanWarning(
            redirect("/owner-contracts/{$contract->id}")->with('status', __('registry.saved')),
            $contract,
        );
    }

    /**
     * Договорът се вижда целият (PROJECT.md, „Обхват и договори“): номерът и
     * адресът на имот в него се показват, дори имотът да не е прикачен.
     */
    private function anyProperty(): \Closure
    {
        return fn ($q) => $q->withoutGlobalScope(RegistryVisibilityScope::class);
    }

    /** Плащане по банка без IBAN: записва се, но с предупреждение (PROJECT.md, 20.11.2026). */
    private function withIbanWarning(RedirectResponse $redirect, OwnerContract $contract): RedirectResponse
    {
        $payee = $contract->payees()->whereNull('valid_to')->with('beneficiary')->first();

        if ($payee?->payment_method === PaymentMethod::Bank && $payee->beneficiary?->getRawOriginal('iban') === null) {
            $redirect->with('warning', __('contracts.screens.no_iban_warning', ['name' => $payee->beneficiary->name]));
        }

        return $redirect;
    }
}
