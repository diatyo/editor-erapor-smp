$ErrorActionPreference = 'Stop'
$port = 8765
$endpoint = "http://127.0.0.1:$port"
$editor = Join-Path $PSScriptRoot 'editor-erapor.exe'
if (-not (Test-Path -LiteralPath $editor -PathType Leaf)) {
    throw 'Gunakan ZIP Windows siap pakai yang berisi editor-erapor.exe.'
}

$tailscale = Get-Command tailscale.exe -ErrorAction SilentlyContinue
$client = if ($tailscale) { $tailscale.Source } else { Join-Path $env:ProgramFiles 'Tailscale\tailscale.exe' }
if (-not (Test-Path -LiteralPath $client -PathType Leaf)) {
    throw 'Tailscale belum terpasang di server.'
}
$node = & $client status --json | ConvertFrom-Json
if ($LASTEXITCODE -ne 0 -or $node.BackendState -ne 'Running') {
    throw 'Hubungkan Tailscale server ke jaringan privat terlebih dahulu.'
}
$name = ([string]$node.Self.DNSName).TrimEnd('.')
if ($name -notmatch '^[a-zA-Z0-9.-]+\.ts\.net$') {
    throw 'Nama perangkat Tailscale belum tersedia. Periksa pengaturan DNS jaringan Tailscale.'
}
$authority = '{0}:{1}' -f $name,$port
$existing = & $client serve status --json | ConvertFrom-Json
if ($LASTEXITCODE -ne 0) { throw 'Gagal memeriksa pengaturan Tailscale Serve.' }
if ($existing.AllowFunnel -and $existing.AllowFunnel.PSObject.Properties[$authority].Value) {
    throw "Port $port sudah memakai Tailscale Funnel. Matikan Funnel untuk port tersebut sebelum menjalankan editor."
}
$web = if ($existing.Web) { $existing.Web.PSObject.Properties[$authority].Value }
$handler = if ($web) { $web.Handlers.PSObject.Properties['/'].Value }
$tcp = if ($existing.TCP) { $existing.TCP.PSObject.Properties[[string]$port].Value }
if ($tcp -and ($handler.Proxy -ne $endpoint -or -not $tcp.HTTPS)) {
    throw "Port Tailscale $port sudah dipakai layanan lain."
}
if (-not $tcp) {
    & $client serve --bg "--https=$port" $endpoint
    if ($LASTEXITCODE -ne 0) {
        throw 'Tailscale Serve gagal diaktifkan. Jalankan sebagai administrator dan periksa permintaan aktivasi HTTPS.'
    }
}
& $editor --port $port --tailscale-host $authority
exit $LASTEXITCODE
