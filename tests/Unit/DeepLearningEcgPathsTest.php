<?php

namespace Tests\Unit;

use App\Services\DeepLearningEcgPaths;
use Tests\TestCase;

class DeepLearningEcgPathsTest extends TestCase
{
    public function test_bundled_model_is_used_despite_stale_artifact_settings(): void
    {
        config([
            'ekg.deep_learning.use_custom_paths' => false,
            'ekg.deep_learning.model_dir' => 'Z:/old/model',
            'ekg.deep_learning.predict_script' => 'Z:/old/predict.py',
            'ekg.deep_learning.weights_file' => 'old.pth',
        ]);

        $paths = app(DeepLearningEcgPaths::class);
        $this->assertSame(base_path('models/DeployFixAllDataEks3'), $paths->modelDirectory());
        $this->assertSame(base_path('scripts/predict_dl_ecg.py'), $paths->adapter());
        $this->assertFileExists($paths->modelDirectory().'/'.$paths->weights());
    }

    public function test_explicit_custom_model_paths_remain_supported(): void
    {
        config([
            'ekg.deep_learning.use_custom_paths' => true,
            'ekg.deep_learning.model_dir' => 'custom-model',
            'ekg.deep_learning.predict_script' => 'Z:\\custom\\predict.py',
            'ekg.deep_learning.weights_file' => 'custom.pth',
        ]);

        $paths = app(DeepLearningEcgPaths::class);
        $this->assertSame(base_path('custom-model'), $paths->modelDirectory());
        $this->assertSame('Z:\\custom\\predict.py', $paths->adapter());
        $this->assertSame('custom.pth', $paths->weights());
    }

    public function test_missing_python_path_uses_the_same_discovery_as_auto_mode(): void
    {
        $paths = app(DeepLearningEcgPaths::class);
        config(['ekg.deep_learning.python_binary' => 'auto']);
        $automatic = $paths->python();

        config(['ekg.deep_learning.python_binary' => 'missing/old-venv/python.exe']);
        $this->assertSame($automatic, $paths->python());
    }
}
