<x-filament-panels::page>
    @php($rota = $this->rota())
    @php($tabs = $this->tabs())
    @php($manager = $this->canManageRotas())

    <div>
        <x-filament::link :href="$this->backUrl()" icon="heroicon-o-arrow-left">
            Back to {{ $this->section()->name }} rotas
        </x-filament::link>
    </div>

    @if (count($tabs) > 1)
        <nav class="portal-rota-tabs" role="tablist">
            @foreach ($tabs as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="selectTab('{{ $key }}')" @class(['portal-rota-tabs__tab', 'is-active' => $tab === $key])>{{ $label }}</button>
            @endforeach
        </nav>
    @endif

    @if ($tab === 'calendar' && $manager)
        <x-filament::section>
            @livewire(\App\Livewire\Portal\RotaMonthGrid::class, ['rotaId' => $rota->getKey(), 'mode' => 'dates'], key('grid-dates-'.$rota->getKey()))
        </x-filament::section>
    @elseif ($tab === 'rota' && $rota->isPublished())
        @php($table = \App\Portal\Rotas\PublishedRotaTable::for($rota))
        @php($myPersonId = auth()->user()?->person_id)
        @php($mine = $myPersonId === null ? collect() : $table->mine($myPersonId))
        @if ($rota->published_announcement)
            <x-filament::section heading="Announcement">
                <div class="portal-rota-announcement">{!! nl2br(e($rota->published_announcement)) !!}</div>
            </x-filament::section>
        @endif
        <x-filament::section heading="Your dates">
            @if ($mine->isEmpty())
                <p>You are not on the rota for any upcoming date.</p>
            @else
                <ul class="portal-rota-mine">
                    @foreach ($mine as $row)
                        <li>
                            <strong>{{ $row['date']->format('D j M Y') }}</strong>
                            @if ($row['label']) - {{ $row['label'] }}@endif
                            @php($roles = collect($row['cells'])->filter(fn ($people) => collect($people)->contains('person_id', $myPersonId))->keys()->filter()->implode(', '))
                            @if ($roles) ({{ $roles }})@endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
        <x-filament::section heading="Full rota">
            @include('filament.portal.partials.rota-table', ['table' => $table, 'me' => $myPersonId])
        </x-filament::section>
    @elseif ($tab === 'publish' && $manager)
        @php($changes = $this->pendingChanges())
        @php($shareUrl = $this->shareUrl())
        <x-filament::section heading="Announcement" description="Plain text, up to 1000 characters. Published with the rota; everyone on it is told when it changes.">
            <form wire:submit="saveAnnouncement" class="portal-announcement-form">
                <textarea wire:model="announcementDraft" rows="4" maxlength="1000" class="portal-announcement-input" aria-label="Announcement"></textarea>
                @error('announcementDraft')<p class="portal-announcement-error">{{ $message }}</p>@enderror
                <x-filament::button type="submit" size="sm">Save announcement</x-filament::button>
            </form>
        </x-filament::section>
        <x-filament::section heading="Status">
            @if ($rota->isPublished())
                <p>Published {{ $rota->published_at?->diffForHumans() }}@if ($rota->changes_published_at), changes published {{ $rota->changes_published_at->diffForHumans() }}@endif.</p>
                @if ($changes->isEmpty())
                    <p>The published version is up to date.</p>
                @else
                    <p>There are unpublished changes.</p>
                    @if ($changes->added !== [])
                        <strong>Will be added</strong>
                        <ul>@foreach ($changes->added as $c)<li>{{ $c['person']->name }} - {{ $c['date']->format('D j M Y') }}@if ($c['role_name']) ({{ $c['role_name'] }})@endif</li>@endforeach</ul>
                    @endif
                    @if ($changes->removed !== [])
                        <strong>Will be removed</strong>
                        <ul>@foreach ($changes->removed as $c)<li>{{ $c['person']->name }} - {{ $c['date']->format('D j M Y') }}@if ($c['role_name']) ({{ $c['role_name'] }})@endif</li>@endforeach</ul>
                    @endif
                    @if ($changes->announcementChanged)
                        <p>Announcement updated.</p>
                    @endif
                    @if ($changes->detailsChanged)
                        <p>Role names have also changed.</p>
                    @endif
                @endif
            @else
                <p>This rota is a draft. Only managers can see it until it is published.</p>
            @endif
        </x-filament::section>
        @php($stats = $this->stats())
        <x-filament::section heading="Review" description="Draft assignments on upcoming dates.">
            <div class="portal-rota-stats">
                <div>
                    <strong>Availability</strong>
                    @if ($stats['mode'] === \App\Enums\AvailabilityMode::UnavailableOnly)
                        <p>Not set counts as available.</p>
                        <ul>
                            @foreach ($stats['perMember'] as $row)
                                <li>{{ $row['person']->name }}: {{ $stats['unavailableByPerson'][$row['person']->id] ?? 0 }} unavailable</li>
                            @endforeach
                        </ul>
                        <ul>
                            @foreach ($rota->dates()->from(\App\Portal\PortalTime::today()->format('Y-m-d'))->get() as $d)
                                <li>{{ $d->date->format('D j M Y') }}: {{ $stats['unavailableByDate'][$d->id] ?? 0 }} unavailable</li>
                            @endforeach
                        </ul>
                    @else
                        <p>{{ $stats['availability']['answered'] }} answered, {{ $stats['availability']['notAnswered'] }} not answered.</p>
                    @endif
                </div>
                <div>
                    <strong>Assignments per member</strong>
                    <table class="portal-rota-stats__table">
                        <tbody>
                            @foreach ($stats['perMember'] as $row)
                                <tr>
                                    <td>{{ $row['person']->name }}</td>
                                    <td>{{ $row['count'] }}</td>
                                    <td>@if ($row['doubleRoleDates'] !== []) More than one role on {{ collect($row['doubleRoleDates'])->map(fn ($d) => $d->format('j M'))->implode(', ') }}@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div>
                    <strong>Unfilled roles</strong>
                    @if ($stats['unfilled'] === [])
                        <p>Every upcoming date is covered.</p>
                    @else
                        <ul>@foreach ($stats['unfilled'] as $row)<li>{{ $row['date']->format('D j M Y') }}@if ($row['label']) - {{ $row['label'] }}@endif: {{ implode(', ', $row['roles']) }}</li>@endforeach</ul>
                    @endif
                </div>
                <div>
                    <strong>Assigned but unavailable</strong>
                    @if ($stats['unavailableAssigned'] === [])
                        <p>Nobody.</p>
                    @else
                        <ul>@foreach ($stats['unavailableAssigned'] as $row)<li>{{ $row['person']->name }} - {{ $row['date']->format('D j M Y') }}@if ($row['role']) ({{ $row['role'] }})@endif</li>@endforeach</ul>
                    @endif
                </div>
                <div>
                    <strong>Not on the rota</strong>
                    @if ($stats['unused'] === [])
                        <p>Everyone has an assignment.</p>
                    @else
                        <p>{{ collect($stats['unused'])->map->name->implode(', ') }}</p>
                    @endif
                </div>
            </div>
        </x-filament::section>
        <x-filament::section heading="Public share link">
            @if (! $rota->isPublished())
                <p>Publish the rota to create a share link.</p>
            @elseif ($shareUrl)
                <div x-data="{ copied: false }" class="portal-share-link">
                    <input type="text" readonly value="{{ $shareUrl }}" x-ref="url" onfocus="this.select()">
                    <button type="button" class="portal-rota-tabs__tab" x-on:click="navigator.clipboard.writeText($refs.url.value); copied = true; setTimeout(() => copied = false, 2000)">
                        <span x-show="!copied">Copy</span><span x-show="copied" x-cloak>Copied</span>
                    </button>
                </div>
                <p>Anyone with this link can see the published rota, without logging in.</p>
            @else
                <p>No share link yet.</p>
            @endif
        </x-filament::section>
    @elseif ($tab === 'build' && $manager)
        @livewire(\App\Livewire\Portal\RotaBuildGrid::class, ['rotaId' => $rota->getKey()], key('build-'.$rota->getKey()))
    @else
        @if ($manager)
            <x-filament::section heading="Answers">
                @livewire(\App\Livewire\Portal\RotaAvailabilityTable::class, ['rotaId' => $rota->getKey()], key('table-'.$rota->getKey()))
            </x-filament::section>
        @endif

        @if (auth()->user()?->person_id !== null && $this->section()->members()->whereKey(auth()->user()->person_id)->exists())
            <x-filament::section :heading="$manager ? 'Your availability' : 'Give your availability'">
                @livewire(\App\Livewire\Portal\RotaMonthGrid::class, ['rotaId' => $rota->getKey(), 'mode' => 'availability'], key('grid-availability-'.$rota->getKey()))
            </x-filament::section>
        @elseif (! $manager)
            <x-filament::section>You are viewing this rota without being a member of the section.</x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
