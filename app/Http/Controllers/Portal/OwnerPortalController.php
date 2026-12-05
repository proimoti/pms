<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Portal\OwnerPortal;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Порталът за собственика (27.11.2026): договорите за управление, имотите
 * „Под наем“ или „Свободен“, по месеци начислено, изплатено и остатък и
 * начинът на изплащане. Чужд, архивиран или несъществуващ собственик — 404.
 */
class OwnerPortalController extends Controller
{
    public function __construct(private readonly OwnerPortal $portal) {}

    public function show(Request $request, int $owner): View
    {
        $owner = $this->portal->owner($request->user(), $owner) ?? abort(404);

        $contracts = $this->portal->contracts($owner);
        // Ръчните операции по 408, с основанието (05.12.2026).
        $manual = collect(app(\App\Services\Portal\PortalManualOperations::class)->rows((int) $owner->company_id, 'owner_contract_id', $contracts->pluck('id'),
            [\App\Enums\LedgerAccount::Owner]))->groupBy('contract_id');

        return view('portal.owner', ['owner' => $owner, 'portal' => $this->portal, 'contracts' => $contracts, 'manual' => $manual]);
    }
}
