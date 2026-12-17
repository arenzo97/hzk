<?php

use App\Portal\Calendar\RepeatFor;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

it('offers the choices with 4 weeks as the default', function () {
    expect(RepeatFor::options())->toBe([
        '2w' => '2 weeks', '4w' => '4 weeks', '3m' => '3 months', '6m' => '6 months', '1y' => '1 year', 'custom' => 'Until a date…',
    ])->and(RepeatFor::DEFAULT)->toBe('4w');
});

it('converts each choice to its last day', function (string $choice, string $expected) {
    expect(RepeatFor::until($choice, CarbonImmutable::parse('2026-01-31'), null))->toBe($expected);
})->with([
    ['2w', '2026-02-13'],
    ['4w', '2026-02-27'],
    ['3m', '2026-04-29'],
    ['6m', '2026-07-30'],
    ['1y', '2027-01-30'],
]);

it('passes a custom date through and refuses a custom choice without one', function () {
    expect(RepeatFor::until('custom', CarbonImmutable::parse('2026-01-05'), '2026-03-01'))->toBe('2026-03-01');
    RepeatFor::until('custom', CarbonImmutable::parse('2026-01-05'), null);
})->throws(ValidationException::class);

it('falls back to the default for a missing choice and refuses an unknown one', function () {
    expect(RepeatFor::until(null, CarbonImmutable::parse('2026-01-05'), null))->toBe('2026-02-01');
    RepeatFor::until('9y', CarbonImmutable::parse('2026-01-05'), null);
})->throws(ValidationException::class);
