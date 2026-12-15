<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Rota;
use App\Portal\Rotas\PublishedRotaTable;
use App\Portal\Shares\PublicShares;
use Illuminate\Contracts\View\View;

/** The public, login-free view of a published rota. Anything not live is a plain 404. */
class ShareController extends Controller
{
    public const ROUTE = 'share';

    public function __invoke(string $token): View
    {
        $rota = app(PublicShares::class)->resolve($token);

        abort_unless($rota instanceof Rota && $rota->isPublished() && $rota->section?->is_active, 404);

        return view('portal.share', ['rota' => $rota, 'table' => PublishedRotaTable::for($rota)])
            ->with('noindex', true);
    }
}
