<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Patient;
use App\Models\Prediction;
use App\Models\Puskesmas;
use App\Models\RecordingSession;
use App\Support\AccessScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Throwable;

class RecordingController extends Controller
{
    public function index(Request $request)
    {
        try {
            $user = $request->user();
            $puskesmasId = $user->isSuperAdmin() ? $request->integer('puskesmas_id') : $user->puskesmas_id;
            $deviceId = $request->integer('device_id');
            $patientId = $request->integer('patient_id');

            $query = RecordingSession::query()
                ->with(['patient.puskesmas', 'puskesmas', 'device', 'feature', 'prediction'])
                ->visibleTo($user)
                ->when($puskesmasId, fn ($query) => $query->where('recording_sessions.puskesmas_id', $puskesmasId))
                ->when($deviceId, fn ($query) => $query->where('device_id', $deviceId))
                ->when($patientId, fn ($query) => $query->where('patient_id', $patientId))
                ->when($request->filled('recorded_from'), fn ($query) => $query->whereDate('recorded_at', '>=', $request->query('recorded_from')))
                ->when($request->filled('recorded_to'), fn ($query) => $query->whereDate('recorded_at', '<=', $request->query('recorded_to')))
                ->when($request->filled('q'), function ($query) use ($request) {
                    $term = '%'.$request->query('q').'%';
                    $query->where(function ($inner) use ($term) {
                        $inner->whereHas('patient', fn ($patient) => $patient->where('name', 'like', $term))
                            ->orWhereHas('puskesmas', fn ($puskesmas) => $puskesmas->where('name', 'like', $term))
                            ->orWhereHas('device', fn ($device) => $device->where('name', 'like', $term));
                    });
                })
                ->when($request->filled('status'), fn ($query) => $query->where('status', $request->query('status')))
                ->when($request->filled('prediction'), function ($query) use ($request) {
                    $predictionLabel = $request->query('prediction');

                    $query->whereHas('prediction', fn ($prediction) => $prediction->where('label', $predictionLabel));
                })
                ->latest('recorded_at');

            $sessions = $query
                ->paginate(min(max((int) $request->query('per_page', 10), 5), 50))
                ->withQueryString();

            $base = (clone $query)->reorder();
            $summary = [
                'total_sessions' => (clone $base)->count(),
                'total_persistent_af' => (clone $base)->whereHas('prediction', fn ($prediction) => $prediction->where('label', 'PERSISTENT_AF'))->count(),
                'total_paroxysmal_af' => (clone $base)->whereHas('prediction', fn ($prediction) => $prediction->where('label', 'PAROXYSMAL_AF'))->count(),
                'total_non_af' => (clone $base)->whereHas('prediction', fn ($prediction) => $prediction->where('label', 'NON_AF'))->count(),
            ];

            $puskesmasOptions = $user->isSuperAdmin()
                ? Puskesmas::query()->orderBy('name')->get()
                : Puskesmas::query()->whereKey($user->puskesmas_id)->get();

            $deviceOptions = Device::query()
                ->visibleTo($user)
                ->when($puskesmasId, fn ($query) => $query->where(function ($inner) use ($puskesmasId) {
                    $inner->whereHas('activeAssignments', fn ($assignment) => $assignment->where('puskesmas_id', $puskesmasId))
                        ->orWhere('puskesmas_id', $puskesmasId);
                }))
                ->orderBy('name')
                ->get();

            $patientOptions = AccessScope::apply(Patient::query(), $user)
                ->when($puskesmasId, fn ($query) => $query->where('puskesmas_id', $puskesmasId))
                ->orderBy('name')
                ->get();

            $dbError = null;
        } catch (QueryException $exception) {
            $sessions = collect();
            $summary = ['total_sessions' => 0, 'total_persistent_af' => 0, 'total_paroxysmal_af' => 0, 'total_non_af' => 0];
            $puskesmasOptions = collect();
            $deviceOptions = collect();
            $patientOptions = collect();
            $dbError = $exception->getMessage();
        }

        return view('recordings.index', compact('sessions', 'summary', 'puskesmasOptions', 'deviceOptions', 'patientOptions', 'dbError'));
    }

    public function show(Request $request, RecordingSession $recording)
    {
        $recording = RecordingSession::query()
            ->visibleTo($request->user())
            ->with(['patient.puskesmas', 'puskesmas', 'device', 'feature', 'rawSignal', 'prediction'])
            ->findOrFail($recording->id);

        return view('recordings.show', compact('recording'));
    }

    public function update(Request $request, RecordingSession $recording)
    {
        $recording = RecordingSession::query()
            ->visibleTo($request->user())
            ->findOrFail($recording->id);

        $data = $request->validate([
            'recorded_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $recording->update([
                'recorded_at' => $data['recorded_at'],
                'notes' => $data['notes'] ?? null,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return $this->recordingRedirect($request, $recording)
                ->with('error', 'Informasi sesi gagal diperbarui. Silakan coba kembali.');
        }

        return $this->recordingRedirect($request, $recording)
            ->with('success', 'Informasi sesi berhasil diperbarui.');
    }

    public function destroy(Request $request, RecordingSession $recording)
    {
        $recording = RecordingSession::query()
            ->visibleTo($request->user())
            ->with('patient')
            ->findOrFail($recording->id);
        $patientId = $recording->patient_id;
        $facilityId = $recording->puskesmas_id;
        $sourceFilePath = $recording->source_file_path;

        try {
            $recording->delete();
        } catch (Throwable $exception) {
            report($exception);

            return $this->recordingRedirect($request, $recording)
                ->with('error', 'Sesi gagal dihapus. Silakan coba kembali.');
        }

        if ($sourceFilePath) {
            try {
                Storage::disk(config('filesystems.default'))->delete($sourceFilePath);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($request->query('from') === 'patient' && $patientId) {
            return redirect()->route('patients.show', $patientId)
                ->with('success', 'Sesi dan data terkait berhasil dihapus.');
        }

        if ($request->query('from') === 'facility' && $facilityId) {
            return redirect()->route('facilities.show', $facilityId)
                ->with('success', 'Sesi dan data terkait berhasil dihapus.');
        }

        return redirect()->route('recordings.index')->with('success', 'Sesi dan data terkait berhasil dihapus.');
    }

    private function recordingRedirect(Request $request, RecordingSession $recording)
    {
        if ($request->query('from') === 'patient') {
            return redirect()->route('patients.show', $recording->patient_id);
        }

        if ($request->query('from') === 'facility') {
            return redirect()->route('facilities.show', $recording->puskesmas_id);
        }

        return redirect()->route('recordings.show', ['recording' => $recording, 'from' => $request->query('from')]);
    }

    public function chartData(Request $request, RecordingSession $recording): JsonResponse
    {
        $recording = RecordingSession::query()
            ->visibleTo($request->user())
            ->with(['feature', 'rawSignal'])
            ->findOrFail($recording->id);

        $heartRate = $recording->feature?->heart_rate ?? [];
        $raw = $recording->rawSignal?->voltage_values ?? [];
        $filtered = $recording->rawSignal?->filtered_values ?? [];
        $rPeaks = $recording->rawSignal?->r_peak_indices ?? [];
        $sampleRate = $recording->rawSignal?->chartSampleRate();
        $totalSamples = $recording->rawSignal?->total_samples ?: count($raw);
        $minimumSamples = max((int) config('ekg.minimum_samples'), 2);

        if ($totalSamples < $minimumSamples || ! $sampleRate) {
            return response()->json([
                'heart_rate' => [],
                'rr' => [],
                'raw_signal' => [],
                'filtered_signal' => [],
                'r_peaks' => [],
                'sample_rate' => $sampleRate,
                'total_samples' => $totalSamples,
                'minimum_samples' => $minimumSamples,
                'signal_sufficient' => $totalSamples >= $minimumSamples,
                'charts_available' => false,
            ]);
        }

        $rrSeries = $this->rrSeriesFromPeaks($rPeaks, $sampleRate);
        $bpmSeries = $rrSeries
            ? array_map(fn (array $point) => ['x' => $point['x'], 'y' => $point['y'] > 0 ? 60 / $point['y'] : null], $rrSeries)
            : array_values($heartRate);

        if (! $rrSeries && $recording->feature?->rr !== null) {
            $rrSeries = [['x' => 1, 'y' => (float) $recording->feature->rr]];
        }

        if (! $bpmSeries && $recording->feature?->bpm !== null) {
            $bpmSeries = [['x' => 1, 'y' => (float) $recording->feature->bpm]];
        }

        return response()->json([
            'heart_rate' => $bpmSeries,
            'rr' => $rrSeries,
            'raw_signal' => array_values($raw),
            'filtered_signal' => array_values($filtered),
            'r_peaks' => array_values($rPeaks),
            'sample_rate' => $sampleRate,
            'total_samples' => $totalSamples,
            'minimum_samples' => $minimumSamples,
            'signal_sufficient' => true,
            'charts_available' => true,
            'sample_rate_estimated' => $recording->rawSignal->sample_rate === null,
        ]);
    }

    public function predictionStatus(Request $request, RecordingSession $recording): JsonResponse
    {
        $recording = RecordingSession::query()
            ->visibleTo($request->user())
            ->with('prediction')
            ->findOrFail($recording->id);
        $prediction = $recording->prediction;
        $label = $prediction?->label ?? 'PENDING_MODEL';

        return response()->json([
            'label' => $label,
            'display_label' => $prediction?->displayLabel() ?? 'Belum tersedia',
            'processing' => $prediction?->isProcessing() ?? false,
            'completed' => $label === 'AF' || in_array($label, Prediction::MODEL_LABELS, true),
            'confidence' => $prediction?->confidence,
            'error_message' => $prediction?->error_message,
        ]);
    }

    private function rrSeriesFromPeaks(array $rPeaks, float $sampleRate): array
    {
        $series = [];

        for ($index = 1; $index < count($rPeaks); $index++) {
            $rr = ($rPeaks[$index] - $rPeaks[$index - 1]) / $sampleRate;
            if ($rr > 0) {
                $series[] = [
                    'x' => $rPeaks[$index] / $sampleRate,
                    'y' => $rr,
                ];
            }
        }

        return $series;
    }
}
