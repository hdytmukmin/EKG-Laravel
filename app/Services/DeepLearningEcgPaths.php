<?php

namespace App\Services;

use Symfony\Component\Process\ExecutableFinder;

class DeepLearningEcgPaths
{
    public const MODEL_DIRECTORY = 'models/DeployFixAllDataEks3';

    public const ADAPTER = 'scripts/predict_dl_ecg.py';

    public const WEIGHTS = 'best_dl_modelExp3LSTMTuned.pth';

    public function modelDirectory(): string
    {
        return $this->projectPath($this->artifactSetting('model_dir', self::MODEL_DIRECTORY));
    }

    public function adapter(): string
    {
        return $this->projectPath($this->artifactSetting('predict_script', self::ADAPTER));
    }

    public function weights(): string
    {
        return $this->artifactSetting('weights_file', self::WEIGHTS);
    }

    public function python(): string
    {
        $configured = trim((string) config('ekg.deep_learning.python_binary', 'auto'));
        $finder = new ExecutableFinder;

        if (str_contains($configured, '/') || str_contains($configured, '\\')) {
            $path = $this->projectPath($configured);
            if (is_file($path)) {
                return $path;
            }
        } elseif (! in_array($configured, ['', 'auto', 'python', 'python3'], true)) {
            if ($path = $finder->find($configured)) {
                return $path;
            }
        }

        $venv = base_path(windows_os() ? '.venv/Scripts/python.exe' : '.venv/bin/python');
        if (is_file($venv)) {
            return $venv;
        }

        $commands = $configured === 'python3' || (! windows_os() && $configured !== 'python')
            ? ['python3', 'python'] : ['python', 'python3'];

        return $finder->find($commands[0]) ?? $finder->find($commands[1]) ?? $commands[0];
    }

    private function artifactSetting(string $key, string $default): string
    {
        if (! config('ekg.deep_learning.use_custom_paths', false)) {
            return $default;
        }

        return trim((string) config("ekg.deep_learning.{$key}")) ?: $default;
    }

    private function projectPath(string $path): string
    {
        if (preg_match('/^[A-Za-z]:[\/\\\\]/', $path) || str_starts_with($path, '/') || str_starts_with($path, '\\\\')) {
            return $path;
        }

        return base_path($path);
    }
}
