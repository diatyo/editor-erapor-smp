<?php
declare(strict_types=1);

namespace EraporPatch\BaseUrl;

use RuntimeException;
use Throwable;

const START = '// BEGIN ERAPOR BASE URL';
const END = '// END ERAPOR BASE URL';

function readUrl(string $input, string $scheme): array
{
    $url = parse_url(trim($input));
    if ($url === false || ($url['scheme'] ?? '') !== $scheme || ! isset($url['host'])
        || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
        throw new RuntimeException("Masukkan URL $scheme yang lengkap tanpa kredensial atau parameter.");
    }
    $host = strtolower($url['host']);
    if (($scheme === 'http' && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
        || ($scheme === 'https' && (! str_contains($host, '.') || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)))) {
        throw new RuntimeException('Gunakan alamat IPv4 untuk akses langsung dan nama domain untuk HTTPS.');
    }
    $path = rtrim($url['path'] ?? '', '/');
    if (! preg_match('~\A(?:/[a-zA-Z0-9_-]+)*\z~', $path)) {
        throw new RuntimeException('Path URL hanya boleh berupa folder dengan huruf, angka, garis bawah, atau tanda hubung.');
    }
    $default = $scheme === 'https' ? 443 : 80;
    $suffix = ! isset($url['port']) || $url['port'] === $default ? '' : ':' . $url['port'];
    return [$host, $suffix, $path, "$scheme://$host$suffix$path/"];
}

function patchConstants(string $text, array $origins, string $canonical): string
{
    $lineEnding = str_contains($text, "\r\n") ? "\r\n" : "\n";
    $pattern = '~^' . preg_quote(START, '~') . '\R.*?^' . preg_quote(END, '~') . '(?:\R|$)~ms';
    $original = preg_replace($pattern, '', $text, -1, $count);
    if ($original === null || $count > 1 || substr_count($text, START) !== $count || substr_count($text, END) !== $count) {
        throw new RuntimeException('Blok BASE di Constants.php tidak lengkap atau ganda.');
    }
    $anchor = '~^[ \t]*defined\([ \t]*[\'\"]BASE[\'\"][ \t]*\)[ \t]*\|\|[ \t]*define\([ \t]*[\'\"]BASE[\'\"][ \t]*,[^;\r\n]*\);[^\r\n]*~m';
    if (preg_match_all($anchor, $original, $matches, PREG_OFFSET_CAPTURE) !== 1) {
        throw new RuntimeException('Definisi BASE di Constants.php tidak sesuai dengan versi patch ini.');
    }
    $lines = [START, 'if (! defined(\'BASE\')) {', '    $eraporOrigins = ['];
    foreach ($origins as $host => $url) {
        $lines[] = '        ' . var_export($host, true) . ' => ' . var_export($url, true) . ',';
    }
    $lines[] = '    ];';
    $lines[] = '    $eraporHost = strtolower((string) ($_SERVER[\'HTTP_HOST\'] ?? \'\'));';
    $lines[] = '    define(\'BASE\', $eraporOrigins[$eraporHost] ?? ' . var_export($canonical, true) . ');';
    $lines[] = '    unset($eraporHost, $eraporOrigins);';
    $lines[] = '}';
    $lines[] = END;
    return substr_replace($original, implode($lineEnding, $lines) . $lineEnding, $matches[0][0][1], 0);
}

function readFile(string $path): string
{
    $data = @file_get_contents($path);
    if ($data === false) {
        throw new RuntimeException('Gagal membaca ' . basename($path) . '.');
    }
    return $data;
}

function writeFile(string $path, string $data): void
{
    if (file_put_contents($path, $data, LOCK_EX) !== strlen($data)) {
        throw new RuntimeException('Gagal menyimpan ' . basename($path) . '.');
    }
}

function apply(string $root, string $domainInput, string $ipInput): ?string
{
    [$domain, $domainPort, , $canonical] = readUrl($domainInput, 'https');
    [$ip, $ipPort, $ipPath, $direct] = readUrl($ipInput, 'http');
    $origins = [$domain . $domainPort => $canonical, $ip . $ipPort => $direct];
    foreach (['localhost', '127.0.0.1'] as $host) {
        $origins[$host . $ipPort] = "http://$host$ipPort$ipPath/";
    }

    $constants = $root . '/app/Config/Constants.php';
    $app = $root . '/app/Config/App.php';
    $env = $root . '/.env';
    $previous = [$constants => readFile($constants), $app => readFile($app)];
    $appLine = '~^([ \t]*public[ \t]+(?:string[ \t]+)?\$baseURL[ \t]*=[ \t]*)(?:BASE|\'[^\'\r\n]*\'|"[^"\r\n]*");~m';
    $appUpdated = preg_replace($appLine, '${1}BASE;', $previous[$app], -1, $count);
    if ($appUpdated === null || $count !== 1) {
        throw new RuntimeException('Pengaturan baseURL di App.php tidak sesuai dengan versi patch ini.');
    }
    $updated = [$constants => patchConstants($previous[$constants], $origins, $canonical), $app => $appUpdated];
    if (is_file($env)) {
        $previous[$env] = readFile($env);
        $envLine = '~^([ \t]*)((?:app[._]baseURL|Config\\\\App[._]baseURL)[ \t]*=[^\r\n]*)~m';
        $updated[$env] = preg_replace($envLine, '${1}# ${2}', $previous[$env]) ?? $previous[$env];
    }
    $changes = array_filter($updated, static fn (string $value, string $path) => $value !== $previous[$path], ARRAY_FILTER_USE_BOTH);
    if ($changes === []) {
        return null;
    }

    $backup = $root . '/writable/base-url-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    if (! mkdir($backup, 0700)) {
        throw new RuntimeException('Folder cadangan tidak bisa dibuat.');
    }
    $staged = [];
    $written = [];
    try {
        foreach ($changes as $path => $data) {
            writeFile($backup . '/' . basename($path), $previous[$path]);
            $temp = tempnam(dirname($path), 'base-');
            if ($temp === false) {
                throw new RuntimeException('File sementara tidak bisa dibuat.');
            }
            $staged[$path] = $temp;
            writeFile($temp, $data);
            if (str_ends_with($path, '.php')) {
                $process = proc_open([PHP_BINARY, '-l', $temp], [STDIN, ['pipe', 'w'], ['pipe', 'w']], $pipes);
                if (! is_resource($process)) {
                    throw new RuntimeException('Pemeriksaan sintaks PHP tidak bisa dijalankan.');
                }
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                if (proc_close($process) !== 0) {
                    throw new RuntimeException('Pemeriksaan sintaks gagal untuk ' . basename($path) . '.');
                }
            }
        }
        foreach ($staged as $path => $temp) {
            if (readFile($path) !== $previous[$path] || ! @rename($temp, $path)) {
                throw new RuntimeException('Penggantian gagal pada ' . basename($path) . '.');
            }
            $written[] = $path;
        }
        return $backup;
    } catch (Throwable $error) {
        foreach (array_reverse($written) as $path) {
            if (readFile($path) === $updated[$path]) {
                $restore = tempnam(dirname($path), 'base-');
                if ($restore !== false) {
                    try {
                        writeFile($restore, $previous[$path]);
                        @rename($restore, $path);
                    } finally {
                        if (is_file($restore)) unlink($restore);
                    }
                }
            }
        }
        throw new RuntimeException($error->getMessage() . ' Cadangan ada di ' . $backup . '.', 0, $error);
    } finally {
        foreach ($staged as $temp) {
            if (is_file($temp)) unlink($temp);
        }
    }
}

try {
    $installation = $argv[1] ?? 'C:/newappraporsmp2025';
    $root = realpath($installation . '/wwwroot');
    if ($root === false || ! is_dir($root . '/writable')) {
        throw new RuntimeException('Folder wwwroot e-Rapor SMP tidak ditemukan.');
    }
    $domain = $argv[2] ?? (static function (): string {
        echo 'URL domain HTTPS, misalnya https://erapor.example.com/: ';
        return (string) fgets(STDIN);
    })();
    $ip = $argv[3] ?? (static function (): string {
        echo 'URL akses IP, misalnya http://192.0.2.10:8534/: ';
        return (string) fgets(STDIN);
    })();
    $backup = apply($root, $domain, $ip);
    echo $backup === null ? 'Pengaturan BASE sudah sesuai.' : 'Pengaturan BASE terpasang. Cadangan ada di ' . $backup,
        PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
