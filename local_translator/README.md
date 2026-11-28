# Local UI translation

The ERP uses AI4Bharat IndicTrans2 distilled models for offline English, Hindi, and Gujarati UI translation. The model license is MIT. The first download requires accepting the model conditions in Hugging Face for both repositories; no account password or token belongs in this project.

## One-time setup

1. Install Python 3.14.
2. In your Hugging Face account, accept the conditions for:
   - `ai4bharat/indictrans2-en-indic-dist-200M`
   - `ai4bharat/indictrans2-indic-en-dist-200M`
3. From the project root, run `.\local_translator\setup.ps1`.
4. Sign in locally: `.\.venv-translator\Scripts\hf.exe auth login`.
5. Download both model files: `.\.venv-translator\Scripts\python.exe .\local_translator\download_models.py`.

The download is about 2–3 GB. Hugging Face is used only to fetch the model files; page text is never sent there.

## Start the service

Keep `.\local_translator\start.ps1` running while using the ERP. It listens only on `127.0.0.1:8765`; translations are posted from the authenticated ERP to this local service. The browser translator reads labels, headings, buttons, and table headers, and skips table rows, form values, and marked data regions.

If the service is stopped, the UI shows an error notice and retains its original text. Restart the service and reload the page.
