<?php
namespace EraporEkskulV2;

function activityProfile(): ?array
{
    $path = __DIR__ . '/../../writable/ekskul-v2-nonaktif.json';
    if (!is_file($path)) {
        return null;
    }
    $contents = @file_get_contents($path);
    $profile = $contents === false ? null : json_decode($contents, true);
    $semester = $profile['semester'] ?? null;
    $hidden = $profile['nonaktif'] ?? null;
    if (!is_string($semester) || !preg_match('~^20\d{2}/20\d{2} (?:Ganjil|Genap)$~D', $semester)
        || !is_array($hidden) || !array_is_list($hidden) || !$hidden) {
        return null;
    }
    foreach ($hidden as $uuid) {
        if (!is_string($uuid) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $uuid)) {
            return null;
        }
    }
    return ['semester' => $semester, 'nonaktif' => array_map('strtolower', $hidden)];
}

function filterActivities(string $html): string
{
    $profile = activityProfile();
    if ($profile === null) {
        return $html;
    }
    $visibleText = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $visibleText = preg_replace('/\s+/u', ' ', $visibleText) ?? $visibleText;
    if (!str_contains($visibleText, 'SMP | ' . $profile['semester'])) {
        return $html;
    }
    $byId = array_fill_keys($profile['nonaktif'], true);
    return preg_replace_callback(
        '~<select\b[^>]*\bid="kls_ekskul"[^>]*>.*?</select>~is',
        static fn ($select) => preg_replace_callback(
            '~<option\b[^>]*\svalue=(["\'])([a-f0-9-]{36})\1[^>]*>.*?</option>~is',
            static fn ($option) => isset($byId[strtolower($option[2])]) ? '' : $option[0],
            $select[0],
        ) ?? $select[0],
        $html,
        1,
    ) ?? $html;
}

function addAdminLink(string $html): string
{
    $session = session();
    if (!$session->get('isLoggedIn') || $session->get('sesrsmp26_level') !== 'Admin') {
        return $html;
    }
    helper('url');
    $href = htmlspecialchars(site_url('input_nilai_ekskul_admin'), ENT_QUOTES, 'UTF-8');
    $link = '<p class="mb-3"><a class="btn btn-outline-primary" href="' . $href . '">Input Nilai Ekskul · Admin</a></p>';
    $changed = preg_replace('~<div\b[^>]*\bclass=["\'][^"\']*\bpage-content\b[^"\']*["\'][^>]*>~i', '$0' . $link, $html, 1, $count);
    if ($count === 1 && $changed !== null) {
        return $changed;
    }
    return preg_replace('~</body>~i', $link . '</body>', $html, 1) ?? $html;
}

function enhanceResponse(): void
{
    if (!defined('ERAPOR_EKSKUL_MODE')) {
        return;
    }
    $response = \Config\Services::response();
    $html = $response->getBody();
    if ($response->getStatusCode() !== 200 || !is_string($html)) {
        return;
    }
    if (constant('ERAPOR_EKSKUL_MODE') === 'dashboard') {
        $updated = addAdminLink($html);
        if (is_file(__DIR__ . '/ekskul-v2-progress.php')) {
            require_once __DIR__ . '/ekskul-v2-progress.php';
            $updated = updateDashboardProgress($updated);
        }
        if ($updated !== $html) {
            $response->removeHeader('Content-Length');
            $response->setBody($updated);
        }
        return;
    }
    if (!str_contains($html, 'id="kls_ekskul"')
        || !str_contains($html, 'id="table-data"')) {
        return;
    }
    $html = filterActivities($html);
    $prefix = constant('ERAPOR_EKSKUL_PREFIX');
    if (constant('ERAPOR_EKSKUL_MODE') === 'v2') {
        $scripts = '';
        foreach (['exceljs-ekskul-v2.min.js', 'ekskul-v2-excel.js', 'ekskul-v2.js'] as $name) {
            $asset = htmlspecialchars($prefix . 'assets/' . $name . '?v=4', ENT_QUOTES, 'UTF-8');
            $scripts .= '<script defer src="' . $asset . '"></script>';
        }
        $html = preg_replace('~</body>~i', $scripts . '</body>', $html, 1) ?? $html;
    } else {
        $link = htmlspecialchars($prefix . 'input_nilai_ekskul_v2', ENT_QUOTES, 'UTF-8');
        $button = '<p class="mb-3"><a class="btn btn-outline-primary" href="' . $link
            . '">Input Ekskul Semua Rombel</a></p>';
        $html = preg_replace('~<h6\b~i', $button . '<h6', $html, 1) ?? $html;
    }
    $response->removeHeader('Content-Length');
    $response->setBody($html);
}

// Send the v2 URL through the original route, including its normal login and filters.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    return;
}
$uri = $_SERVER['REQUEST_URI'] ?? '';
if (preg_match('~^/(?:[^/?]+/)?(?:dashboard(?:/guru|/admin)?|data_ekskul)/?(?:\?.*)?$~D', $uri)) {
    define('ERAPOR_EKSKUL_MODE', 'dashboard');
    return;
}
if (!preg_match('~^(/(?:[^/?]+/)?)input_nilai_ekskul(_v2)?/?(\?.*)?$~D', $uri, $match)) {
    return;
}
$isV2 = ($match[2] ?? '') === '_v2';
$prefix = $match[1];
define('ERAPOR_EKSKUL_MODE', $isV2 ? 'v2' : 'link');
define('ERAPOR_EKSKUL_PREFIX', $prefix);
if ($isV2) {
    $_SERVER['REQUEST_URI'] = $prefix . 'input_nilai_ekskul' . ($match[3] ?? '');
    foreach (['PATH_INFO', 'ORIG_PATH_INFO', 'REDIRECT_URL'] as $key) {
        if (isset($_SERVER[$key])) {
            $_SERVER[$key] = preg_replace('~/input_nilai_ekskul_v2/?$~D', '/input_nilai_ekskul', $_SERVER[$key]);
        }
    }
}
