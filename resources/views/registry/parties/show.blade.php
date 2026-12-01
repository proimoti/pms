@extends('layouts.app')

@php($heading = __('registry.one.'.$section).' № '.$party->number)
@section('title', $heading)
@section('width', 'full')

@section('content')
    <h1>{{ $heading }}: {{ $party->name }}</h1>

    <dl>
        @if ($party instanceof \App\Models\Tenant) {{-- вид и ЕИК само при наемателя (01.12.2026) --}}
            <dt>{{ __('registry.fields.kind') }}</dt><dd>{{ __('registry.kinds.'.$party->kind->value) }}</dd>
            @if ($party->isLegalEntity())
                <dt>{{ __('registry.fields.eik') }}</dt><dd>{{ $party->eik }}</dd>
            @endif
        @endif
        {{-- Телефон и имейл само за тези с право (01.12.2026), иначе „скрито“. --}}
        <dt>{{ __('registry.fields.phone') }}</dt><dd>{{ \App\Support\Contacts::show(auth()->user(), $party, 'phone') ?? __('registry.none') }}</dd>
        <dt>{{ __('registry.fields.email') }}</dt><dd>{{ \App\Support\Contacts::show(auth()->user(), $party, 'email') ?? __('registry.none') }}</dd>
        <dt>{{ __('registry.fields.note') }}</dt><dd style="white-space: pre-line;">{{ $party->note ?? __('registry.none') }}</dd>
    </dl>

    @if ($party instanceof \App\Models\Owner)
        @include('dossiers.owner')
    @elseif ($party instanceof \App\Models\Tenant)
        @include('dossiers.tenant')
    @endif

    @include('portal.card', ['party' => $party, 'section' => $section])

    @include('registry.partials.record-actions', ['section' => $section, 'record' => $party])
@endsection
