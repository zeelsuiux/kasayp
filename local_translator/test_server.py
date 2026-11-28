import json
import unittest
import urllib.request
from http.server import ThreadingHTTPServer
from threading import Thread
from unittest.mock import Mock

from local_translator.server import (
    LANGUAGE_CODES,
    LocalTranslator,
    RequestHandler,
    RequestError,
    detect_source_language,
    select_language_variant,
    validate_request,
)


class TranslationRequestTests(unittest.TestCase):
    def test_detects_english_hindi_and_gujarati(self):
        self.assertEqual(detect_source_language("Search"), LANGUAGE_CODES["en"])
        self.assertEqual(detect_source_language("खोजें"), LANGUAGE_CODES["hi"])
        self.assertEqual(detect_source_language("શોધો"), LANGUAGE_CODES["gu"])

    def test_accepts_only_supported_target_languages(self):
        target, texts = validate_request(
            {"target_language": "hi", "texts": ["Search"]}
        )
        self.assertEqual(target, "hi")
        self.assertEqual(texts, ["Search"])

        with self.assertRaises(RequestError):
            validate_request({"target_language": "fr", "texts": ["Search"]})

    def test_selects_existing_language_from_paired_copy(self):
        self.assertEqual(select_language_variant("Language / ભાષા", "en"), "Language")
        self.assertEqual(select_language_variant("Language / ભાષા", "gu"), "ભાષા")
        self.assertEqual(select_language_variant("खोजें (Search)", "hi"), "खोजें")

    def test_rejects_empty_oversized_and_non_text_batches(self):
        with self.assertRaises(RequestError):
            validate_request({"target_language": "gu", "texts": []})
        with self.assertRaises(RequestError):
            validate_request({"target_language": "gu", "texts": ["x" * 401]})
        with self.assertRaises(RequestError):
            validate_request({"target_language": "gu", "texts": ["Search", 1]})

    def test_indic_to_indic_translation_uses_english_pivot(self):
        translator = LocalTranslator()
        translator._run_model = Mock(
            side_effect=[["Search"], ["खोजें"]]
        )

        result = translator._translate_uncached(["શોધો"], "hi")

        self.assertEqual(result, ["खोजें"])
        self.assertEqual(
            translator._run_model.call_args_list[0].args,
            ("indic_to_en", ["શોધો"], LANGUAGE_CODES["gu"], LANGUAGE_CODES["en"]),
        )
        self.assertEqual(
            translator._run_model.call_args_list[1].args,
            ("en_to_indic", ["Search"], LANGUAGE_CODES["en"], LANGUAGE_CODES["hi"]),
        )

    def test_translation_cache_reuses_static_labels(self):
        translator = LocalTranslator()
        translator._translate_uncached = Mock(return_value=["खोजें"])

        first = translator.translate(["Search", "Search"], "hi")
        second = translator.translate(["Search"], "hi")

        self.assertEqual(first, ["खोजें", "खोजें"])
        self.assertEqual(second, ["खोजें"])
        translator._translate_uncached.assert_called_once_with(["Search"], "hi")

    def test_translation_cache_uses_the_selected_language_variant(self):
        translator = LocalTranslator()
        translator._translate_uncached = Mock(return_value=["ભાષા"])

        first = translator.translate(["Language / ભાષા"], "gu")
        second = translator.translate(["ભાષા"], "gu")

        self.assertEqual(first, ["ભાષા"])
        self.assertEqual(second, ["ભાષા"])
        translator._translate_uncached.assert_called_once_with(["ભાષા"], "gu")

    def test_health_endpoint_reports_local_service_without_loading_models(self):
        server = ThreadingHTTPServer(("127.0.0.1", 0), RequestHandler)
        thread = Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            with urllib.request.urlopen(
                f"http://127.0.0.1:{server.server_port}/health", timeout=3
            ) as response:
                body = json.loads(response.read().decode("utf-8"))
            self.assertTrue(body["success"])
            self.assertEqual(body["service"], "local")
            self.assertIsNone(body["loaded_model"])
        finally:
            server.shutdown()
            server.server_close()
            thread.join(timeout=3)


if __name__ == "__main__":
    unittest.main()
