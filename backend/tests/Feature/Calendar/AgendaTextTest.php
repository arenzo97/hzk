<?php

use App\Enums\CalendarEntryType;
use App\Enums\CalendarModuleKind;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\PortalSection;
use App\Portal\Calendar\AgendaText;
use Carbon\CarbonImmutable;

function textEntry(int $id, array $attrs): CalendarEntry
{
    $entry = new CalendarEntry($attrs + ['type' => CalendarEntryType::Event]);
    $entry->forceFill(['id' => $id]);

    return $entry;
}

function textBlock(string $kind, string $name, PortalSection $team, bool $own, array $data): array
{
    return [
        'module' => new CalendarModule(['kind' => CalendarModuleKind::from($kind), 'name' => $name]),
        'team' => $team,
        'own' => $own,
        'data' => $data,
    ];
}

function textAgenda(array $entries, array $blocks = []): array
{
    return [
        'section' => new PortalSection(['name' => 'Music']),
        'from' => CarbonImmutable::parse('2027-01-03'),
        'to' => CarbonImmutable::parse('2027-01-24'),
        'months' => collect($entries)->groupBy(fn ($e) => $e->date->format('Y-m')),
        'blocks' => $blocks,
    ];
}

it('renders the agenda as markdown', function () {
    $music = new PortalSection(['name' => 'Music']);
    $service = textEntry(1, ['date' => '2027-01-03', 'title' => 'Sunday service', 'starts_at' => '10:30:00', 'ends_at' => '12:00:00', 'venue' => 'Main hall']);
    $holiday = textEntry(2, ['date' => '2027-01-18', 'title' => 'Bank holiday', 'type' => CalendarEntryType::Holiday]);

    $text = AgendaText::render(textAgenda([$service, $holiday], [
        1 => [
            textBlock('rota', 'Rota', $music, true, ['rotas' => [['name' => 'Sunday rota', 'roles' => [
                ['name' => 'Bass', 'people' => [
                    ['person_id' => 1, 'name' => 'Alex Smith', 'note' => 'bring DI'],
                    ['person_id' => 2, 'name' => 'Sam Lee', 'note' => null],
                ]],
                ['name' => 'Vocals', 'people' => [['person_id' => 3, 'name' => 'Jo Bloggs', 'note' => '']]],
            ]]]]),
            textBlock('text', 'Setlist', $music, true, ['html' => '<p><a href="https://example.test/way-maker">Way Maker</a></p><p>Build My Life</p>']),
        ],
    ]), 'https://portal.hzk.test/agenda/TOKEN');

    expect($text)->toBe(<<<'TXT'
# Music agenda · 03/01/27 – 24/01/27

## January 2027

### Sun 03/01/27 · Sunday service
10:30–12:00 · Main hall

**Sunday rota**
- Bass: Alex Smith (bring DI), Sam Lee
- Vocals: Jo Bloggs

**Setlist**
[Way Maker](https://example.test/way-maker)
Build My Life

### Mon 18/01/27 · Bank holiday (holiday)

[See it live](https://portal.hzk.test/agenda/TOKEN)
TXT);
});

it('turns rich text into markdown lines with links', function () {
    $music = new PortalSection(['name' => 'Music']);
    $entry = textEntry(1, ['date' => '2027-01-03', 'title' => 'Service']);
    $html = '<p>Tom &amp; Jerry</p><ul><li><a href="https://x.test/a">A</a></li><li><a href="https://x.test/b">https://x.test/b</a></li></ul>';

    $text = AgendaText::render(textAgenda([$entry], [1 => [textBlock('text', 'Notes', $music, true, ['html' => $html])]]), 'https://l.test/x');

    expect($text)->toContain("**Notes**\nTom & Jerry\n- [A](https://x.test/a)\n- https://x.test/b\n")
        ->not->toContain('<');
});

it('labels shared modules with their team', function () {
    $media = new PortalSection(['name' => 'Media']);
    $entry = textEntry(1, ['date' => '2027-01-03', 'title' => 'Service']);

    $text = AgendaText::render(textAgenda([$entry], [1 => [textBlock('text', 'Setup', $media, false, ['html' => '<p>Cables</p>'])]]), 'https://l.test/x');

    expect($text)->toContain("**Setup** (Media)\nCables");
});

it('handles an empty range', function () {
    expect(AgendaText::render(textAgenda([]), 'https://l.test/x'))
        ->toBe("# Music agenda · 03/01/27 – 24/01/27\n\nNothing on the calendar for these dates.\n\n[See it live](https://l.test/x)");
});

it('escapes markdown in names and titles', function () {
    $entry = textEntry(1, ['date' => '2027-01-03', 'title' => 'Kids_club *special* [new]']);

    expect(AgendaText::render(textAgenda([$entry]), 'https://l.test/x'))
        ->toContain('### Sun 03/01/27 · Kids\_club \*special\* \[new\]');
});

function textFor(string $html): string
{
    $entry = textEntry(1, ['date' => '2027-01-03', 'title' => 'Service']);
    $team = new PortalSection(['name' => 'Music']);

    return AgendaText::render(textAgenda([$entry], [1 => [textBlock('text', 'N', $team, true, ['html' => $html])]]), 'https://l.test/x');
}

it('leaves bare urls unescaped', function () {
    expect(textFor('<p><a href="https://x.test/a_b">https://x.test/a_b</a></p>'))->toContain("**N**\nhttps://x.test/a_b\n");
});

it('keeps non-ASCII text', function () {
    expect(textFor('<p>Café – ½ time</p>'))->toContain("**N**\nCafé – ½ time\n");
});

it('flattens nested lists', function () {
    expect(textFor('<ul><li>One<ul><li>Two</li></ul></li></ul>'))->toContain("**N**\n- One\n- Two\n");
});

it('decodes nbsp and escaped tags as text', function () {
    expect(textFor('<p>A&nbsp;B &lt;b&gt;</p>'))->toContain("**N**\nA B <b>\n");
});

it('keeps embedded newlines from breaking the layout', function () {
    $entry = textEntry(1, ['date' => '2027-01-03', 'title' => "Line\n\nbreak", 'venue' => "Hall\nA"]);

    expect(AgendaText::render(textAgenda([$entry]), 'https://l.test/x'))->toContain("### Sun 03/01/27 · Line break\nHall A");
});
