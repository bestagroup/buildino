<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\SystemRelease;
use App\Services\System\ReleaseAccess;
use App\Services\System\SystemReleaseService;
use Illuminate\Http\Request;

final class SystemReleaseController extends Controller
{
    private function authorizeAccess(Request $request): void
    {
        abort_unless(app(ReleaseAccess::class)->allows($request->user()), 403);
    }

    public function index(Request $request)
    {
        $this->authorizeAccess($request);
        return view('management.releases.index', ['releases' => SystemRelease::latest('id')->paginate(10), 'active' => SystemRelease::whereNotNull('active_key')->first()]);
    }

    public function notes(Request $request, SystemRelease $release)
    {
        abort_unless($release->status === 'succeeded', 404);
        $user = $request->user();
        abort_unless(app(ReleaseAccess::class)->allows($user) || \App\Models\NotificationLog::where(
            'idempotency_key', 'system-release:'.$release->id.':'.$user->id
        )->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)->exists(), 403);
        return view('management.releases.notes', ['release' => $release]);
    }

    public function store(Request $request, SystemReleaseService $service)
    {
        $this->authorizeAccess($request);
        $data = $request->validate([
            'version' => ['required', 'string', 'max:50', 'regex:/^v?\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/D'],
            'changes' => ['required', 'string', 'max:5000'],
        ]);
        $service->create($request->user(), $data['version'], $data['changes']);
        return redirect()->route('management.releases.index');
    }

    public function step(Request $request, SystemRelease $release, SystemReleaseService $service)
    {
        $this->authorizeAccess($request);
        $data = $request->validate(['step' => ['required', 'integer', 'min:0', 'max:8']]);
        return response()->json($service->step($release, $data['step']));
    }
}
