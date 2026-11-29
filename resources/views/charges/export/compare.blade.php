@extends('layouts.app')

@use('App\Support\Format')
@use('App\Services\Charges\Cents')
@use('App\Services\Charges\Month')

@section('title', __('export.compare.title'))
@section('width', 'full')

@php($c = 'export.compare.columns.')
@php($money = fn (int $cents) => Format::money(Cents::format($cents)))

@section('content')
    <h1>{{ __('export.compare.title') }}</h1>
    <p class="muted">{{ __('export.compare.intro') }}</p>

    @if ($batches->isEmpty())
        <p class="muted">{{ __('export.compare.none') }}</p>
    @else
        <form method="POST" action="/export/compare" enctype="multipart/form-data">
            @csrf
            <label for="batch">{{ __('export.compare.batch') }}</label>
            <select id="batch" name="batch">
                @foreach ($batches as $b)
                    <option value="{{ $b->id }}" @selected($b->id === $selected)>{{ __('export.compare.result', ['number' => $b->number, 'month' => Month::label($b->month)]) }}</option>
                @endforeach
            </select>
            @error('batch')<div class="error">{{ $message }}</div>@enderror
            <label for="file">{{ __('export.compare.file') }}</label>
            <input id="file" type="file" name="file" accept=".xlsx">
            @error('file')<div class="error">{{ $message }}</div>@enderror
            <button type="submit">{{ __('export.compare.submit') }}</button>
        </form>
    @endif

    @if ($result !== null)
        <h2>{{ __('export.compare.result', ['number' => $batch->number, 'month' => Month::label($batch->month)]) }}</h2>
        @if ($result['error'] !== null)
            <div class="warning">{{ $result['error'] }}</div>
        @else
            @foreach ($result['warnings'] as $warning)
                <div class="warning">{{ $warning }}</div>
            @endforeach
            <div class="status">{{ __('export.compare.equal', ['count' => $result['equal']]) }}</div>

            {{-- Един ред от файла: Access или програмата. --}}
            @php($cells = fn (?array $r) => $r === null ? array_fill(0, 6, '') : [$r['line'] ?? '', $money($r['cents']), $r['accounts'], $r['date'], $r['basis'], $r['document']])
            @php($head = '<th>'.e(__($c.'line')).'</th><th class="num">'.e(__($c.'amount')).'</th><th>'.e(__($c.'accounts')).'</th><th>'.e(__($c.'date')).'</th><th>'.e(__($c.'basis')).'</th><th>'.e(__($c.'document')).'</th>')

            @if ($result['invalid'] !== [])
                <h3>{{ __('export.compare.invalid_title') }}</h3>
                <ul>
                    @foreach ($result['invalid'] as $bad)
                        <li>{{ __($c.'line') }} {{ $bad['line'] }}: {{ $bad['message'] }}</li>
                    @endforeach
                </ul>
            @endif

            <h3>{{ __('export.compare.differences') }}</h3>
            @if ($result['differences'] === [] && $result['only_access'] === [] && $result['only_program'] === [])
                <p class="muted">{{ __('export.compare.no_differences') }}</p>
            @else
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>{{ __($c.'kind') }}</th><th>{{ __($c.'side') }}</th>{!! $head !!}</tr></thead>
                        <tbody>
                        @foreach ($result['differences'] as $d)
                            @foreach (['access', 'program'] as $side)
                                <tr class="flagged">
                                    <td>{{ $side === 'access' ? __('export.compare.kinds.'.$d['kind']) : '' }}</td>
                                    <td>{{ __('export.compare.sides.'.$side) }}</td>
                                    @foreach ($cells($d[$side]) as $i => $cell)<td @class(['num' => $i === 1])>{{ $cell }}</td>@endforeach
                                </tr>
                            @endforeach
                        @endforeach
                        @foreach (['only_access' => 'access', 'only_program' => 'program'] as $key => $side)
                            @foreach ($result[$key] as $r)
                                <tr class="flagged">
                                    <td>{{ __('export.compare.'.$key) }}</td>
                                    <td>{{ __('export.compare.sides.'.$side) }}</td>
                                    @foreach ($cells($r) as $i => $cell)<td @class(['num' => $i === 1])>{{ $cell }}</td>@endforeach
                                </tr>
                            @endforeach
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($result['reversed'] !== [])
                <h3>{{ __('export.compare.reversed') }}</h3>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>{{ __($c.'side') }}</th>{!! $head !!}</tr></thead>
                        <tbody>
                        @foreach ($result['reversed'] as $d)
                            @foreach (['access', 'program'] as $side)
                                <tr>
                                    <td>{{ __('export.compare.sides.'.$side) }}</td>
                                    @foreach ($cells($d[$side]) as $i => $cell)<td @class(['num' => $i === 1])>{{ $cell }}</td>@endforeach
                                </tr>
                            @endforeach
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <h3>{{ __('export.compare.totals') }}</h3>
            <div class="table-wrap">
                <table>
                    <thead><tr>
                        <th>{{ __($c.'account') }}</th><th class="num">{{ __($c.'access_debit') }}</th><th class="num">{{ __($c.'access_credit') }}</th>
                        <th class="num">{{ __($c.'program_debit') }}</th><th class="num">{{ __($c.'program_credit') }}</th><th class="num">{{ __($c.'difference') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($result['totals'] as $t)
                        <tr @class(['flagged' => $t['difference'] !== 0])>
                            <td><strong>{{ $t['account'] }}</strong></td>
                            @foreach (['access_debit', 'access_credit', 'program_debit', 'program_credit', 'difference'] as $k)<td class="num">{{ $money($t[$k]) }}</td>@endforeach
                        </tr>
                        @foreach ($t['details'] as $d)
                            @continue($d['account'] === $t['account'])
                            <tr @class(['flagged' => $d['difference'] !== 0])>
                                <td class="muted">&nbsp;&nbsp;{{ $d['account'] }}</td>
                                @foreach (['access_debit', 'access_credit', 'program_debit', 'program_credit', 'difference'] as $k)<td class="num muted">{{ $money($d[$k]) }}</td>@endforeach
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
    <p><a href="/export">{{ __('registry.back_to_list') }}</a></p>
@endsection
