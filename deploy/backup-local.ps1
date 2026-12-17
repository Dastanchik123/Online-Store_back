# Ежедневный бэкап: база PostgreSQL (pg_dump, формат custom, уже сжат) + загруженные
# файлы (storage/app). Папка копий по умолчанию D:\Магазин проект 2\backups.
#
# Хранение: все копии за 14 дней + воскресные копии за 8 недель.
# Запуск вручную:  powershell -ExecutionPolicy Bypass -File backup-local.ps1
# Восстановление: см. docs/BACKUP_RESTORE.md, раздел «Локальный бэкап».
param(
    [string]$BackupDir = "D:\Магазин проект 2\backups",
    [string]$PgBin     = "C:\OSPanel\modules\database\PostgreSQL-14-Win10\bin",
    [int]$KeepDays     = 14,
    [int]$KeepSundayDays = 56,
    # Копия в Google Диск: папка Google Drive для компьютера. Пусто — ищем сами
    # (G:\Мой диск, G:\My Drive и т.п.); не нашли — пропускаем без ошибки.
    [string]$CloudDir  = "",
    [int]$CloudKeepDays = 14,
    # Шифрование копий перед выгрузкой в облако (gpg из Git for Windows, AES256).
    # Пароль лежит в файле рядом со скриптом. Нет файла/gpg - в облако НЕ грузим.
    [string]$GpgExe    = "C:\Program Files\Git\usr\bin\gpg.exe",
    [string]$PassFile  = (Join-Path $PSScriptRoot "backup-password.txt")
)

$ErrorActionPreference = "Stop"
$backRoot = Split-Path -Parent $PSScriptRoot          # ...\Online-Store_back
$envFile  = Join-Path $backRoot ".env"
$stamp    = Get-Date -Format "yyyy-MM-dd_HHmm"
$log      = Join-Path $BackupDir "backup.log"

New-Item -ItemType Directory -Force -Path $BackupDir | Out-Null

function Write-Log([string]$msg) {
    "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $msg" | Add-Content -Path $log -Encoding UTF8
}

try {
    # Параметры БД читаем из .env, пароль в логи не пишем
    $cfg = @{}
    Get-Content $envFile -Encoding UTF8 | ForEach-Object {
        if ($_ -match '^\s*(DB_[A-Z]+)\s*=\s*(.*?)\s*$') { $cfg[$Matches[1]] = $Matches[2].Trim('"').Trim("'") }
    }
    if ($cfg.DB_CONNECTION -ne "pgsql") { throw "DB_CONNECTION=$($cfg.DB_CONNECTION), ожидается pgsql" }

    $env:PGPASSWORD = $cfg.DB_PASSWORD
    $dump = Join-Path $BackupDir "db_$stamp.dump"

    & "$PgBin\pg_dump.exe" -h $cfg.DB_HOST -p $cfg.DB_PORT -U $cfg.DB_USERNAME `
        -Fc --no-owner -f $dump $cfg.DB_DATABASE
    if ($LASTEXITCODE -ne 0) { throw "pg_dump завершился с кодом $LASTEXITCODE" }

    # Проверка, что дамп читается
    & "$PgBin\pg_restore.exe" --list $dump | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "pg_restore --list не смог прочитать $dump" }

    # Загруженные файлы (фото товаров и т.п.)
    $files   = Join-Path $backRoot "storage\app"
    $zipPath = Join-Path $BackupDir "files_$stamp.zip"
    if (Test-Path $files) {
        Compress-Archive -Path (Join-Path $files "*") -DestinationPath $zipPath -CompressionLevel Optimal
    }

    # Статичные картинки сайта (public/*). public/storage - ярлык на storage/app/public,
    # _nuxt и vendor - сборка, их не берём.
    $pubZip = Join-Path $BackupDir "public_$stamp.zip"
    $pubDirs = @("about","blog","catalog","contacts","icons","product") |
        ForEach-Object { Join-Path $backRoot "public\$_" } | Where-Object { Test-Path $_ }
    if ($pubDirs) { Compress-Archive -Path $pubDirs -DestinationPath $pubZip -CompressionLevel Optimal }

    # Очистка старых копий
    Get-ChildItem $BackupDir -File | Where-Object { $_.Name -match '^(db|files|public)_\d{4}-\d{2}-\d{2}_\d{4}\.(dump|zip)$' } | ForEach-Object {
        $age = (Get-Date) - $_.LastWriteTime
        $limit = if ($_.LastWriteTime.DayOfWeek -eq 'Sunday') { $KeepSundayDays } else { $KeepDays }
        if ($age.TotalDays -gt $limit) { Remove-Item $_.FullName -Force }
    }

    # Копия в Google Диск (клиент Google Drive сам выгрузит файлы в облако)
    $cloudNote = "cloud=нет"
    if (-not $CloudDir) {
        foreach ($d in (Get-PSDrive -PSProvider FileSystem).Root) {
            foreach ($n in @("Мой диск", "My Drive")) {
                $c = Join-Path $d $n
                if (Test-Path $c) { $CloudDir = Join-Path $c "Kurulush-backups"; break }
            }
            if ($CloudDir) { break }
        }
    }
    if ($CloudDir) {
        try {
            if (-not (Test-Path $GpgExe))   { throw "нет gpg: $GpgExe" }
            if (-not (Test-Path $PassFile)) { throw "нет файла пароля: $PassFile" }
            New-Item -ItemType Directory -Force -Path $CloudDir | Out-Null
            $env:GNUPGHOME = "/c/fc-temp/gnupg"
            New-Item -ItemType Directory -Force -Path "C:\fc-temp\gnupg" | Out-Null
            $ErrorActionPreference = "Continue"   # gpg пишет предупреждения в stderr
            foreach ($f in @($dump, $zipPath, $pubZip)) {
                if (-not (Test-Path $f)) { continue }
                $out = Join-Path $CloudDir ((Split-Path $f -Leaf) + ".gpg")
                & $GpgExe --batch --yes --pinentry-mode loopback --passphrase-file ($PassFile -replace '\\','/') `
                    --symmetric --cipher-algo AES256 -o $out $f 2>$null
                if ($LASTEXITCODE -ne 0) { Remove-Item $out -Force -ErrorAction SilentlyContinue; throw "gpg завершился с кодом $LASTEXITCODE на $(Split-Path $f -Leaf)" }
            }
            $ErrorActionPreference = "Stop"
            Get-ChildItem $CloudDir -File | Where-Object { $_.Name -match '^(db|files|public)_\d{4}-\d{2}-\d{2}_\d{4}\.(dump|zip)(\.gpg)?$' -and ((Get-Date) - $_.LastWriteTime).TotalDays -gt $CloudKeepDays } |
                Remove-Item -Force
            $cloudNote = "cloud=OK(шифр.)"
        } catch {
            $cloudNote = "cloud=ОШИБКА: $($_.Exception.Message)"
        }
    }

    $sizeDb = [math]::Round((Get-Item $dump).Length / 1MB, 2)
    $sizeZip = if (Test-Path $zipPath) { [math]::Round((Get-Item $zipPath).Length / 1MB, 2) } else { 0 }
    Write-Log "OK  db=$sizeDb МБ  files=$sizeZip МБ  $cloudNote  ($stamp)"
}
catch {
    Write-Log "ОШИБКА: $($_.Exception.Message)"
    exit 1
}
finally {
    Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue
}
