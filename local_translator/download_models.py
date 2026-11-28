from __future__ import annotations

import os

os.environ["HF_HUB_DISABLE_TELEMETRY"] = "1"

from huggingface_hub import snapshot_download

MODELS = {
    "ai4bharat/indictrans2-en-indic-dist-200M": "2cfd0a20057756d756bf3e53528f492afc52f91a",
    "ai4bharat/indictrans2-indic-en-dist-200M": "d66a2122ad6d28184f3dc3797b652bd80ae3f65f",
}

REQUIRED_FILES = [
    "config.json",
    "configuration_indictrans.py",
    "dict.SRC.json",
    "dict.TGT.json",
    "generation_config.json",
    "model.SRC",
    "model.TGT",
    "model.safetensors",
    "modeling_indictrans.py",
    "special_tokens_map.json",
    "tokenization_indictrans.py",
    "tokenizer_config.json",
]


def main() -> None:
    for model_id, revision in MODELS.items():
        print(f"Downloading {model_id}...")
        snapshot_download(
            repo_id=model_id,
            revision=revision,
            allow_patterns=REQUIRED_FILES,
            token=True,
        )
    print("Both models are ready for offline use.")


if __name__ == "__main__":
    main()
