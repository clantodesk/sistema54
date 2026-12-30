<?php
/*
 * Pagina di download e guida. Scarica github.com/clantodesk/guide al massimo ogni
 * 10 minuti e la serve da questo sito. Non va modificato: dati, testi, grafica e
 * download si cambiano in quella repo. Serve PHP 7.4+ con curl e zip.
 */
declare(strict_types=1);

const GUIDE = 'https://codeload.github.com/clantodesk/guide/zip/refs/heads/main';
const API   = 'https://clanto.it/api/clantodesk.php';
const CACHE = __DIR__ . '/cache';
const TYPES = [
    'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
    'png' => 'image/png', 'svg' => 'image/svg+xml', 'woff2' => 'font/woff2',
];

function fail(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message . "\n");
}

/** File in cache, aggiornato se scaduto; se la fonte non risponde resta la copia precedente. */
function cached(string $name, string $url, callable $valid): ?string
{
    $file = CACHE . '/' . $name;
    if (is_file($file)) {
        if (time() - filemtime($file) < 600) return $file;
        touch($file); // Le altre visite usano la copia mentre questa la aggiorna.
    }
    $tmp = (string)tempnam(CACHE, 'tmp');
    $out = fopen($tmp, 'wb');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE => $out, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['User-Agent: ClantoDesk-Guide', 'Accept: application/json, */*'],
    ]);
    $ok = curl_exec($ch) && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
    fclose($out);
    if (!$ok || !$valid($tmp) || !rename($tmp, $file)) unlink($tmp);
    return is_file($file) ? $file : null;
}

/** Legge un file della guida; GitHub mette tutto in una cartella "<repo>-<branch>/". */
function guide(string $zipFile, string $path): ?string
{
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) return null;
    $data = $zip->getFromName(strstr((string)$zip->getNameIndex(0), '/', true) . '/' . $path);
    return $data === false ? null : $data;
}

function version(string $file): string
{
    $v = json_decode((string)file_get_contents($file), true)['version'] ?? '';
    return is_string($v) && preg_match('/^\d+(\.\d+){1,3}$/', $v) ? $v : '';
}

function send(string $type, string $body): void
{
    $etag = '"' . md5($body) . '"';
    header('Content-Type: ' . $type);
    header('Cache-Control: ' . ($type === TYPES['woff2'] ? 'public, max-age=604800' : 'no-cache'));
    header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    exit($body);
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
    . "img-src 'self' data:; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");

$site = require __DIR__ . '/config.php';
if (!is_string($site) || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $site)) fail(500, 'config.php: nome del sito non valido.');
if (!extension_loaded('curl') || !extension_loaded('zip')) fail(500, 'Servono le estensioni curl e zip di PHP.');
if (!is_dir(CACHE)) @mkdir(CACHE, 0755);
if (!is_writable(CACHE)) fail(500, 'La cartella "cache" non è scrivibile dal server web.');
if (!is_file(CACHE . '/.htaccess')) file_put_contents(CACHE . '/.htaccess', "Require all denied\n");

$zip = cached('guida.zip', GUIDE, function (string $f): bool { return guide($f, 'it/scarica.html') !== null; });
if ($zip === null) fail(503, 'La guida non è disponibile in questo momento. Riprova tra qualche minuto.');

$file = $_GET['f'] ?? '';
if ($file === 'config.js') {
    $data = guide($zip, "siti/{$site}.js");
    if ($data === null) fail(404, 'Sito non configurato nella guida.');
    $json = cached('versione.json', API . ($site === 'clantodesk' ? '' : '?repo=' . $site),
        function (string $f): bool { return version($f) !== ''; });
    send(TYPES['js'], $data . 'window.GUIDE_CONFIG.version = "' . ($json ? version($json) : '') . "\";\n");
}
if ($file !== '') {
    $ok = is_string($file)
        && preg_match("#^(?:assets/[a-z]+/[a-z0-9-]+|it/strings|siti/{$site})\.(css|js|png|svg|woff2)$#D", $file, $m);
    $data = $ok ? guide($zip, $file) : null;
    if ($data === null) fail(404, 'File non trovato.');
    // I percorsi del CSS partono da assets/css/, qui da questa pagina.
    send(TYPES[$m[1]], $m[1] === 'css' ? str_replace('url(../', 'url(?f=assets/', $data) : $data);
}

$page = $_GET['p'] ?? 'scarica';
$html = is_string($page) && preg_match('/^[a-z0-9-]+$/D', $page) ? guide($zip, "it/{$page}.html") : null;
if ($html === null) {
    header('Location: ?p=scarica', true, 302);
    exit;
}
$html = str_replace(['"../assets/', '"../config.js"', '"strings.js"', '<html '],
    ['"?f=assets/', '"?f=config.js"', '"?f=it/strings.js"', '<html data-page="' . $page . '" '], $html);
send('text/html; charset=utf-8', $html);
