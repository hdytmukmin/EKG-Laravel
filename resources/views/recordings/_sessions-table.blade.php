@php($showActions = $showActions ?? true)

<div class="table-responsive">
    <table class="table table-hover align-middle">
        <thead>
            <tr>
                <th>Sesi</th>
                <th>Pasien</th>
                <th>Fasilitas Kesehatan</th>
                <th>BPM</th>
                <th>RR</th>
                <th>Prediksi</th>
                <th>Waktu</th>
                @if ($showActions)
                    <th class="text-end">Aksi</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse ($sessions as $session)
                @php($predictionLabel = $session->prediction?->label)
                @php($predictionBadge = match ($predictionLabel) {
                    'PERSISTENT_AF' => 'danger',
                    'PAROXYSMAL_AF' => 'warning',
                    'NON_AF' => 'success',
                    default => 'secondary',
                })
                @php($predictionText = $session->prediction?->displayLabel() ?? 'Belum tersedia')
                <tr>
                    <td>#{{ $session->id }}</td>
                    <td>
                        <div class="entity-cell">
                            <div class="entity-avatar {{ in_array($predictionBadge, ['danger', 'success'], true) ? $predictionBadge : '' }}">
                                <i class="bi bi-heart-pulse"></i>
                            </div>
                            <div>
                                <div class="fw-bold">{{ $session->patient?->name ?? '-' }}</div>
                                <div class="small text-secondary">{{ $session->device?->name ?? 'Alat belum tercatat' }}</div>
                            </div>
                        </div>
                    </td>
                    <td>{{ $session->puskesmas?->name ?? '-' }}</td>
                    <td class="fw-bold">{{ $session->feature?->bpm ?? '-' }}</td>
                    <td>{{ $session->feature?->rr ?? '-' }}</td>
                    <td><span class="badge text-bg-{{ $predictionBadge }}">{{ $predictionText }}</span></td>
                    <td>{{ $session->recorded_at?->format('Y-m-d H:i') ?? '-' }}</td>
                    @if ($showActions)
                        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="{{ route('recordings.show', $session) }}"><i class="bi bi-eye"></i></a></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $showActions ? 8 : 7 }}"><div class="empty-state">Belum ada sesi rekaman.</div></td></tr>
            @endforelse
        </tbody>
    </table>
</div>

@if ($sessions instanceof \Illuminate\Pagination\LengthAwarePaginator)
    @include('partials.pagination', ['records' => $sessions])
@endif
