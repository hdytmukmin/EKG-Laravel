<?php

namespace Tests\Unit;

use App\Models\Prediction;
use Tests\TestCase;

class PredictionStatusTest extends TestCase
{
    public function test_only_enqueued_predictions_show_as_processing(): void
    {
        $prediction = new Prediction([
            'label' => 'PENDING_MODEL',
            'error_message' => Prediction::PROCESSING_MESSAGE,
        ]);

        $this->assertTrue($prediction->isProcessing());
        $this->assertSame('Sedang diproses', $prediction->displayLabel());

        $prediction->error_message = 'DLL load failed.';
        $this->assertFalse($prediction->isProcessing());
        $this->assertSame('Prediksi tidak tersedia', $prediction->displayLabel());
    }
}
