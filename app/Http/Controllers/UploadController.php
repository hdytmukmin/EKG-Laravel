<?php

namespace App\Http\Controllers;

use App\Jobs\PredictRecordingSession;
use App\Models\Patient;
use App\Models\Prediction;
use App\Models\RecordingSession;
use App\Services\EcgCsvReader;
use App\Services\EcgSignalProcessingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

class UploadController extends Controller
{
    public function store(
        Request $request,
        Patient $patient,
        EcgSignalProcessingService $processor,
        EcgCsvReader $reader
    ) {
        $patient = Patient::query()->visibleTo($request->user())->findOrFail($patient->id);
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:20480'],
            'sample_rate' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'signal_column' => ['nullable', 'integer', 'min:1'],
        ]);

        $file = $request->file('file');
        $sampleRate = $request->filled('sample_rate') ? $request->integer('sample_rate') : null;
        $column = $request->filled('signal_column') ? $request->integer('signal_column') : null;
        $path = null;
        try {
            $rawValues = $reader->read($file->getPathname(), $column);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['file' => $exception->getMessage()]);
        }

        $sampleCount = count($rawValues);
        $minimum = max((int) config('ekg.minimum_samples'), 2);
        $processable = $sampleCount >= $minimum;
        $message = $processable ? Prediction::PROCESSING_MESSAGE : "Sinyal belum mencukupi: {$sampleCount} dari minimal {$minimum} sampel.";

        try {
            $processed = $sampleRate === null || ! $processable ? [] : $processor->process($rawValues, $sampleRate);
            $path = $file->store('ekg-uploads');
            if (! $path) {
                throw new \RuntimeException('File CSV tidak berhasil disimpan.');
            }

            $session = DB::transaction(function () use ($patient, $rawValues, $sampleCount, $sampleRate, $processed, $message, $path) {
                $session = RecordingSession::create([
                    'puskesmas_id' => $patient->puskesmas_id,
                    'patient_id' => $patient->id,
                    'recorded_at' => now(),
                    'status' => 'completed',
                    'source' => 'upload',
                    'source_file_path' => $path,
                    'notes' => 'Import CSV lokal',
                ]);

                $session->rawSignal()->create([
                    'voltage_values' => $rawValues,
                    'filtered_values' => $processed['filtered_values'] ?? null,
                    'r_peak_indices' => $processed['r_peak_indices'] ?? null,
                    'sample_rate' => $sampleRate,
                    'total_samples' => $sampleCount,
                ]);

                $session->feature()->create([
                    'subject' => $patient->name,
                    'interval_pt' => null,
                    'bpm' => $processed['bpm'] ?? null,
                    'rr' => $processed['rr'] ?? null,
                    'rr_lokal' => $processed['rr_lokal'] ?? null,
                    'status' => 'uploaded',
                    'sdnn' => $processed['sdnn'] ?? null,
                    'sns' => $processed['sns'] ?? null,
                    'heart_rate' => $processed['heart_rate'] ?? null,
                ]);

                $session->prediction()->create([
                    'label' => 'PENDING_MODEL',
                    'error_message' => $message,
                ]);

                return $session;
            });
        } catch (Throwable $exception) {
            if ($path) {
                Storage::delete($path);
            }
            report($exception);

            return back()->withInput()->with('error', 'Upload CSV gagal disimpan. Silakan coba lagi.');
        }

        $redirect = redirect()->route('recordings.show', $session);
        if (! $processable) {
            return $redirect->with('warning', 'CSV berhasil disimpan. '.$message);
        }

        try {
            PredictRecordingSession::dispatch($session->id)
                ->onQueue((string) config('ekg.prediction_queue', 'ekg-predictions'));
        } catch (Throwable $exception) {
            report($exception);
            $session->prediction()->update(['error_message' => 'Prediksi tidak dapat dimasukkan ke antrean.']);

            return $redirect->with('warning', 'CSV berhasil disimpan, tetapi antrean prediksi tidak dapat diakses.');
        }

        return $redirect->with('success', 'CSV berhasil disimpan.');
    }
}
