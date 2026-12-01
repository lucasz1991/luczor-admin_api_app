@php
    $tierTabs = collect($draft['models'])->mapWithKeys(fn ($model, $index) => ['tier-'.$index => 'Stufe '.($index + 1)])->all();
    $activeTier = 'tier-0';
    $featureLabels = [
        'text_generation' => 'Text',
        'text_edit' => 'Text-Edit',
        'tool_calling' => 'Tools',
        'coding' => 'Coding',
        'cybersecurity' => 'Netzwerk-Sicherheit',
        'image_to_text' => 'Image-to-text',
        'audio_input' => 'Audio-Eingabe',
        'audio_output' => 'Audio-Ausgabe',
        'uncensored' => 'Unrestricted',
    ];
    $featureTones = ['verified' => 'success', 'candidate' => 'info', 'unsupported' => 'neutral', 'unknown' => 'neutral'];
    foreach ($errors->keys() as $field) {
        if (preg_match('/^(?:profiles|models)\.(\d+)/', $field, $match)) {
            $activeTier = 'tier-'.$match[1];
            break;
        }
    }
@endphp
<x-app-layout>
    <x-ui.page title="Lokale Modelle · Modellstufen" eyebrow="Administration" description="Aktuell fünf editierbare Profile; das Katalogschema akzeptiert später variabel mehr Stufen. Luczor wählt das stärkste freigegebene Modell, das zu den verfügbaren Ressourcen passt.">
        <x-slot:actions><x-ui.button href="{{ route('admin.page', 'models') }}" variant="secondary">Externe Modelle & Routing</x-ui.button></x-slot:actions>
        @if(session('status'))<div class="ui-notice ui-notice--success" role="status">{{ session('status') }}</div>@endif
        @if($errors->any())<div class="ui-notice ui-notice--danger" role="alert">{{ $errors->first() }}</div>@endif
        <section aria-label="Modellsignatur" class="space-y-2 border-b border-slate-700 pb-4 text-sm">
            @if($signingKey)
                <p>Modellsignatur: <strong>Bereit</strong></p>
                <dl class="grid gap-2 sm:grid-cols-2">
                    <div><dt>Schlüssel-ID</dt><dd class="break-all font-mono text-xs">{{ $signingKey['key_id'] }}</dd></div>
                    <div><dt>SHA-256</dt><dd class="break-all font-mono text-xs">{{ $signingKey['public_key_sha256'] }}</dd></div>
                </dl>
            @else
                <p role="alert">Modellsignatur nicht verfügbar: <code>{{ $signingError }}</code></p>
            @endif
        </section>
        <x-ui.panel title="Modelle und Startprofile" description="Die aktuellen Stufen können unterschiedliche Modelle enthalten. Identische Modelldateien werden gemeinsam genutzt.">
            <div class="flex flex-wrap items-center gap-3"><x-ui.badge tone="info">Katalogschema 2</x-ui.badge><x-ui.badge>Revision {{ $revision }}</x-ui.badge><span class="text-sm text-slate-400">Ein geladenes Modell bleibt für Folgeanfragen im Speicher.</span></div>
        </x-ui.panel>
        <x-ui.panel title="Laptop-Modell hinzufügen" description="Qwen3-4B Q4_K_M · offizielle Qwen-Datei · etwa 2,50 GB Download · Apache-2.0">
            <p class="text-sm text-slate-400">Ersetzt Stufe 1 im Entwurf durch das kleinere Modell. SHA-256 und Downloadgröße sind vom offiziellen Repository übernommen. 8 GiB RAM, 4 GiB freier RAM und 8.192 Kontexttokens sind Startvorschläge, keine gemessene Leistungszusage. CPU/RAM und GPU-Hybrid sind vorgesehen. Die Freigabe benötigt eine passende Runtime, Templateprüfung und Benchmarknachweise.</p>
            <form method="POST" action="{{ route('admin.local-models.laptop') }}" class="mt-4">
                @csrf
                <input type="hidden" name="revision" value="{{ $revision }}">
                <x-ui.button type="submit" variant="secondary">Stufe 1 als Laptop-Modell vorbereiten</x-ui.button>
            </form>
        </x-ui.panel>
        <form method="POST" action="{{ route('admin.local-models.update') }}" class="space-y-6">
            @csrf @method('PUT')
            <input type="hidden" name="revision" value="{{ $revision }}">
            <x-ui.tabs id="admin-local-models" :tabs="$tierTabs" :active="$activeTier" :force-active="$errors->any()">
                @foreach($draft['models'] as $index => $model)
                    <x-ui.tab-panel name="tier-{{ $index }}">
                        <x-ui.panel title="Stufe {{ $index + 1 }} · {{ $model['display_name'] }}">
                            <x-slot:actions><x-ui.badge :tone="$model['enabled'] ? 'success' : 'neutral'">{{ $model['enabled'] ? 'Aktiv konfiguriert' : 'Entwurf · noch nicht ausführbar' }}</x-ui.badge></x-slot:actions>
                            <div class="space-y-6">
                                <div class="grid gap-4 sm:grid-cols-2">
                                    <x-ui.stat label="RAM zum Laden" :value="isset($model['capacity_policy']['min_available_ram_bytes']) ? round($model['capacity_policy']['min_available_ram_bytes'] / 1024 ** 3, 1).' GiB' : 'Offen'" />
                                    <x-ui.stat label="Mindest-RAM" :value="isset($model['capacity_policy']['min_total_ram_bytes']) ? round($model['capacity_policy']['min_total_ram_bytes'] / 1024 ** 3, 1).' GiB' : 'Offen'" />
                                </div>
                                @if(!empty($model['features']) && is_array($model['features']))
                                    <div class="ui-record">
                                        <p class="mb-3 text-sm font-semibold">Gespeicherte Modellfunktionen</p>
                                        <div class="flex flex-wrap gap-2">
                                            @foreach($featureLabels as $feature => $label)
                                                @php($state = $model['features'][$feature] ?? 'unknown')
                                                <x-ui.badge :tone="$featureTones[$state] ?? 'neutral'">{{ $label }} · {{ $state }}</x-ui.badge>
                                            @endforeach
                                        </div>
                                        <p class="mt-3 text-xs text-slate-400">„candidate“ stammt aus Modell-/Repo-Metadaten oder plausibler Modellfamilie. „verified“ ist für Luczor-Prüfungen reserviert. Vision/Audio benötigen zusätzlich einen passenden Eingabe- und Runtime-Pfad.</p>
                                    </div>
                                @endif
                                <div class="grid gap-5 md:grid-cols-2">
                                    <label class="ui-field md:col-span-2">Anzeigename<x-ui.input name="profiles[{{ $index }}][name]" value="{{ old('profiles.'.$index.'.name', $model['display_name']) }}" required maxlength="160" /></label>
                                    @foreach(['total_ram' => ['Mindest-RAM (GiB)', 'min_total_ram_bytes'], 'free_ram' => ['Freier RAM zum Start (GiB)', 'min_available_ram_bytes'], 'vram' => ['GPU-Speicher (GiB; 0 = CPU erlaubt)', 'min_vram_bytes']] as $field => [$label, $policyKey])
                                        <label class="ui-field">{{ $label }}<x-ui.input type="number" step="0.1" min="{{ $field === 'vram' ? 0 : ($field === 'total_ram' ? 1 : 0.5) }}" max="1024" name="profiles[{{ $index }}][{{ $field }}]" value="{{ old('profiles.'.$index.'.'.$field, isset($model['capacity_policy'][$policyKey]) ? $model['capacity_policy'][$policyKey] / 1024 ** 3 : '') }}" required /></label>
                                    @endforeach
                                    <label class="ui-field">GPU-Speicherprüfung
                                        <x-ui.select name="profiles[{{ $index }}][accelerator_memory_scope]" aria-describedby="accelerator-memory-scope-{{ $index }}">
                                            @foreach(['' => 'Standard: eine GPU', 'single_device' => 'Eine GPU ausdrücklich festlegen', 'compatible_group' => 'Kompatible GPUs gemeinsam'] as $scope => $label)
                                                <option value="{{ $scope }}" @selected(old('profiles.'.$index.'.accelerator_memory_scope', $model['capacity_policy']['accelerator_memory_scope'] ?? '') === $scope)>{{ $label }}</option>
                                            @endforeach
                                        </x-ui.select>
                                        <span id="accelerator-memory-scope-{{ $index }}" class="text-sm text-slate-400">Standard: Eine GPU muss die VRAM-Grenze erfüllen. Gemeinsamer Speicher zählt nur bei einer kompatiblen, von der Runtime unterstützten GPU-Gruppe. Die RAM-Mindestwerte gelten weiterhin.</span>
                                    </label>
                                    <label class="ui-field">Start-Kontextfenster (Tokens)<x-ui.input name="profiles[{{ $index }}][context]" type="number" min="512" max="{{ $model['runtime']['max_context_tokens'] ?? 2000000 }}" value="{{ old('profiles.'.$index.'.context', $model['context_limit'] ?? 32768) }}" required /></label>
                                    <p class="text-sm">Aktualisierte Desktops erweitern bei Bedarf bis zur signierten Runtime-Grenze ({{ number_format($model['runtime']['max_context_tokens'] ?? $model['context_limit'] ?? 32768, 0, ',', '.') }} Tokens). Eine Erweiterung benötigt Speicher und kann das Modell neu laden. Das Denkziel wird separat eingestellt. Ältere Desktops verwenden das Startfenster als feste Grenze.</p>
                                </div>
                                <div class="ui-record flex flex-wrap items-center justify-between gap-3">
                                    <input type="hidden" name="profiles[{{ $index }}][enabled]" value="0">
                                    <label class="inline-flex items-center gap-3 text-sm"><input type="checkbox" name="profiles[{{ $index }}][enabled]" value="1" @checked(old('profiles.'.$index.'.enabled', $model['enabled']))> Diese Stufe freigeben</label>
                                    <span class="break-all font-mono text-xs text-slate-400">Profil: {{ $model['id'] }}</span>
                                </div>
                                <details class="ui-disclosure">
                                    <summary>Windows- und Linux-Runtimes dieser Modellstufe</summary>
                                    <p class="mt-4 text-sm">Die Modelldatei bleibt identisch. Hier können geprüfte Runtime-Profile je Betriebssystem hinterlegt werden: <code>windows-x86_64</code> und <code>linux-x86_64</code>. Jedes Profil benötigt <code>runtime</code>; optional sind eigene <code>capacity_policy</code>, <code>context_limit</code>, <code>chat_template_hash</code> und <code>evaluation_report_hash</code> möglich. Fehlende Plattformen sind bei eingerichteten Profilen nicht freigegeben. Leer verwendet die bisherige einzelne Runtime.</p>
                                    <p class="mt-2 text-sm">Mit <code>local_vision_enabled</code> auf <code>false</code> lässt sich die lokale Bildanalyse für dieses Plattformprofil deaktivieren. Bildanalyse wird nur für geprüfte Kombinationen aus Modell, Runtime und Vorlage angeboten.</p>
                                    <label class="ui-field mt-5">Plattformprofile (JSON)
                                        <x-ui.textarea class="font-mono text-xs" name="platform_profiles[{{ $index }}]" rows="10">{{ old('platform_profiles.'.$index, isset($model['platform_profiles']) ? json_encode($model['platform_profiles'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '') }}</x-ui.textarea>
                                    </label>
                                </details>
                                <details class="ui-disclosure">
                                    <summary>Modelldatei, Runtime, Lizenz und Prüfnachweise bearbeiten</summary>
                                    <p class="mt-4 text-sm text-slate-400">GPU-Beschleunigung benötigt einen passenden llama.cpp-Build. Optional legt <code>runtime.backend</code> die Variante fest: <code>auto</code>, <code>cuda</code> (NVIDIA), <code>vulkan</code>, <code>metal</code> oder <code>cpu</code>. Begleitbibliotheken können unter <code>runtime.files</code> mit Dateiname und SHA-256 verifiziert werden. Der Desktop meldet die tatsächlich genutzte Beschleunigung.</p>
                                    <label class="ui-field mt-5">Modell, Kontext, RAM/VRAM-Grenzen und verifizierte Dateien
                                        <x-ui.textarea class="font-mono text-xs" name="models[]" rows="20" required>{{ old('models.'.$index, json_encode($model, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) }}</x-ui.textarea>
                                    </label>
                                </details>
                            </div>
                        </x-ui.panel>
                    </x-ui.tab-panel>
                @endforeach
            </x-ui.tabs>
            <x-ui.panel title="Änderungen übernehmen" description="Entwürfe ändern den aktiven Katalog noch nicht. Zur Aktivierung werden Dateien und Prüfnachweise validiert und der Katalog signiert.">
                <div class="flex flex-wrap gap-3"><x-ui.button type="submit" variant="secondary" name="publish" value="0">Entwurf speichern</x-ui.button><x-ui.button type="submit" name="publish" value="1">Prüfen, signieren und aktivieren</x-ui.button></div>
                <p class="mt-4 text-sm text-slate-400">Aktivierung benötigt Desktop-Unterstützung für Katalogschema 2. Alle Geräte laden weiterhin nur signierte Modell- und Runtime-Dateien. RAM-Grenzen sind gemessene Startanforderungen, keine feste Windows-Reservierung.</p>
            </x-ui.panel>
        </form>
    </x-ui.page>
</x-app-layout>
