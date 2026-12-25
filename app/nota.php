<?php
declare(strict_types=1);

/* Salva etichette e nota di una prova. Stanno solo nel database: i file della
 * prova, il manifesto e il verbale non cambiano. */

require __DIR__ . '/config.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/cercalib.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Metodo non consentito');
}
csrf_check();

$short = (string)($_POST['short'] ?? '');
if (!preg_match('/^[A-Za-z0-9]{5,12}$/', $short)) {
    http_response_code(400);
    exit('short non valido');
}
$tags = implode(',', etichette_leggi((string)($_POST['tags'] ?? '')));
$note = trim(mb_substr(str_replace("\r\n", "\n", (string)($_POST['note'] ?? '')), 0, 10000));
$pdo = db();
$pdo->prepare('UPDATE snapshots SET tags=?, note=? WHERE short=?')
    ->execute([$tags !== '' ? $tags : null, $note !== '' ? $note : null, $short]);
$f = $pdo->prepare('UPDATE snapshots_fts SET tags=?, note=? WHERE short=?');
$f->execute([$tags, $note, $short]);
if ($f->rowCount() === 0) {
    cerca_indicizza($pdo, $short, '');              // cattura fallita o in corso: non e' ancora nell'indice
}
$_SESSION['flash'] = 'Etichette e nota salvate.';
header('Location: ' . app_url() . '/scheda.php?s=' . rawurlencode($short));
