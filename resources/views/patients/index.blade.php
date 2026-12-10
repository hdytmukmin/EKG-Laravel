@extends('layouts.app')

@section('title', 'Pasien EKG')
@section('page_title', 'Manajemen Pasien')
@section('page_subtitle', 'Data pasien')

@section('content')
    <section class="page-hero">
        <div class="hero-kicker"><i class="bi bi-person-vcard"></i> Pasien</div>
        <h2>Data pasien</h2>
    </section>

    <div class="panel">
        <div class="panel-header">
            <h2 class="h5 fw-bold mb-0">Daftar Pasien</h2>
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addPatientModal">
                <i class="bi bi-person-plus me-1"></i> Tambah pasien
            </button>
        </div>
        <div class="panel-body">
            <form method="GET" class="table-toolbar row g-2 align-items-end">
                <div class="col-12 col-lg-8">
                    <label class="form-label small text-secondary">Pencarian</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="search" name="q" value="{{ request('q') }}" class="form-control" placeholder="Nama, alamat, atau ID pasien">
                    </div>
                </div>
                <div class="col-6 col-lg-2">
                    <label class="form-label small text-secondary">Tampil</label>
                    <select name="per_page" class="form-select">
                        @foreach ([5, 10, 25, 50] as $size)
                            <option value="{{ $size }}" @selected((int) request('per_page', 10) === $size)>{{ $size }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-lg-2 d-grid"><button class="btn btn-primary" type="submit"><i class="bi bi-search me-1"></i>Cari</button></div>
            </form>
            @include('patients._table', ['patients' => $patients])
        </div>
    </div>
    @include('patients._create-modal')
@endsection

@if ($errors->any() && old('_patient_form') === 'create')
    @push('scripts')
        <script>new bootstrap.Modal(document.getElementById('addPatientModal')).show();</script>
    @endpush
@elseif ($errors->any() && old('_patient_form') === 'edit' && old('_patient_id'))
    @push('scripts')
        <script>
            const editPatientModal = document.getElementById(@json('editPatient'.old('_patient_id')));
            if (editPatientModal) new bootstrap.Modal(editPatientModal).show();
        </script>
    @endpush
@endif
