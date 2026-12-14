<?php

namespace App\Mail;

use App\Filament\Portal\Pages\RotaPage;
use App\Models\Person;
use App\Models\Rota;
use App\Models\User;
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

    /** People without an account cannot sign in, so they get no portal link. */
    public static function rotaUrlFor(Rota $rota, User|Person $recipient): string
    {
        return $recipient instanceof Person && $recipient->user === null ? '' : self::rotaUrl($rota);
    }

    public static function rotaLine(string $url): string
    {
        return $url === '' ? '' : '<p>See the rota at '.e($url).'</p>';
    }

    public static function rotaUrl(Rota $rota): string
    {
        $path = parse_url(RotaPage::urlFor($rota->section, $rota), PHP_URL_PATH);

        return rtrim(PortalHosts::homeUrl(), '/').$path;
    }
}
