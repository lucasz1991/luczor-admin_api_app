<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DesktopRelease;
use App\Services\DesktopReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Admin approval of desktop versions uploaded by the release workflow. */
final class DesktopReleaseController extends Controller
{
    public function __construct(private readonly DesktopReleaseService $releases) {}

    public function index(): View
    {
        $releases = DesktopRelease::query()->with(['artifacts', 'publisher'])->get()
            ->sort(function (DesktopRelease $a, DesktopRelease $b) {
                $left = DesktopReleaseService::parseVersion($a->version);
                $right = DesktopReleaseService::parseVersion($b->version);

                return ($right ?? [0, 0, 0]) <=> ($left ?? [0, 0, 0]);
            })->values();

        return view('admin.desktop-releases', [
            'releases' => $releases,
            'platforms' => DesktopReleaseService::PLATFORM_LABELS,
        ]);
    }

    public function publish(Request $request, DesktopRelease $desktopRelease): RedirectResponse
    {
        $data = $this->validated($request);
        if (! $desktopRelease->isDraft()) {
            return back()->withErrors(['release' => 'Nur Entwürfe können freigegeben werden. Eine Korrektur erscheint als höhere Version.']);
        }
        if (! $desktopRelease->artifacts()->exists()) {
            return back()->withErrors(['release' => 'Version '.$desktopRelease->version.' hat noch keine Installationsdatei.']);
        }
        $this->releases->publish($desktopRelease, $request->user(), $data['mode'], $data['notes'] ?? null);

        return back()->with('status', 'Version '.$desktopRelease->version.' ist freigegeben.');
    }

    public function update(Request $request, DesktopRelease $desktopRelease): RedirectResponse
    {
        $data = $this->validated($request);
        if (! $desktopRelease->isPublished()) {
            return back()->withErrors(['release' => 'Nur freigegebene Versionen können geändert werden.']);
        }
        $desktopRelease->forceFill(['mode' => $data['mode'], 'notes' => $data['notes'] ?? null])->save();

        return back()->with('status', 'Version '.$desktopRelease->version.' wurde aktualisiert.');
    }

    public function withdraw(DesktopRelease $desktopRelease): RedirectResponse
    {
        if (! $desktopRelease->isPublished()) {
            return back()->withErrors(['release' => 'Nur freigegebene Versionen können zurückgezogen werden.']);
        }
        $this->releases->withdraw($desktopRelease);

        return back()->with('status', 'Version '.$desktopRelease->version.' wurde zurückgezogen.');
    }

    /** @return array{mode: string, notes?: string|null} */
    private function validated(Request $request): array
    {
        return $request->validate([
            'mode' => ['required', Rule::in(DesktopRelease::MODES)],
            'notes' => ['nullable', 'string', 'max:20000'],
        ]);
    }
}
