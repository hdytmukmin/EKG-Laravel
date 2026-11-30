<?php

namespace App\Console;

use Illuminate\Foundation\Console\ServeCommand;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Process\Process;

class ServeWithPredictionWorker extends ServeCommand
{
    private ?Process $predictionWorker = null;

    public function handle()
    {
        $connection = (string) config('queue.default');

        // Laravel can re-enter handle() when it tries another port.
        if ($this->predictionWorker !== null
            || ! $this->laravel->environment('local')
            || $this->option('no-prediction-worker')
            || config("queue.connections.{$connection}.driver") !== 'database') {
            return parent::handle();
        }

        $queue = (string) config('ekg.prediction_queue', 'ekg-predictions');
        $command = [PHP_BINARY, base_path('artisan'), 'ekg:watch-worker', $connection, $queue];

        if ($environment = $this->option('env')) {
            $command[] = "--env={$environment}";
        }

        $this->predictionWorker = new Process($command, base_path());
        $this->predictionWorker->setTimeout(null)->disableOutput();

        try {
            $this->predictionWorker->start();
            $this->components->info("Pemantauan worker prediksi lokal aktif untuk antrean [{$queue}].");

            return parent::handle();
        } finally {
            $this->predictionWorker->stop(3);
            $this->predictionWorker = null;
        }
    }

    protected function getOptions(): array
    {
        return [
            ...parent::getOptions(),
            ['no-prediction-worker', null, InputOption::VALUE_NONE, 'Do not start the local EKG prediction worker'],
        ];
    }
}
