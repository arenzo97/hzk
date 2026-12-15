<?php

namespace Tests\Feature\Rota\RotaSummaryTest;

use App\Models\Rota;
use App\Models\RotaDate;
use App\Portal\Rotas\RotaSummary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['portal.timezone' => 'Europe/London']);
    Carbon::setTestNow(CarbonImmutable::parse('2026-02-10 12:00', 'Europe/London'));
});

afterEach(fn () => Carbon::setTestNow());

function rotaWithDates(array $dates): Rota
{
    $rota = Rota::factory()->create();

    foreach ($dates as $date) {
        RotaDate::factory()->for($rota)->on($date)->create();
    }

    return $rota->fresh();
}

it('summarises a weekly run', function () {
    expect(RotaSummary::for(rotaWithDates(['2026-03-01', '2026-03-08', '2026-03-15'])))
        ->toBe('Every Sunday · 1 Mar – 15 Mar');
});

it('summarises the same weekday with gaps', function () {
    expect(RotaSummary::for(rotaWithDates(['2026-03-01', '2026-03-15', '2026-03-29'])))
        ->toBe('Sundays · 1 Mar – 29 Mar');
});

it('summarises mixed weekdays by count', function () {
    expect(RotaSummary::for(rotaWithDates(['2026-03-01', '2026-03-04', '2026-03-09'])))
        ->toBe('3 dates · 1 Mar – 9 Mar');
});

it('summarises a single date and no dates', function () {
    expect(RotaSummary::for(rotaWithDates(['2026-03-01'])))->toBe('1 Mar')
        ->and(RotaSummary::for(rotaWithDates([])))->toBe('No dates yet');
});

it('shows the year when any date is outside the current year', function () {
    expect(RotaSummary::for(rotaWithDates(['2026-12-27', '2027-01-03'])))->toBe('Every Sunday · 27 Dec 2026 – 3 Jan 2027')
        ->and(RotaSummary::for(rotaWithDates(['2027-01-03'])))->toBe('3 Jan 2027');
});

it('does not query per rota when dates are eager loaded', function () {
    foreach (range(1, 4) as $i) {
        rotaWithDates(['2026-03-01', '2026-03-08']);
    }

    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Rota::query()->with('dates')->get()->each(fn (Rota $r) => RotaSummary::for($r));

        return count(DB::getQueryLog());
    };

    // rotas, their dates, and the dates' entries
    expect($count())->toBe(3);
});
