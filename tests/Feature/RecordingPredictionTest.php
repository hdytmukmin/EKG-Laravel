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
        foreach ([
            [now()->subDay(), 'PERSISTENT_AF', 5000],
            [now(), 'NON_AF', 5000],
        ] as [$date, $label, $samples]) {
            $session = $patient->recordingSessions()->create([
                'puskesmas_id' => $patient->puskesmas_id,
                'recorded_at' => $date,
                'status' => 'completed',
                'source' => 'test',
            ]);
            $session->rawSignal()->create(['voltage_values' => [], 'total_samples' => $samples]);
            $session->prediction()->create(['label' => $label]);
        }

        $this->get(route('dashboard'))->assertOk()->assertViewHas('dashboard', fn (array $dashboard) => (int) $dashboard['breakdown']->first()->af_patients === 0
            && (int) $dashboard['breakdown']->first()->non_af_patients === 1);
        $this->getJson(route('monitoring.latest'))->assertJsonPath('classification', [
            'af' => 0, 'non_af' => 1, 'unclassified' => 0, 'total' => 1,
        ]);
    }

    private function createPatientAndSignIn(): Patient
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $facility = Puskesmas::create(['name' => 'Faskes Test', 'code' => 'TEST']);

        return Patient::create(['name' => 'Pasien Test', 'puskesmas_id' => $facility->id]);
    }
}
