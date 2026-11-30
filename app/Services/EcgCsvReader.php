<?php

namespace App\Services;

use InvalidArgumentException;

class EcgCsvReader
{
    private const SIGNAL_HEADERS = ['ecg', 'ekg', 'signal', 'sinyal', 'voltage', 'amplitude', 'amplitudo', 'lead ii', 'ecg lead ii', 'ekg lead ii'];

    private const MAX_SAMPLES = 2_000_000;

    /** @return list<float> */
    public function read(string $path, ?int $column = null): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException('File CSV tidak dapat dibaca.');
        }

        $values = [];
        $first = true;
        try {
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                $row = array_map(static fn ($cell) => trim((string) $cell), $row);
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
                if ($row === ['']) {
                    continue;
                }

                if ($first) {
                    $first = false;
                    $headers = array_map(static fn (string $cell) => strtolower(str_replace('_', ' ', $cell)), $row);
                    $matches = array_keys(array_filter($headers, static fn (string $cell) => in_array($cell, self::SIGNAL_HEADERS, true)));
                    $column ??= count($row) === 1 ? 1 : (count($matches) === 1 ? $matches[0] + 1 : null);
                    if ($column === null) {
                        throw new InvalidArgumentException('Kolom sinyal tidak dapat ditentukan. Isi nomor kolom EKG (dimulai dari 1).');
                    }

                    $isHeader = in_array($column - 1, $matches, true)
                        || (isset($row[$column - 1]) && $this->looksLikeHeader($row));
                    if ($isHeader) {
                        continue;
                    }
                }

                $cell = $row[$column - 1] ?? '';
                if (! is_numeric($cell) || ! is_finite((float) $cell)) {
                    throw new InvalidArgumentException('Nilai pada kolom sinyal kosong atau bukan angka yang valid.');
                }

                $values[] = (float) $cell;
                if (count($values) > self::MAX_SAMPLES) {
                    throw new InvalidArgumentException('File CSV melebihi batas 2.000.000 sampel.');
                }
            }
        } finally {
            fclose($handle);
        }

        if (count($values) < 2) {
            throw new InvalidArgumentException('File CSV tidak memiliki data numerik EKG yang cukup.');
        }

        return $values;
    }

    private function looksLikeHeader(array $row): bool
    {
        foreach ($row as $cell) {
            if (! preg_match('/^[a-z][a-z0-9 _().\/-]*$/i', $cell)
                || in_array(strtolower($cell), ['nan', 'inf', 'infinity', 'null', 'na', 'n/a'], true)) {
                return false;
            }
        }

        return true;
    }
}
