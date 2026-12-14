<?php
declare(strict_types=1);

const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const SHEETS_SCOPE = 'https://www.googleapis.com/auth/spreadsheets';

function bacaJson(string $path): array
{
    $input = @file_get_contents($path);
    if ($input === false) {
        throw new RuntimeException('Berkas ' . basename($path) . ' belum tersedia atau tidak bisa dibaca.');
    }
    $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $input), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException(basename($path) . ' harus berupa JSON object.');
    }
    return $data;
}

function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function pernyataanGoogle(array $credentials, int $now): string
{
    $email = $credentials['client_email'] ?? '';
    $keyId = $credentials['private_key_id'] ?? '';
    if (($credentials['type'] ?? '') !== 'service_account'
        || ($credentials['token_uri'] ?? '') !== GOOGLE_TOKEN_URL
        || !is_string($email) || !str_ends_with($email, '.iam.gserviceaccount.com')
        || !is_string($keyId) || !is_string($credentials['private_key'] ?? null)) {
        throw new RuntimeException('service-account.json bukan kredensial service account Google yang didukung.');
    }
    $private = @openssl_pkey_get_private($credentials['private_key']);
    $info = $private ? openssl_pkey_get_details($private) : false;
    if (!$info || $info['type'] !== OPENSSL_KEYTYPE_RSA || $info['bits'] < 2048) {
        throw new RuntimeException('Kunci privat service account tidak valid.');
    }
    $header = b64url(json_encode(['alg'=>'RS256','typ'=>'JWT','kid'=>$keyId], JSON_THROW_ON_ERROR));
    $claims = b64url(json_encode([
        'iss'=>$email, 'scope'=>SHEETS_SCOPE, 'aud'=>GOOGLE_TOKEN_URL, 'iat'=>$now-5, 'exp'=>$now+300,
    ], JSON_THROW_ON_ERROR));
    $jwt = "$header.$claims";
    if (!openssl_sign($jwt, $signature, $private, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Gagal menandatangani permintaan OAuth.');
    }
    return $jwt . '.' . b64url($signature);
}

function requestGoogle(string $url, string $label, array $headers, ?string $body = null, ?string $caFile = null): array
{
    $curl = curl_init($url);
    $options = [
        CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 22,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_RETURNTRANSFER => true,
    ];
    if ($caFile !== null) {
        $options[CURLOPT_CAINFO] = $caFile;
    } elseif (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
    }
    if ($body !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($curl, $options);
    $output = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_errno($curl);
    curl_close($curl);
    if ($output === false || $status < 200 || $status >= 300) {
        $hint = match ($status) {
            400 => ' Periksa waktu VPS, kredensial Google, atau struktur tab yang dituju.',
            401 => ' Periksa apakah kunci service account masih aktif.',
            403, 404 => ' Periksa aktivasi Sheets API, ID file, dan akses service account.',
            429, 500, 502, 503 => ' Percobaan berikutnya mengikuti jadwal.',
            default => $error === 60 ? ' Periksa sertifikat tepercaya Windows atau setel ca_file di config.json.' : '',
        };
        throw new RuntimeException("$label gagal (HTTP $status, cURL $error).$hint");
    }
    $parsed = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($parsed)) {
        throw new RuntimeException("$label menghasilkan respons tidak valid.");
    }
    return $parsed;
}

final class GoogleSheets
{
    private string $url;
    private array $headers;

    public function __construct(string $spreadsheet, array $credentials, private ?string $caFile)
    {
        if (!preg_match('/^[A-Za-z0-9_-]{30,100}$/D', $spreadsheet)) {
            throw new RuntimeException('Masukkan spreadsheet_id Google yang valid.');
        }
        $this->url = 'https://sheets.googleapis.com/v4/spreadsheets/' . $spreadsheet;
        $token = requestGoogle(GOOGLE_TOKEN_URL, 'Login Google', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query([
                'grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'=>pernyataanGoogle($credentials, time()),
            ]), $this->caFile);
        $accessToken = $token['access_token'] ?? '';
        if (!is_string($accessToken) || !preg_match('/^[A-Za-z0-9_.~+\/=\-]+$/D', $accessToken)) {
            throw new RuntimeException('Google tidak mengembalikan token yang valid.');
        }
        $this->headers = ['Authorization: Bearer ' . $accessToken, 'Accept: application/json', 'Content-Type: application/json'];
    }

    public function metadata(): array
    {
        $fields = 'spreadsheetId,properties(title),sheets(properties(sheetId,title,gridProperties(rowCount,columnCount,frozenRowCount)))';
        return requestGoogle($this->url . '?' . http_build_query(['fields'=>$fields]),
            'Pembacaan metadata spreadsheet', $this->headers, null, $this->caFile);
    }

    public function nilai(array $ranges): array
    {
        $parts = ['valueRenderOption=UNFORMATTED_VALUE'];
        foreach ($ranges as $tab => $range) {
            $a1 = "'" . str_replace("'", "''", $tab) . "'!" . $range;
            $parts[] = 'ranges=' . rawurlencode($a1);
        }
        $result = requestGoogle($this->url . '/values:batchGet?' . implode('&', $parts),
            'Pembacaan laporan terdahulu', $this->headers, null, $this->caFile);
        $values = $result['valueRanges'] ?? [];
        if (count($values) !== count($ranges)) {
            throw new RuntimeException('Google tidak mengembalikan semua rentang yang diperiksa.');
        }
        $out = [];
        foreach (array_keys($ranges) as $i => $tab) {
            $out[$tab] = $values[$i]['values'] ?? [];
        }
        return $out;
    }

    public function tulis(array $requests): void
    {
        $body = json_encode(['requests'=>$requests], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $result = requestGoogle($this->url . ':batchUpdate', 'Pembaruan spreadsheet', $this->headers, $body, $this->caFile);
        if (count($result['replies'] ?? []) !== count($requests)) {
            throw new RuntimeException('Jumlah hasil pembaruan Google berbeda. Periksa spreadsheet.');
        }
    }
}
