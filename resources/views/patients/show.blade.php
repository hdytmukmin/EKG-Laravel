@extends('layouts.app')

@section('title', 'Detail Pasien')
@section('page_title', $patient->name)
@section('page_subtitle', 'Riwayat pasien')

@section('content')
    <a class="btn btn-outline-secondary mb-3" href="{{ route('patients.index') }}"><i class="bi bi-arrow-left me-1"></i>Kembali ke daftar pasien</a>
    @php
        $minimumSamples = max((int) config('ekg.minimum_samples'), 2);
        $allSessionChartData = $sessions->map(function ($session) {
            $raw = $session->rawSignal?->voltage_values ?? [];

            return [
                'label' => ($session->recorded_at?->format('Y-m-d H:i') ?? '#'.$session->id)
                    .($session->rawSignal?->estimated_sample_rate !== null ? ' (Hz estimasi)' : ''),
                'bpm' => $session->feature?->bpm,
                'raw' => $raw,
                'filtered' => $session->rawSignal?->filtered_values ?? [],
                'r_peaks' => $session->rawSignal?->r_peak_indices ?? [],
                'sample_rate' => $session->rawSignal?->chartSampleRate(),
                'total_samples' => $session->rawSignal?->total_samples ?: count($raw),
            ];
        })->values();
        $sessionChartData = $allSessionChartData
            ->filter(fn ($session) => $session['total_samples'] >= $minimumSamples && $session['sample_rate'] > 0)
            ->values();
        $excludedSessions = $allSessionChartData->count() - $sessionChartData->count();
        $firstRawSession = $sessionChartData->first(fn ($session) => count($session['raw']) > 0);
        $firstDuration = $firstRawSession ? count($firstRawSession['raw']) / max($firstRawSession['sample_rate'], 1) : 5;
        $firstEkgWidth = min(max((int) ceil($firstDuration * 220), 1200), 30000);
    @endphp

    @if ($excludedSessions > 0)
        <div class="alert alert-warning d-flex align-items-start gap-2 mb-4" role="alert">
            <i class="bi bi-exclamation-triangle-fill mt-1"></i>
            <div>
                <strong>{{ $excludedSessions }} sesi tidak divisualisasikan.</strong>
                Jumlah sampel kurang dari {{ number_format($minimumSamples, 0, ',', '.') }} atau laju sampling belum diketahui.
            </div>
        </div>
    @endif

    <div class="row g-4">
        <div class="col-12 {{ $sessionChartData->isNotEmpty() ? 'col-xl-4' : '' }}">
            <div class="panel">
                <div class="panel-header"><h2 class="h5 fw-bold mb-0">Informasi Pasien</h2></div>
                <div class="panel-body">
                    <dl class="row mb-0">
                        <dt class="col-5 text-secondary">Fasilitas Kesehatan</dt><dd class="col-7">{{ $patient->puskesmas?->name }}</dd>
                        <dt class="col-5 text-secondary">Umur</dt><dd class="col-7">{{ $patient->age ?? '-' }}</dd>
                        <dt class="col-5 text-secondary">Jenis kelamin</dt><dd class="col-7">{{ $patient->gender ?? '-' }}</dd>
                        <dt class="col-5 text-secondary">Alamat</dt><dd class="col-7">{{ $patient->address ?? '-' }}</dd>
                    </dl>

                    <form method="POST" action="{{ route('patients.upload', $patient) }}" enctype="multipart/form-data" class="mt-4 pt-4 border-top">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="ekg_file">Import CSV EKG</label>
                            <input class="form-control @error('file') is-invalid @enderror" type="file" id="ekg_file" name="file" accept=".csv,.txt" required>
                            @error('file')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="signal_column">Nomor Kolom EKG</label>
                            <input class="form-control @error('signal_column') is-invalid @enderror" type="number" id="signal_column" name="signal_column" min="1" value="{{ old('signal_column') }}" placeholder="Otomatis">
                            @error('signal_column')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="sample_rate">Laju sampling (Hz)</label>
                            <input class="form-control @error('sample_rate') is-invalid @enderror" type="number" id="sample_rate" name="sample_rate" min="1" max="5000" value="{{ old('sample_rate') }}" placeholder="Otomatis jika kosong">
                            <div class="form-text">Jika kosong, grafik menggunakan estimasi laju sampling dari model.</div>
                            @error('sample_rate')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <button class="btn btn-primary w-100" type="submit">
                            <i class="bi bi-upload me-2"></i>Import CSV
                        </button>
                    </form>
                </div>
            </div>
        </div>
        @if ($sessionChartData->isNotEmpty())
        <div class="col-12 col-xl-8">
            <div class="panel">
                <div class="panel-header">
                    <h2 class="h5 fw-bold mb-0">Tren BPM</h2>
                    <div class="btn-group" aria-label="Kontrol zoom tren BPM">
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-patient-chart="bpm" data-zoom-action="in" title="Perbesar tren BPM"><i class="bi bi-zoom-in"></i></button>
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-patient-chart="bpm" data-zoom-action="out" title="Perkecil tren BPM"><i class="bi bi-zoom-out"></i></button>
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-patient-chart="bpm" data-zoom-action="reset" title="Reset zoom tren BPM"><i class="bi bi-arrow-counterclockwise"></i></button>
                    </div>
                </div>
                <div class="panel-body"><div class="chart-box"><canvas id="patientBpmChart"></canvas></div></div>
            </div>
        </div>
        @endif
    </div>

    @if ($sessions->isNotEmpty())
    <div class="panel mt-4">
        <div class="panel-header"><h2 class="h5 fw-bold mb-0">Riwayat Sesi</h2></div>
        <div class="panel-body">
            @include('recordings._sessions-table', ['sessions' => $sessions, 'origin' => 'patient'])
        </div>
    </div>
    @endif

    @if ($firstRawSession)
    <div class="panel mt-4">
        <div class="panel-header">
            <h2 class="h5 fw-bold mb-0">Visualisasi Sinyal EKG</h2>
            <div class="btn-group" aria-label="Kontrol zoom grafik EKG">
                <button class="btn btn-sm btn-outline-secondary" type="button" data-patient-chart="ekg" data-zoom-action="in" title="Perbesar grafik EKG"><i class="bi bi-zoom-in"></i></button>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-patient-chart="ekg" data-zoom-action="out" title="Perkecil grafik EKG"><i class="bi bi-zoom-out"></i></button>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-patient-chart="ekg" data-zoom-action="reset" title="Reset zoom grafik EKG"><i class="bi bi-arrow-counterclockwise"></i></button>
            </div>
        </div>
        <div class="panel-body">
            <div class="ekg-scroll">
                <div style="width: {{ $firstEkgWidth }}px; height: 320px">
                    <canvas id="patientEkgChart"></canvas>
                </div>
            </div>
        </div>
    </div>
    @endif
@endsection

@push('scripts')
<script>
    const sessions = @json($sessionChartData);
    let patientBpmChart = null;
    let patientEkgChart = null;

    function patientZoomOptions(minRange = 1) {
        return {
            limits: { x: { min: 'original', max: 'original', minRange } },
            pan: { enabled: true, mode: 'x', threshold: 8 },
            zoom: {
                wheel: { enabled: true, modifierKey: 'ctrl', speed: 0.08 },
                pinch: { enabled: true },
                mode: 'x'
            }
        };
    }

    const bpmCtx = document.getElementById('patientBpmChart');
    if (bpmCtx) {
        patientBpmChart = new Chart(bpmCtx, {
            type: 'line',
            data: {
                labels: sessions.map(session => session.label),
                datasets: [{ data: sessions.map(session => session.bpm), borderColor: '#0a84c1', backgroundColor: 'rgba(10, 132, 193, .12)', fill: true, tension: .25 }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    zoom: patientZoomOptions(1)
                }
            }
        });
    }
    const signalSession = sessions.find(s => s.raw.length) || {};
    const raw = signalSession.raw || [];
    const filtered = signalSession.filtered || [];
    const rPeaks = signalSession.r_peaks || [];
    const sampleRate = signalSession.sample_rate || 360;
    const ekgCtx = document.getElementById('patientEkgChart');
    if (ekgCtx) {
        const processed = filtered.length ? filtered : raw;
        const rPeakPoints = rPeaks
            .filter(index => processed[index] !== undefined)
            .map(index => ({ x: index / sampleRate, y: processed[index] + 0.035 }));
        const toPoints = values => values.map((value, index) => ({ x: index / sampleRate, y: value }));

        patientEkgChart = new Chart(ekgCtx, {
            type: 'line',
            data: {
                datasets: [
                    { label: 'Raw', data: toPoints(raw), borderColor: 'rgba(150, 158, 166, .42)', pointRadius: 0, borderWidth: 1, tension: .12 },
                    { label: 'Filtered', data: toPoints(processed), borderColor: '#1f77b4', pointRadius: 0, borderWidth: 1.45, tension: .1 },
                    { label: 'R-peaks', type: 'scatter', data: rPeakPoints, borderColor: '#e2364f', backgroundColor: '#e2364f', pointStyle: 'triangle', pointRotation: 180, pointRadius: 5 }
                ]
            },
            options: {
                maintainAspectRatio: false,
                animation: false,
                normalized: true,
                parsing: false,
                plugins: {
                    legend: { position: 'top', align: 'start' },
                    decimation: { enabled: true, algorithm: 'lttb', samples: 1200, threshold: 2000 },
                    zoom: patientZoomOptions(0.25)
                },
                scales: {
                    x: { type: 'linear', title: { display: true, text: 'Waktu (s)' }, ticks: { callback: value => `${Number(value).toFixed(1)}s`, maxRotation: 0 } },
                    y: { title: { display: true, text: 'Amplitude' }, grid: { color: 'rgba(16, 42, 53, .08)' } }
                }
            }
        });
    }

    document.querySelectorAll('[data-patient-chart][data-zoom-action]').forEach(button => {
        button.addEventListener('click', () => {
            const chart = button.dataset.patientChart === 'bpm' ? patientBpmChart : patientEkgChart;
            if (!chart) return;

            if (button.dataset.zoomAction === 'in') chart.zoom({ x: 1.2 });
            if (button.dataset.zoomAction === 'out') chart.zoom({ x: 0.8 });
            if (button.dataset.zoomAction === 'reset') chart.resetZoom();
        });
    });
</script>
@endpush
