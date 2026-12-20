<?php

declare(strict_types=1);

namespace App\Portal\Calendar;

use App\Enums\CalendarEntryType;
use App\Enums\CalendarModuleKind;
use App\Livewire\Portal\SectionCalendar;
use App\Models\CalendarEntry;
use App\Models\CalendarModule;
use App\Models\PortalSection;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMNode;
use Illuminate\Support\Collection;

/** A shared agenda as Markdown, ready to paste into Messenger or anywhere else. */
final class AgendaText
{
    /** @param array{section: PortalSection, from: CarbonImmutable, to: CarbonImmutable, months: Collection, blocks: array<int, list<array{module: CalendarModule, team: PortalSection, own: bool, data: array}>>} $agenda */
    public static function render(array $agenda, string $url): string
    {
        $parts = ['# '.self::md($agenda['section']->name).' agenda · '.$agenda['from']->format('d/m/y').' – '.$agenda['to']->format('d/m/y')];

        if ($agenda['months']->isEmpty()) {
            $parts[] = 'Nothing on the calendar for these dates.';
        }

        foreach ($agenda['months'] as $month => $entries) {
            $parts[] = '## '.CarbonImmutable::createFromFormat('Y-m-d', $month.'-01')->format('F Y');
            foreach ($entries as $entry) {
                $parts[] = self::entry($entry, $agenda['blocks'][$entry->id] ?? []);
            }
        }

        $parts[] = '[See it live]('.$url.')';

        return implode("\n\n", $parts);
    }

    private static function entry(CalendarEntry $entry, array $blocks): string
    {
        $holiday = $entry->type === CalendarEntryType::Holiday;
        $parts = ['### '.$entry->date->format('D d/m/y').' · '.self::md($entry->title).($holiday ? ' (holiday)' : '')];
        $details = implode(' · ', array_filter([SectionCalendar::timeLabel($entry), self::md($entry->venue)], fn (string $p): bool => $p !== ''));
        if ($details !== '') {
            $parts[0] .= "\n".$details;
        }

        foreach ($holiday ? [] : $blocks as $block) {
            $lines = $block['module']->kind === CalendarModuleKind::Rota ? self::rotaLines($block['data']) : self::textLines($block);
            if ($lines !== []) {
                $parts[] = implode("\n", $lines);
            }
        }

        return implode("\n\n", $parts);
    }

    /** @return list<string> */
    private static function rotaLines(array $data): array
    {
        $lines = [];
        foreach ($data['rotas'] ?? [] as $rota) {
            $lines[] = '**'.self::md($rota['name']).'**';
            foreach ($rota['roles'] ?? [] as $role) {
                $people = array_map(
                    fn (array $p): string => self::md($p['name']).(self::md($p['note'] ?? null) !== '' ? ' ('.self::md($p['note']).')' : ''),
                    $role['people'] ?? [],
                );
                if ($people !== []) {
                    $lines[] = '- '.self::md($role['name']).': '.implode(', ', $people);
                }
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function textLines(array $block): array
    {
        $body = self::plain((string) ($block['data']['html'] ?? ''));
        if ($body === []) {
            return [];
        }
        $label = '**'.self::md($block['module']->name).'**'.($block['own'] ? '' : ' ('.self::md($block['team']->name).')');

        return [$label, ...$body];
    }

    /** One line of user text, with Markdown characters escaped. */
    private static function md(?string $value): string
    {
        return self::escape(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''));
    }

    private static function escape(string $text): string
    {
        return addcslashes($text, '\\`*_[]');
    }

    /** @return list<string> */
    private static function plain(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }

        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $out = '';
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body !== null) {
            self::walk($body, $out);
        }

        $lines = array_map(fn (string $l): string => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l) ?? $l), explode("\n", $out));

        return array_values(array_filter($lines, fn (string $l): bool => $l !== ''));
    }

    private static function walk(DOMNode $node, string &$out): void
    {
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $out .= self::escape(str_replace("\n", ' ', $child->textContent));

                continue;
            }
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }

            $tag = strtolower($child->nodeName);
            if ($tag === 'br') {
                $out .= "\n";

                continue;
            }
            if ($tag === 'a') {
                $label = trim($child->textContent);
                $href = trim((string) $child->attributes?->getNamedItem('href')?->nodeValue);
                if ($href === '') {
                    $out .= self::escape($label);
                } elseif ($label === '' || $label === $href) {
                    $out .= $href;
                } else {
                    $out .= '['.self::escape($label).']('.$href.')';
                }

                continue;
            }

            $block = in_array($tag, ['p', 'li', 'div', 'ul', 'ol', 'h1', 'h2', 'h3', 'h4', 'blockquote'], true);
            if ($block) {
                $out .= $tag === 'li' ? "\n- " : "\n";
            }
            self::walk($child, $out);
            if ($block) {
                $out .= "\n";
            }
        }
    }
}
