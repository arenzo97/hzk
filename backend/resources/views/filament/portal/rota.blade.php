<x-filament-panels::page>
    @php($rota = $this->rota())
    @php($tabs = $this->tabs())
    @php($manager = $this->canManageRotas())
    @php($wizard = $this->isWizard())
    @php($steps = $this->steps())

    <div>
        <x-filament::link :href="$this->backUrl()" icon="heroicon-o-arrow-left">
            Back to {{ $this->section()->name }} rotas
        </x-filament::link>
    </div>

    @if ($wizard)
        @php($progress = $this->stepProgress())
        @php($stepKeys = array_keys($steps))
        <div class="portal-steps-bar">
            <nav class="portal-steps" aria-label="Rota steps">
                <ol class="portal-steps__list">
                    @foreach ($steps as $key => $label)
                        <li @class(['portal-steps__item', 'is-current' => $tab === $key, 'is-done' => $progress[$key]['done'] ?? false])>
                            <button type="button" class="portal-steps__step" wire:click="selectTab('{{ $key }}')" @if ($tab === $key) aria-current="step" @endif>
                                <span class="portal-steps__number" aria-hidden="true">{{ $loop->iteration }}</span>
                                <span class="portal-steps__text">
                                    <span class="portal-steps__label"><span class="sr-only">Step {{ $loop->iteration }} of {{ count($steps) }}: </span>{{ $label }}</span>
                                    <span class="portal-steps__status">{{ $progress[$key]['status'] ?? '' }}</span>
                                </span>
                            </button>
                        </li>
                    @endforeach
                </ol>
            </nav>
            @if ($rota->isPublished() && $tab !== 'rota')
                <x-filament::button color="gray" size="sm" icon="heroicon-o-eye" wire:click="selectTab('rota')" class="portal-steps-bar__view">View published rota</x-filament::button>
            @endif
        </div>
    @elseif (count($tabs) > 1)
        <nav class="portal-rota-tabs" role="tablist">
            @foreach ($tabs as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="selectTab('{{ $key }}')" @class(['portal-rota-tabs__tab', 'is-active' => $tab === $key])>{{ $label }}</button>
            @endforeach
        </nav>
    @endif

    @if ($tab === 'calendar' && $wizard)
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
    @elseif ($tab === 'publish' && $wizard && ! $manager)
        <x-filament::section heading="Status">
            @if ($rota->isPublished())
                <p>Published {{ $rota->published_at?->diffForHumans() }}@if ($rota->changes_published_at), changes published {{ $rota->changes_published_at->diffForHumans() }}@endif.</p>
            @else
                <p>This rota is a draft.</p>
            @endif
            <p>Only rota managers can review and publish.</p>
        </x-filament::section>
    @elseif ($tab === 'build' && $wizard && ! $manager)
        <x-filament::section>Only rota managers can build the rota.</x-filament::section>
    @elseif ($tab === 'publish' && $manager)
        @php($changes = $this->pendingChanges())
        @php($shareUrl = $this->shareUrl())
        <x-filament::section heading="Announcement" description="Plain text, up to 1000 characters. Sent straight away to everyone with an account on an upcoming date; publishing never sends it.">
            <div class="portal-announcement-form">
                <textarea wire:model.live.debounce.400ms="announcementDraft" rows="4" maxlength="1000" class="portal-announcement-input" aria-label="Announcement"></textarea>
                @error('announcementDraft')<p class="portal-announcement-error">{{ $message }}</p>@enderror
                {{ $this->sendAnnouncementAction }}
                @if (! $rota->isPublished())
                    <p class="portal-announcement-hint">Publish the rota before sending an announcement.</p>
                @endif
            </div>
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
                    @if ($changes->detailsChanged)
                        <p>Role names have also changed.</p>
                    @endif
                @endif
            @else
                <p>This rota is a draft. Only managers can see it until it is published.</p>
            @endif
        </x-filament::section>
        <x-filament::section heading="Review" description="The current draft: what publishing would send. Read only.">
            @livewire(\App\Livewire\Portal\RotaReview::class, ['rotaId' => $rota->getKey()], key('review-'.$rota->getKey()))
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

    @if ($wizard && isset($steps[$tab]))
        @php($at = array_search($tab, $stepKeys, true))
        <div class="portal-steps__footer">
            @if ($at > 0)
                <x-filament::button color="gray" icon="heroicon-m-arrow-left" wire:click="previousStep" :aria-label="'Back to step '.$at.': '.$steps[$stepKeys[$at - 1]]">Back: {{ $steps[$stepKeys[$at - 1]] }}</x-filament::button>
            @endif
            @if (isset($stepKeys[$at + 1]))
                <x-filament::button icon="heroicon-m-arrow-right" icon-position="after" wire:click="nextStep" class="portal-steps__next" :aria-label="'Next, step '.($at + 2).': '.$steps[$stepKeys[$at + 1]]">Next: {{ $steps[$stepKeys[$at + 1]] }}</x-filament::button>
            @endif
        </div>
    @endif
</x-filament-panels::page>
