<?php

namespace Tests\Feature;

use App\Jobs\PredictRecordingSession;
use App\Models\EkgRawSignal;
use App\Models\Patient;
use App\Models\Puskesmas;
use App\Models\RecordingSession;
use App\Models\User;
use App\Services\DeepLearningEcgClassificationService;
use App\Services\EstimatedEcgChartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecordingPredictionTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private refreshIsolatedDatabase;
    }

    public function refreshDatabase(): void
    {
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension is not available in this environment.');
        }

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->refreshIsolatedDatabase();
    }

    public static function predictionCases(): array
    {
        return [
            'automatic sampling' => [null, 'PAROXYSMAL_AF', 'Paroxysmal AF'],
            'explicit sampling' => [200, 'PERSISTENT_AF', 'Persistent AF'],
            'non AF' => [200, 'NON_AF', 'Non-AF'],
        ];
    }

    #[DataProvider('predictionCases')]
    public function test_csv_job_preserves_sampling_mode_and_class(?int $sampleRate, string $label, string $displayLabel): void
    {
        Storage::fake();
        Storage::put('model/test.pth', 'test weights');
        Queue::fake();

        config([
            'ekg.deep_learning.use_custom_paths' => true,
            'ekg.minimum_samples' => 1000,
            'ekg.deep_learning.model_dir' => Storage::path('model'),
            'ekg.deep_learning.weights_file' => 'test.pth',
        ]);

        Process::fake(function ($process) use ($sampleRate, $label) {
            $input = json_decode(file_get_contents($process->command[array_search('--input-json', $process->command, true) + 1]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($sampleRate, $input['sample_rate']);
            $this->assertCount(1000, $input['raw_signal']);

            return Process::result(json_encode([
                'label' => $label,
                'confidence' => 0.7,
                'estimated_sample_rate' => $sampleRate === null ? 312.5 : null,
            ]));
        });

        $facility = Puskesmas::create(['name' => 'Faskes Test', 'code' => 'TEST']);
        $patient = Patient::create(['name' => 'Pasien Test', 'puskesmas_id' => $facility->id]);
        $user = User::factory()->create(['role' => 'super_admin']);

        $this->actingAs($user)->post(route('patients.upload', $patient), [
            'file' => UploadedFile::fake()->createWithContent('ekg.csv', str_repeat("0.125\n", 1000)),
            'sample_rate' => $sampleRate,
        ])->assertRedirect();

        $session = RecordingSession::where('patient_id', $patient->id)->firstOrFail();
        Queue::assertPushed(PredictRecordingSession::class, fn ($job) => $job->recordingSessionId === $session->id);
        $this->getJson(route('recordings.prediction-status', $session))->assertJson(['processing' => true]);

        (new PredictRecordingSession($session->id))->handle(
            app(DeepLearningEcgClassificationService::class),
            app(EstimatedEcgChartService::class),
        );

        $this->assertDatabaseHas('predictions', ['recording_session_id' => $session->id, 'label' => $label]);
        $this->getJson(route('recordings.prediction-status', $session))->assertJson([
            'label' => $label, 'display_label' => $displayLabel, 'processing' => false, 'completed' => true,
        ]);
        $this->getJson(route('recordings.chart-data', $session))->assertJson([
            'charts_available' => true,
            'sample_rate' => $sampleRate ?? 312.5,
            'sample_rate_estimated' => $sampleRate === null,
        ]);
        $this->assertSame($sampleRate, $session->rawSignal->sample_rate);
        $this->get(route('recordings.show', $session))->assertOk()->assertSee($displayLabel);
    }

    public function test_upload_uses_one_signal_column_and_rejects_ambiguous_csv(): void
    {
        Storage::fake();
        Queue::fake();
        $patient = $this->createPatientAndSignIn();

        $this->post(route('patients.upload', $patient), [
            'file' => UploadedFile::fake()->createWithContent('ekg.csv', "0,9\n1,8\n"),
        ])->assertSessionHasErrors('file');
        $this->assertDatabaseCount('recording_sessions', 0);

        $this->post(route('patients.upload', $patient), [
            'file' => UploadedFile::fake()->createWithContent('ekg.csv', "time,ECG,other\n0,0.2,9\n1,0.3,8\n"),
        ])->assertSessionHasNoErrors();
        $this->assertSame([0.2, 0.3], EkgRawSignal::firstOrFail()->voltage_values);

        $this->post(route('patients.upload', $patient), [
            'file' => UploadedFile::fake()->createWithContent('ekg.csv', "0,9\n1,8\n"),
            'signal_column' => 2,
        ])->assertSessionHasNoErrors();
        $this->assertEquals([9, 8], EkgRawSignal::latest('id')->firstOrFail()->voltage_values);

        $this->post(route('patients.upload', $patient), [
            'file' => UploadedFile::fake()->createWithContent('ekg.csv', "time,ECG,other\n0,0.2,9\n1,,8\n2,0.4,7\n"),
        ])->assertSessionHasErrors('file');
        $this->assertDatabaseCount('recording_sessions', 2);
        Queue::assertNothingPushed();
    }

    public function test_failed_write_rolls_back_session_and_removes_original_upload(): void
    {
        Storage::fake();
        Queue::fake();
        $patient = $this->createPatientAndSignIn();
        EkgRawSignal::creating(fn () => throw new \RuntimeException('Test simulated write failure'));

        $this->post(route('patients.upload', $patient), [
            'file' => UploadedFile::fake()->createWithContent('ekg.csv', "0.2\n0.4\n"),
        ])->assertSessionHas('error');

        $this->assertDatabaseCount('recording_sessions', 0);
        $this->assertSame([], Storage::allFiles('ekg-uploads'));
        Queue::assertNothingPushed();
    }

    public function test_dashboard_and_monitoring_count_only_the_latest_session(): void
    {
        $patient = $this->createPatientAndSignIn();
        $this->recordWithLabel($patient, 'PERSISTENT_AF', daysAgo: 1);
        $this->recordWithLabel($patient, 'NON_AF');
        foreach (['PERSISTENT_AF', 'PAROXYSMAL_AF', 'AF'] as $label) {
            $otherPatient = Patient::create(['name' => 'Pasien '.$label, 'puskesmas_id' => $patient->puskesmas_id]);
            $this->recordWithLabel($otherPatient, $label);
        }

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee(['Persistent AF', 'Paroxysmal AF', 'Non-AF', 'AF historis'])
            ->assertViewHas('dashboard', function (array $dashboard): bool {
                $site = $dashboard['breakdown']->first();

                return (int) $site->persistent_af_patients === 1
                    && (int) $site->paroxysmal_af_patients === 1
                    && (int) $site->non_af_patients === 1
                    && (int) $site->legacy_af_patients === 1;
            });
        $this->get(route('monitoring.index'))
            ->assertOk()
            ->assertSee(['Persistent AF', 'Paroxysmal AF', 'Non-AF', 'AF historis']);
        $this->getJson(route('monitoring.latest'))->assertJsonPath('classification', [
            'af' => 3, 'persistent_af' => 1, 'paroxysmal_af' => 1, 'legacy_af' => 1,
            'non_af' => 1, 'unclassified' => 0, 'total' => 4,
        ]);
    }

    public function test_recording_filters_do_not_mix_af_classes(): void
    {
        $patient = $this->createPatientAndSignIn();
        foreach (['PERSISTENT_AF', 'PAROXYSMAL_AF', 'NON_AF', 'AF'] as $label) {
            $this->recordWithLabel($patient, $label);
        }

        $this->get(route('recordings.index'))
            ->assertOk()
            ->assertViewHas('summary', [
                'total_sessions' => 4, 'total_persistent_af' => 1, 'total_paroxysmal_af' => 1, 'total_non_af' => 1,
            ]);

        foreach (['PERSISTENT_AF', 'PAROXYSMAL_AF', 'NON_AF', 'AF'] as $label) {
            $this->get(route('recordings.index', ['prediction' => $label]))
                ->assertOk()
                ->assertViewHas('sessions', fn ($sessions) => $sessions->total() === 1
                    && $sessions->getCollection()->first()->prediction->label === $label);
        }
    }

    public function test_patient_gender_uses_supported_choices(): void
    {
        $patient = $this->createPatientAndSignIn();
        $facility = Puskesmas::findOrFail($patient->puskesmas_id);

        $this->post(route('patients.store'), [
            'puskesmas_id' => $facility->id,
            'name' => 'Pasien Baru',
            'gender' => 'Perempuan',
        ])->assertRedirect(route('patients.index'));

        $this->assertDatabaseHas('patients', ['name' => 'Pasien Baru', 'gender' => 'Perempuan']);

        $this->from(route('patients.index'))->post(route('patients.store'), [
            'puskesmas_id' => $facility->id,
            'name' => 'Pilihan Tidak Valid',
            'gender' => 'Female',
        ])->assertSessionHasErrors('gender');

        $this->assertDatabaseMissing('patients', ['name' => 'Pilihan Tidak Valid']);
    }

    public function test_recording_metadata_can_be_corrected_and_session_can_be_deleted(): void
    {
        $patient = $this->createPatientAndSignIn();
        $session = $this->recordWithLabel($patient, 'NON_AF');
        $recordedAt = now()->subDays(2)->startOfMinute();

        $this->put(route('recordings.update', ['recording' => $session, 'from' => 'patient']), [
            'recorded_at' => $recordedAt->format('Y-m-d H:i:s'),
            'notes' => 'Waktu pemeriksaan dikoreksi',
        ])->assertRedirect(route('patients.show', $patient));

        $this->assertDatabaseHas('recording_sessions', [
            'id' => $session->id,
            'recorded_at' => $recordedAt->format('Y-m-d H:i:s'),
            'notes' => 'Waktu pemeriksaan dikoreksi',
        ]);
        $this->assertDatabaseHas('predictions', ['recording_session_id' => $session->id, 'label' => 'NON_AF']);

        $this->delete(route('recordings.destroy', ['recording' => $session, 'from' => 'patient']))
            ->assertRedirect(route('patients.show', $patient));

        $this->assertDatabaseMissing('recording_sessions', ['id' => $session->id]);
        $this->assertDatabaseMissing('ekg_raw_signals', ['recording_session_id' => $session->id]);
        $this->assertDatabaseMissing('ekg_features', ['recording_session_id' => $session->id]);
        $this->assertDatabaseMissing('predictions', ['recording_session_id' => $session->id]);
    }

    public function test_patient_history_keeps_low_sample_sessions_visible_without_a_chart(): void
    {
        config(['ekg.minimum_samples' => 1000]);
        $patient = $this->createPatientAndSignIn();
        $session = $patient->recordingSessions()->create([
            'puskesmas_id' => $patient->puskesmas_id,
            'recorded_at' => now(),
            'status' => 'completed',
            'source' => 'test',
        ]);
        $session->rawSignal()->create([
            'voltage_values' => array_fill(0, 999, 0.1),
            'sample_rate' => 200,
            'total_samples' => 999,
        ]);

        $this->get(route('patients.show', $patient))
            ->assertOk()
            ->assertSee('#'.$session->id)
            ->assertSee('Hapus sesi')
            ->assertDontSee('<canvas id="patientEkgChart">', false);
    }

    public function test_deleting_uploaded_session_removes_its_source_csv(): void
    {
        Storage::fake();
        Queue::fake();
        $patient = $this->createPatientAndSignIn();

        $this->post(route('patients.upload', $patient), [
            'file' => UploadedFile::fake()->createWithContent('ekg.csv', "0.1\n0.2\n"),
        ])->assertRedirect();

        $session = RecordingSession::query()->where('patient_id', $patient->id)->firstOrFail();
        $sourceFilePath = $session->source_file_path;
        $this->assertNotEmpty($sourceFilePath);
        Storage::assertExists($sourceFilePath);

        $this->delete(route('recordings.destroy', $session))->assertRedirect(route('recordings.index'));

        Storage::assertMissing($sourceFilePath);
        $this->assertDatabaseMissing('recording_sessions', ['id' => $session->id]);
    }

    private function recordWithLabel(Patient $patient, string $label, int $daysAgo = 0): RecordingSession
    {
        $session = $patient->recordingSessions()->create([
            'puskesmas_id' => $patient->puskesmas_id,
            'recorded_at' => now()->subDays($daysAgo),
            'status' => 'completed',
            'source' => 'test',
        ]);
        $session->rawSignal()->create(['voltage_values' => [], 'total_samples' => max((int) config('ekg.minimum_samples'), 2)]);
        $session->prediction()->create(['label' => $label]);

        return $session;
    }

    private function createPatientAndSignIn(): Patient
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $facility = Puskesmas::create(['name' => 'Faskes Test', 'code' => 'TEST']);

        return Patient::create(['name' => 'Pasien Test', 'puskesmas_id' => $facility->id]);
    }
}
