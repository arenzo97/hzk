<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal;

use App\Filament\Portal\Pages\SectionPage;
use App\Http\Controllers\Controller;
use App\Portal\Calendar\AgendaShares;
use App\Portal\Calendar\AgendaText;
use App\Portal\Calendar\SharedAgenda;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;

/** The public, login-free, read-only agenda for a team and a range of dates. Anything not live is a plain 404. */
class AgendaShareController extends Controller
{
    public const ROUTE = 'public-agenda';

    public function __invoke(string $token): View
    {
        $share = app(AgendaShares::class)->live($token);

        abort_unless($share !== null, 404);

        $section = $share->shareable;
        $agenda = SharedAgenda::for($section, CarbonImmutable::instance($share->starts_on), CarbonImmutable::instance($share->ends_on));

        return view('portal.agenda-share', [
            'agenda' => $agenda,
            'section' => $section,
            'range' => $agenda['from']->format('d/m/y').' – '.$agenda['to']->format('d/m/y'),
            'text' => AgendaText::render($agenda, route('filament.portal.'.self::ROUTE, ['token' => $token])),
            'portalUrl' => SectionPage::getUrl(['slug' => $section->slug], panel: 'portal'),
        ])->with('noindex', true);
    }
}
