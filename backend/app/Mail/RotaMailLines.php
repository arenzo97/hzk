<?php

namespace App\Mail;

use App\Filament\Portal\Pages\RotaPage;
use App\Models\Rota;
use App\Portal\PortalHosts;

/** Small helpers shared by the rota emails. */
final class RotaMailLines
{
    /** @param  list<string>  $lines */
    public static function html(array $lines): string
    {
        return '<ul>'.implode('', array_map(fn (string $line): string => '<li>'.e($line).'</li>', $lines)).'</ul>';
    }

    public static function shareLine(?string $url): string
    {
        return $url === null ? '' : '<p>Anyone can view the rota here: '.e($url).'</p>';
    }

    public static function rotaUrl(Rota $rota): string
    {
        $path = parse_url(RotaPage::urlFor($rota->section, $rota), PHP_URL_PATH);

        return rtrim(PortalHosts::homeUrl(), '/').$path;
    }
}
