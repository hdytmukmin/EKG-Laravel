<div class="modal fade" id="addPatientModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="{{ route('patients.store') }}">
            @csrf
            <input type="hidden" name="_patient_form" value="create">
            <div class="modal-header">
                <h2 class="modal-title h5">Tambah Pasien</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                @if (auth()->user()->isSuperAdmin())
                    <div class="mb-3">
                        <label class="form-label" for="patient_puskesmas_id">Fasilitas kesehatan</label>
                        <select id="patient_puskesmas_id" name="puskesmas_id" class="form-select" required>
                            <option value="">Pilih fasilitas kesehatan</option>
                            @foreach ($facilities as $facility)
                                <option value="{{ $facility->id }}" @selected((int) old('puskesmas_id') === $facility->id)>
                                    {{ $facility->name }}{{ $facility->code ? ' ('.$facility->code.')' : '' }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @else
                    <div class="mb-3">
                        <label class="form-label">Fasilitas kesehatan</label>
                        <input class="form-control" value="{{ $facilities->first()?->name ?? 'Belum terhubung' }}" disabled>
                    </div>
                @endif
                <div class="mb-3">
                    <label class="form-label" for="patient_name">Nama pasien</label>
                    <input id="patient_name" name="name" class="form-control @error('name') is-invalid @enderror" required maxlength="255" value="{{ old('name') }}" autocomplete="off">
                    @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label" for="patient_age">Umur</label>
                        <input id="patient_age" name="age" type="number" min="0" max="120" class="form-control @error('age') is-invalid @enderror" value="{{ old('age') }}">
                        @error('age')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-6">
                        <label class="form-label" for="patient_gender">Jenis kelamin</label>
                        <select id="patient_gender" name="gender" class="form-select @error('gender') is-invalid @enderror">
                            <option value="">Pilih</option>
                            @foreach (['Laki-laki', 'Perempuan', 'Tidak diketahui'] as $gender)
                                <option value="{{ $gender }}" @selected(old('gender') === $gender)>{{ $gender }}</option>
                            @endforeach
                        </select>
                        @error('gender')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>
                <div class="mt-3"><label class="form-label" for="patient_address">Alamat</label><textarea id="patient_address" name="address" class="form-control @error('address') is-invalid @enderror" rows="2">{{ old('address') }}</textarea>@error('address')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                @unless (auth()->user()->isSuperAdmin())
                    <div class="form-text mt-2">Pasien otomatis terikat ke fasilitas kesehatan admin yang sedang login.</div>
                @endunless
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Simpan</button>
            </div>
        </form>
    </div>
</div>
