#!/bin/sh
set -eu

# Chooses CUDA when an NVIDIA GPU is exposed with enough free VRAM, otherwise falls back cleanly to CPU.
# Override with BASAL_DEVICE=cuda or BASAL_DEVICE=cpu, or tune BASAL_MIN_VRAM_MB per model container.
DEVICE="${BASAL_DEVICE:-auto}"
MIN_VRAM="${BASAL_MIN_VRAM_MB:-2500}"

case "$MIN_VRAM" in
    ''|*[!0-9]*)
        echo "Basal: invalid BASAL_MIN_VRAM_MB (${MIN_VRAM}), falling back to 2500" >&2
        MIN_VRAM=2500
        ;;
esac

if [ "$DEVICE" = "auto" ]; then
    FREE_MB=""
    if SMI_OUT="$(nvidia-smi --query-gpu=memory.free --format=csv,noheader,nounits 2>/dev/null)"; then
        FREE_MB="$(printf '%s\n' "$SMI_OUT" | awk 'NR==1 && $1 ~ /^[0-9]+(\.[0-9]+)?$/ { print int($1) }')"
    fi
    if [ -n "$FREE_MB" ] && [ "$FREE_MB" -ge "$MIN_VRAM" ]; then
        DEVICE="cuda"
        echo "Basal: NVIDIA GPU detected (${FREE_MB} MiB free >= ${MIN_VRAM} MiB required) -> CUDA" >&2
    else
        DEVICE="cpu"
        echo "Basal: using CPU (free VRAM: ${FREE_MB:-none} MiB, required: ${MIN_VRAM} MiB)" >&2
    fi
fi

# basal-serve --mode gguf always asks llama.cpp for full GPU offload (n_gpu_layers=-1);
# hiding CUDA devices makes a CUDA-enabled llama-cpp-python wheel run cleanly on CPU with 0 VRAM used.
if [ "$DEVICE" = "cpu" ]; then
    export CUDA_VISIBLE_DEVICES=""
fi

# downloads the model file on the first start, into the volume, and prints its path; later starts use that file
GGUF="$(hf download "$BASAL_REPO" "$BASAL_FILE" --revision "$BASAL_REVISION" --quiet)"
# --model gives the tokenizer and the calibration, --gguf the weights; in gguf mode --device changes nothing,
# the GPU is used whenever CUDA can see one.
# --deterministic computes every request on its own. By default basal-serve batches the requests that wait together,
# and with 4 at once that moved the scores of mini by up to 0.10, while the thresholds were measured one message at
# a time. It costs no speed, because gguf mode answers one request at a time anyway.
exec basal-serve --model "$BASAL_REPO" --revision "$BASAL_REVISION" \
    --mode gguf --gguf "$GGUF" --device "$DEVICE" --host 0.0.0.0 --port 8000 --deterministic
