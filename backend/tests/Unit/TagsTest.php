<?php

use App\Portal\Tags;

it('lowercases, trims, drops empties and dedupes, keeping first-seen order', function () {
    expect(Tags::normalise([' Keys', 'keys', 'Vocals ', '', '   ', 'DRUMS', 'vocals']))->toBe(['keys', 'vocals', 'drums']);
});

it('returns a re-indexed list', function () {
    expect(Tags::normalise([3 => 'A', 7 => 'a', 9 => 'B']))->toBe(['a', 'b']);
});

it('skips non-scalar values', function () {
    expect(Tags::normalise(['a', ['x'], new stdClass, null, 'b']))->toBe(['a', 'b']);
});

it('truncates tags to 30 characters and re-dedupes', function () {
    $long = str_repeat('a', 30);

    expect(Tags::normalise([$long.'bbb', $long, str_repeat('é', 40)]))->toBe([$long, str_repeat('é', 30)]);
});

it('caps the result at 20 tags', function () {
    $tags = array_map(fn ($i) => "t$i", range(1, 30));

    expect(Tags::normalise($tags))->toBe(array_slice($tags, 0, 20));
});
