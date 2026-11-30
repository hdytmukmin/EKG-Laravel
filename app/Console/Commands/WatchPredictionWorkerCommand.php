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
                $worker = new Process($arguments, base_path(), timeout: null);
                $worker->disableOutput();
                try {
                    $exitCode = $worker->run();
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
}
