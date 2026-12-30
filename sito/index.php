<?php
/*
 * Pagina di download e guida del programma con il marchio del partner. La pagina
 * iniziale è quella di download, con sotto la guida. Non modificare questo file:
 * i dati si scrivono in config.php.
 *
 * Testi, stili e motore arrivano dalla repo GitHub della guida. Li scarica il
 * server, al massimo ogni 10 minuti, e li tiene nella cartella "cache": il
 * browser di chi legge contatta solo questo sito. I download dei programmi
 * passano da clanto.it. Richiede PHP 7.4 o successivo con l'estensione zip.
 */
declare(strict_types=1);

const GUIDE_ZIP   = 'https://codeload.github.com/clantodesk/guide/zip/refs/heads/main';
const LOGO_URL    = 'https://raw.githubusercontent.com/clantodesk/%s/HEAD/icons/icon.png';
const CLANTO_API  = 'https://clanto.it/api/clantodesk.php';
const CACHE_DIR   = __DIR__ . '/cache';
const REFRESH_SEC = 600;
const MAX_BYTES   = 20 * 1024 * 1024;

const TYPES = [
    'css' => 'text/css; charset=utf-8',
    'js'  => 'text/javascript; charset=utf-8',
    'png' => 'image/png',
    'svg' => 'image/svg+xml',
    'woff2' => 'font/woff2',
];

const DOWNLOADS = [
    ['win_x64_exe', 'Windows', 'Windows (64 bit) — .exe'],
    ['win_x64_msi', 'Windows', 'Windows (64 bit) — .msi per la distribuzione'],
    ['win_arm_exe', 'Windows', 'Windows ARM — .exe'],
    ['win_arm_msi', 'Windows', 'Windows ARM — .msi per la distribuzione'],
    ['mac_arm', 'macOS', 'macOS Apple Silicon (M1 e successivi)'],
    ['mac_x64', 'macOS', 'macOS Intel'],
];

// Valore di "partner" per ClantoDesk senza marchio, che ha anche Linux e Android.
const CLANTO = 'clantodesk';
const CLANTO_DOWNLOADS = [
    ['win_x86_sciter', 'Windows', 'Windows 32 bit — .exe'],
    ['linux_deb_x64', 'Linux', 'Linux .deb (Debian, Ubuntu)'],
    ['linux_rpm_x64', 'Linux', 'Linux .rpm (Fedora, RHEL)'],
    ['linux_rpm_suse_x64', 'Linux', 'Linux .rpm (openSUSE)'],
    ['linux_app_x64', 'Linux', 'Linux AppImage'],
    ['linux_deb_arm', 'Linux', 'Linux ARM64 .deb'],
    ['linux_rpm_arm', 'Linux', 'Linux ARM64 .rpm (Fedora, RHEL)'],
    ['linux_app_arm', 'Linux', 'Linux ARM64 AppImage'],
    ['android_univ', 'Android', 'Android — APK universale'],
];

/** GET dal server. Restituisce [stato, corpo, etag]; stato 0 = rete non disponibile. */
function http_get(string $url, array $headers = []): array
{
    $headers[] = 'User-Agent: ClantoDesk-Guide';
    if (function_exists('curl_init')) {
        $etag = '';
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$etag) {
                if (stripos($line, 'etag:') === 0) $etag = trim(substr($line, 5));
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => function ($c, $data) use (&$body) {
                $body .= $data;
                return strlen($body) > MAX_BYTES ? 0 : strlen($data);
            },
        ]);
        $ok = curl_exec($ch);
        $status = $ok === false ? 0 : (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [$status, $body, $etag];
    }
    $ctx = stream_context_create(['http' => [
        'header' => $headers, 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $in = @fopen($url, 'rb', false, $ctx);
    if (!$in) return [0, '', ''];
    $status = 0;
    $etag = '';
    foreach (stream_get_meta_data($in)['wrapper_data'] ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) $status = (int)$m[1];
        elseif (stripos($line, 'etag:') === 0) $etag = trim(substr($line, 5));
    }
    $body = stream_get_contents($in, MAX_BYTES + 1);
    fclose($in);
    return $body === false || strlen($body) > MAX_BYTES ? [0, '', ''] : [$status, $body, $etag];
}

/**
 * File in cache, aggiornato quando è scaduto. Se la fonte non risponde o manda
 * un contenuto non valido resta la copia precedente. null = mai scaricato.
 */
function cached(string $name, string $url, callable $valid, array $headers = []): ?string
{
    $file = CACHE_DIR . '/' . $name;
    $check = $file . '.check';
    clearstatcache();
    $fresh = is_file($check) && time() - (int)filemtime($check) < REFRESH_SEC;
    // Senza una copia si riprova dopo un minuto, non a ogni visita.
    if ($fresh && !is_file($file)) $fresh = time() - (int)filemtime($check) < 60;
    if ($fresh) return is_file($file) ? $file : null;

    $lock = @fopen($file . '.lock', 'c');
    if (!$lock) return is_file($file) ? $file : null;
    // Con una copia pronta chi trova il lock occupato non aspetta.
    if (!flock($lock, is_file($file) ? LOCK_EX | LOCK_NB : LOCK_EX)) {
        fclose($lock);
        return $file;
    }
    clearstatcache();
    if (!is_file($check) || time() - (int)filemtime($check) >= (is_file($file) ? REFRESH_SEC : 60)) {
        $old = is_file($file) ? trim((string)@file_get_contents($check)) : '';
        if ($old !== '') $headers[] = 'If-None-Match: ' . $old;
        [$status, $body, $etag] = http_get($url, $headers);
        if ($status === 200 && $valid($body)) {
            $tmp = $file . '.part';
            if (file_put_contents($tmp, $body) === strlen($body) && rename($tmp, $file)) $old = $etag;
        }
        file_put_contents($check, $old);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    clearstatcache();
    return is_file($file) ? $file : null;
}

/** Legge un file della guida dall'archivio; null se non c'è. */
function guide_file(ZipArchive $zip, string $path): ?string
{
    // GitHub mette tutto in una cartella "<repo>-<branch>/".
    $root = strstr((string)$zip->getNameIndex(0), '/', true);
    $data = $zip->getFromName($root . '/' . $path);
    return $data === false ? null : $data;
}

function valid_guide(string $body): bool
{
    $tmp = CACHE_DIR . '/verifica.zip';
    if (file_put_contents($tmp, $body) !== strlen($body)) return false;
    $zip = new ZipArchive();
    $ok = $zip->open($tmp) === true;
    if ($ok) {
        $ok = guide_file($zip, 'it/index.html') !== null && guide_file($zip, 'assets/js/guide.js') !== null;
        $zip->close();
    }
    @unlink($tmp);
    return $ok;
}

function fail(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    if ($code === 503) header('Retry-After: 60');
    echo $message, "\n";
    exit;
}

function send(string $type, string $body, int $maxAge): void
{
    $etag = '"' . md5($body) . '"';
    header('Content-Type: ' . $type);
    header('Cache-Control: ' . ($maxAge ? 'public, max-age=' . $maxAge : 'no-cache'));
    header('ETag: ' . $etag);
    if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    echo $body;
    exit;
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
// Il browser può caricare solo da questo sito.
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
    . "img-src 'self' data:; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");

$cfg = require __DIR__ . '/config.php';
$text = function (string $key) use ($cfg): string {
    return isset($cfg[$key]) && is_scalar($cfg[$key]) ? trim((string)$cfg[$key]) : '';
};
$partner = $text('partner');
if (!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $partner)) {
    fail(500, 'config.php: il campo "partner" non è valido.');
}
$isClanto = $partner === CLANTO;
$repoQuery = $isClanto ? '' : 'repo=' . $partner;
if (!class_exists('ZipArchive')) fail(500, 'Serve l\'estensione zip di PHP.');
if (!is_dir(CACHE_DIR)) @mkdir(CACHE_DIR, 0755, true);
if (!is_writable(CACHE_DIR)) fail(500, 'La cartella "cache" non è scrivibile dal server web.');
if (!is_file(CACHE_DIR . '/.htaccess')) @file_put_contents(CACHE_DIR . '/.htaccess', "Require all denied\n");

$asset = $_GET['f'] ?? '';
if ($asset === 'logo') {
    $logo = $isClanto ? null : cached('logo.png', sprintf(LOGO_URL, $partner), function (string $b): bool {
        return strncmp($b, "\x89PNG\r\n\x1a\n", 8) === 0;
    });
    if ($logo !== null) send(TYPES['png'], (string)file_get_contents($logo), 3600);
    $asset = 'assets/img/logo.png';
}

$path = cached('guida.zip', GUIDE_ZIP, 'valid_guide');
$zip = new ZipArchive();
if ($path === null || $zip->open($path) !== true) {
    fail(503, 'La guida non è disponibile in questo momento. Riprova tra qualche minuto.');
}
$lang = preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $text('language')) ? $text('language') : 'it';

if ($asset === 'config.js') {
    $release = cached('versione.json', CLANTO_API . ($isClanto ? '' : '?' . $repoQuery), function (string $b): bool {
        $v = json_decode($b, true)['version'] ?? null;
        return is_string($v) && preg_match('/^\d+(\.\d+){1,3}$/', $v) === 1;
    }, ['Accept: application/json']);
    $self = strtok($_SERVER['REQUEST_URI'] ?? '', '?') ?: '';
    $local = $text('logo');
    $js = [
        'name'         => $text('name'),
        'company'      => $text('company'),
        'companyShort' => $text('companyShort'),
        'mobileName'   => 'ClantoDesk',
        'mobileLogo'   => $self . '?f=assets/img/logo-mobile.png',
        'logo'         => preg_match('/^[\w-]+\.(png|jpe?g|svg|webp)$/i', $local) ? $local : $self . '?f=logo',
        'filePrefix'   => $partner,
        'urlScheme'    => 'clantodesk',
        'website'      => $text('website'),
        'supportUrl'   => $text('supportUrl'),
        'email'        => $text('email'),
        'phone'        => $text('phone'),
        'privacyUrl'   => $text('privacyUrl'),
        'accentColor'  => $text('accentColor'),
        'version'      => $release ? json_decode((string)file_get_contents($release), true)['version'] : '',
        'downloads'    => array_map(function (array $d) use ($repoQuery): array {
            return ['os' => $d[1], 'label' => $d[2], 'url' => CLANTO_API . '?dl=' . $d[0] . ($repoQuery === '' ? '' : '&' . $repoQuery)];
        }, $isClanto ? array_merge(DOWNLOADS, CLANTO_DOWNLOADS) : DOWNLOADS),
    ];
    send(TYPES['js'], 'window.GUIDE_CONFIG = '
        . json_encode($js, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . ";\n", 0);
}

if ($asset !== '') {
    if (!is_string($asset)
        || !preg_match('#^(assets/[a-z]+/[a-z0-9-]+|[a-z]{2}(?:-[a-z]{2})?/strings)\.(css|js|png|svg|woff2)$#', $asset, $m)) {
        fail(404, 'File non trovato.');
    }
    $body = guide_file($zip, $asset);
    if ($body === null) fail(404, 'File non trovato.');
    // Nel sito statico i percorsi del CSS partono da assets/css/, qui da questa pagina.
    if ($m[2] === 'css') $body = str_replace('url(../', 'url(?f=assets/', $body);
    send(TYPES[$m[2]], $body, $m[2] === 'woff2' ? 604800 : 0);
}

$page = $_GET['p'] ?? 'scarica';
if (!is_string($page) || !preg_match('/^[a-z0-9-]+$/', $page)) $page = 'scarica';
$html = guide_file($zip, "{$lang}/{$page}.html");
if ($html === null) {
    if ($page === 'index') fail(503, 'La guida non è disponibile in questa lingua.');
    header('Location: ?p=index', true, 302);
    exit;
}
$html = preg_replace_callback('#\b(href|src)="(\.\./assets/[^"]+|\.\./config\.js|strings\.js)"#',
    function (array $m) use ($lang): string {
        $file = $m[2] === 'strings.js' ? $lang . '/strings.js' : substr($m[2], 3);
        return $m[1] . '="?f=' . $file . '"';
    }, $html);
$html = preg_replace('/<html\b/', '<html data-page="' . $page . '"', $html, 1);
send('text/html; charset=utf-8', $html, 0);
