@extends('layouts.app')

@use('App\Support\Format')

@section('title', __('manual.screen.title'))
@section('width', 'list')

@section('content')
    @php($m = 'manual.screen.')
    <div class="row">
        <h1 style="margin: 0;">{{ __($m.'title') }}</h1>
        <a class="button" style="margin-top: 0;" href="/manual-operations/create">{{ __($m.'new') }}</a>
    </div>
    <p class="muted">{{ __($m.'intro') }}</p>

    @if ($operations->isEmpty())
        <p class="muted">{{ __($m.'empty') }}</p>
    @else
        @php($f = 'manual.screen.fields.')
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>{{ __($f.'number') }}</th><th>{{ __($f.'operated_on') }}</th><th>{{ __($m.'debit') }}</th><th>{{ __($m.'credit') }}</th>
                    <th class="num">{{ __($f.'amount') }}</th><th>{{ __($f.'reason') }}</th><th>{{ __($f.'in_export') }}</th><th>{{ __($f.'status') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($operations as $operation)
                    <tr data-href="/manual-operations/{{ $operation->id }}">
                        <td class="nowrap"><a href="/manual-operations/{{ $operation->id }}">№ {{ $operation->number }}</a></td>
                        <td class="nowrap">{{ $operation->operated_on->format('d.m.Y') }}</td>
                        <td>{{ $service->describe($operation, 'debit') }}</td>
                        <td>{{ $service->describe($operation, 'credit') }}</td>
                        <td class="num">{{ Format::money($operation->amount) }}</td>
                        <td>{{ $operation->reason }}</td>
                        <td>{{ __($m.($operation->in_export ? 'yes' : 'no')) }}</td>
                        <td>
                            @if ($operation->isReversal())
                                <span class="badge state-archived">{{ __($m.'reversal_of', ['number' => $operation->reversalOf?->number]) }}</span>
                            @elseif ($operation->reversal)
                                <span class="badge state-archived">{{ __($m.'reversed_by', ['number' => $operation->reversal->number]) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $operations->links() }}
    @endif
@endsection
