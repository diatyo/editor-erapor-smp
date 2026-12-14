<?php
declare(strict_types=1);

namespace EraporAktivitas;

use Config\Database;
use Config\Services;

const MONITOR = 'pantau_aktivitas_pengguna';
const REPORT = 'pantau_aktivitas_pengguna/data';
const HEARTBEAT = 'pantau_aktivitas_pengguna/aktif';
const TOKEN_KEY = 'erapor_aktivitas_token';
const ACTIVE_WINDOW_SECONDS = 60;

function registerRoutes(): void
{
    $routes = service('routes');
    $routes->get(MONITOR, static fn () => monitor());
    $routes->get(REPORT, static fn () => report());
    $routes->post(HEARTBEAT, static fn () => heartbeat());
}

function context(): ?array
{
    // Only load an existing browser session.
    if (! isset($_COOKIE[config('Session')->cookieName])) {
        return null;
    }
    $session = session();
    $account = $session->get('sesrsmp26_id');
    $school = $session->get('sesrsmp26_idsekolah');
    $role = $session->get('sesrsmp26_level');
    $uuid = '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i';
    if (! $session->get('isLoggedIn') || ! is_string($account) || ! is_string($school)
        || ! preg_match($uuid, $account) || ! preg_match($uuid, $school)
        || ! in_array($role, ['Admin', 'Guru'], true)) {
        return null;
    }
    return [$school, $account, $role];
}

function db(): \PgSql\Connection
{
    $db = Database::connect();
    $db->initialize();
    return $db->connID;
}

function query(\PgSql\Connection $db, string $sql, array $params = []): \PgSql\Result
{
    $result = @pg_query_params($db, $sql, $params);
    if ($result === false) {
        throw new \RuntimeException('Kueri pemantauan aktivitas gagal.');
    }
    return $result;
}

function recordPage(\PgSql\Connection $db, string $school, string $account, string $page): void
{
    query($db, <<<'SQL'
        INSERT INTO public.erapor_aktivitas_pengguna AS activity
            (sekolah_id, akun_id, halaman_terakhir, waktu_halaman)
        SELECT $1::uuid, id, $3, statement_timestamp()
        FROM public.user_login
        WHERE id = $2::uuid AND level = 'Guru' AND is_active = 1
        ON CONFLICT (sekolah_id, akun_id) DO UPDATE
        SET halaman_terakhir = EXCLUDED.halaman_terakhir, waktu_halaman = EXCLUDED.waktu_halaman
        WHERE activity.waktu_halaman IS NULL OR activity.waktu_halaman <= EXCLUDED.waktu_halaman
        SQL, [$school, $account, $page]);
}

function recordHeartbeat(\PgSql\Connection $db, string $school, string $account): bool
{
    return pg_affected_rows(query($db, <<<'SQL'
        INSERT INTO public.erapor_aktivitas_pengguna AS activity (sekolah_id, akun_id, terakhir_aktif)
        SELECT $1::uuid, id, statement_timestamp()
        FROM public.user_login
        WHERE id = $2::uuid AND level = 'Guru' AND is_active = 1
        ON CONFLICT (sekolah_id, akun_id) DO UPDATE
        SET terakhir_aktif = GREATEST(activity.terakhir_aktif, EXCLUDED.terakhir_aktif)
        SQL, [$school, $account])) === 1;
}

function readActivity(\PgSql\Connection $db, string $school): array
{
    return pg_fetch_all(query($db, <<<'SQL'
        SELECT account.nama AS nama, activity.halaman_terakhir AS halaman,
            COALESCE(activity.terakhir_aktif > statement_timestamp() - make_interval(secs => $2::int), false)::int AS online,
            to_char(activity.terakhir_aktif AT TIME ZONE 'Asia/Jakarta', 'DD-MM-YYYY HH24:MI:SS') AS terakhir_aktif,
            to_char(activity.waktu_halaman AT TIME ZONE 'Asia/Jakarta', 'DD-MM-YYYY HH24:MI:SS') AS waktu_halaman
        FROM public.erapor_aktivitas_pengguna activity
        JOIN public.user_login account ON account.id = activity.akun_id
        WHERE activity.sekolah_id = $1::uuid AND account.level = 'Guru' AND account.is_active = 1
        ORDER BY online DESC, account.nama, account.id
        SQL, [$school, ACTIVE_WINDOW_SECONDS]));
}

function response(): \CodeIgniter\HTTP\ResponseInterface
{
    return Services::response()->setHeader('Cache-Control', 'private, no-store')
        ->setHeader('X-Content-Type-Options', 'nosniff');
}

function monitor(): \CodeIgniter\HTTP\ResponseInterface
{
    $response = response()->setHeader('X-Frame-Options', 'DENY');
    if ((context()[2] ?? null) !== 'Admin') {
        return $response->setStatusCode(403)->setBody('Masuk sebagai admin e-Rapor untuk memantau aktivitas.');
    }
    return $response->setContentType('text/html')->setBody(monitorHtml());
}

function report(): \CodeIgniter\HTTP\ResponseInterface
{
    $response = response();
    $context = context();
    if (($context[2] ?? null) !== 'Admin') {
        return $response->setStatusCode(403)->setJSON(['pesan' => 'Sesi admin berakhir. Masuk kembali ke e-Rapor.']);
    }
    try {
        $rows = readActivity(db(), $context[0]);
        foreach ($rows as &$row) {
            $row['online'] = (int) $row['online'] === 1;
        }
        unset($row);
        return $response->setJSON(['guru' => $rows]);
    } catch (\Throwable) {
        log_message('error', 'Pemantauan aktivitas: pembacaan database gagal.');
        return $response->setStatusCode(503)->setJSON(['pesan' => 'Data aktivitas belum dapat dimuat.']);
    }
}

function heartbeat(): \CodeIgniter\HTTP\ResponseInterface
{
    $response = response();
    $context = context();
    if (($context[2] ?? null) !== 'Guru') {
        return $response->setStatusCode(403);
    }
    $sessionToken = session()->get(TOKEN_KEY);
    if (! is_array($sessionToken) || ($sessionToken['context'] ?? null) !== $context
        || ! is_string($sessionToken['token'] ?? null)
        || ! hash_equals($sessionToken['token'], Services::request()->getHeaderLine('X-Erapor-Aktivitas'))) {
        return $response->setStatusCode(403);
    }
    try {
        return $response->setStatusCode(recordHeartbeat(db(), $context[0], $context[1]) ? 204 : 403);
    } catch (\Throwable) {
        log_message('error', 'Pemantauan aktivitas: sinyal aktif gagal disimpan.');
        return $response->setStatusCode(503);
    }
}

function pathUrl(string $route, bool $asset = false): string
{
    return (string) parse_url($asset ? base_url($route) : site_url($route), PHP_URL_PATH);
}

function html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function enhanceResponse(): void
{
    $request = Services::request();
    $response = Services::response();
    $destination = $request->getHeaderLine('Sec-Fetch-Dest');
    if (strtoupper($request->getMethod()) !== 'GET' || $request->isAJAX()
        || ($destination !== '' && $destination !== 'document')
        || $response->getStatusCode() !== 200
        || ! str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/html')) {
        return;
    }
    $body = $response->getBody();
    if (! is_string($body) || ($end = strripos($body, '</body>')) === false) {
        return;
    }
    $path = trim($request->getUri()->getRoutePath(), '/');
    $segments = explode('/', $path);
    $route = trim((string) (service('router')->getMatchedRoute()[0] ?? ''), '/');
    $staticParts = [];
    foreach (explode('/', $route) as $index => $part) {
        if (($segments[$index] ?? null) !== $part || ! preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $part)) {
            break;
        }
        $staticParts[] = $part;
    }
    if ($staticParts === [] || in_array($staticParts[0], ['login', 'logout', 'keluar', MONITOR], true)) {
        return;
    }
    try {
        $context = context();
        if (($context[2] ?? null) === 'Admin' && $path === 'data_pengguna') {
            $attributes = 'data-link="' . html(pathUrl(MONITOR)) . '"';
        } elseif (($context[2] ?? null) === 'Guru') {
            $ekskulV2 = $staticParts[0] === 'input_nilai_ekskul' && defined('ERAPOR_EKSKUL_MODE')
                && constant('ERAPOR_EKSKUL_MODE') === 'v2';
            $page = $ekskulV2 ? '/input_nilai_ekskul_v2' : '/' . implode('/', $staticParts);
            recordPage(db(), $context[0], $context[1], substr($page, 0, 160));
            $token = session()->get(TOKEN_KEY);
            if (! is_array($token) || ($token['context'] ?? null) !== $context || ! is_string($token['token'] ?? null)) {
                $token = ['context' => $context, 'token' => bin2hex(random_bytes(32))];
                session()->set(TOKEN_KEY, $token);
            }
            $attributes = 'data-heartbeat="' . html(pathUrl(HEARTBEAT)) . '" data-token="' . html($token['token']) . '"';
        } else {
            return;
        }
        $script = '<script src="' . html(pathUrl('assets/erapor-aktivitas.js', true)) . '" defer ' . $attributes . '></script>';
        $response->setHeader('Cache-Control', 'private, no-store');
        $response->removeHeader('Content-Length');
        $response->setBody(substr_replace($body, $script, $end, 0));
    } catch (\Throwable) {
        log_message('error', 'Pemantauan aktivitas: halaman e-Rapor gagal dicatat.');
    }
}

function monitorHtml(): string
{
    $css = html(pathUrl('assets/erapor-aktivitas.css', true));
    $js = html(pathUrl('assets/erapor-aktivitas.js', true));
    $back = html(pathUrl('data_pengguna'));
    $report = html(pathUrl(REPORT));
    return <<<HTML
        <!doctype html>
        <html lang="id">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Pantau Aktivitas Guru | e-Rapor SMP</title>
            <link rel="stylesheet" href="$css">
        </head>
        <body>
            <main>
                <a class="back" href="$back">← Data Pengguna</a>
                <h1>Pantau Aktivitas Guru</h1>
                <p>Guru tampil setelah membuka e-Rapor. Status Online berarti ada aktivitas dari tab e-Rapor yang terlihat dalam 60 detik terakhir.</p>
                <section aria-label="Daftar aktivitas guru">
                    <div class="toolbar">
                        <label>Cari nama guru <input id="ea-search" type="search" autocomplete="off"></label>
                        <label class="online-filter"><input id="ea-online" type="checkbox"> Online saja</label>
                        <p id="ea-status" role="status">Memuat aktivitas…</p>
                    </div>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th scope="col">Nama guru</th><th scope="col">Status</th><th scope="col">Halaman terakhir</th><th scope="col">Halaman dibuka (WIB)</th><th scope="col">Terakhir aktif (WIB)</th></tr></thead>
                            <tbody id="ea-rows"></tbody>
                        </table>
                    </div>
                </section>
            </main>
            <script src="$js" defer data-report="$report"></script>
        </body>
        </html>
        HTML;
}
