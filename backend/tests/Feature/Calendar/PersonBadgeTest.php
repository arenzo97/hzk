<?php

use Illuminate\Support\Facades\Blade;

function badge(string $attrs): string
{
    return Blade::render('<x-portal.person-badge '.$attrs.' />');
}

it('renders initials with a hue and the note after the name', function () {
    $html = badge(':name="\'Jane Doe\'" :note="\'support back up\'"');

    expect($html)->toContain('>JD</span>')
        ->toContain('--hue: '.\App\Portal\People\Initials::hue('Jane Doe'))
        ->toContain('Jane Doe')
        ->toContain(' · support back up')
        ->not->toContain('is-me');
});

it('highlights the viewer with a class and a text label', function () {
    $html = badge(':name="\'Jane Doe\'" :highlight="true"');

    expect($html)->toContain('portal-person is-me')->toContain('(you)');
});

it('escapes names and notes', function () {
    $html = badge(':name="\'<b>x</b>\'" :note="\'<i>n</i>\'"');

    expect($html)->not->toContain('<b>x</b>')->not->toContain('<i>n</i>')
        ->toContain('&lt;b&gt;x&lt;/b&gt;');
});

it('uses the picture only for http(s) urls', function () {
    expect(badge(':name="\'Jane\'" :avatar-url="\'https://example.test/a.png\'"'))
        ->toContain('<img')->toContain('https://example.test/a.png');
    expect(badge(':name="\'Jane\'" :avatar-url="\'javascript:alert(1)\'"'))
        ->not->toContain('<img')->toContain('>J</span>');
});

it('has no picture source yet', function () {
    expect((new \App\Models\Person)->avatarUrl())->toBeNull();
});
