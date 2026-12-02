<?php

namespace App\Services;

class DeviceDebugTimeline
{
    private const PHASES = [
        'model.request' => 'Modellanfrage',
        'model.response' => 'Modellantwort',
        'model.error' => 'Modellfehler',
        'tool.response' => 'Werkzeug',
        'agent.job' => 'Teilauftrag',
        'run.visible_output' => 'Erste sichtbare Ausgabe',
        'run.terminal' => 'Laufabschluss',
    ];

    private const STATUSES = [
        'started' => 'Gestartet',
        'visible' => 'Sichtbar',
        'executed' => 'Ausgeführt',
        'rejected' => 'Abgelehnt',
        'blocked' => 'Vorab blockiert',
        'failed' => 'Fehlgeschlagen',
        'completed' => 'Abgeschlossen',
        'interrupted' => 'Unterbrochen',
        'cancelled' => 'Abgebrochen',
    ];

    public function fromReport(?array $report, ?string $requestedRun): array
    {
        $events = data_get($report, 'chat_trace.events', []);
        $groups = [];
        foreach (is_array($events) ? array_slice($events, -500) : [] as $event) {
            $kind = data_get($event, 'kind');
            $id = $this->identifier(data_get($event, 'data.runId'));
            if ($id === null || ! is_string($kind) || ! isset(self::PHASES[$kind])) {
                continue;
            }
            $groups[$id][] = $this->row($kind, $event);
        }
        uasort($groups, fn (array $left, array $right) => strcmp(end($right)['at'], end($left)['at']));
        $runId = $requestedRun === null ? array_key_first($groups) : $this->identifier($requestedRun);
        $rows = $runId === null ? [] : ($groups[$runId] ?? []);
        usort($rows, fn (array $left, array $right) => strcmp($left['at'], $right['at']));

        return [
            'runId' => $runId,
            'runs' => array_keys($groups),
            'rows' => $rows,
            'terminal' => collect($rows)->last(fn (array $row) => $row['kind'] === 'run.terminal'),
            'dropped' => $this->duration(data_get($report, 'chat_trace.dropped_events')),
            'platform' => $this->identifier(data_get($report, 'runtime.platform')),
            'version' => $this->identifier(data_get($report, 'runtime.app_version')),
        ];
    }

    private function row(string $kind, mixed $event): array
    {
        $at = data_get($event, 'at');
        $phase = data_get($event, 'data.phase', data_get($event, 'data.outcome.output.phase'));
        $status = match ($kind) {
            'model.request' => 'started',
            'model.response' => 'completed',
            'model.error' => 'failed',
            'run.visible_output' => 'visible',
            default => data_get($event, 'data.status'),
        };
        if ($kind === 'tool.response' && $status === 'failed' && $phase === 'preflight') {
            $status = 'blocked';
        }
        $code = null;
        foreach (['data.code', 'data.outcome.output.code', 'data.outcome.code', 'data.error.code'] as $path) {
            $candidate = data_get($event, $path);
            if (is_string($candidate) && preg_match('/^[a-z][a-z0-9_]{0,99}$/D', $candidate)) {
                $code = $candidate;
                break;
            }
        }

        return [
            'kind' => $kind,
            'phase' => self::PHASES[$kind],
            'at' => is_string($at) && preg_match('/^[0-9TZ:.\x2b-]{10,35}$/D', $at) ? $at : '',
            'status' => is_string($status) ? (self::STATUSES[$status] ?? 'Status offen') : 'Status offen',
            'tool' => $this->identifier(data_get($event, 'data.tool')),
            'jobId' => $kind === 'agent.job' ? $this->identifier(data_get($event, 'data.jobId')) : null,
            'target' => $kind === 'agent.job' ? match (data_get($event, 'data.target')) {
                'local' => 'Dieses Gerät', 'device' => 'Eigenes Zweitgerät', 'external' => 'Externer Spezialist', 'auto' => 'Automatische Zielwahl', default => null,
            } : null,
            'reason' => $this->identifier(data_get($event, 'data.reason')),
            'code' => $code,
            'duration' => $this->duration(data_get($event, 'data.durationMs')),
            'firstStream' => $this->duration(data_get($event, 'data.firstStreamMs')),
            'lastStream' => $this->duration(data_get($event, 'data.lastStreamMs')),
        ];
    }

    private function identifier(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,99}$/D', $value) ? $value : null;
    }

    private function duration(mixed $value): ?int
    {
        return (is_int($value) || is_float($value)) && is_finite($value) && $value >= 0 && $value <= PHP_INT_MAX
            ? (int) round($value)
            : null;
    }
}
