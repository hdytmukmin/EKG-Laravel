import io
import os
import threading
import warnings
import numpy as np
import pandas as pd
import torch
import neurokit2 as nk
from scipy.signal import butter, filtfilt, iirnotch, detrend as scipy_detrend, resample

try:
    from .model import LSTMClassifier
except ImportError:
    from model import LSTMClassifier

warnings.filterwarnings("ignore")

# ==============================================================================
# Konstanta Domain & Model (Identik dengan /home/ssh/ecg/DLModel/ujivalidasimodelDL.ipynb)
# ==============================================================================
MODEL_DIR = os.path.dirname(os.path.abspath(__file__))
WEIGHTS_PATH = os.path.join(MODEL_DIR, "best_dl_modelExp3LSTMTuned.pth")

TARGET_FS = 200
WINDOW_SIZE = 1000         # 1000 sampel = 5.0 detik @ 200 Hz
BASE_ADC_FS = 125.0        # Laju ADC alat sendiri (~15.000 transisi unik / ~120 detik)
AF_BURDEN_CLIN_TH = 15.0   # Ambang klinis (%) untuk deteksi Paroxysmal AF episodik

HIDDEN_DIM = 64
DROPOUT = 0.2
NUM_CLASSES = 3
INPUT_DIM = 1
BATCH_SIZE = 64

LABEL_MAP = {0: "Non-AF", 1: "Persistent AF", 2: "Paroxysmal AF"}

# Batas keamanan input untuk endpoint web
MAX_CSV_BYTES = 20 * 1024 * 1024   # 20 MB
MAX_RAW_SAMPLES = 2_000_000        # Maksimum panjang sinyal per request
MIN_RAW_SAMPLES = 100

device = torch.device("cuda" if torch.cuda.is_available() else "cpu")
_model_lock = threading.Lock()
_model_cache = {}


def _resolve_safe_weights_path(weights_path):
    """Pastikan file bobot berada pada lokasi lokal terpercaya."""
    resolved = os.path.realpath(weights_path)
    base_dir = os.path.realpath(MODEL_DIR)
    if resolved != os.path.realpath(WEIGHTS_PATH):
        if not (resolved == base_dir or resolved.startswith(base_dir + os.sep)):
            raise ValueError("Path bobot model harus berada di dalam direktori deployment.")
    if not os.path.isfile(resolved):
        raise FileNotFoundError(f"File bobot model tidak ditemukan di: {resolved}")
    return resolved


def load_model(weights_path=WEIGHTS_PATH, target_device=device):
    """Muat model LSTM AllData secara thread-safe dengan weights_only=True."""
    resolved = _resolve_safe_weights_path(weights_path)
    cache_key = (resolved, str(target_device))
    with _model_lock:
        if cache_key in _model_cache:
            return _model_cache[cache_key]

        net = LSTMClassifier(
            input_dim=INPUT_DIM,
            hidden_dim=HIDDEN_DIM,
            num_layers=1,
            num_classes=NUM_CLASSES,
            dropout=DROPOUT,
        )
        # Gunakan weights_only=True untuk mencegah deserialisasi objek pickle sembarangan
        try:
            state_dict = torch.load(resolved, map_location=target_device, weights_only=True)
        except TypeError:
            # TODO(security): Upgrade PyTorch >= 1.13 agar mendukung weights_only=True
            state_dict = torch.load(resolved, map_location=target_device)

        net.load_state_dict(state_dict)
        net.to(target_device)
        net.eval()
        _model_cache[cache_key] = net
        return net


# ==============================================================================
# Preprocessing, Estimasi Sampling Rate & Diagnostik (Identik ujivalidasimodelDL)
# ==============================================================================
def bandpass_filter(signal, fs, low=0.5, high=40.0, order=4):
    """Butterworth Bandpass Filter (0.5-40 Hz) aman untuk berbagai nilai fs."""
    nyq = 0.5 * float(fs)
    if nyq <= low:
        raise ValueError(f"Frekuensi sampling terlalu rendah ({fs} Hz) untuk bandpass filter.")
    high_cut = min(float(high), nyq * 0.9)
    if high_cut <= low:
        raise ValueError(f"Frekuensi cutoff tidak valid untuk fs={fs} Hz.")
    b, a = butter(order, [low / nyq, high_cut / nyq], btype="band")
    return filtfilt(b, a, signal)


def notch_filter(signal, fs, notch_freq=50.0, quality_factor=30.0):
    """Notch Filter 50 Hz untuk mereduksi noise jala-jala PLN."""
    if float(fs) <= 2.0 * notch_freq + 5.0:
        return signal
    w0 = notch_freq / (float(fs) / 2.0)
    b, a = iirnotch(w0, quality_factor)
    return filtfilt(b, a, signal)


def robust_detrend(signal, chunk_size=8000):
    """Detrending robust per-chunk dengan fallback scipy untuk menghindari error MKL DGELSD."""
    n = len(signal)
    if n <= chunk_size:
        try:
            return np.asarray(nk.signal_detrend(signal), dtype=float)
        except Exception:
            return scipy_detrend(signal, type="linear").astype(float)

    result = np.empty(n, dtype=float)
    for start in range(0, n, chunk_size):
        end = min(start + chunk_size, n)
        chunk = signal[start:end]
        try:
            result[start:end] = nk.signal_detrend(chunk)
        except Exception:
            result[start:end] = scipy_detrend(chunk, type="linear")
    return result


def estimate_effective_fs(raw_signal, base_adc_fs=BASE_ADC_FS):
    """Estimasi laju sampling logger efektif dari rasio sample-and-hold (run <= 12)."""
    diffs = np.diff(raw_signal)
    repeat_pct = float(np.mean(diffs == 0) * 100.0)
    if repeat_pct < 15.0:
        return float(TARGET_FS), repeat_pct
    chg_idx = np.where(diffs != 0)[0]
    runs = np.diff(np.concatenate(([-1], chg_idx, [len(raw_signal) - 1])))
    valid_runs = runs[runs <= 12]
    if len(valid_runs) == 0:
        return float(TARGET_FS), repeat_pct
    return float(base_adc_fs * np.mean(valid_runs)), repeat_pct


def preprocess_improved_signal(raw_signal, fs_eff, target_fs=float(TARGET_FS)):
    """Filter pada fs_eff lalu resample ke 200 Hz dan detrending."""
    sig_bp = bandpass_filter(raw_signal, fs_eff)
    sig_nt = notch_filter(sig_bp, fs_eff)
    sig_det = robust_detrend(sig_nt)
    if abs(float(fs_eff) - float(target_fs)) > 1.0:
        n_target = max(1, int(round(len(sig_det) * float(target_fs) / float(fs_eff))))
        return resample(sig_det, n_target)
    return sig_det


def segment_signal(signal, window_size=WINDOW_SIZE, per_window_norm=True):
    """Pecah sinyal 200 Hz menjadi window 5 detik non-overlapping + z-score per window."""
    n_windows = len(signal) // window_size
    if n_windows == 0:
        return np.empty((0, window_size), dtype=float)
    windows = signal[: n_windows * window_size].reshape(n_windows, window_size).astype(float)
    if per_window_norm:
        means = windows.mean(axis=1, keepdims=True)
        stds = windows.std(axis=1, keepdims=True)
        stds[stds <= 1e-10] = 1.0
        windows = (windows - means) / stds
    return windows


def compute_signal_diagnostics(raw_signal, clean_200hz, repeat_pct, fs_eff):
    """Hitung indikator kualitas sinyal dan HRV referensi (BPM, SDNN, RMSSD, CV_RR)."""
    clip_pct = float(np.mean((raw_signal <= -1.49) | (raw_signal >= 0.49)) * 100.0)
    jumps_05 = int(np.sum(np.abs(np.diff(raw_signal)) > 0.5))

    p1, p99 = float(np.percentile(clean_200hz, 1)), float(np.percentile(clean_200hz, 99))
    polarity = "Negatif" if abs(p1) > abs(p99) * 1.1 else "Positif"
    sig_oriented = -clean_200hz if polarity == "Negatif" else clean_200hz

    bpm = sdnn = rmssd = cv_rr = None
    try:
        _, info = nk.ecg_peaks(sig_oriented, sampling_rate=TARGET_FS)
        rp = info["ECG_R_Peaks"]
        if len(rp) >= 5:
            rr = np.diff(rp) / float(TARGET_FS)
            rr_clean = rr[(rr >= 0.3) & (rr <= 2.0)]
            if len(rr_clean) >= 5:
                bpm = round(float(60.0 / np.mean(rr_clean)), 1)
                sdnn = round(float(np.std(rr_clean) * 1000.0), 1)
                rmssd = round(float(np.sqrt(np.mean(np.diff(rr_clean) ** 2)) * 1000.0), 1)
                cv_rr = round(float(np.std(rr_clean) / np.mean(rr_clean)), 3)
    except Exception:
        pass

    return {
        "fs_eff_hz": round(float(fs_eff), 1),
        "repeat_pct": round(float(repeat_pct), 1),
        "clip_pct": round(clip_pct, 1),
        "jumps_gt_05": jumps_05,
        "polarity": polarity,
        "bpm": bpm,
        "sdnn_ms": sdnn,
        "rmssd_ms": rmssd,
        "cv_rr": cv_rr,
    }


def _infer_windows(net, windows, target_device=device, batch_size=BATCH_SIZE):
    all_preds, all_probs = [], []
    net.eval()
    with torch.no_grad():
        for i in range(0, len(windows), batch_size):
            batch = windows[i : i + batch_size]
            x = torch.FloatTensor(batch).unsqueeze(-1).to(target_device)
            outputs = net(x)
            probs = torch.softmax(outputs, dim=1)
            _, preds = torch.max(outputs, 1)
            all_preds.extend(preds.cpu().numpy())
            all_probs.extend(probs.cpu().numpy())
    return np.array(all_preds, dtype=int), np.array(all_probs, dtype=float)


def aggregate_binary_majority_af(label_counts):
    """Majority vote biner AF (Persistent + Paroxysmal) vs Non-AF."""
    af_wins = label_counts[1] + label_counts[2]
    if af_wins >= label_counts[0]:
        return "Persistent AF" if label_counts[1] >= label_counts[2] else "Paroxysmal AF"
    return "Non-AF"


def aggregate_clinical_burden(label_counts, total_wins, burden_thr=AF_BURDEN_CLIN_TH):
    """Klasifikasi klinis identik ujivalidasimodelDL: AF>=50% subtipe dominan; 15%-<50% Paroxysmal AF."""
    af_burden = (label_counts[1] + label_counts[2]) / total_wins * 100.0 if total_wins else 0.0
    if af_burden >= 50.0:
        return "Persistent AF" if label_counts[1] >= label_counts[2] else "Paroxysmal AF"
    if af_burden >= burden_thr:
        return "Paroxysmal AF"
    return "Non-AF"


# ==============================================================================
# Endpoint Inferensi Utama (Untuk Sinyal Array, CSV Upload, atau File CSV Tervalidasi)
# ==============================================================================
def _sanitize_signal_array(raw_signal):
    arr = np.asarray(raw_signal, dtype=float)
    if arr.ndim != 1:
        raise ValueError("Sinyal ECG harus berbentuk array 1-dimensi.")
    if len(arr) > MAX_RAW_SAMPLES:
        raise ValueError(f"Panjang sinyal melebihi batas maksimum ({MAX_RAW_SAMPLES} sampel).")
    arr = arr[np.isfinite(arr)]
    if len(arr) < MIN_RAW_SAMPLES:
        raise ValueError(f"Sinyal terlalu pendek ({len(arr)} sampel valid; minimal {MIN_RAW_SAMPLES} sampel).")
    return arr


def parse_ecg_csv_content(csv_content):
    """Parse isi file CSV menjadi array float64 1D secara aman (identik pembacaan ujivalidasimodelDL)."""
    if isinstance(csv_content, (bytes, bytearray)):
        if len(csv_content) > MAX_CSV_BYTES:
            raise ValueError(f"Ukuran file CSV melebihi batas maksimum ({MAX_CSV_BYTES // (1024 * 1024)} MB).")
        text = csv_content.decode("utf-8-sig", errors="strict")
    elif isinstance(csv_content, str):
        if len(csv_content.encode("utf-8")) > MAX_CSV_BYTES:
            raise ValueError(f"Ukuran file CSV melebihi batas maksimum ({MAX_CSV_BYTES // (1024 * 1024)} MB).")
        text = csv_content
    else:
        raise ValueError("Format konten CSV harus bytes atau str.")

    df = pd.read_csv(io.StringIO(text), header=None)
    if df.empty or df.shape[1] < 1:
        raise ValueError("File CSV kosong atau tidak memiliki kolom sinyal.")

    col0 = df.iloc[:, 0]
    try:
        arr = col0.values.astype(float)
    except (ValueError, TypeError):
        # Fallback aman bila baris pertama berisi nama header teks (mis. 'ECG')
        arr = pd.to_numeric(col0, errors="coerce").values.astype(float)
    return _sanitize_signal_array(arr)


def predict_ecg(
    raw_signal,
    fs=None,
    base_adc_fs=BASE_ADC_FS,
    af_burden_clin_th=AF_BURDEN_CLIN_TH,
    weights_path=WEIGHTS_PATH,
):
    """
    Jalankan pipeline prediksi AF penuh yang identik dengan ujivalidasimodelDL.ipynb.

    Parameters
    ----------
    raw_signal : array-like (1D)
        Sinyal ECG mentah.
    fs : float or None
        Jika None (direkomendasikan untuk CSV alat sendiri tanpa header fs),
        sampling rate efektif diestimasi otomatis lewat `estimate_effective_fs`.
        Jika float diberikan, pipeline menggunakan nilai `fs` tersebut untuk filter & resample ke 200 Hz.
    base_adc_fs : float
        Baseline ADC alat sendiri (default 125.0 Hz).
    af_burden_clin_th : float
        Ambang klinis AF Burden (%) untuk Paroxysmal AF (default 15.0%).
    """
    raw = _sanitize_signal_array(raw_signal)

    if fs is None:
        fs_eff, repeat_pct = estimate_effective_fs(raw, base_adc_fs=float(base_adc_fs))
    else:
        fs_val = float(fs)
        if not np.isfinite(fs_val) or fs_val <= 0:
            raise ValueError("Nilai sampling rate (fs) tidak valid.")
        _, repeat_pct = estimate_effective_fs(raw, base_adc_fs=float(base_adc_fs))
        fs_eff = fs_val

    sig_imp_raw = preprocess_improved_signal(raw, fs_eff=fs_eff, target_fs=float(TARGET_FS))
    wins_imp = segment_signal(sig_imp_raw, window_size=WINDOW_SIZE, per_window_norm=True)
    num_wins = len(wins_imp)
    if num_wins == 0:
        raise ValueError(
            f"Sinyal terlalu pendek setelah resample ke {TARGET_FS} Hz "
            f"(butuh minimal {WINDOW_SIZE} sampel / 5 detik, tersedia {len(sig_imp_raw)} sampel)."
        )

    net = load_model(weights_path=weights_path, target_device=device)
    preds_imp, probs_imp = _infer_windows(net, wins_imp, target_device=device, batch_size=BATCH_SIZE)

    imp_counts = {k: int(np.sum(preds_imp == k)) for k in range(NUM_CLASSES)}
    mean_probs = probs_imp.mean(axis=0)
    af_burden = (imp_counts[1] + imp_counts[2]) / num_wins * 100.0
    pred_maj = aggregate_binary_majority_af(imp_counts)
    pred_clin = aggregate_clinical_burden(imp_counts, num_wins, float(af_burden_clin_th))

    diag = compute_signal_diagnostics(raw, sig_imp_raw, repeat_pct, fs_eff)
    duration_eff = len(sig_imp_raw) / float(TARGET_FS)

    quality_warning = None
    if diag["clip_pct"] >= 5.0 or diag["jumps_gt_05"] >= 5000:
        quality_warning = (
            "Sinyal mengalami clipping/lonjakan artefak tinggi; "
            "periksa kontak elektroda atau pertimbangkan perekaman ulang."
        )

    segments_results = []
    for i in range(num_wins):
        start_sample_orig = int(round(i * WINDOW_SIZE * fs_eff / float(TARGET_FS)))
        end_sample_orig = int(round((i + 1) * WINDOW_SIZE * fs_eff / float(TARGET_FS)))
        cls_id = int(preds_imp[i])
        segments_results.append({
            "segment_index": i,
            "start_sample_original": start_sample_orig,
            "end_sample_original": end_sample_orig,
            "start_time_seconds": float(i * 5.0),
            "end_time_seconds": float((i + 1) * 5.0),
            "predicted_class_id": cls_id,
            "predicted_class": LABEL_MAP[cls_id],
            "probabilities": {
                "Non-AF": float(probs_imp[i, 0]),
                "Persistent AF": float(probs_imp[i, 1]),
                "Paroxysmal AF": float(probs_imp[i, 2]),
            },
        })

    return {
        "overall_diagnosis": pred_clin,
        "diagnosis_clinical": pred_clin,
        "diagnosis_majority": pred_maj,
        "af_burden_pct": round(float(af_burden), 1),
        "overall_probabilities": {
            "Non-AF": float(mean_probs[0]),
            "Persistent AF": float(mean_probs[1]),
            "Paroxysmal AF": float(mean_probs[2]),
        },
        "overall_probabilities_pct": {
            "Non-AF": round(float(mean_probs[0]) * 100.0, 1),
            "Persistent AF": round(float(mean_probs[1]) * 100.0, 1),
            "Paroxysmal AF": round(float(mean_probs[2]) * 100.0, 1),
        },
        "window_counts": {
            "total": num_wins,
            "Non-AF": imp_counts[0],
            "Persistent AF": imp_counts[1],
            "Paroxysmal AF": imp_counts[2],
        },
        "total_segments": num_wins,
        "raw_samples": int(len(raw)),
        "sampling_rate_effective_hz": diag["fs_eff_hz"],
        "sampling_rate_original_hz": diag["fs_eff_hz"],
        "effective_duration_seconds": round(float(duration_eff), 1),
        "diagnostics": diag,
        "quality_warning": quality_warning,
        "segments": segments_results,
    }


def predict_ecg_csv(csv_content, fs=None, **kwargs):
    """Parse konten upload CSV (bytes/str) lalu jalankan `predict_ecg`."""
    raw = parse_ecg_csv_content(csv_content)
    return predict_ecg(raw, fs=fs, **kwargs)


def predict_ecg_csv_file(csv_path, allowed_dir=None, fs=None, **kwargs):
    """Baca file CSV dari disk dengan validasi ekstensi, ukuran, dan batas direktori."""
    if not isinstance(csv_path, (str, os.PathLike)):
        raise ValueError("Path CSV tidak valid.")
    path_str = os.fspath(csv_path)
    if "\x00" in path_str:
        raise ValueError("Path CSV mengandung karakter null.")

    resolved = os.path.realpath(path_str)
    if allowed_dir is not None:
        base_dir = os.path.realpath(allowed_dir)
        if not (resolved == base_dir or resolved.startswith(base_dir + os.sep)):
            raise PermissionError("Akses path di luar direktori yang diizinkan ditolak.")

    if os.path.splitext(resolved)[1].lower() != ".csv":
        raise ValueError("Hanya file berekstensi .csv yang diizinkan.")
    if not os.path.isfile(resolved):
        raise FileNotFoundError("File CSV tidak ditemukan.")
    if os.path.getsize(resolved) > MAX_CSV_BYTES:
        raise ValueError(f"Ukuran file CSV melebihi batas maksimum ({MAX_CSV_BYTES // (1024 * 1024)} MB).")

    with open(resolved, "rb") as f:
        data = f.read(MAX_CSV_BYTES + 1)
    if len(data) > MAX_CSV_BYTES:
        raise ValueError("Ukuran file CSV melebihi batas maksimum.")
    return predict_ecg_csv(data, fs=fs, **kwargs)
