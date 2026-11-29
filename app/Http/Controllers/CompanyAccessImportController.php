<?php

namespace App\Http\Controllers;

use App\Models\AccessImport;
use App\Services\Access\AccessImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

/**
 * „Внос от Access“ в „Фирма“ (PROJECT.md, „Внос от Access“, 28–29.11.2026):
 * само за администратора на фирмата с право „ЕГН и IBAN“ (иначе 403).
 * Прегледът без грешки се пази в сесията до потвърждението (IBAN е шифрован, ЕГН
 * го няма); файловете не се пазят. „Изтрий вноса“ иска код от телефона и причина.
 */
class CompanyAccessImportController extends Controller
{
    private const SESSION = 'access.preview';

    private function allowed(Request $request): void
    {
        abort_unless($request->user()->is_company_admin && $request->user()->can_view_sensitive, 403);
    }

    private function form(?array $preview = null): View
    {
        return view('company.access', ['import' => AccessImport::active(), 'preview' => $preview]);
    }

    public function show(Request $request): View
    {
        $this->allowed($request);

        return $this->form();
    }

    public function preview(Request $request, AccessImporter $importer): View
    {
        $this->allowed($request);
        $request->validate(['files' => ['required', 'array', 'max:30'], 'files.*' => ['file', 'max:10240']],
            ['files.required' => __('access.errors.no_files')]);
        $request->session()->forget(self::SESSION);

        $preview = $importer->preview($request->file('files', []));
        if (! $preview['has_errors']) {
            $request->session()->put(self::SESSION, $preview);
        }

        return $this->form($preview);
    }

    public function confirm(Request $request, AccessImporter $importer): RedirectResponse
    {
        $this->allowed($request);
        $importer->confirm($request->session()->pull(self::SESSION));

        return redirect('/company/access')->with('status', __('access.saved'));
    }

    public function delete(Request $request, AccessImporter $importer): RedirectResponse
    {
        $this->allowed($request);
        $user = $request->user();
        $code = trim((string) $request->input('code'));
        $valid = $code !== '' && $user->two_factor_secret !== null
            && app(TwoFactorAuthenticationProvider::class)->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $code);
        if (! $valid) {
            throw ValidationException::withMessages(['code' => __('access.errors.code')]);
        }
        $importer->delete($request->input('reason'));

        return redirect('/company/access')->with('status', __('access.deleted'));
    }
}
