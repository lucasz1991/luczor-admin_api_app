<?php

namespace App\Http\Controllers\Admin;

use App\Models\DeviceDebugRequest;
use App\Services\AdminDashboardData;
use App\Services\DeviceDebugTimeline;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DashboardController extends AdminController
{
    public function __construct(private readonly AdminDashboardData $data) {}

    public function index(Request $request)
    {
        return view('dashboard.index', $this->data->dashboard($request));
    }

    public function page(Request $request, string $page)
    {
        $this->ensureAdmin($request);
        abort_unless(in_array($page, ['overview', 'providers', 'models', 'telemetry', 'optimizer', 'experiments', 'workflows', 'agents', 'users', 'costs', 'devices', 'api-keys', 'archives', 'settings'], true), 404);

        $data = $this->data->forPage($page);
        if ($page === 'devices' && $request->query('diagnose') !== null) {
            $id = $request->query('diagnose');
            $runId = $request->query('run');
            abort_unless(is_string($id) && Str::isUuid($id) && ($runId === null || is_string($runId)), 404);
            $debug = DeviceDebugRequest::query()->with('device')
                ->where('public_id', $id)->where('status', 'completed')->firstOrFail();
            $data['selectedDiagnostic'] = $debug;
            $data['diagnosticTimeline'] = app(DeviceDebugTimeline::class)->fromReport($debug->payload, $runId);
        }

        return view('admin.page', $data);
    }
}
