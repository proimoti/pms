@extends('layouts.app')

@use('App\Support\Format')

@section('title', __('utilities.cancel_bill.title'))

@section('content')
    <h1>{{ __('utilities.cancel_bill.title') }}</h1>
    <p class="muted">{{ __('utilities.cancel_bill.intro') }}</p>

    <dl>
        <dt>{{ __('utilities.split.fields.bill') }}</dt>
        <dd><a href="/utility-accounts/{{ $bill->utility_account_id }}">{{ __('utilities.kinds.'.$bill->account?->kind?->value) }} · {{ $bill->account?->provider?->name }} · № {{ $bill->account?->number }}</a></dd>
        <dt>{{ __('utilities.split.fields.transfer') }}</dt>
        <dd>{{ __('utilities.movements.transfer', ['reference' => $bill->reference]) }} · {{ Format::date($bill->paid_at) }}</dd>
        <dt>{{ __('utilities.import.amount') }}</dt>
        <dd><strong>{{ Format::money((string) $bill->amount) }} €</strong></dd>
    </dl>

    @error('bill')<p class="error">{{ $message }}</p>@enderror

    @if ($blocker !== null)
        <p class="error">{{ $blocker }}</p>
    @else
        @if ($exported)
            <div class="warning">{{ __('utilities.cancel_bill.exported') }}</div>
        @endif
        <form method="POST" action="/utility-bills/{{ $bill->id }}/cancel">
            @csrf
            <label for="reason">{{ __('utilities.cancel_bill.reason') }}</label>
            <textarea id="reason" name="reason" maxlength="500" rows="3" required>{{ old('reason') }}</textarea>
            @error('reason')<p class="error">{{ $message }}</p>@enderror
            <div class="actions">
                <button type="submit">{{ __('utilities.cancel_bill.confirm') }}</button>
                <a class="button secondary" href="/utility-accounts/{{ $bill->utility_account_id }}">{{ __('utilities.cancel_bill.back') }}</a>
            </div>
        </form>
    @endif
@endsection
