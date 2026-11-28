$ErrorActionPreference = 'Stop'

$projectRoot = Split-Path -Parent $PSScriptRoot
$venvPython = Join-Path $projectRoot '.venv-translator\Scripts\python.exe'

if (-not (Test-Path $venvPython)) {
    py -3.14 -m venv (Join-Path $projectRoot '.venv-translator')
    if ($LASTEXITCODE -ne 0) {
        throw 'Python 3.14 is required. Install it, then run this script again.'
    }
}

& $venvPython -m pip install --upgrade pip
if ($LASTEXITCODE -ne 0) {
    throw 'Could not update pip in the local translator environment.'
}

& $venvPython -m pip install --index-url https://download.pytorch.org/whl/cpu torch==2.15.0+cpu
if ($LASTEXITCODE -ne 0) {
    throw 'Could not install the CPU-only PyTorch runtime.'
}

& $venvPython -m pip install -r (Join-Path $PSScriptRoot 'requirements.txt')
if ($LASTEXITCODE -ne 0) {
    throw 'Could not install local translator dependencies.'
}

Write-Host ''
Write-Host 'Dependencies installed. Next:'
Write-Host '1. Accept the model conditions for both AI4Bharat models in your Hugging Face account.'
Write-Host '2. Sign in locally with: .\.venv-translator\Scripts\hf.exe auth login'
Write-Host '3. Download the models: .\.venv-translator\Scripts\python.exe .\local_translator\download_models.py'
Write-Host '4. Start the local service: .\local_translator\start.ps1'
