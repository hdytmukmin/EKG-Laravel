<?php

namespace App\Services;

use App\Models\EkgRawSignal;
use Illuminate\Support\Facades\DB;

class EstimatedEcgChartService
{
    public function __construct(private EcgSignalProcessingService $processor) {}

    public function prepare(EkgRawSignal $signal, ?float $rate): bool
    {
        if ($rate === null || $signal->sample_rate !== null || $signal->estimated_sample_rate !== null) {
            return false;
        }

        $values = $signal->voltage_values ?? [];
        if (count($values) < max((int) config('ekg.minimum_samples', 5000), 2)) {
            return false;
        }

        $processed = $this->processor->process($values, $rate);
        DB::transaction(function () use ($signal, $rate, $processed): void {
            $signal->update([
                'estimated_sample_rate' => $rate,
                'filtered_values' => $processed['filtered_values'],
                'r_peak_indices' => $processed['r_peak_indices'],
            ]);
            $signal->recordingSession->feature()->updateOrCreate([], [
                'bpm' => $processed['bpm'] ?: null,
                'rr' => $processed['rr'] ?: null,
                'rr_lokal' => $processed['rr_lokal'] ?: null,
                'heart_rate' => $processed['heart_rate'],
            ]);
        });

        return true;
    }
}
