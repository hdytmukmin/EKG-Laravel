# Panduan Integrasi Pipeline Klasifikasi ECG AFIB ke Sistem Web

Paket ini menyediakan model **LSTM Tuned** (dilatih pada dataset CPSC2021 gabungan `Training_set_I` + `Training_set_II`, 3 kelas: `Non-AF`, `Persistent AF`, `Paroxysmal AF`) beserta modul preprocessing dan inferensi siap pakai untuk backend aplikasi web (FastAPI, Flask, atau Django).

---

## 1. Struktur Berkas
- `__init__.py`: Memungkinkan impor langsung sebagai package Python (`from DeployFixAllDataEks3 import predict_ecg, predict_ecg_csv`).
- `best_dl_modelExp3LSTMTuned.pth`: Berkas bobot model PyTorch (`hidden_dim=64`, `num_classes=3`).
- `model.py`: Definisi arsitektur `LSTMClassifier` dengan *Global Average Pooling*.
- `pipeline.py`: Modul preprocessing sinyal ECG, estimasi/resampling ke `200 Hz`, segmentasi window 5 detik, diagnostik HRV/kualitas sinyal, serta fungsi `predict_ecg`, `predict_ecg_csv`, dan `predict_ecg_csv_file`.
- `test_pipeline.py`: Skrip pengujian mandiri (validasi keamanan/input, plus uji paritas bila dataset referensi lokal tersedia).
- `requirements.txt`: Daftar dependensi Python (mendukung **CPU-only** maupun **GPU**; direkomendasikan Python >= 3.8).

---

## 2. Alur Pemrosesan & Cara Pemakaian di Kode Web

1. **Instalasi dependensi & uji awal:**
   Salin seluruh isi folder `DeployFixAllDataEks3` ke direktori proyek backend web Anda, lalu jalankan:
   ```bash
   pip install -r requirements.txt
   python test_pipeline.py
   ```
   *(Di server tim pengembang tanpa dataset lokal, `test_pipeline.py` akan otomatis melewati cek dataset lokal dan menjalankan seluruh uji fungsi inferensi + validasi input.)*

2. **Impor modul di Python:**
   ```python
   # Sebagai package (jika folder DeployFixAllDataEks3 berada di root backend)
   from DeployFixAllDataEks3.pipeline import predict_ecg, predict_ecg_csv

   # Atau langsung dari dalam folder DeployFixAllDataEks3
   from pipeline import predict_ecg, predict_ecg_csv
   ```

3. **Parameter Input Penting (`fs`):**
   - **Data CSV dari alat sendiri / tanpa header sampling rate (`fs=None`):** Gunakan `predict_ecg_csv(file_bytes)` atau `predict_ecg(signal, fs=None)`. Pipeline akan otomatis memperkirakan laju sampling efektif logger (`estimate_effective_fs`, baseline `125.0 Hz`) dari pola duplikasi sampel lalu melakukan filtering dan resampling ke `200 Hz`.
   - **Data dengan sampling rate terkalibrasi (`fs=<Hz>`):** Kirim nilai sampling rate yang diketahui, misalnya `predict_ecg(signal, fs=250.0)`.
   - **Panjang minimal sinyal:** Setelah resampling ke `200 Hz`, sinyal minimal berdurasi **5 detik (`1000` sampel)**.

4. **Aturan Preprocessing & Diagnosis Global:**
   - Sinyal melewati *Butterworth bandpass filter* (`0.5–40 Hz`), *notch filter* (`50 Hz`), detrending aman per-chunk (`robust_detrend`), resample seragam ke `200 Hz`, serta standardisasi Z-score **per window 5 detik (`1000` sampel)**.
   - Diagnosis akhir ditentukan dari **`AF Burden (%)`** (persentase window `Persistent AF + Paroxysmal AF`):
     - `AF Burden >= 50%` → subtipe dominan (`Persistent AF` atau `Paroxysmal AF`)
     - `15% <= AF Burden < 50%` → `Paroxysmal AF`
     - `AF Burden < 15%` → `Non-AF`
   - Bila terdeteksi *clipping* >= `5.0%` atau lonjakan artefak >= `5000`, field `quality_warning` berisi pesan peringatan untuk ditampilkan di UI web.

5. **Contoh Struktur Output (`dict` / JSON):**
   ```json
   {
     "overall_diagnosis": "Persistent AF",
     "diagnosis_clinical": "Persistent AF",
     "diagnosis_majority": "Persistent AF",
     "af_burden_pct": 87.5,
     "overall_probabilities_pct": {
       "Non-AF": 19.2,
       "Persistent AF": 74.9,
       "Paroxysmal AF": 5.9
     },
     "window_counts": {
       "total": 24,
       "Non-AF": 3,
       "Persistent AF": 21,
       "Paroxysmal AF": 0
     },
     "sampling_rate_effective_hz": 317.7,
     "effective_duration_seconds": 123.2,
     "diagnostics": {
       "bpm": 71.0,
       "sdnn_ms": 260.4,
       "rmssd_ms": 382.3,
       "cv_rr": 0.308,
       "clip_pct": 0.0,
       "jumps_gt_05": 3
     },
     "quality_warning": null,
     "segments": [
       {
         "segment_index": 0,
         "start_time_seconds": 0.0,
         "end_time_seconds": 5.0,
         "predicted_class_id": 1,
         "predicted_class": "Persistent AF",
         "probabilities": {"Non-AF": 0.12, "Persistent AF": 0.85, "Paroxysmal AF": 0.03}
       }
     ]
   }
   ```

---

## 3. Contoh Integrasi Aman ke Backend Web (FastAPI)

Panduan minimum keamanan untuk endpoint produksi:
- Pasang autentikasi API (JWT / OAuth2 + `Authorization: Bearer`) dan *rate limiting* di reverse proxy/middleware.
- Proses file `.csv` upload langsung di memori (tanpa memakai nama file upload sebagai path disk), batasi ekstensi `.csv` dan ukuran maksimal (`<= 20 MB` / `MAX_CSV_BYTES`).
- Kembalikan pesan error generik untuk kegagalan internal (`HTTP 500`) dan sertakan header `X-Content-Type-Options: nosniff` serta `Cache-Control: no-store`.

```python
from typing import List, Optional
from fastapi import FastAPI, File, Header, HTTPException, UploadFile
from fastapi.responses import JSONResponse
from pydantic import BaseModel, Field

from DeployFixAllDataEks3.pipeline import (
    MAX_CSV_BYTES,
    MAX_RAW_SAMPLES,
    predict_ecg,
    predict_ecg_csv,
)

app = FastAPI()


class ECGRequest(BaseModel):
    signal: List[float] = Field(..., max_items=MAX_RAW_SAMPLES)
    sampling_rate: Optional[float] = None  # None = auto-estimasi fs_eff sinyal alat


def verify_api_token(authorization: Optional[str]):
    # Ganti dengan verifikasi JWT/OAuth2 backend Anda sebelum deploy produksi
    if not authorization or not authorization.startswith("Bearer "):
        raise HTTPException(status_code=401, detail="Unauthorized")


@app.post("/api/predict-ecg")
def predict_ecg_endpoint(
    data: ECGRequest,
    authorization: Optional[str] = Header(default=None),
):
    verify_api_token(authorization)
    try:
        res = predict_ecg(data.signal, fs=data.sampling_rate)
        return JSONResponse(
            content=res,
            headers={"Cache-Control": "no-store", "X-Content-Type-Options": "nosniff"},
        )
    except ValueError as exc:
        raise HTTPException(status_code=400, detail=str(exc))
    except Exception:
        raise HTTPException(status_code=500, detail="Gagal memproses sinyal ECG.")


@app.post("/api/predict-ecg-csv")
async def predict_ecg_csv_endpoint(
    file: UploadFile = File(...),
    sampling_rate: Optional[float] = None,
    authorization: Optional[str] = Header(default=None),
):
    verify_api_token(authorization)
    if not file.filename or not file.filename.lower().endswith(".csv"):
        raise HTTPException(status_code=400, detail="Hanya file .csv yang diizinkan.")
    raw_bytes = await file.read(MAX_CSV_BYTES + 1)
    if len(raw_bytes) > MAX_CSV_BYTES:
        raise HTTPException(status_code=413, detail="Ukuran file melebihi batas maksimum.")
    try:
        res = predict_ecg_csv(raw_bytes, fs=sampling_rate)
        return JSONResponse(
            content=res,
            headers={"Cache-Control": "no-store", "X-Content-Type-Options": "nosniff"},
        )
    except ValueError as exc:
        raise HTTPException(status_code=400, detail=str(exc))
    except Exception:
        raise HTTPException(status_code=500, detail="Gagal memproses file CSV ECG.")
```
*(Saat menguji server lokal di terminal, gunakan `--host 127.0.0.1`.)*
