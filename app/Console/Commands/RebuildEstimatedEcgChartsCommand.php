<?php

namespace App\Console\Commands;

use App\Models\EkgRawSignal;
use App\Services\DeepLearningEcgClassificationService;
use App\Services\EstimatedEcgChartService;
use Illuminate\Console\Command;

class RebuildEstimatedEcgChartsCommand extends Command
{
    protected $signature = 'ekg:rebuild-estimated-charts {session : ID sesi rekaman}';

    protected $description = 'Bangun grafik dari laju sampling estimasi tanpa mengubah hasil prediksi yang tersimpan';

    public function handle(DeepLearningEcgClassificationService $classifier, EstimatedEcgChartService $charts): int
    {
        $signal = EkgRawSignal::query()->where('recording_session_id', $this->argument('session'))->first();
        if (! $signal) {
            $this->error('Sinyal sesi rekaman tidak ditemukan.');

            return self::FAILURE;
        }

        if ($signal->chartSampleRate() !== null) {
            $this->info('Rekaman sudah memiliki laju sampling untuk grafik.');

            return self::SUCCESS;
        }

        $result = $classifier->classify($signal->voltage_values, null);
        if (! $charts->prepare($signal, $result['estimated_sample_rate'])) {
            $this->error($result['error_message'] ?? 'Pipeline tidak menghasilkan laju sampling estimasi.');

            return self::FAILURE;
        }

        $this->info("Grafik sesi #{$signal->recording_session_id} diperbarui ({$signal->estimated_sample_rate} Hz estimasi).");

        return self::SUCCESS;
    }
}
