param(
    [ValidateSet('Menu', 'Validate', 'Status', 'Worker')]
    [string]$Action = 'Menu',
    [switch]$Once
)
$ErrorActionPreference = 'Stop'
$repo = Split-Path $PSScriptRoot -Parent
$settingsRoot = Join-Path $env:LOCALAPPDATA 'KuraStreamStation'
$settings = Get-Content (Join-Path $settingsRoot 'station.json') -Raw | ConvertFrom-Json
$php = $settings.php
$queueScript = Join-Path $repo 'php_backend/scripts/station_queue.php'
Set-Location $repo

function Invoke-Queue([string[]]$QueueArguments) {
    & $php -c (Join-Path $repo 'php.ini') $queueScript @QueueArguments
    if ($LASTEXITCODE -ne 0) { throw "La cola termino con codigo $LASTEXITCODE. Revisa el estado; no se confirma la entrega." }
}

function Start-Translator {
    try {
        $health = Invoke-RestMethod 'http://127.0.0.1:5031/health' -TimeoutSec 3
        if ($health.status -ne 'ready') { throw 'El modelo no esta listo.' }
        return
    } catch { }
    $python = Join-Path $repo '.tools/translator-venv/Scripts/python.exe'
    if (!(Test-Path $python)) { throw 'Falta instalar el traductor. Consulta processing/translator/README.md.' }
    $server = Join-Path $repo 'processing/translator/server.py'
    $stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
    Start-Process -FilePath $python -ArgumentList @(('"{0}"' -f $server), '--port', '5031') -WorkingDirectory $repo -WindowStyle Hidden -RedirectStandardOutput (Join-Path $settings.logs "translator-$stamp.out.log") -RedirectStandardError (Join-Path $settings.logs "translator-$stamp.err.log") | Out-Null
    for ($attempt = 0; $attempt -lt 45; $attempt++) {
        Start-Sleep -Seconds 1
        try {
            $health = Invoke-RestMethod 'http://127.0.0.1:5031/health' -TimeoutSec 2
            if ($health.status -eq 'ready') { return }
        } catch { }
    }
    throw 'El traductor no inicio. Revisa los logs; no se procesaron trabajos.'
}

function Start-Worker([bool]$Single) {
    Start-Translator
    $arguments = @('work', '--queue', $settings.queue, '--station', $env:COMPUTERNAME,
        '--output', $settings.output, '--apply', '--delivery-config', $settings.deliveryConfig,
        '--retire-sources', '--cleanup-package', '--managed-input-root', $settings.input)
    if ($Single) { $arguments += '--once' } else { $arguments += '--watch' }
    Write-Host 'PC: procesa y traduce. Debian: verifica, almacena y publica.'
    Write-Host 'Los originales de Entrada y la copia preparada se retiran SOLO tras un recibo firmado valido.'
    Invoke-Queue $arguments
}

function New-FolderJob {
    Add-Type -AssemblyName System.Windows.Forms
    $dialog = New-Object System.Windows.Forms.FolderBrowserDialog
    $dialog.Description = 'Selecciona una carpeta de una serie dentro de Entrada'
    $dialog.SelectedPath = $settings.input
    if ($dialog.ShowDialog() -ne [System.Windows.Forms.DialogResult]::OK) { return }
    $folder = [IO.Path]::GetFullPath($dialog.SelectedPath)
    $inputRoot = [IO.Path]::GetFullPath($settings.input).TrimEnd('\') + '\'
    if (!$folder.StartsWith($inputRoot, [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Copia primero los archivos a una subcarpeta de Entrada. No se retiran archivos externos.'
    }
    $media = @(Get-ChildItem -LiteralPath $folder -File -Recurse | Where-Object { $_.Extension -match '^\.(mkv|mp4|avi|mov|webm|m4v|ts)$' } | Sort-Object FullName)
    if (!$media.Count) { throw 'No hay videos en la carpeta.' }
    $title = Read-Host "Titulo de la serie [$(Split-Path $folder -Leaf)]"
    if (!$title) { $title = Split-Path $folder -Leaf }
    $slug = (($title.Normalize([Text.NormalizationForm]::FormD) -replace '\p{Mn}', '').ToLowerInvariant() -replace '[^a-z0-9]+', '-').Trim('-')
    if (!$slug) { throw 'Escribe un titulo con letras o numeros.' }
    $showId = Read-Host "ID de serie (usa el existente si ya esta en la web) [$slug]"
    if (!$showId) { $showId = $slug }
    $seasonText = Read-Host 'Temporada si el nombre no incluye SxxExx [1]'
    $season = 1
    if ($seasonText) { $season = [int]$seasonText }
    $firstText = Read-Host 'Primer episodio si el nombre no incluye SxxExx [1]'
    $next = 1
    if ($firstText) { $next = [int]$firstText }
    $episodes = @()
    foreach ($file in $media) {
        $episodeSeason = $season
        $episodeNumber = $next
        if ($file.BaseName -match '(?i)S(\d{1,3})E(\d{1,4})') {
            $episodeSeason = [int]$Matches[1]
            $episodeNumber = [int]$Matches[2]
        }
        $episodes += @{ season_number = $episodeSeason; episode_number = $episodeNumber; title = $file.BaseName; source_file = $file.FullName }
        $next++
    }
    $packageId = 'pc_' + (Get-Date -Format 'yyyyMMdd_HHmmss') + '_' + [Guid]::NewGuid().ToString('N').Substring(0, 8)
    $job = @{ package_id = $packageId; show = @{ id = $showId; title = $title; media_type = 'anime' }; episodes = $episodes }
    $assets = @{}
    foreach ($asset in @('poster', 'backdrop')) {
        $image = Get-ChildItem -LiteralPath $folder -File | Where-Object { $_.BaseName -eq $asset -and $_.Extension -match '^\.(jpg|jpeg|png|webp)$' } | Select-Object -First 1
        if ($image) { $assets[$asset] = $image.FullName }
    }
    if ($assets.Count) { $job.assets = $assets }
    $jobPath = Join-Path $settings.jobs "$packageId.json"
    [IO.File]::WriteAllText($jobPath, ($job | ConvertTo-Json -Depth 10), [Text.UTF8Encoding]::new($false))
    Invoke-Queue @('enqueue', '--job', $jobPath, '--queue', $settings.queue)
    Start-Worker $true
}

$secure = (Get-Content (Join-Path $settingsRoot 'delivery-secret.dpapi') -Raw).Trim() | ConvertTo-SecureString
$pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
$previousSecret = $env:KURA_DELIVERY_SECRET
$previousTranslator = $env:SUBTITLE_TRANSLATE_URL
$previousMediaProcessing = $env:KURA_ALLOW_MEDIA_PROCESSING
try {
    $env:KURA_DELIVERY_SECRET = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
    $env:SUBTITLE_TRANSLATE_URL = 'http://127.0.0.1:5031/translate'
    $env:KURA_ALLOW_MEDIA_PROCESSING = '1'
    switch ($Action) {
        'Validate' {
            if (!(Test-Path $php)) { throw 'PHP no esta disponible.' }
            $delivery = Get-Content $settings.deliveryConfig -Raw | ConvertFrom-Json
            & ssh -F $delivery.ssh_config_file -i $delivery.id_file -o "UserKnownHostsFile=$($delivery.known_hosts_file)" -p $delivery.port $delivery.user_host '/usr/local/libexec/kurastream-php /srv/kurastream/current/php_backend/scripts/import_media_package.php --help'
            if ($LASTEXITCODE -ne 0) { throw 'Fallo la conexion SSH con clave y host fijado.' }
            Invoke-RestMethod "$($settings.server)/api/health" -TimeoutSec 15 | ConvertTo-Json
            Start-Translator
            Write-Host 'ESTACION VALIDADA: PHP, SSH, receptor y traductor disponibles.'
        }
        'Status' { Invoke-Queue @('status', '--queue', $settings.queue) }
        'Worker' { Start-Worker ([bool]$Once) }
        'Menu' {
            do {
                Write-Host "`nKuraStream - Estacion de procesamiento"
                Write-Host '1. Abrir Entrada (una carpeta por serie, videos y subtitulos juntos)'
                Write-Host '2. Seleccionar carpeta, procesar y enviar a Debian'
                Write-Host '3. Procesar la cola continuamente (Ctrl+C para parar)'
                Write-Host '4. Ver estado de los trabajos'
                Write-Host '5. Abrir KuraStream en Debian'
                Write-Host '6. Abrir la guia'
                Write-Host '7. Reintentar un trabajo fallido o bloqueado'
                Write-Host '0. Salir'
                $choice = Read-Host 'Opcion'
                try {
                    switch ($choice) {
                        '1' { Start-Process explorer.exe -ArgumentList $settings.input }
                        '2' { New-FolderJob }
                        '3' { Start-Worker $false }
                        '4' { Invoke-Queue @('status', '--queue', $settings.queue) }
                        '5' { Start-Process $settings.server }
                        '6' { Start-Process notepad.exe -ArgumentList ('"' + (Join-Path $repo 'docs/ESTACION_INSTALADA.md') + '"') }
                        '7' {
                            $jobId = Read-Host 'ID del trabajo a reintentar'
                            Invoke-Queue @('retry', '--queue', $settings.queue, '--job-id', $jobId)
                        }
                    }
                } catch { Write-Host $_.Exception.Message -ForegroundColor Red }
            } while ($choice -ne '0')
        }
    }
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
    $env:KURA_DELIVERY_SECRET = $previousSecret
    $env:SUBTITLE_TRANSLATE_URL = $previousTranslator
    $env:KURA_ALLOW_MEDIA_PROCESSING = $previousMediaProcessing
}
