<?php
// The office's own page for the person in the held room (README.md, «A room for a person»): the files and the API of the
// plugin as they are installed, served on the server's loopback only and without Unraid's login - reached through ssh by
// dead.sh, ended by dead-room.php leave. As: php -S 127.0.0.1:<port> /tmp/uso-dead-new/web.php
// Around it only Unraid's colours. Refused: what would reach people or servers outside the room.
declare(strict_types=1);
$plugin = getenv('USO_PLUGIN') ?: '/usr/local/emhttp/plugins/unraid-secretary-office';
$base = '/plugins/unraid-secretary-office/';
$path = rawurldecode((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH));
$zone = (@parse_ini_file('/var/local/emhttp/var.ini') ?: [])['timeZone'] ?? '';
if (in_array($zone, timezone_identifiers_list(), true)) { date_default_timezone_set($zone); }            // as Unraid's local_prepend.php

if (!is_file("$plugin/src/bootstrap.php")) {
    http_response_code(404);
    echo '<!doctype html><title>Unraid</title><div id="sso">Unraid: there is no entry «USO» in the menu. The office is not installed on this server.</div>';
    return true;
}
if ($path === "{$base}api.php") {
    $a = (string) (json_decode((string) file_get_contents('php://input'), true)['a'] ?? '');
    if (preg_match('/^office\.(report_|supporter_)|\.usonet_(join|leave)|\.partner_(add|accept|finish|ticket_)/', $a)) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => ['key' => 'internal', 'params' => ['detail' => "not in this room: «{$a}» would reach somebody outside"]]]);
        return true;
    }
    chdir($plugin);
    require "$plugin/api.php";
    return true;
}
if ($path === '/' || $path === '/SecretaryOffice') {
    define('OFFICE_IN_UNRAID', true);
    require "$plugin/src/bootstrap.php";
    require "$plugin/src/page.php";
    $css = static fn(string $f): string => (string) @file_get_contents("/tmp/uso-dead-new/tree/tests/ui/unraid/$f");
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Unraid - USO</title><style>', $css('default-color-palette.css'), $css('black.css'),
        'html{font-family:clear-sans,sans-serif;font-size:62.5%}body{font-size:1.3rem;color:var(--text-color);background-color:var(--background-color);margin:0;padding:1rem 1rem 4rem}</style></head><body>';
    officeInUnraid();
    echo '</body></html>';
    return true;
}
$types = ['js' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'woff' => 'font/woff', 'woff2' => 'font/woff2'];
$file = str_starts_with($path, $base) ? realpath($plugin . '/' . substr($path, strlen($base))) : false;
$ext = $file === false ? '' : pathinfo($file, PATHINFO_EXTENSION);
if ($file === false || !str_starts_with($file, (string) realpath($plugin) . '/') || !isset($types[$ext])) { http_response_code(404); return true; }
header("Content-Type: $types[$ext]");
readfile($file);
return true;
