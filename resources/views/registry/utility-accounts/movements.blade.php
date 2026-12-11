{{-- „Движение по 407“ за абонат (08.12.2026): салдата по имот и общо, после за всеки имот
     хронологично записите по 407 с текущо салдо. Само четене. --}}
@extends('layouts.app')
@php use App\Support\Format; @endphp

@section('title', __('utilities.movements.title').' '.($account->number ?? ''))
@section('width', 'wide')

@section('content')
    <h1>{{ __('utilities.movements.title') }}: <a href="/utility-accounts/{{ $account->id }}">{{ __('registry.one.utility-accounts') }} {{ $account->number }}</a></h1>
    <p class="muted">{{ $account->provider?->name }} · {{ __('utilities.kinds.'.$account->kind->value) }}</p>
    <p class="muted">{{ __('utilities.movements.intro') }}</p>

    <h2>{{ __('utilities.movements.balances') }}</h2>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>{{ __('utilities.movements.property') }}</th>
                <th class="num">{{ __('utilities.movements.balance') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($properties as $item)
                <tr>
                    <td><a href="#property-{{ $item['property_id'] }}">№ {{ $item['property']?->number }}</a> {{ $item['property'] ? \App\Support\Address::format($item['property']) : '' }}</td>
                    <td class="num">{{ Format::money($item['balance']) }}</td>
                </tr>
            @endforeach
            @if ($awaiting !== '0.00')
                <tr>
                    <td><a href="/utility-unallocated#awaiting-split">{{ __('utilities.movements.awaiting') }}</a></td>
                    <td class="num">{{ Format::money($awaiting) }}</td>
                </tr>
            @endif
            </tbody>
            <tfoot>
            <tr>
                <th>{{ __('utilities.movements.total') }}</th>
                <th class="num">{{ Format::money($total) }}</th>
            </tr>
            </tfoot>
        </table>
    </div>

    <div class="accordion-list" id="movements">
        @foreach ($properties as $item)
            <x-accordion :state="$item['balance'] === '0.00' ? 'ok' : 'warning'" :open="$item['balance'] !== '0.00' || count($properties) === 1" :anchor="'property-'.$item['property_id']">
                <x-slot:title>№ {{ $item['property']?->number }}</x-slot:title>
                <x-slot:sub>{{ $item['property'] ? \App\Support\Address::format($item['property']) : '' }}</x-slot:sub>
                <x-slot:amount>{{ Format::money($item['balance']) }}</x-slot:amount>

                @if ($item['rows'] === [])
                    <p class="muted">{{ __('utilities.movements.empty') }}</p>
                @else
                    <div class="table-wrap">
                        <table>
                            <thead>
                            <tr>
                                <th>{{ __('utilities.movements.date') }}</th>
                                <th>{{ __('utilities.movements.entry') }}</th>
                                <th>{{ __('utilities.movements.basis') }}</th>
                                <th class="num">{{ __('utilities.movements.amount') }}</th>
                                <th class="num">{{ __('utilities.movements.balance') }}</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach ($item['rows'] as $row)
                                <tr>
                                    <td>{{ Format::date(\Carbon\CarbonImmutable::parse($row['date'])) }}</td>
                                    <td>
                                        @if ($row['kind'] === 'other')
                                            {{ $row['kind_label'] }}
                                        @else
                                            {{ __('utilities.movements.kinds.'.$row['kind'], ['number' => $row['operation_number']]) }}
                                        @endif
                                    </td>
                                    <td>
                                        @switch($row['kind'])
                                            @case('paid')
                                                {{ __('utilities.movements.transfer', ['reference' => $row['reference']]) }}
                                                @if ($row['share'] !== null)
                                                    · {{ __('utilities.movements.share', ['share' => Format::percent($row['share']), 'amount' => Format::money($row['bill_amount'])]) }}
                                                @endif
                                                @break
                                            @case('cancelled')
                                                {{ __('utilities.movements.transfer', ['reference' => $row['reference']]) }} · {{ $row['reason'] }}
                                                @break
                                            @case('issue')
                                            @case('correction')
                                                @if ($row['statement_id'])
                                                    <a href="/statements/{{ $row['statement_id'] }}">{{ __('utilities.movements.statement', ['number' => $row['statement_number']]) }}</a>,
                                                @endif
                                                {{ $row['tenant'] }}
                                                @if ($row['month']) · {{ __('utilities.movements.for_month', ['month' => $row['month']->format('m.Y')]) }}@endif
                                                @if ($row['kind'] === 'correction' && $row['reason']) · {{ $row['reason'] }}@endif
                                                @break
                                            @case('next_tenant')
                                                {{ __('utilities.movements.next_tenant', ['number' => $row['lease_number'], 'amount' => Format::money($row['decided_amount'])]) }}
                                                · {{ $row['reason'] }}
                                                @break
                                            @default
                                                {{ $row['reason'] }}
                                        @endswitch
                                    </td>
                                    <td class="num">
                                        @if ($row['amount'] === null)
                                            <span class="muted">{{ __('utilities.movements.note') }}</span>
                                        @else
                                            {{ Format::money($row['amount']) }}
                                        @endif
                                    </td>
                                    <td class="num">{{ Format::money($row['balance']) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-accordion>
        @endforeach
    </div>
@endsection
