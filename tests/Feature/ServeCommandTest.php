<?php

namespace Tests\Feature;

use Tests\TestCase;

class ServeCommandTest extends TestCase
{
    public function test_artisan_exposes_the_prediction_worker_opt_out(): void
    {
        $this->artisan('help', ['command_name' => 'serve'])
            ->expectsOutputToContain('--no-prediction-worker')
            ->assertSuccessful();
    }
}
