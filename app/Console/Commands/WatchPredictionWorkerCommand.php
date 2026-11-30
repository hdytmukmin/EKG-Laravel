<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

class WatchPredictionWorkerCommand extends Command
{
    protected $signature = 'ekg:watch-worker {connection} {queue}';

    protected $description = 'Supervise the local EKG prediction worker';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            return self::FAILURE;
        }

        $connection = (string) $this->argument('connection');
        $queue = (string) $this->argument('queue');
        $arguments = [
            PHP_BINARY, base_path('artisan'), 'queue:work', $connection,
            "--queue={$queue}", '--sleep=1', '--tries=1', '--timeout=300',
        ];
        if ($this->option('env')) {
            $arguments[] = '--env='.$this->option('env');
        }

        $lock = fopen(storage_path('framework/ekg-worker-'.hash('sha256', $connection.':'.$queue).'.lock'), 'c');
        if ($lock === false) {
            logger()->error('Tidak dapat membuat kunci worker prediksi lokal.');

            return self::FAILURE;
        }

        try {
            // Another local serve on the same project may already own this queue.
            while (! flock($lock, LOCK_EX | LOCK_NB)) {
                sleep(2);
            }

            while (true) {
                // The supervisor booted Laravel once. Do not pass its stale model settings to new workers.
                $worker = new Process($arguments, base_path(), env: $this->modelEnvironmentOverrides(), timeout: null);
                $worker->disableOutput();
                try {
                    $worker->start();
                    while ($worker->isRunning()) {
                        usleep(250_000);
                    }
                    $exitCode = $worker->getExitCode();
                    if ($exitCode !== 0) {
                        logger()->warning('Worker prediksi lokal berhenti dan akan dimulai ulang.', ['exit_code' => $exitCode]);
                    }
                } catch (Throwable $exception) {
                    report($exception);
                } finally {
                    $worker->stop(3);
                }

                sleep(3);
            }
        } finally {
            fclose($lock);
        }
    }

    /** @return array<string, false> */
    private function modelEnvironmentOverrides(): array
    {
        return array_fill_keys([
            'DL_MODEL_DIR',
            'DL_USE_CUSTOM_PATHS',
            'DL_MODEL_WEIGHTS',
            'DL_MODEL_ENABLED',
            'DL_PREDICT_SCRIPT',
            'DL_PREDICTION_TIMEOUT',
            'PYTHON_BINARY',
            'EKG_PYTHON_BIN',
            'EKG_PREDICTION_TIMEOUT',
            'EKG_MINIMUM_SAMPLES',
        ], false);
    }
}
