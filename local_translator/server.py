from __future__ import annotations

import json
import gc
import re
import sys
import threading
from collections import OrderedDict
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any

HOST = "127.0.0.1"
PORT = 8765
MAX_REQUEST_BYTES = 65_536
MAX_TEXTS = 32
MAX_TEXT_LENGTH = 400
MAX_CACHE_ENTRIES = 2048

LANGUAGE_CODES = {
    "en": "eng_Latn",
    "hi": "hin_Deva",
    "gu": "guj_Gujr",
}
MODEL_CONFIG = {
    "en_to_indic": (
        "ai4bharat/indictrans2-en-indic-dist-200M",
        "2cfd0a20057756d756bf3e53528f492afc52f91a",
    ),
    "indic_to_en": (
        "ai4bharat/indictrans2-indic-en-dist-200M",
        "d66a2122ad6d28184f3dc3797b652bd80ae3f65f",
    ),
}

_GUJARATI = re.compile(r"[\u0A80-\u0AFF]")
_HINDI = re.compile(r"[\u0900-\u097F]")
_LATIN = re.compile(r"[A-Za-z]")
_SLASH_PAIR = re.compile(r"^\s*(.*?)\s*/\s*(.*?)\s*$")
_PAREN_PAIR = re.compile(r"^\s*(.*?)\s*\(([^()]*)\)\s*$")


class RequestError(ValueError):
    pass


class ModelAccessError(RuntimeError):
    pass


def detect_source_language(text: str) -> str:
    if _GUJARATI.search(text):
        return LANGUAGE_CODES["gu"]
    if _HINDI.search(text):
        return LANGUAGE_CODES["hi"]
    return LANGUAGE_CODES["en"]


def select_language_variant(text: str, target: str) -> str:
    target_script = {
        "en": _LATIN,
        "hi": _HINDI,
        "gu": _GUJARATI,
    }[target]

    for pattern in (_SLASH_PAIR, _PAREN_PAIR):
        match = pattern.match(text)
        if not match:
            continue

        left, right = match.groups()
        left_has_target = bool(target_script.search(left))
        right_has_target = bool(target_script.search(right))
        if left_has_target != right_has_target:
            return left if left_has_target else right

        left_has_indic = bool(_GUJARATI.search(left) or _HINDI.search(left))
        right_has_indic = bool(_GUJARATI.search(right) or _HINDI.search(right))
        left_has_latin = bool(re.search(r"[A-Za-z]", left))
        right_has_latin = bool(re.search(r"[A-Za-z]", right))
        if target != "en" and left_has_indic != right_has_indic:
            return left if left_has_indic else right
        if target == "en" and left_has_latin != right_has_latin:
            return left if left_has_latin else right

    return text


def validate_request(data: Any) -> tuple[str, list[str]]:
    if not isinstance(data, dict):
        raise RequestError("The request must be a JSON object.")

    target = data.get("target_language")
    if not isinstance(target, str) or target not in LANGUAGE_CODES:
        raise RequestError("Choose English, Hindi, or Gujarati.")

    texts = data.get("texts")
    if not isinstance(texts, list) or not 1 <= len(texts) <= MAX_TEXTS:
        raise RequestError(f"Send between 1 and {MAX_TEXTS} interface labels.")

    for text in texts:
        if not isinstance(text, str) or not text.strip() or len(text) > MAX_TEXT_LENGTH:
            raise RequestError(f"Each label must be 1 to {MAX_TEXT_LENGTH} characters.")

    return target, texts


class LocalTranslator:
    def __init__(self) -> None:
        self.lock = threading.Lock()
        self.loaded_model_id: str | None = None
        self.model = None
        self.tokenizer = None
        self.processor = None
        self.cache: OrderedDict[tuple[str, str, str], str] = OrderedDict()

    def _load_model(self, direction: str) -> None:
        model_id, revision = MODEL_CONFIG[direction]
        if self.loaded_model_id == model_id:
            return

        self.model = None
        self.tokenizer = None
        self.processor = None
        self.loaded_model_id = None
        gc.collect()

        try:
            import torch
            from huggingface_hub.errors import (
                GatedRepoError,
                HfHubHTTPError,
                LocalEntryNotFoundError,
            )
            from transformers import AutoModelForSeq2SeqLM, AutoTokenizer
            from .processor import IndicProcessor
        except ImportError as error:
            raise ModelAccessError(
                "Translator dependencies are missing. Run local_translator/setup.ps1."
            ) from error

        torch.set_num_threads(2)
        try:
            self.tokenizer = AutoTokenizer.from_pretrained(
                model_id,
                revision=revision,
                trust_remote_code=True,
                use_fast=False,
                local_files_only=True,
            )
            self.model = AutoModelForSeq2SeqLM.from_pretrained(
                model_id,
                revision=revision,
                trust_remote_code=True,
                use_safetensors=True,
                local_files_only=True,
            ).to("cpu")
            self.model.eval()
            self.processor = IndicProcessor()
            self.loaded_model_id = model_id
        except LocalEntryNotFoundError as error:
            raise ModelAccessError(
                "Local model files are missing. Sign in to Hugging Face and run "
                "download_models.py before restarting this service."
            ) from error
        except GatedRepoError as error:
            raise ModelAccessError(
                "Hugging Face model access is blocked. Accept the model conditions, "
                "sign in locally with hf auth login, then run download_models.py."
            ) from error
        except HfHubHTTPError as error:
            raise ModelAccessError(
                "The local model is unavailable. Sign in to Hugging Face and run "
                "download_models.py before restarting this service."
            ) from error
        except (OSError, RuntimeError, ValueError) as error:
            raise ModelAccessError(
                "The local model could not be loaded. Check the setup and model files."
            ) from error

    def _run_model(self, direction: str, texts: list[str], source: str, target: str) -> list[str]:
        self._load_model(direction)
        processed = self.processor.preprocess_batch(
            texts,
            src_lang=source,
            tgt_lang=target,
            visualize=False,
        )
        inputs = self.tokenizer(
            processed,
            padding="longest",
            truncation=True,
            max_length=256,
            return_tensors="pt",
        )

        import torch

        with torch.inference_mode():
            generated = self.model.generate(
                **inputs,
                num_beams=4,
                num_return_sequences=1,
                max_length=256,
            )

        decoded = self.tokenizer.batch_decode(
            generated,
            skip_special_tokens=True,
            clean_up_tokenization_spaces=True,
        )
        translated = self.processor.postprocess_batch(decoded, lang=target)
        if len(translated) != len(texts):
            raise RuntimeError("The model returned an unexpected translation count.")
        if any(not isinstance(value, str) or not value.strip() for value in translated):
            raise RuntimeError("The model returned an empty translation.")
        return translated

    def _translate_uncached(self, texts: list[str], target: str) -> list[str]:
        target_code = LANGUAGE_CODES[target]
        texts = [select_language_variant(text, target) for text in texts]
        results = list(texts)
        groups: dict[str, list[int]] = {}

        for index, text in enumerate(texts):
            source_code = detect_source_language(text)
            if source_code != target_code:
                groups.setdefault(source_code, []).append(index)

        for source_code, indexes in groups.items():
            source_texts = [texts[index] for index in indexes]
            if source_code == LANGUAGE_CODES["en"]:
                translated = self._run_model(
                    "en_to_indic", source_texts, source_code, target_code
                )
            elif target_code == LANGUAGE_CODES["en"]:
                translated = self._run_model(
                    "indic_to_en", source_texts, source_code, target_code
                )
            else:
                english = self._run_model(
                    "indic_to_en",
                    source_texts,
                    source_code,
                    LANGUAGE_CODES["en"],
                )
                translated = self._run_model(
                    "en_to_indic",
                    english,
                    LANGUAGE_CODES["en"],
                    target_code,
                )

            if len(translated) != len(indexes):
                raise RuntimeError("The model returned an unexpected translation count.")
            for index, value in zip(indexes, translated):
                results[index] = value

        return results

    def translate(self, texts: list[str], target: str) -> list[str]:
        with self.lock:
            results: list[str | None] = [None] * len(texts)
            missing: dict[tuple[str, str], list[int]] = {}

            for index, text in enumerate(texts):
                selected_text = select_language_variant(text, target)
                key = (target, detect_source_language(selected_text), selected_text)
                cached = self.cache.get(key)
                if cached is not None:
                    self.cache.move_to_end(key)
                    results[index] = cached
                else:
                    missing.setdefault((key[1], selected_text), []).append(index)

            if missing:
                unique_texts = [key[1] for key in missing]
                translated = self._translate_uncached(unique_texts, target)
                if len(translated) != len(missing):
                    raise RuntimeError("The translator returned an unexpected translation count.")
                for (source_code, text), value in zip(missing, translated):
                    key = (target, source_code, text)
                    self.cache[key] = value
                    self.cache.move_to_end(key)
                    for index in missing[(source_code, text)]:
                        results[index] = value

                while len(self.cache) > MAX_CACHE_ENTRIES:
                    self.cache.popitem(last=False)

            if any(value is None for value in results):
                raise RuntimeError("The translator did not return every requested label.")
            return [value for value in results if value is not None]


translator = LocalTranslator()


class RequestHandler(BaseHTTPRequestHandler):
    server_version = "KasyapLocalTranslator/1.0"

    def log_message(self, format_string: str, *args: Any) -> None:
        print(f"{self.address_string()} - {format_string % args}", file=sys.stderr)

    def _send_json(self, status: int, data: dict[str, Any]) -> None:
        payload = json.dumps(data, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(payload)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(payload)

    def do_GET(self) -> None:
        if self.path != "/health":
            self._send_json(404, {"success": False, "error": "Not found."})
            return
        self._send_json(
            200,
            {
                "success": True,
                "service": "local",
                "loaded_model": translator.loaded_model_id,
            },
        )

    def do_POST(self) -> None:
        if self.path != "/translate":
            self._send_json(404, {"success": False, "error": "Not found."})
            return

        try:
            content_length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            self._send_json(400, {"success": False, "error": "Invalid request size."})
            return
        if content_length <= 0 or content_length > MAX_REQUEST_BYTES:
            self._send_json(413, {"success": False, "error": "Request is too large."})
            return

        try:
            data = json.loads(self.rfile.read(content_length).decode("utf-8"))
            target, texts = validate_request(data)
        except (UnicodeDecodeError, json.JSONDecodeError, RequestError) as error:
            self._send_json(400, {"success": False, "error": str(error)})
            return

        try:
            translated = translator.translate(texts, target)
        except ModelAccessError as error:
            self._send_json(503, {"success": False, "error": str(error)})
            return
        except (RuntimeError, ValueError, OSError) as error:
            print(f"Translation failed: {type(error).__name__}: {error}", file=sys.stderr)
            self._send_json(
                500,
                {
                    "success": False,
                    "error": "Local translation failed. Check the service console.",
                },
            )
            return

        self._send_json(200, {"success": True, "translations": translated})


def main() -> None:
    server = ThreadingHTTPServer((HOST, PORT), RequestHandler)
    print(f"Local translator listening on http://{HOST}:{PORT}", file=sys.stderr)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
