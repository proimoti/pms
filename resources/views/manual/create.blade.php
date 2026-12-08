@extends('layouts.app')

@use('App\Support\Format')
@use('App\Services\Charges\Cents')

@php $m = 'manual.screen.'; @endphp
@php $f = 'manual.screen.fields.'; @endphp
@section('title', __($m.'new'))
@section('width', 'wide')

{{-- Коя аналитика за коя сметка (PROJECT.md, т. 8): договор и имот, абонат (и по избор сметка), фонд. --}}
@php
    $groups = [
    'lease_contract_id' => ['418', '491'],
    'owner_contract_id' => ['408'],
    'utility_account_id' => ['407'],
    'property_id' => ['418', '491', '408', '407'],
    'paid_utility_bill_id' => ['407'],
    'fund_id' => ['fund'],
    ];
@endphp

@section('content')
    <h1>{{ __($m.'new') }}</h1>
    <p class="muted">{{ __($m.'intro') }}</p>

    <form method="POST" action="/manual-operations" id="manual-form">
        @csrf
        <div class="grid">
            <div>
                <label for="operated_on">{{ __($f.'operated_on') }} *</label>
                <x-date-input id="operated_on" name="operated_on" required :value="$form['operated_on'] ?? now()->format('d.m.Y')" />
                @if ($earliest)<p class="muted">{{ __($m.'earliest', ['date' => $earliest->format('d.m.Y')]) }}</p>@endif
            </div>
            <div>
                <label for="amount">{{ __($f.'amount') }} *</label>
                <input id="amount" type="text" inputmode="decimal" name="amount" required value="{{ $form['amount'] ?? '' }}" style="max-width: 160px;">
            </div>
        </div>

        <div class="grid">
            @foreach ($sides as $side => $data)
                @php $input = $data['input']; @endphp
                @php $chosen = (string) ($input['account'] ?? ''); @endphp
                <fieldset data-side="{{ $side }}">
                    <legend>{{ __($m.$side) }}</legend>
                    <label for="{{ $side }}_account">{{ __($f.'account') }} *</label>
                    <select id="{{ $side }}_account" name="{{ $side }}[account]" data-account>
                        <option value="">{{ __($m.'choose') }}</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->value }}" @selected($chosen === $account->value)>{{ $account->label() }}</option>
                        @endforeach
                    </select>

                    @foreach ($groups as $field => $for)
                        @php $value = (string) ($input[$field] ?? ''); @endphp
                        <div data-for="{{ implode(' ', $for) }}" @if (! in_array($chosen, $for, true)) hidden @endif>
                            <label for="{{ $side }}_{{ $field }}">{{ __($f.$field) }}{{ $field === 'paid_utility_bill_id' ? '' : ' *' }}</label>
                            <select id="{{ $side }}_{{ $field }}" name="{{ $side }}[{{ $field }}]">
                                <option value="">{{ __($m.($field === 'paid_utility_bill_id' ? 'no_bill' : 'choose')) }}</option>
                                @switch($field)
                                    @case('lease_contract_id')
                                        @foreach ($leases as $lease)
                                            <option value="{{ $lease->id }}" @selected($value === (string) $lease->id)>№ {{ $lease->number }} · {{ $lease->tenant?->name }}</option>
                                        @endforeach
                                        @break
                                    @case('owner_contract_id')
                                        @foreach ($ownerContracts as $contract)
                                            <option value="{{ $contract->id }}" @selected($value === (string) $contract->id)>№ {{ $contract->number }} · {{ $contract->owner?->name }}</option>
                                        @endforeach
                                        @break
                                    @case('utility_account_id')
                                        @foreach ($meters as $meter)
                                            <option value="{{ $meter->id }}" @selected($value === (string) $meter->id)>{{ $meter->provider?->name }} · {{ $meter->number }}</option>
                                        @endforeach
                                        @break
                                    @case('property_id')
                                        @foreach ($data['properties'] as $property)
                                            <option value="{{ $property->id }}" @selected($value === (string) $property->id)>№ {{ $property->number }}</option>
                                        @endforeach
                                        @break
                                    @case('paid_utility_bill_id')
                                        @foreach ($data['bills'] as $bill)
                                            <option value="{{ $bill->id }}" @selected($value === (string) $bill->id)>{{ $bill->paid_at?->format('d.m.Y') }} · {{ Format::money($bill->amount) }} · {{ $bill->reference }}</option>
                                        @endforeach
                                        @break
                                    @case('fund_id')
                                        @foreach ($funds as $fund)
                                            <option value="{{ $fund->id }}" @selected($value === (string) $fund->id)>{{ $fund->name }}</option>
                                        @endforeach
                                        @break
                                @endswitch
                            </select>
                        </div>
                    @endforeach
                </fieldset>
            @endforeach
        </div>

        <label for="reason">{{ __($f.'reason') }} *</label>
        <textarea id="reason" name="reason" required maxlength="500">{{ $form['reason'] ?? '' }}</textarea>
        <p class="portal-note"{{ $portalNote ? "" : " hidden" }}>{{ __($m.'portal_note') }}</p>

        <input type="hidden" name="in_export" value="0">
        <label class="check"><input type="checkbox" id="in_export" name="in_export" value="1" @checked($inExport)> {{ __($f.'in_export') }}</label>
        <p class="muted">{{ __($m.'export_hint') }}</p>

        <div class="actions">
            <button type="submit" name="preview" value="1">{{ __($m.'preview_button') }}</button>
            <a href="/manual-operations" style="margin-top: 18px;">{{ __('registry.cancel') }}</a>
        </div>
    </form>

    @if ($preview !== null)
        <h2>{{ __($m.'preview') }}</h2>
        <div class="table-wrap">
            <table>
                <thead><tr><th></th><th>{{ __($f.'account') }}</th><th class="num">{{ __($m.'before') }}</th><th class="num">{{ __($m.'after') }}</th></tr></thead>
                <tbody>
                @foreach ($preview as $row)
                    <tr>
                        <td>{{ __($m.$row['side']) }}</td>
                        <td>{{ $row['account']->label() }}@if ($row['scope'] ?? null)<div class="muted">{{ $row['scope'] }}</div>@endif</td>
                        <td class="num">{{ Format::money(Cents::format($row['before'])) }}</td>
                        <td class="num">{{ Format::money(Cents::format($row['after'])) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @if (count($preview) < 2)<p class="muted">{{ __($m.'not_in_ledger') }}</p>@endif

        {{-- „Запиши“ изпраща точно прегледаните данни. --}}
        @php
            $fields = [];
            $flatten = function (array $data, string $prefix) use (&$flatten, &$fields) {
                foreach ($data as $key => $value) {
                    $name = $prefix === '' ? (string) $key : $prefix.'['.$key.']';
                    is_array($value) ? $flatten($value, $name) : $fields[$name] = (string) $value;
                }
            };
            $flatten(\Illuminate\Support\Arr::except($form, ['in_export']), '');
        @endphp
        <form method="POST" action="/manual-operations">
            @csrf
            @foreach ($fields as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <input type="hidden" name="in_export" value="{{ $inExport ? '1' : '0' }}">
            <input type="hidden" name="confirm" value="1">
            <div class="actions">
                <button type="submit">{{ __($m.'save') }}</button>
            </div>
        </form>
    @endif

    <script>
        (function () {
            var form = document.getElementById('manual-form');
            var portal = ['418', '408', '491'];
            var money = ['cash', 'bank'];
            var exportBox = document.getElementById('in_export');
            var touched = false;
            exportBox.addEventListener('change', function () { touched = true; });
            function refresh() {
                var chosen = [];
                form.querySelectorAll('fieldset[data-side]').forEach(function (set) {
                    var account = set.querySelector('[data-account]').value;
                    chosen.push(account);
                    set.querySelectorAll('[data-for]').forEach(function (group) {
                        group.hidden = group.dataset.for.split(' ').indexOf(account) === -1;
                    });
                });
                form.querySelector('.portal-note').hidden = !chosen.some(function (a) { return portal.indexOf(a) !== -1; });
                if (!touched) {
                    exportBox.checked = !chosen.some(function (a) { return money.indexOf(a) !== -1; });
                }
            }
            form.querySelectorAll('[data-account]').forEach(function (select) { select.addEventListener('change', refresh); });
        })();
    </script>
@endsection
