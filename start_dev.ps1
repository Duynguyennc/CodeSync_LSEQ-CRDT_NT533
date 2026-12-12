# Script khoi dong nhanh moi truong Dev cho CodeSync (IS207 + NT533)
# Tu dong do PHP (PATH / XAMPP / WAMP / Laragon) va cai dat thu vien Node.js neu thieu.
$ErrorActionPreference = "Stop"

$projectRoot = Split-Path -Parent $MyInvocation.MyCommand.Path

function Resolve-PhpExecutable {
    $cmd = Get-Command "php" -ErrorAction SilentlyContinue
    if ($cmd -and (Test-Path $cmd.Source)) {
        return $cmd.Source
    }

    $xamppPhp = "C:\xampp\php\php.exe"
    if (Test-Path $xamppPhp) {
        return $xamppPhp
    }

    $wampDirs = Get-ChildItem -Path "C:\wamp64\bin\php\php*" -Directory -ErrorAction SilentlyContinue | Sort-Object Name -Descending
    foreach ($dir in $wampDirs) {
        $candidate = Join-Path $dir.FullName "php.exe"
        if (Test-Path $candidate) {
            return $candidate
        }
    }

    $laragonDirs = Get-ChildItem -Path "C:\laragon\bin\php\php*" -Directory -ErrorAction SilentlyContinue | Sort-Object Name -Descending
    foreach ($dir in $laragonDirs) {
        $candidate = Join-Path $dir.FullName "php.exe"
        if (Test-Path $candidate) {
            return $candidate
        }
    }

    return $null
}

$phpExe = Resolve-PhpExecutable
if (-not $phpExe) {
    Write-Host "[LOI] Khong tim thay php.exe trong PATH, XAMPP, WAMP hoac Laragon." -ForegroundColor Red
    Write-Host "Vui long cai dat XAMPP/WampServer/Laragon hoac them PHP vao PATH roi thu lai." -ForegroundColor Yellow
    exit 1
}

$nodeCmd = Get-Command "node" -ErrorAction SilentlyContinue
if (-not $nodeCmd) {
    Write-Host "[LOI] Khong tim thay Node.js (node). Vui long cai dat Node.js LTS roi thu lai." -ForegroundColor Red
    exit 1
}

$relayDir = Join-Path $projectRoot "realtime-relay"
$nodeModulesDir = Join-Path $relayDir "node_modules"
if (-not (Test-Path $nodeModulesDir)) {
    Write-Host "[Setup] Chua co node_modules trong realtime-relay/. Dang chay npm install..." -ForegroundColor Yellow
    Push-Location $relayDir
    try {
        & npm.cmd install --no-audit --no-fund
        if ($LASTEXITCODE -ne 0) {
            throw "npm install that bai voi ma loi $LASTEXITCODE"
        }
    } finally {
        Pop-Location
    }
}

Write-Host "================================================================" -ForegroundColor Cyan
Write-Host "  KHOI DONG CODESYNC (PHP MVC + NODE.JS WEBSOCKET RELAY)" -ForegroundColor Cyan
Write-Host "================================================================" -ForegroundColor Cyan
Write-Host "  PHP Executable: $phpExe" -ForegroundColor Gray

# 1. Khoi dong Node.js WebSocket Relay tren cong 8765
$relayProc = Start-Process -FilePath "node" -ArgumentList "server.js" -WorkingDirectory $relayDir -PassThru -NoNewWindow

# 2. Khoi dong PHP Built-in Server tren tat ca giao dien mang (0.0.0.0:8000) de may khac trong LAN/Wi-Fi truy cap duoc
$phpArgs = @("-S", "0.0.0.0:8000", "-t", (Join-Path $projectRoot "public"), (Join-Path $projectRoot "public\router.php"))
$phpProc = Start-Process -FilePath $phpExe -ArgumentList $phpArgs -WorkingDirectory $projectRoot -PassThru -NoNewWindow

Start-Sleep -Seconds 1
$lanIps = Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue |
    Where-Object { $_.IPAddress -notmatch '^127\.|^169\.254\.' -and $_.InterfaceAlias -notmatch 'Loopback|vEthernet' } |
    Select-Object -ExpandProperty IPAddress -Unique

Write-Host ""
Write-Host "  -> Web App (Local)   : http://127.0.0.1:8000" -ForegroundColor Green
foreach ($ip in $lanIps) {
    Write-Host "  -> Web App (LAN/WiFi): http://${ip}:8000" -ForegroundColor Green
}
Write-Host "  -> WebSocket Relay   : ws://0.0.0.0:8765/ws  (Health: http://127.0.0.1:8765/health)" -ForegroundColor Green
Write-Host ""
Write-Host "  Tai khoan demo (mat khau chung: 123456):" -ForegroundColor Yellow
Write-Host "    * Admin : admin@codesync.uit.edu.vn"
Write-Host "    * User 1: duynd@codesync.uit.edu.vn"
Write-Host "    * User 2: duydnt@codesync.uit.edu.vn"
Write-Host ""
Write-Host "  Luu y 1: Dam bao MySQL (XAMPP/WAMP/Laragon) dang chay va da chay 'php database/setup_db.php'." -ForegroundColor Gray
Write-Host "  Luu y 2: Neu may khac trong mang Wi-Fi khong vao duoc, hay cho phep Windows Firewall mo cong 8000 va 8765 (Private/Public)." -ForegroundColor Gray
Write-Host "  Nhan Ctrl + C hoac dong cua so nay de dung ca 2 server." -ForegroundColor Gray
Write-Host ""

try {
    while (-not $phpProc.HasExited -and -not $relayProc.HasExited) {
        Start-Sleep -Seconds 1
    }
} finally {
    if (-not $phpProc.HasExited) { Stop-Process -Id $phpProc.Id -Force -ErrorAction SilentlyContinue }
    if (-not $relayProc.HasExited) { Stop-Process -Id $relayProc.Id -Force -ErrorAction SilentlyContinue }
    Write-Host "`n[CodeSync] Da dung tat ca server." -ForegroundColor Yellow
}
