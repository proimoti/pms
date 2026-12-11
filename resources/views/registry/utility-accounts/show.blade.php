@extends('layouts.app')

@section('title', __('registry.one.utility-accounts').' '.($account->number ?? ''))
@section('width', 'wide')

@section('content')
    <h1>{{ __('registry.one.utility-accounts') }} {{ $account->number }}</h1>

    <dl>
        <dt>{{ __('utilities.fields.provider') }}</dt><dd>{{ $account->provider?->name ?? __('registry.none') }}</dd>
        <dt>{{ __('utilities.fields.number') }}</dt><dd>{{ $account->number ?? __('registry.none') }}</dd>
        <dt>{{ __('utilities.fields.kind') }}</dt><dd>{{ __('utilities.kinds.'.$account->kind->value) }}</dd>
        <dt>{{ __('utilities.fields.billing') }}</dt>
        <dd>
            {{ __('utilities.billing.'.$account->billing->value) }}
            @if ($account->isFixed()) · {{ \App\Support\Format::money($account->fixed_amount) }} € @endif
        </dd>
        @if ($account->fund_id)
            <dt>{{ __('utilities.fields.fund') }}</dt>
            <dd>
                <a href="/funds/{{ $account->fund_id }}">{{ $account->fund?->name }}</a>
                @if ($account->paid_from_fund) · {{ __('utilities.fields.paid_from_fund') }} @endif
            </dd>
        @endif
        @unless ($account->isFixed() || $account->paid_from_fund)
            <dt>{{ __('utilities.fields.split_method') }}</dt><dd>{{ __('utilities.split_methods.'.$account->split_method->value) }}</dd>
        @endunless
        @unless ($account->isFixed())
            <dt>{{ __('utilities.fields.period') }}</dt>
            <dd>
                {{ $account->period_start_day }} – {{ $account->period_end_day ?? __('utilities.hints.last_day') }}
                <div class="muted">{{ __('utilities.hints.period_days') }}</div>
            </dd>
        @endunless
        <dt>{{ __('utilities.fields.valid_from') }}</dt><dd>{{ \App\Support\Format::date($account->valid_from) }}</dd>
        <dt>{{ __('utilities.fields.valid_to') }}</dt><dd>{{ \App\Support\Format::date($account->valid_to) }}</dd>
        <dt>{{ __('utilities.fields.note') }}</dt><dd style="white-space: pre-line;">{{ $account->note ?? __('registry.none') }}</dd>
    </dl>

    {{-- „По суми“ и „плаща се от фонд“: без проценти. --}}
    @php($withShares = ! $account->paid_from_fund && $account->split_method !== \App\Enums\UtilitySplitMethod::Amounts)
    <h2>{{ __('utilities.fields.properties') }}</h2>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>{{ __('utilities.fields.property') }}</th>
                @if ($withShares)<th class="num">{{ __('utilities.fields.share') }}</th>@endif
            </tr>
            </thead>
            <tbody>
            @foreach ($account->properties as $line)
                <tr>
                    <td>
                        @if ($line->property)
                            <a href="/properties/{{ $line->property_id }}">№ {{ $line->property->number }}</a> {{ \App\Support\Address::format($line->property) }}
                        @endif
                    </td>
                    @if ($withShares)<td class="num">{{ \App\Support\Format::percent($line->share) }}</td>@endif
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @if ($account->properties->count() > 1 && $withShares)
        <p class="muted">{{ __('utilities.hints.remainder', ['number' => $account->properties->last()->property?->number]) }}</p>
    @endif

    {{-- Разделените сметки (08.12.2026): по проценти преди смяната („Преразпредели по суми“) или със суми („Отмени разбивката“). --}}
    @if ($resplit !== [])
        <h2>{{ __('utilities.resplit.title') }}</h2>
        <p class="muted">{{ __('utilities.resplit.intro') }}</p>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>{{ __('utilities.unallocated.fields.paid_at') }}</th>
                    <th>{{ __('utilities.movements.basis') }}</th>
                    <th class="num">{{ __('utilities.unallocated.fields.paid') }}</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @foreach ($resplit as $item)
                    <tr>
                        <td>{{ \App\Support\Format::date($item['bill']->paid_at) }}</td>
                        <td>{{ __('utilities.movements.transfer', ['reference' => $item['bill']->reference]) }}</td>
                        <td class="num">{{ \App\Support\Format::money((string) $item['bill']->amount) }}</td>
                        <td>
                            @if ($item['blocker'] !== null)
                                <span class="muted">{{ $item['blocker'] }}</span>
                            @elseif ($canManage)
                                @php($cancel = $item['kind'] === 'cancel')
                                <form method="POST" action="/utility-bills/{{ $item['bill']->id }}/{{ $cancel ? 'cancel-split' : 'resplit' }}" style="margin: 0;">
                                    @csrf
                                    <button type="submit" class="secondary" style="margin-top: 0;">{{ $cancel ? __('utilities.split.cancel_button') : __('utilities.resplit.button') }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @error('bill')<p class="error">{{ $message }}</p>@enderror
    @endif

    {{-- Платените сметки; „Отмени“ — само администраторът на фирмата (10.12.2026). --}}
    @if ($bills->isNotEmpty())
        <h2>{{ __('utilities.cancel_bill.section') }}</h2>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>{{ __('utilities.unallocated.fields.paid_at') }}</th>
                    <th>{{ __('utilities.movements.basis') }}</th>
                    <th class="num">{{ __('utilities.import.amount') }}</th>
                    <th>{{ __('utilities.cancel_bill.state') }}</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @foreach ($bills as $bill)
                    <tr>
                        <td>{{ \App\Support\Format::date($bill->paid_at) }}</td>
                        <td>{{ __('utilities.movements.transfer', ['reference' => $bill->reference]) }}</td>
                        <td class="num">{{ \App\Support\Format::money((string) $bill->amount) }}</td>
                        <td>
                            @if ($bill->cancellation)
                                <strong>{{ __('utilities.cancel_bill.cancelled') }}</strong>
                                <div class="muted">{{ __('utilities.cancel_bill.cancelled_by', ['date' => $bill->cancellation->created_at?->format('d.m.Y'), 'name' => $bill->cancellation->cancelledBy?->name, 'reason' => $bill->cancellation->reason]) }}</div>
                            @else
                                {{ __('utilities.cancel_bill.active') }}
                            @endif
                        </td>
                        <td>
                            @if (! $bill->cancellation && $isAdmin)
                                <a class="button secondary" style="margin-top: 0;" href="/utility-bills/{{ $bill->id }}/cancel">{{ __('utilities.cancel_bill.button') }}</a>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="actions" style="margin-top: 18px;">
        <a class="button secondary" style="margin-top: 0;" href="/utility-accounts/{{ $account->id }}/movements">{{ __('utilities.movements.title') }}</a>
    </div>

    {{-- Абонат към фонд: операцията е по фонда. --}}
    @if (! $account->archived_at && ! $account->fund_id)@include('manual.button', ['account' => '407', 'field' => 'utility_account_id', 'id' => $account->id])@endif
    @include('registry.partials.record-actions', ['section' => 'utility-accounts', 'record' => $account])
@endsection
