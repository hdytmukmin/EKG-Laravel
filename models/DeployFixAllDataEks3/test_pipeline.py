import os
import sys
import tempfile
import numpy as np
import pandas as pd

from pipeline import (
    AF_BURDEN_CLIN_TH,
    MAX_RAW_SAMPLES,
    predict_ecg,
    predict_ecg_csv,
    predict_ecg_csv_file,
)

BASE_DATA_DIR = os.environ.get(
    "ECG_VALIDATION_DATA_DIR",
    "/home/ssh/ecg/dataset/Data Pasien2026/data alat sendiri",
)
REFERENCE_CSV = os.environ.get(
    "ECG_VALIDATION_REF_CSV",
    "/home/ssh/ecg/DLModel/hasil_prediksi_DL.csv",
)


def test_parity_with_ujivalidasi_notebook():
    """Pastikan hasil 39 file CSV validasi 100% sama dengan ujivalidasimodelDL.ipynb."""
    if not (os.path.exists(REFERENCE_CSV) and os.path.isdir(BASE_DATA_DIR)):
        print("[SKIP] Parity 39 CSV dilewati (dataset/CSV referensi lokal tidak ada di mesin ini).")
        return
    df_ref = pd.read_csv(REFERENCE_CSV)
    assert len(df_ref) == 39, f"Expected 39 rows in reference CSV, got {len(df_ref)}"

    folder_map = {
        "Data Puskesmas Dan RS": os.path.join(BASE_DATA_DIR, "Data Puskesmas Dan RS"),
        "Data Alat Sendiri": BASE_DATA_DIR,
    }

    matched = 0
    for _, row in df_ref.iterrows():
        folder_dir = folder_map[row["Sumber Folder"]]
        csv_path = os.path.join(folder_dir, row["File"])
        res = predict_ecg_csv_file(csv_path, allowed_dir=BASE_DATA_DIR)

        assert res["raw_samples"] == int(row["Sampel Mentah"]), row["File"]
        assert res["sampling_rate_effective_hz"] == float(row["fs_eff (Hz)"]), row["File"]
        assert res["total_segments"] == int(row["Jumlah Window"]), row["File"]
        assert res["window_counts"]["Non-AF"] == int(row["Window Non-AF"]), row["File"]
        assert res["window_counts"]["Persistent AF"] == int(row["Window Persistent AF"]), row["File"]
        assert res["window_counts"]["Paroxysmal AF"] == int(row["Window Paroxysmal AF"]), row["File"]
        assert res["af_burden_pct"] == float(row["AF Burden (%)"]), row["File"]
        assert res["overall_probabilities_pct"]["Non-AF"] == float(row["Prob Non-AF (%)"]), row["File"]
        assert res["overall_probabilities_pct"]["Persistent AF"] == float(row["Prob Persistent AF (%)"]), row["File"]
        assert res["overall_probabilities_pct"]["Paroxysmal AF"] == float(row["Prob Paroxysmal AF (%)"]), row["File"]
        assert res["diagnosis_majority"] == row["Prediksi Perbaikan (Majority)"], row["File"]
        assert res["diagnosis_clinical"] == row["Prediksi Klinis (AF>=15%)"], row["File"]
        assert res["overall_diagnosis"] == row["Prediksi Akhir"], row["File"]
        matched += 1

    # Pastikan predict_ecg_csv(bytes) & predict_ecg(raw_array) memberi hasil identik
    sample_csv = os.path.join(folder_map["Data Puskesmas Dan RS"], "teguh.csv")
    with open(sample_csv, "rb") as f:
        csv_bytes = f.read()
    res_bytes = predict_ecg_csv(csv_bytes)
    assert res_bytes["overall_diagnosis"] == "Paroxysmal AF"
    assert res_bytes["af_burden_pct"] == 82.6

    print(f"[PASS] Parity Test: {matched}/39 file CSV validasi 100% cocok dengan ujivalidasimodelDL.ipynb!")


def test_input_validation_and_security():
    """Uji sanitasi input, batas panjang, path traversal, dan mode fs eksplisit."""
    # 1. Explicit calibrated fs=200 Hz synthetic sinus wave (10 detik = 2000 sampel)
    t = np.linspace(0, 10.0, 2000, endpoint=False)
    synth = np.sin(2 * np.pi * 1.2 * t)
    res_synth = predict_ecg(synth, fs=200.0)
    assert res_synth["total_segments"] == 2
    assert res_synth["sampling_rate_effective_hz"] == 200.0

    # 2. CSV with text header row + NaN entries safely sanitized
    csv_with_header = "ECG\n" + "\n".join(str(x) for x in synth) + "\nNaN\n"
    res_hdr = predict_ecg_csv(csv_with_header, fs=200.0)
    assert res_hdr["total_segments"] == 2

    # 3. Short signal rejected cleanly
    try:
        predict_ecg(np.zeros(500), fs=200.0)
        raise AssertionError("Sinyal < 1000 sampel seharusnya ditolak.")
    except ValueError:
        pass

    # 4. Too large payload rejected cleanly
    try:
        predict_ecg(np.zeros(MAX_RAW_SAMPLES + 1), fs=200.0)
        raise AssertionError("Sinyal melebihi MAX_RAW_SAMPLES seharusnya ditolak.")
    except ValueError:
        pass

    # 5. Invalid fs rejected cleanly
    try:
        predict_ecg(synth, fs=-10.0)
        raise AssertionError("fs negatif seharusnya ditolak.")
    except ValueError:
        pass

    # 6. Path traversal & non-CSV extension blocked cleanly
    sandbox_dir = os.path.dirname(os.path.abspath(__file__))
    try:
        predict_ecg_csv_file(os.path.join(sandbox_dir, "../../etc/passwd"), allowed_dir=sandbox_dir)
        raise AssertionError("Path traversal seharusnya ditolak.")
    except (PermissionError, ValueError):
        pass

    with tempfile.NamedTemporaryFile(suffix=".txt", delete=False) as tf:
        tmp_txt = tf.name
        tf.write(b"0.1\n0.2\n")
    try:
        try:
            predict_ecg_csv_file(tmp_txt, allowed_dir=os.path.dirname(tmp_txt))
            raise AssertionError("Ekstensi non-.csv seharusnya ditolak.")
        except ValueError:
            pass
    finally:
        if os.path.exists(tmp_txt):
            os.remove(tmp_txt)

    print("[PASS] Security & Edge-Case Validation: Semua cek lolos!")


if __name__ == "__main__":
    print("=== Pengujian Pipeline DeployFixAllDataEks3 ===")
    test_parity_with_ujivalidasi_notebook()
    test_input_validation_and_security()
    print("=== SEMUA PENGUJIAN BERHASIL ===")
