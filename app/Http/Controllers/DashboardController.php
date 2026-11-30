<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Prediction;
use App\Models\Puskesmas;
use App\Models\RecordingSession;
use App\Support\AccessScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        try {
            $user = $request->user();

            $sessionQuery = AccessScope::apply(RecordingSession::query(), $user, 'recording_sessions.puskesmas_id');

            $puskesmasBreakdown = $this->puskesmasBreakdown($user);

            $dashboard = [
                'is_super_admin' => $user->isSuperAdmin(),
                'breakdown' => $puskesmasBreakdown,
            ];

            $sessions = (clone $sessionQuery)
                ->with(['patient', 'puskesmas', 'device', 'feature', 'prediction'])
                ->latest('recorded_at')
                ->limit(8)
                ->get();

            $devices = Device::query()->visibleTo($user)
                ->get();

            $dbError = null;
        } catch (QueryException $exception) {
            $sessions = collect();
            $devices = collect();
            $dashboard = [
                'is_super_admin' => false,
                'breakdown' => collect(),
            ];
            $dbError = $exception->getMessage();
        }

        return view('dashboard.index', compact('sessions', 'devices', 'dashboard', 'dbError'));
    }

    private function puskesmasBreakdown($user)
    {
        return AccessScope::apply(Puskesmas::query(), $user, 'id')
            ->withCount([
                'patients',
                'recordingSessions',
                'patients as af_patients' => fn ($query) => $query->withLatestEcgClassification(Prediction::AF_LABELS),
                'patients as non_af_patients' => fn ($query) => $query->withLatestEcgClassification(['NON_AF']),
            ])
            ->withMax('recordingSessions as latest_recorded_at', 'recorded_at')
            ->withCasts(['latest_recorded_at' => 'datetime'])
            ->orderBy('name')
            ->get();
    }
}
