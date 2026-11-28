from __future__ import annotations

from indicnlp.normalize.indic_normalize import IndicNormalizerFactory
from indicnlp.tokenize import indic_detokenize, indic_tokenize
from indicnlp.transliterate.unicode_transliterate import UnicodeIndicTransliterator
from sacremoses import MosesDetokenizer, MosesPunctNormalizer, MosesTokenizer

LANGUAGE_ISO_CODES = {
    "eng_Latn": "en",
    "hin_Deva": "hi",
    "guj_Gujr": "gu",
}


class IndicProcessor:
    def __init__(self) -> None:
        self.normalizers = {
            code: IndicNormalizerFactory().get_normalizer(iso_code)
            for code, iso_code in LANGUAGE_ISO_CODES.items()
            if code != "eng_Latn"
        }
        self.english_normalizer = MosesPunctNormalizer()
        self.english_tokenizer = MosesTokenizer(lang="en")
        self.english_detokenizer = MosesDetokenizer(lang="en")
        self.transliterator = UnicodeIndicTransliterator()

    def preprocess_batch(
        self,
        sentences: list[str],
        src_lang: str,
        tgt_lang: str,
        visualize: bool = False,
    ) -> list[str]:
        if src_lang not in LANGUAGE_ISO_CODES or tgt_lang not in LANGUAGE_ISO_CODES:
            raise ValueError("Unsupported IndicTrans language.")

        iso_code = LANGUAGE_ISO_CODES[src_lang]
        processed = []
        for sentence in sentences:
            sentence = " ".join(sentence.replace("\r", " ").split())
            if src_lang == "eng_Latn":
                normalized = self.english_normalizer.normalize(sentence)
                tokens = self.english_tokenizer.tokenize(normalized, escape=False)
                source_text = " ".join(tokens)
            else:
                normalized = self.normalizers[src_lang].normalize(sentence)
                tokens = indic_tokenize.trivial_tokenize(normalized, iso_code)
                source_text = " ".join(tokens)
                source_text = self.transliterator.transliterate(
                    source_text, iso_code, "hi"
                ).replace(" ् ", "्")

            processed.append(f"{src_lang} {tgt_lang} {source_text.strip()}")

        return processed

    def postprocess_batch(self, sentences: list[str], lang: str) -> list[str]:
        if lang not in LANGUAGE_ISO_CODES:
            raise ValueError("Unsupported IndicTrans language.")

        iso_code = LANGUAGE_ISO_CODES[lang]
        results = []
        for sentence in sentences:
            if lang == "eng_Latn":
                results.append(self.english_detokenizer.detokenize(sentence.split()))
            else:
                translated = self.transliterator.transliterate(sentence, "hi", iso_code)
                results.append(indic_detokenize.trivial_detokenize(translated, iso_code))
        return results
