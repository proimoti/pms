@extends('layouts.app')

@use('App\Support\Format')
@use('App\Support\Address')

@section('title', __('utilities.split.title'))

@section('content')
    <h1>{{ __('utilities.split.title') }}</h1>
    <p class="muted">{{ __('utilities.split.intro') }}</p>

    <dl>
        <dt>{{ __('utilities.split.fields.bill') }}</dt>
        <dd><a href="/utility-accounts/{{ $bill->utility_account_id }}">{{ __('utilities.kinds.'.$bill->account?->kind?->value) }} · {{ $bill->account?->provider?->name }} · № {{ $bill->account?->number }}</a></dd>
        <dt>{{ __('utilities.split.fields.transfer') }}</dt>
        <dd>{{ __('utilities.movements.transfer', ['reference' => $bill->reference]) }} · {{ Format::date($bill->paid_at) }}</dd>
        <dt>{{ __('utilities.split.fields.awaiting') }}</dt>
        <dd><strong id="awaiting" data-cents="{{ \App\Services\Charges\Cents::from($awaiting) }}">{{ Format::money($awaiting) }} €</strong></dd>
    </dl>

    @if ($notes !== [])
        <div class="errors">
            <ul style="margin: 0;">
                @foreach ($notes as $note)
                    <li>{{ $note }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="/utility-bills/{{ $bill->id }}/split">
        @csrf
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>{{ __('utilities.split.fields.property') }}</th>
                    <th class="num">{{ __('utilities.split.fields.amount') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($properties as $property)
                    <tr>
                        <td><label for="amount-{{ $property->id }}">№ {{ $property->number }}</label> <span class="muted">{{ Address::format($property) }}</span></td>
                        <td class="num">
                            <input id="amount-{{ $property->id }}" class="split-amount" type="text" inputmode="decimal" name="amounts[{{ $property->id }}]" value="{{ old('amounts.'.$property->id) }}" style="max-width: 140px; text-align: right;">
                            @error('amounts.'.$property->id)<div style="color: var(--error);">{{ $message }}</div>@enderror
                        </td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot>
                <tr>
                    <th>{{ __('utilities.split.fields.sum') }}</th>
                    <th class="num" id="split-sum"></th>
                </tr>
                <tr>
                    <th>{{ __('utilities.split.fields.left') }}</th>
                    <th class="num" id="split-left"></th>
                </tr>
                </tfoot>
            </table>
        </div>
        <div class="actions">
            <button type="submit">{{ __('utilities.split.save') }}</button>
            <a class="button secondary" href="/utility-unallocated#awaiting-split">{{ __('utilities.split.back') }}</a>
        </div>
    </form>

    <div class="panel" style="margin-top: 24px;">
        <h2 style="margin-top: 0;">{{ __('utilities.split.excel.title') }}</h2>
        <p class="muted">{{ __('utilities.split.excel.hint') }}</p>
        <form method="POST" action="/utility-bills/{{ $bill->id }}/split/excel" enctype="multipart/form-data">
            @csrf
            <label for="file">{{ __('utilities.split.excel.file') }}</label>
            <input id="file" type="file" name="file" accept=".xlsx" required>
            <div class="actions">
                <button type="submit" class="secondary">{{ __('utilities.split.excel.button') }}</button>
            </div>
        </form>
    </div>

    <script>
        (function () {
            // Само показва сбора и остатъка; проверката е на сървъра.
            const inputs = document.querySelectorAll('.split-amount');
            const total = Number(document.getElementById('awaiting').dataset.cents);
            const money = cents => (cents / 100).toLocaleString('bg-BG', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' €';
            const update = () => {
                let sum = 0;
                inputs.forEach(input => {
                    const value = input.value.replace(/[\s €]/g, '').replace(',', '.');
                    if (value !== '' && !isNaN(Number(value))) {
                        sum += Math.round(Number(value) * 100);
                    }
                });
                document.getElementById('split-sum').textContent = money(sum);
                document.getElementById('split-left').textContent = money(total - sum);
            };
            inputs.forEach(input => input.addEventListener('input', update));
            update();
        })();
    </script>
@endsection
