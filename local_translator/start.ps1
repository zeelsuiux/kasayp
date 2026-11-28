$ErrorActionPreference = 'Stop'

$projectRoot = Split-Path -Parent $PSScriptRoot
$venvPython = Join-Path $projectRoot '.venv-translator\Scripts\python.exe'

if (-not (Test-Path $venvPython)) {
    throw 'Run local_translator\setup.ps1 first.'
}

Push-Location $projectRoot
try {
    & $venvPython -m local_translator.server
} finally {
    Pop-Location
}
