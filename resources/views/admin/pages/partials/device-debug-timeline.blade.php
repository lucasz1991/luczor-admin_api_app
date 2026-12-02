<section id="laufdiagnose" aria-label="Laufdiagnose">
    <x-ui.panel title="Laufdiagnose" :description="$selectedDiagnostic->device?->name ?? 'Gerätebericht'">
        <div class="mb-4 flex flex-wrap items-end gap-3">
            @if(count($diagnosticTimeline['runs']))
                <form method="GET" action="{{ route('admin.page', 'devices') }}#laufdiagnose" class="flex flex-wrap items-end gap-2">
                    <input type="hidden" name="diagnose" value="{{ $selectedDiagnostic->public_id }}">
                    <label class="block text-sm">
                        Lauf
                        <select name="run" class="mt-1 block max-w-full rounded-lg border border-slate-500 bg-transparent p-2 font-mono">
                            @foreach($diagnosticTimeline['runs'] as $run)
                                <option value="{{ $run }}" @selected($run === $diagnosticTimeline['runId'])>{{ $run }}</option>
                            @endforeach
                        </select>
                    </label>
                    <x-ui.button type="submit" variant="secondary">Lauf anzeigen</x-ui.button>
                </form>
            @endif
            <x-ui.button :href="route('dashboard.devices.debug.download', $selectedDiagnostic)" variant="secondary">JSON herunterladen</x-ui.button>
        </div>
        <p class="mb-3 text-sm">
            {{ $diagnosticTimeline['platform'] ?? 'Plattform offen' }} · {{ $diagnosticTimeline['version'] ?? 'App-Version offen' }}
            @if($diagnosticTimeline['dropped'] !== null) · {{ $diagnosticTimeline['dropped'] }} Ereignisse verworfen @endif
        </p>
        @if($diagnosticTimeline['rows'])
            @php($terminal = $diagnosticTimeline['terminal'])
            <p class="mb-3 text-sm font-semibold">
                {{ $terminal ? $terminal['status'] : 'Laufabschluss im Export offen' }}
                @if(($terminal['code'] ?? null) === 'user_stop') · Durch Nutzer gestoppt @endif
            </p>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[55rem] text-left text-sm">
                    <thead><tr class="border-b border-slate-500">
                        <th scope="col" class="p-2">Zeit (ISO 8601)</th>
                        <th scope="col" class="p-2">Phase</th>
                        <th scope="col" class="p-2">Ergebnis</th>
                        <th scope="col" class="p-2">Dauer</th>
                        <th scope="col" class="p-2">Ursache</th>
                    </tr></thead>
                    <tbody>
                        @foreach($diagnosticTimeline['rows'] as $event)
                            <tr class="border-b border-slate-500/40 align-top">
                                <td class="whitespace-nowrap p-2 font-mono">{{ $event['at'] ?: '–' }}</td>
                                <td class="p-2">{{ $event['phase'] }} @if($event['tool'])<code class="block">{{ $event['tool'] }}</code>@endif
                                    @if($event['jobId'])<small class="block">{{ $event['target'] }} · <code>{{ $event['jobId'] }}</code></small>@endif
                                </td>
                                <td class="p-2">{{ $event['status'] }}</td>
                                <td class="whitespace-nowrap p-2">
                                    {{ $event['duration'] === null ? '–' : number_format($event['duration'] / 1000, 2, ',', '.').' s' }}
                                    @if($event['firstStream'] !== null && $event['lastStream'] !== null)
                                        <small class="block">Stream {{ $event['firstStream'] }}–{{ $event['lastStream'] }} ms</small>
                                    @endif
                                </td>
                                <td class="p-2"><code>{{ $event['code'] ?? '–' }}</code>@if($event['reason'])<small class="block">{{ $event['reason'] }}</small>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p>Für diese Auswahl sind keine Laufereignisse verfügbar.</p>
        @endif
    </x-ui.panel>
</section>
