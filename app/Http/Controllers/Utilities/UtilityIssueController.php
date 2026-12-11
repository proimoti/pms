<?php

namespace App\Http\Controllers\Utilities;

use App\Http\Controllers\Controller;
use App\Models\Provider;
use App\Models\UtilityImportIssue;
use App\Services\Utilities\UtilityImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Редовете „за решение“ от вноса (PROJECT.md, т. 5.3 „Внос, уточнения“):
 * „Свържи“ (нов абонат или име на доставчик), „Игнорирай“ с причина и
 * „Премахни игнорирането“. Списъкът е в таба „Внос“ на „За решение“ (11.12.2026).
 */
class UtilityIssueController extends Controller
{
    public function __construct(private readonly UtilityImporter $importer) {}

    public function ignore(Request $request, UtilityImportIssue $issue): RedirectResponse
    {
        $this->importer->ignore($issue, $request->input('reason'));

        return redirect('/utility-decide?tab=import')->with('status', __('utilities.import.ignored'));
    }

    public function unignore(UtilityImportIssue $issue): RedirectResponse
    {
        $this->importer->unignore($issue);

        return redirect('/utility-decide?tab=import&status=ignored')->with('status', __('utilities.import.unignored'));
    }

    public function linkProvider(Request $request, UtilityImportIssue $issue): RedirectResponse
    {
        $provider = Provider::query()->find($request->input('provider_id'))
            ?? throw ValidationException::withMessages(['provider_id' => __('utilities.errors.provider_not_found')]);

        $count = $this->importer->linkProvider($issue, $provider);

        return redirect('/utility-decide?tab=import')->with('status', __('utilities.import.retried', ['count' => $count]));
    }

    public function retry(): RedirectResponse
    {
        return redirect('/utility-decide?tab=import')->with('status', __('utilities.import.retried', ['count' => $this->importer->retryOpen()]));
    }
}
