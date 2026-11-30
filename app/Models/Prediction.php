<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Prediction extends Model
{
    public const PROCESSING_MESSAGE = 'Prediksi sedang diproses.';

    public const MODEL_LABELS = ['NON_AF', 'PERSISTENT_AF', 'PAROXYSMAL_AF'];

    public const AF_LABELS = ['AF', 'PERSISTENT_AF', 'PAROXYSMAL_AF'];

    public function isProcessing(): bool
    {
        return $this->label === 'PENDING_MODEL'
            && $this->error_message === self::PROCESSING_MESSAGE;
    }

    public function displayLabel(): string
    {
        return match ($this->label) {
            'AF' => 'AF',
            'NON_AF' => 'Non-AF',
            'PERSISTENT_AF' => 'Persistent AF',
            'PAROXYSMAL_AF' => 'Paroxysmal AF',
            'PENDING_MODEL' => match (true) {
                $this->isProcessing() => 'Sedang diproses',
                filled($this->error_message) => 'Prediksi tidak tersedia',
                default => 'Belum tersedia',
            },
            default => $this->label ?? 'Belum tersedia',
        };
    }

    protected $fillable = [
        'recording_session_id',
        'label',
        'confidence',
        'model_version',
        'error_message',
        'predicted_at',
    ];

    protected function casts(): array
    {
        return [
            'confidence' => 'float',
            'predicted_at' => 'datetime',
        ];
    }

    public function recordingSession(): BelongsTo
    {
        return $this->belongsTo(RecordingSession::class);
    }
}
