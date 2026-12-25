<?php
declare(strict_types=1);

/* Riduce ai soli valori una config.php scritta prima del 25 dicembre 2026, che
 * conteneva anche le funzioni ora in nucleo.php. Non modifica nulla: scrive la
 * configurazione breve sull'uscita standard, solo se da' gli stessi valori.
 *
 *   sudo -u www-data php deploy/accorcia-config.php /var/www/html/snapper/config.php > /tmp/config.nuova
 */

if (PHP_SAPI !== 'cli') {
    exit;
}
function no(string $m): never
{
    fwrite(STDERR, "$m: configurazione lasciata com'e'\n");
    exit(1);
}
$f = realpath($argv[1] ?? '') ?: no('indica il percorso di config.php');
$s = (string)file_get_contents($f);
str_contains($s, 'nucleo.php') and no('e\' gia\' nella forma breve');
is_file(dirname($f) . '/nucleo.php') or no('manca nucleo.php: prima aggiorna Snapper');
// i valori finiscono dove comincia la lettura dei segreti
preg_match('~^(.*?)(?:/\* -+ Segreti\b|\(function \(\))~s', $s, $m) or no('struttura non riconosciuta');

$valori = 'require $argv[1]; $c = get_defined_constants(true)["user"]; ksort($c); echo hash("sha256", serialize($c));';
$note = ['db', 'boot_session', 'require_login', 'csrf_token', 'csrf_check', 'safe_short', 'path_within_data', 'client_ip', 'audit'];
$php = fn(string $codice, string $file): string => trim((string)shell_exec(
    escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($codice) . ' ' . escapeshellarg($file)));
$altre = array_diff(explode(' ', $php('require $argv[1]; echo implode(" ", get_defined_functions()["user"]);', $f)), $note);
$altre and no('contiene funzioni aggiunte a mano (' . implode(', ', $altre) . ')');

$breve = rtrim($m[1]) . "\n\nrequire " . var_export(dirname($f) . '/nucleo.php', true) . ";\n";
$t = tempnam(sys_get_temp_dir(), 'snapper-config-');
file_put_contents($t, str_replace('__DIR__', var_export(dirname($f), true), $breve));    // la copia sta altrove
$uguali = $php($valori, $f) === $php($valori, $t) && strlen($php($valori, $t)) === 64;
unlink($t);
$uguali or no('i valori non coinciderebbero (forse la password e\' scritta in config.php)');
echo str_replace(var_export(dirname($f) . '/nucleo.php', true), "__DIR__ . '/nucleo.php'", $breve);
