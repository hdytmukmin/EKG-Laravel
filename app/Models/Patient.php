<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Patient extends Model
{
    protected $fillable = [
        'puskesmas_id',
        'name',
        'age',
        'gender',
        'address',
        'external_subject_id',
    ];

    public function puskesmas(): BelongsTo
    {
        return $this->belongsTo(Puskesmas::class);
    }

    public function recordingSessions(): HasMany
    {
        return $this->hasMany(RecordingSession::class);
    }

    public function latestRecordingSession(): HasOne
    {
        return $this->hasOne(RecordingSession::class)->latestOfMany('recorded_at');
    }

    public function scopeWithLatestEcgClassification(Builder $query, array $labels): Builder
    {
        $minimumSamples = max((int) config('ekg.minimum_samples', 5000), 2);

        return $query->whereHas('latestRecordingSession', fn (Builder $session) => $session
            ->whereHas('rawSignal', fn (Builder $raw) => $raw->where('total_samples', '>=', $minimumSamples))
            ->whereHas('prediction', fn (Builder $prediction) => $prediction->whereIn('label', $labels)));
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isSuperAdmin()) {
            return $query;
        }

        return $query->where('puskesmas_id', $user->puskesmas_id);
    }
}
