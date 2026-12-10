<?php

namespace App\Jobs;

use App\Models\Prediction;
use App\Models\RecordingSession;
use App\Services\DeepLearningEcgClassificationService;
use App\Services\EstimatedEcgChartService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class PredictRecordingSession implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $recordingSessionId) {}

    public function handle(DeepLearningEcgClassificationService $classifier, EstimatedEcgChartService $charts): void
    {
        $session = RecordingSession::query()
            ->with('rawSignal')
            ->findOrFail($this->recordingSessionId);
        $rawSignal = $session->rawSignal;

        if (! $rawSignal) {
            throw new \RuntimeException('Raw signal sesi rekaman tidak ditemukan.');
        }

        $result = $classifier->classify(
            array_map('floatval', $rawSignal->voltage_values ?? []),
            $rawSignal->sample_rate === null ? null : (int) $rawSignal->sample_rate
        );

        $charts->prepare($rawSignal, $result['estimated_sample_rate']);

        Prediction::query()->updateOrCreate(
            ['recording_session_id' => $session->id],
            [
                'label' => $result['label'],
                'confidence' => $result['confidence'],
                'model_version' => $result['model_version'],
                'error_message' => $result['error_message'],
                'predicted_at' => now(),
            ]
        );
    }

    public function failed(?Throwable $exception): void
    {
        if (! RecordingSession::query()->whereKey($this->recordingSessionId)->exists()) {
            if ($exception !== null) {
                report($exception);
            }

            return;
        }

        Prediction::query()->updateOrCreate(
            ['recording_session_id' => $this->recordingSessionId],
            [
                'label' => 'PENDING_MODEL',
                'confidence' => null,
                'error_message' => 'Prediksi gagal diproses oleh worker.',
                'predicted_at' => now(),
            ]
        );

        if ($exception !== null) {
            report($exception);
        }
    }
}
