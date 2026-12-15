@if ($inline ?? false)
    <div class="calendar-module calendar-module-text is-inline" x-data="{ open: false, long: false }"
        x-init="$nextTick(() => long = $refs.body.scrollHeight > $refs.body.clientHeight + 1)">
        <h4>{{ $module->name }}</h4>
        <div class="calendar-module__clamp" x-ref="body" x-bind:class="{ 'is-open': open }">{!! $html !!}</div>
        <button type="button" class="calendar-module__toggle" x-show="long" x-cloak x-on:click="open = ! open" x-text="open ? 'Show less' : 'Show more'">Show more</button>
    </div>
@else
    <div class="calendar-module calendar-module-text">
        <h4>{{ $module->name }}</h4>
        <div>{!! $html !!}</div>
    </div>
@endif
