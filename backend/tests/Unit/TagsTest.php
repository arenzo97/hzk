<?php

use App\Portal\Tags;

it('lowercases, trims, drops empties and dedupes, keeping first-seen order', function () {
    expect(Tags::normalise([' Keys', 'keys', 'Vocals ', '', '   ', 'DRUMS', 'vocals']))->toBe(['keys', 'vocals', 'drums']);
});

it('returns a re-indexed list', function () {
    expect(Tags::normalise([3 => 'A', 7 => 'a', 9 => 'B']))->toBe(['a', 'b']);
});
