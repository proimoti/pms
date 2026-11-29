@extends('layouts.app')

@section('title', __('access.title'))
@section('width', 'wide')

{{-- Внос от Access (28–29.11.2026). Само броят и грешките: без ЕГН, IBAN и съдържание на редовете. --}}
@section('content')
    <h1>{{ __('access.title') }}</h1>
    <p><a href="/company">{{ __('company.title') }}</a></p>

    @if ($import)
        <p class="status">{{ __('access.done') }}</p>
        <p class="muted">{{ __('access.done_by', ['name' => $import->createdBy?->name ?? '—', 'at' => $import->created_at?->format('d.m.Y H:i')]) }}</p>
        <ul>
            @foreach ($import->counts as $key => $count)
                @if ($count > 0)<li>{{ __('access.counts.'.$key) }}: {{ $count }}</li>@endif
            @endforeach
        </ul>

        <h2>{{ __('access.delete.title') }}</h2>
        <div class="errors" style="font-weight: 600;">{{ __('access.delete.warning') }}</div>
        <form method="POST" action="/company/access/delete">
            @csrf
            <div class="grid">
                <div>
                    <label for="code">{{ __('access.delete.code') }}</label>
                    <input id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
                </div>
                <div>
                    <label for="reason">{{ __('access.delete.reason') }}</label>
                    <input id="reason" type="text" name="reason" value="{{ old('reason') }}" maxlength="500" required>
                </div>
            </div>
            <div class="actions">
                <button type="submit" style="background: var(--error); border-color: var(--error);">{{ __('access.delete.button') }}</button>
            </div>
        </form>
    @else
        <p class="muted">{{ __('access.intro') }}</p>

        @if ($preview)
            <h2>{{ __('access.preview') }}</h2>
            <p><strong>{{ __('access.files_read') }}:</strong>
                {{ implode(', ', $preview['files']) }}@foreach ($preview['skipped'] as $skipped), {{ $skipped }} ({{ __('access.skipped') }})@endforeach
            </p>

            <h3>{{ __('access.counts.title') }}</h3>
            <ul>
                @foreach ($preview['counts'] as $key => $count)
                    <li>{{ __('access.counts.'.$key) }}: {{ $count }}</li>
                @endforeach
            </ul>

            <h3>{{ __('access.issues') }}</h3>
            @if ($preview['issues'] === [])
                <p class="muted">{{ __('access.no_issues') }}</p>
            @else
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>@foreach (['level', 'file', 'row', 'column', 'message'] as $c)<th>{{ __('access.columns.'.$c) }}</th>@endforeach</tr>
                        </thead>
                        <tbody>
                            @foreach (collect($preview['issues'])->sortBy(fn ($i) => $i['level'] === 'error' ? 0 : 1) as $issue)
                                <tr class="issue {{ $issue['level'] }}" style="color: var({{ $issue['level'] === 'error' ? '--error' : '--warn' }}); background: none; border: 0;">
                                    <td>{{ __('access.levels.'.$issue['level']) }}</td>
                                    <td>{{ $issue['file'] }}</td>
                                    <td>{{ $issue['row'] ?? '' }}</td>
                                    <td>{{ $issue['column'] ?? '' }}</td>
                                    <td>{{ $issue['message'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($preview['has_errors'])
                <div class="errors">{{ __('access.has_errors') }}</div>
            @else
                <form method="POST" action="/company/access/confirm">
                    @csrf
                    <div class="actions"><button type="submit">{{ __('access.confirm') }}</button></div>
                </form>
            @endif
            <hr>
        @endif

        <form method="POST" action="/company/access/preview" enctype="multipart/form-data">
            @csrf
            <div>
                <label for="files">{{ __('access.files') }}</label>
                <input id="files" type="file" name="files[]" accept=".xlsx" multiple required>
            </div>
            <p class="muted">{{ __('access.files_hint') }}</p>
            <div class="actions"><button type="submit">{{ __('access.show_preview') }}</button></div>
        </form>
    @endif
@endsection
