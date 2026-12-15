<?php

use App\Portal\People\Initials;

it('derives initials', function (string $name, string $expected) {
    expect(Initials::for($name))->toBe($expected);
})->with([
    ['Jane Doe', 'JD'],
    ['Jane', 'J'],
    ['  mary   ann  smith ', 'MS'],
    ['Élodie Brun', 'ÉB'],
    ['', '?'],
    ['   ', '?'],
]);

it('gives a deterministic hue in range', function () {
    expect(Initials::hue('Jane Doe'))->toBe(Initials::hue('  jane   DOE '))
        ->toBeGreaterThanOrEqual(0)->toBeLessThan(360);
    expect(Initials::hue('Jane Doe'))->not->toBe(Initials::hue('John Smith'));
});
