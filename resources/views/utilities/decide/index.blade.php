{{-- „За решение“ под „Битови сметки“ (11.12.2026): табове с броя в скоби, като в „Начисления“.
     „Внос“ (само за „четене и запис“ + „всички имоти“), „Чакат разбивка“, „Искат решение“ и
     „Чакат месеца“ (само за сведение). Отворен е табът $tab. --}}
@extends('layouts.app')

@section('title', __('registry.sections.utility-decide'))
@section('width', 'list')

@section('content')
    <h1>{{ __('registry.sections.utility-decide') }}</h1>

    <div class="tab-bar" role="tablist" data-tabs>
        @foreach ($counts as $tabKey => $tabCount)
            <button type="button" role="tab" data-tab="{{ $tabKey }}" aria-selected="{{ $tabKey === $tab ? 'true' : 'false' }}">{{ __('utilities.decide.tabs.'.$tabKey) }} <span class="tab-count">({{ $tabCount }})</span></button>
        @endforeach
    </div>

    @foreach (array_keys($counts) as $tabKey)
    <section class="tab-panel" data-tab-panel="{{ $tabKey }}"{{ $tabKey !== $tab ? ' hidden' : '' }}>
        @if ($tabKey === 'import')
            @include('utilities.decide.import')
        @else
            @include('utilities.decide.bills', ['part' => $tabKey])
        @endif
    </section><!-- /{{ $tabKey }} -->
    @endforeach
@endsection
