@php
    $statusLabels = ['draft' => 'Entwurf', 'published' => 'Freigegeben', 'withdrawn' => 'Zurückgezogen'];
    $statusTones = ['draft' => 'warning', 'published' => 'success', 'withdrawn' => 'neutral'];
    $modeLabels = ['offer' => 'Anbieten', 'auto' => 'Automatisch installieren'];
@endphp
<x-app-layout>
    <x-ui.page title="Desktop-Versionen" eyebrow="Administration" description="Neue Luczor-Versionen für Windows, Linux und macOS prüfen und freigeben. Erst eine freigegebene Version wird den Apps angeboten.">
        @if(session('status'))<div class="ui-notice ui-notice--success" role="status">{{ session('status') }}</div>@endif
        @if($errors->any())<div class="ui-notice ui-notice--danger" role="alert">{{ $errors->first() }}</div>@endif

        <x-ui.panel title="So funktioniert die Verteilung">
            <ul class="list-disc space-y-1 pl-5 text-sm text-slate-300">
                <li>Entwürfe legt der Release-Workflow an. Er braucht einen API-Schlüssel mit der Berechtigung <code>desktop.releases.write</code> (unter „Geräte &amp; Keys“ als Administrator erstellen).</li>
                <li>Nur freigegebene Versionen werden den Apps angeboten. Entwürfe und zurückgezogene Versionen sieht kein Gerät.</li>
                <li><strong>Anbieten:</strong> Die App zeigt einen Hinweis; der Benutzer entscheidet, wann installiert wird.</li>
                <li><strong>Automatisch installieren:</strong> Die App lädt im Hintergrund und installiert, sobald sie untätig ist oder beendet wird. Laufende Aufträge werden nicht unterbrochen.</li>
                <li>Unter Linux fragt die Installation immer einmal nach dem Administratorpasswort.</li>
                <li>Zurückziehen stoppt die weitere Verteilung, setzt bereits aktualisierte Apps aber nicht zurück. Eine Korrektur erscheint als höhere Version.</li>
            </ul>
        </x-ui.panel>

        @forelse($releases as $release)
            <x-ui.panel :title="'Version '.$release->version">
                <x-slot:actions>
                    <x-ui.badge :tone="$statusTones[$release->status] ?? 'neutral'">{{ $statusLabels[$release->status] ?? $release->status }}</x-ui.badge>
                    @if($release->status === 'published')<x-ui.badge tone="info">{{ $modeLabels[$release->mode] ?? $release->mode }}</x-ui.badge>@endif
                </x-slot:actions>
                <div class="space-y-5">
                    <p class="text-sm text-slate-400">
                        Angelegt {{ $release->created_at?->format('d.m.Y H:i') }}
                        @if($release->published_at) · Freigegeben {{ $release->published_at->format('d.m.Y H:i') }} von {{ $release->publisher?->name ?? 'unbekannt' }} @endif
                        @if($release->withdrawn_at) · Zurückgezogen {{ $release->withdrawn_at->format('d.m.Y H:i') }} @endif
                    </p>

                    <x-ui.table :label="'Dateien der Version '.$release->version">
                        <thead><tr><th scope="col">Plattform</th><th scope="col">Datei</th><th scope="col">Größe</th><th scope="col">SHA-256</th><th scope="col">Hochgeladen</th></tr></thead>
                        <tbody>
                            @foreach($platforms as $platform => $label)
                                @php($artifact = $release->artifacts->firstWhere('platform', $platform))
                                <tr>
                                    <td>{{ $label }}</td>
                                    @if($artifact)
                                        <td class="break-all font-mono text-xs">{{ $artifact->filename }}</td>
                                        <td>{{ number_format($artifact->size / 1024 / 1024, 1, ',', '.') }} MB</td>
                                        <td class="font-mono text-xs" title="{{ $artifact->sha256 }}">{{ substr($artifact->sha256, 0, 12) }}…</td>
                                        <td>{{ $artifact->updated_at?->format('d.m.Y H:i') }}</td>
                                    @else
                                        <td colspan="4" class="text-slate-500">fehlt</td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </x-ui.table>

                    @if($release->status === 'draft')
                        <form method="POST" action="{{ route('admin.desktop-releases.publish', $release) }}" class="space-y-4">
                            @csrf
                            <x-ui.textarea name="notes" rows="4" :label="'Änderungshinweise'" hint="Werden in der App beim Update angezeigt.">{{ old('notes', $release->notes) }}</x-ui.textarea>
                            <x-ui.select name="mode" :label="'Verteilung'">
                                <option value="offer" @selected(old('mode', $release->mode) === 'offer')>Anbieten (Hinweis in der App)</option>
                                <option value="auto" @selected(old('mode', $release->mode) === 'auto')>Automatisch installieren</option>
                            </x-ui.select>
                            <x-ui.button type="submit" :disabled="$release->artifacts->isEmpty()">Version {{ $release->version }} freigeben</x-ui.button>
                            @if($release->artifacts->isEmpty())<p class="ui-hint">Noch keine Installationsdatei hochgeladen.</p>@endif
                        </form>
                    @elseif($release->status === 'published')
                        <form method="POST" action="{{ route('admin.desktop-releases.update', $release) }}" class="space-y-4">
                            @csrf @method('PATCH')
                            <x-ui.textarea name="notes" rows="4" :label="'Änderungshinweise'">{{ $release->notes }}</x-ui.textarea>
                            <x-ui.select name="mode" :label="'Verteilung'">
                                <option value="offer" @selected($release->mode === 'offer')>Anbieten (Hinweis in der App)</option>
                                <option value="auto" @selected($release->mode === 'auto')>Automatisch installieren</option>
                            </x-ui.select>
                            <x-ui.button type="submit" variant="secondary">Änderungen speichern</x-ui.button>
                        </form>
                        <form method="POST" action="{{ route('admin.desktop-releases.withdraw', $release) }}" onsubmit="return confirm('Version {{ $release->version }} zurückziehen? Weitere Geräte erhalten sie dann nicht mehr; bereits aktualisierte Apps bleiben auf dieser Version.');">
                            @csrf
                            <x-ui.button type="submit" variant="danger">Version zurückziehen</x-ui.button>
                        </form>
                    @elseif($release->notes)
                        <p class="text-sm text-slate-300" style="white-space: pre-line">{{ $release->notes }}</p>
                    @endif
                </div>
            </x-ui.panel>
        @empty
            <x-ui.empty title="Noch keine Desktop-Versionen">Versionen erscheinen hier als Entwurf, sobald der Release-Workflow Installationsdateien hochgeladen hat.</x-ui.empty>
        @endforelse
    </x-ui.page>
</x-app-layout>
