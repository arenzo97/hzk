<?php

namespace App\Mail;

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
        return rtrim(PortalHosts::homeUrl(), '/').'/sections/'.$rota->section->slug.'/rotas/'.$rota->getKey();
    }
}
