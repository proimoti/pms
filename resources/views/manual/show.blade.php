@extends('layouts.app')

@use('App\Support\Format')

@php($m = 'manual.screen.')
@php($f = 'manual.screen.fields.')
@php($heading = __($m.'one', ['number' => $operation->number]))
@section('title', $heading)
@section('width', 'wide')

@section('content')
    <h1>{{ $heading }}</h1>
    @if ($operation->isReversal())
        <div class="warning">{{ __($m.'reversal_of', ['number' => $operation->reversalOf?->number]) }} · {{ __($m.'reversal_reason') }}: {{ $operation->reversal_reason }}</div>
    @elseif ($operation->reversal)
        <div class="warning">{{ __($m.'reversed_by', ['number' => $operation->reversal->number]) }} · {{ __($m.'reversal_reason') }}: {{ $operation->reversal->reversal_reason }}</div>
    @endif

    <div class="table-wrap">
        <table>
            <tbody>
            <tr><th>{{ __($f.'operated_on') }}</th><td>{{ $operation->operated_on->format('d.m.Y') }}</td></tr>
            <tr><th>{{ __($m.'debit') }}</th><td>{{ $service->describe($operation, 'debit') }}</td></tr>
            <tr><th>{{ __($m.'credit') }}</th><td>{{ $service->describe($operation, 'credit') }}</td></tr>
            <tr><th>{{ __($f.'amount') }}</th><td>{{ Format::money($operation->amount) }}</td></tr>
            <tr><th>{{ __($f.'reason') }}</th><td>{{ $operation->reason }}</td></tr>
            <tr><th>{{ __($f.'in_export') }}</th><td>{{ __($m.($operation->in_export ? 'yes' : 'no')) }}</td></tr>
            </tbody>
        </table>
    </div>

    @if (! $operation->isReversal() && ! $operation->reversal)
        <h2>{{ __($m.'reverse') }}</h2>
        <form method="POST" action="/manual-operations/{{ $operation->id }}/reverse" onsubmit="return confirm(@js(__($m.'reverse_confirm')));">
            @csrf
            <label for="reason">{{ __($m.'reversal_reason') }} *</label>
            <textarea id="reason" name="reason" required maxlength="500">{{ old('reason') }}</textarea>
            <div class="actions">
                <button type="submit" class="secondary">{{ __($m.'reverse') }}</button>
            </div>
        </form>
    @endif

    <div class="actions" style="margin-top: 18px;">
        <a href="/manual-operations">{{ __($m.'back') }}</a>
    </div>
@endsection
