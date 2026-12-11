<div>
    @if ($pages->isEmpty())
        <p class="fi-section-header-description">No Facebook Pages yet. Connect Facebook to load them.</p>
    @else
        <div style="overflow-x: auto;">
            <table style="width: 100%; border-collapse: collapse; text-align: left;">
                <thead>
                    <tr>
                        <th style="padding: .5rem;">Page</th>
                        <th style="padding: .5rem;">Label</th>
                        <th style="padding: .5rem;">Status</th>
                        <th style="padding: .5rem;">Used by</th>
                        <th style="padding: .5rem;">Last fetched</th>
                        <th style="padding: .5rem;">Last error</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($pages as $page)
                        <tr style="border-top: 1px solid rgba(128, 128, 128, .25); vertical-align: top;">
                            <td style="padding: .5rem;">
                                {{ $page->name }}
                                @if ($link = \App\Models\FacebookPage::safeUrl($page->link))
                                    <br><a href="{{ $link }}" target="_blank" rel="noopener" class="fi-link">View on Facebook</a>
                                @endif
                            </td>
                            <td style="padding: .5rem;">
                                {{ $page->label ?: '—' }}
                                {{ ($this->editLabelAction)(['page' => $page->id]) }}
                            </td>
                            <td style="padding: .5rem;">
                                <x-filament::badge :color="$page->isAvailable() ? 'success' : 'gray'">{{ $page->isAvailable() ? 'Available' : 'Not connected' }}</x-filament::badge>
                            </td>
                            <td style="padding: .5rem;">{{ $page->pages->pluck('title')->join(', ') ?: '—' }}</td>
                            <td style="padding: .5rem;">{{ $page->last_fetched_at?->timezone(config('app.timezone'))->format('j M Y, H:i') ?? '—' }}</td>
                            <td style="padding: .5rem; overflow-wrap: anywhere;">{{ $page->last_error ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
