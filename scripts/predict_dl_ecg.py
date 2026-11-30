import argparse
import inspect
import json
import math
import os
import sys
import traceback


LABELS = {
    "Non-AF": "NON_AF",
    "Persistent AF": "PERSISTENT_AF",
    "Paroxysmal AF": "PAROXYSMAL_AF",
}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--pipeline-dir", required=True)
    parser.add_argument("--input-json", required=True)
    parser.add_argument("--weights-file", default="best_dl_modelExp3LSTMTuned.pth")
    args = parser.parse_args()

    pipeline_dir = os.path.abspath(args.pipeline_dir)
    if not os.path.isdir(pipeline_dir):
        raise FileNotFoundError(f"Folder pipeline model tidak ditemukan: {pipeline_dir}")

    sys.path.insert(0, pipeline_dir)

    from pipeline import predict_ecg

    with open(args.input_json, "r", encoding="utf-8") as handle:
        payload = json.load(handle)

    raw_signal = payload.get("raw_signal", [])
    sample_rate = payload.get("sample_rate")
    weights_path = os.path.realpath(os.path.join(pipeline_dir, args.weights_file))
    if os.path.commonpath([os.path.realpath(pipeline_dir), weights_path]) != os.path.realpath(pipeline_dir):
        raise ValueError("File bobot harus berada di dalam folder model.")

    parameters = inspect.signature(predict_ecg).parameters
    options = {"fs": None if sample_rate is None else float(sample_rate)}
    if "weights_path" in parameters:
        options["weights_path"] = weights_path
    else:
        if sample_rate is None or args.weights_file != parser.get_default("weights_file"):
            raise ValueError("Pipeline lama memerlukan laju sampling eksplisit dan file bobot bawaan.")
    result = predict_ecg(raw_signal, **options)
    diagnosis = result.get("overall_diagnosis")
    if diagnosis not in LABELS:
        raise ValueError("Pipeline tidak mengembalikan kelas EKG yang dikenal.")

    score = float(result["overall_probabilities"][diagnosis])
    if not math.isfinite(score) or not 0 <= score <= 1:
        raise ValueError("Skor kelas model tidak valid.")

    print(json.dumps({
        "label": LABELS[diagnosis],
        "confidence": score,
        "estimated_sample_rate": result.get("sampling_rate_effective_hz") if sample_rate is None else None,
    }, allow_nan=False))


if __name__ == "__main__":
    try:
        main()
    except Exception as exc:
        print(json.dumps({"error": str(exc), "traceback": traceback.format_exc()}))
        sys.exit(1)
