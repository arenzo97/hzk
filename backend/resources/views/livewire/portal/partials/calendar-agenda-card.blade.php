@php($holiday = $entry->type === \App\Enums\CalendarEntryType::Holiday)
@php($readonly = $readonly ?? false)
<li wire:key="{{ $keyPrefix ?? 'entry' }}-{{ $entry->id }}" @class(['portal-cal__card', 'is-holiday' => $holiday, 'is-compact' => $blocks === [], 'is-readonly' => $readonly])>
    @if ($readonly)<div class="portal-cal__row">@else<button type="button" class="portal-cal__row" wire:click="openEntry({{ $entry->id }})">@endif
        <span class="portal-cal__date">{{ $entry->date->format('D j') }}</span>
        <span class="portal-cal__time">{{ \App\Livewire\Portal\SectionCalendar::timeLabel($entry) }}</span>
        <span class="portal-cal__title">{{ $entry->title }}@if (filled($entry->venue)) <span class="portal-cal__venue">· {{ $entry->venue }}</span>@endif</span>
        @if ($holiday)
            <span class="portal-cal__holiday">(holiday)</span>
        @elseif ($blocks === [])
            <span class="portal-cal__nothing">(nothing added yet)</span>
        @endif
    @if ($readonly)</div>@else</button>@endif
    @if ($blocks !== [])
        <div class="portal-cal__content"@unless ($readonly)
            x-on:click="if (! $event.target.closest('a, button') && ! window.getSelection()?.toString()) $wire.openEntry({{ $entry->id }})"@endunless>
            @foreach (collect($blocks)->partition(fn ($block) => $block['module']->kind === \App\Enums\CalendarModuleKind::Rota) as $column => $group)
                @continue($group->isEmpty())
                <div @class(['portal-cal__col', 'portal-cal__col--rota' => $column === 0, 'portal-cal__col--info' => $column === 1])>
                    @foreach ($group as $block)
                        <div class="portal-cal__inline" wire:key="{{ $keyPrefix ?? 'entry' }}-{{ $entry->id }}-module-{{ $block['module']->id }}">
                            @include('portal.calendar.modules.'.$block['module']->kind->value, ['module' => $block['module'], 'inline' => true, 'me' => $readonly ? null : $me] + $block['data'])
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif
</li>
