<?php
declare(strict_types=1);

/* =========================================================================
 * Ricerca nell'archivio, etichette e note.  Solo include.
 *
 * L'indice FTS5 conserva le parole come sono, senza accenti ne' maiuscole
 * (unicode61). La tolleranza sta nella domanda: ogni parola diventa l'elenco
 * delle forme presenti in archivio che hanno la stessa radice italiana
 * (guerra -> guerra, guerre). Fra virgolette si cerca invece alla lettera.
 * =======================================================================*/

const CERCA_CAMPI = ['etichetta', 'tag', 'sito', 'tipo', 'stato', 'dal', 'al', 'titolo', 'nota'];

/** Crea o ricostruisce gli indici (idempotente, chiamata da migrate.php). */
function cerca_schema(object $pdo): array
{
    $fatto = [];
    foreach (['snapshots' => [['short UNINDEXED', 'title', 'url', 'body', 'tags', 'note'], 'short,title,url,body'],
              'site_pages' => [['short UNINDEXED', 'url', 'title', 'body'], 'short,url,title,body']] as $n => [$cols, $da]) {
        $s = $pdo->prepare('SELECT sql FROM sqlite_master WHERE name=?');
        $s->execute(["{$n}_fts"]);
        $sql = (string)($s->fetch()['sql'] ?? '');
        $s->closeCursor();
        if (str_contains($sql, 'unicode61')) {
            continue;
        }
        // tutto o niente: un'interruzione lascia l'indice di prima
        $pdo->beginTransaction();
        $pdo->exec("DROP TABLE IF EXISTS {$n}_vocab");
        $pdo->exec("CREATE VIRTUAL TABLE {$n}_fts_nuovo USING fts5(" . implode(', ', $cols) . ", tokenize='unicode61 remove_diacritics 2')");
        if ($sql !== '') {
            $pdo->exec("INSERT INTO {$n}_fts_nuovo($da) SELECT $da FROM {$n}_fts");
            $pdo->exec("DROP TABLE {$n}_fts");
        }
        $pdo->exec("ALTER TABLE {$n}_fts_nuovo RENAME TO {$n}_fts");
        $pdo->exec("CREATE VIRTUAL TABLE {$n}_vocab USING fts5vocab('{$n}_fts', 'row')");
        $pdo->commit();
        $fatto[] = "{$n}_fts";
    }
    return $fatto;
}

/** Riscrive la riga di una prova nell'indice; etichette e nota vengono dal database. */
function cerca_indicizza(object $pdo, string $short, string $body): void
{
    $pdo->prepare('DELETE FROM snapshots_fts WHERE short=?')->execute([$short]);
    $pdo->prepare("INSERT INTO snapshots_fts(short,title,url,body,tags,note)
                   SELECT short, COALESCE(title,''), url, ?, COALESCE(tags,''), COALESCE(note,'') FROM snapshots WHERE short=?")
        ->execute([$body, $short]);
}

/* ---- parole ------------------------------------------------------------- */

/** minuscole e senza accenti, come fa l'indice */
function cerca_norm(string $s): string
{
    static $m = null;
    if ($m === null) {
        foreach (['a' => 'àáâãäåÀÁÂÃÄÅ', 'c' => 'çÇ', 'e' => 'èéêëÈÉÊË', 'i' => 'ìíîïÌÍÎÏ', 'n' => 'ñÑ',
                  'o' => 'òóôõöÒÓÔÕÖ', 'u' => 'ùúûüÙÚÛÜ', 'y' => 'ýÿÝ'] as $a => $b) {
            foreach (preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) as $x) $m[$x] = $a;
        }
    }
    return strtolower(strtr($s, $m));
}

/**
 * Radice leggera di una parola gia' normalizzata: toglie solo la fine, quindi e'
 * sempre un prefisso. Prudente apposta: unisce singolare e plurale, maschile e
 * femminile, ma non le forme dei verbi (per quelle c'e' l'asterisco).
 */
function cerca_radice(string $w): string
{
    if (strlen($w) < 4 || !preg_match('/^[a-z]+$/', $w)) {
        return $w;
    }
    if (strlen($w) >= 5 && str_ends_with($w, 's')) {
        $w = substr($w, 0, -1);                               // reports, notes
    }
    $w = preg_replace('/[aeio]$/', '', $w);
    if (strlen($w) >= 4) {
        $w = preg_replace('/(?<=[cg])h$|(?<=...)i$/', '', $w);    // banche, notizie
    }
    return $w;
}

/** forme presenti nell'indice con la stessa radice */
function cerca_forme(object $pdo, string $w, string $vocab): array
{
    $r = cerca_radice($w);
    if ($r === $w && strlen($w) < 4) {
        return [$w];
    }
    $s = $pdo->prepare("SELECT term FROM $vocab WHERE term >= ? AND term < ? LIMIT 20000");
    $s->execute([$r, $r . "\u{10FFFF}"]);
    $out = [];
    foreach ($s->fetchAll() as $t) {
        if ($t['term'] === $w || cerca_radice((string)$t['term']) === $r) $out[] = (string)$t['term'];
    }
    return array_slice($out, 0, 60);
}

/** la parola dell'archivio piu' simile a una che non c'e' */
function cerca_simile(object $pdo, string $w, string $vocab): ?string
{
    $n = strlen($w);
    if ($n < 4 || $n > 30 || !preg_match('/^[a-z]+$/', $w)) {
        return null;
    }
    $s = $pdo->prepare("SELECT term, doc FROM $vocab WHERE length(term) BETWEEN " . ($n - 2) . ' AND ' . ($n + 2) . " AND term GLOB ? ORDER BY doc DESC LIMIT 50000");
    $s->execute([$w[0] . '*']);             // i numeri stanno nel testo: PDO li passerebbe come stringhe
    $best = null;
    $min = $n >= 8 ? 3 : 2;                     // al massimo 2 errori, 1 nelle parole corte
    foreach ($s->fetchAll() as $t) {
        $d = levenshtein($w, (string)$t['term']);
        if ($d > 0 && $d < $min) [$min, $best] = [$d, (string)$t['term']];
    }
    return $best;
}

/* ---- domanda ------------------------------------------------------------ */

/**
 * Traduce cio' che scrive l'utente in una MATCH di FTS5 e in condizioni SQL.
 * @return array{match:string,where:string[],args:array,assenti:string[]}
 * @throws InvalidArgumentException con un messaggio per l'utente
 */
function cerca_analizza(object $pdo, string $q, string $vocab = 'snapshots_vocab'): array
{
    $filtri = $vocab === 'snapshots_vocab';
    preg_match_all('/-?[a-z]+:"[^"]*"|-?"[^"]*"|[()]|[^\s()"]+/iu', $q, $m);
    $where = $args = $assenti = $tok = [];
    foreach ($m[0] as $t) {
        if ($filtri && preg_match('/^(-?)([a-z]+):"?([^"]*)"?$/iu', $t, $x) && in_array($c = strtolower($x[2]), CERCA_CAMPI, true)
            && !in_array($c, ['titolo', 'nota'], true)) {
            [$sql, $a] = cerca_filtro($c, trim($x[3]));
            $where[] = $x[1] ? "NOT ($sql)" : "($sql)";
            array_push($args, ...$a);
        } else {
            $tok[] = $t;
        }
    }
    if (count($tok) > 60) {
        throw new InvalidArgumentException('Ricerca troppo lunga.');
    }
    $i = 0;
    $voce = function (string $t) use ($pdo, $vocab, $filtri, &$assenti): string {
        $col = '';
        if ($filtri && preg_match('/^(titolo|nota):(.*)$/isu', $t, $x)) {
            $col = ['titolo' => 'title', 'nota' => 'note'][strtolower($x[1])] . ' : ';
            $t = $x[2];
        }
        $esatta = str_starts_with($t, '"');
        $prefisso = !$esatta && str_ends_with($t, '*');
        if (!$esatta) {
            $t = preg_replace('/^\p{L}{1,6}[\'’](?=\p{L})/u', '', $t);      // l'acqua, dell'arte
        }
        preg_match_all('/[\p{L}\p{N}\p{M}]+/u', $t, $p);
        $p = array_map('cerca_norm', $p[0]);
        if (!$p) {
            return '';
        }
        if ($prefisso) {
            return $col . '"' . implode(' ', $p) . '" *';
        }
        if ($esatta || count($p) > 1) {                                       // frase, indirizzo, sigla con trattini
            return $col . '"' . implode(' ', $p) . '"';
        }
        $f = cerca_forme($pdo, $p[0], $vocab);
        if (!$f) {
            $assenti[] = $p[0];
            $f = $p;
        }
        return $col . '(' . implode(' OR ', array_map(fn($x) => "\"$x\"", $f)) . ')';
    };
    $o = function (int $liv = 0) use (&$o, &$i, $tok, $voce): string {
        if ($liv > 8) {
            throw new InvalidArgumentException('Troppe parentesi.');
        }
        $alt = [];
        $si = $no = [];
        $chiudi = function () use (&$alt, &$si, &$no): void {
            if ($no && !$si) {
                throw new InvalidArgumentException('Serve almeno una parola da cercare, oltre a quelle da escludere.');
            }
            if ($si) {
                $e = implode(' AND ', $si);
                $alt[] = $no ? "(($e) NOT (" . implode(' OR ', $no) . '))' : "($e)";
            }
            $si = $no = [];
        };
        $nega = false;
        while ($i < count($tok)) {
            $t = $tok[$i++];
            if ($t === ')') {
                break;                                                        // una di troppo non disturba
            }
            if ($t === 'OR') { $chiudi(); continue; }
            if ($t === 'AND') continue;
            if ($t === 'NOT') { $nega = true; continue; }
            if ($t !== '-' && $t[0] === '-') { $nega = true; $t = substr($t, 1); }
            $e = $t === '(' ? $o($liv + 1) : $voce($t);
            if ($e !== '') {
                if ($nega) $no[] = $e; else $si[] = $e;
            }
            $nega = false;
        }
        $chiudi();
        return $alt ? '(' . implode(' OR ', $alt) . ')' : '';
    };
    $match = '';
    while ($i < count($tok)) {                                                // riparte dopo una ) spaiata
        $e = $o();
        if ($e !== '') $match .= ($match !== '' ? ' AND ' : '') . $e;
    }
    if ($match === '' && $tok) {
        throw new InvalidArgumentException('Scrivi almeno una parola o un numero.');
    }
    return ['match' => $match, 'where' => $where, 'args' => $args, 'assenti' => $assenti];
}

/** un filtro nome:valore -> [condizione su s, argomenti] */
function cerca_filtro(string $c, string $v): array
{
    if ($v === '') {
        throw new InvalidArgumentException("Manca il valore dopo «{$c}:».");
    }
    $n = cerca_norm($v);
    $scelta = function (array $vie) use ($c, $n): string {
        return $vie[$n] ?? throw new InvalidArgumentException("«{$c}:» accetta: " . implode(', ', array_keys($vie)) . '.');
    };
    switch ($c) {
        case 'etichetta':
        case 'tag':
            return ["instr(',' || COALESCE(s.tags,'') || ',', ?) > 0", [',' . (etichette_leggi($v)[0] ?? '?') . ',']];
        case 'sito':
            $h = preg_replace('~^(https?://)?(www\.)?~i', '', strtolower($v));
            return ["instr(lower(s.url), ?) > 0 OR instr(lower(COALESCE(s.final_url,'')), ?) > 0", [$h, $h]];
        case 'tipo':
            return [$scelta(['pagina' => "COALESCE(s.kind,'page')='page'", 'vista' => "s.kind='vista'", 'sito' => "s.kind='site'",
                'wiki' => "s.kind IN ('wiki','wikiexport')", 'pdf' => "s.content_type LIKE 'application/pdf%'"]), []];
        case 'stato':
            return [$scelta(['pronta' => "s.status='ready'", 'attesa' => "s.status IN ('pending','running')", 'errore' => "s.status='error'",
                'rivedere' => "s.status='ready' AND COALESCE(s.quality,'') IN ('bloccata','errore','vuota','parziale')",
                'selezionata' => 'COALESCE(s.pinned,0)=1']), []];
    }
    if (!preg_match('/^(\d{4})(-\d{2})?(-\d{2})?$/', $v)) {
        throw new InvalidArgumentException("La data dopo «{$c}:» si scrive così: 2026, 2026-04 oppure 2026-04-15.");
    }
    // anche solo anno o mese: il confronto e' sui primi caratteri della data locale
    return ["substr(date(s.ts,'localtime'),1," . strlen($v) . ') ' . ($c === 'dal' ? '>=' : '<=') . ' ?', [$v]];
}

/**
 * Cerca nell'archivio.
 * @return array{rows:array,total:int,error:?string,forse:?string}  ogni riga ha anche 'estratto'
 */
function cerca_prove(object $pdo, string $q, string $ordine, int $lim, int $off = 0): array
{
    try {
        $a = cerca_analizza($pdo, $q);
    } catch (InvalidArgumentException $e) {
        return ['rows' => [], 'total' => 0, 'error' => $e->getMessage(), 'forse' => null];
    }
    $w = $a['where'];
    $args = $a['args'];
    $from = 'snapshots s';
    $extra = "'' AS estratto";
    $ord = 's.ts DESC, s.id DESC';
    if ($a['match'] !== '') {
        $from = 'snapshots_fts JOIN snapshots s ON s.short = snapshots_fts.short';
        array_unshift($w, 'snapshots_fts MATCH ?');
        array_unshift($args, $a['match']);
        // i due segni di controllo diventano <mark> dopo l'escape
        $extra = "snippet(snapshots_fts, 3, char(2), char(3), '…', 18) AS estratto";
        if ($ordine === 'pertinenza') $ord = 'bm25(snapshots_fts, 0, 10, 4, 1, 8, 6), s.ts DESC';
    }
    $sql = "FROM $from" . ($w ? ' WHERE ' . implode(' AND ', $w) : '');
    try {
        $c = $pdo->prepare("SELECT COUNT(*) c $sql");
        $c->execute($args);
        $total = (int)$c->fetch()['c'];
        $r = $pdo->prepare("SELECT s.*, $extra $sql ORDER BY $ord LIMIT " . max(1, $lim) . ' OFFSET ' . max(0, $off));
        $r->execute($args);
        $rows = $r->fetchAll();
    } catch (Throwable $e) {
        error_log('snapper ricerca: ' . $e->getMessage());
        return ['rows' => [], 'total' => 0, 'error' => 'Ricerca non riuscita: prova a semplificarla.', 'forse' => null];
    }
    $forse = null;
    if ($total === 0) {
        foreach ($a['assenti'] as $x) {
            if (($y = cerca_simile($pdo, $x, 'snapshots_vocab')) === null) continue;
            $forse = preg_replace_callback('/[\p{L}\p{N}\p{M}]+/u', fn($m) => cerca_norm($m[0]) === $x ? $y : $m[0], $forse ?? $q);
        }
    }
    return ['rows' => $rows, 'total' => $total, 'error' => null, 'forse' => $forse];
}

/** estratto -> HTML sicuro con le parole trovate in evidenza; '' se il testo non ne contiene */
function cerca_estratto(?string $s): string
{
    if (!str_contains((string)$s, "\x02")) {
        return '';
    }
    $s = htmlspecialchars(preg_replace('/\s+/u', ' ', (string)$s) ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return strtr($s, ["\x02" => '<mark>', "\x03" => '</mark>']);
}

/* ---- etichette ---------------------------------------------------------- */

/** "Clima, guerra fredda" -> ['clima', 'guerra fredda']: minuscole, senza doppioni, al massimo 20 */
function etichette_leggi(?string $s): array
{
    $out = [];
    foreach (preg_split('/[,;\n]+/', (string)$s) as $t) {
        $t = trim(preg_replace('/[^\p{L}\p{N}\p{M} _.-]+/u', ' ', $t) ?? '');
        $t = trim(mb_substr(mb_strtolower(preg_replace('/\s+/u', ' ', $t)), 0, 40));
        if ($t !== '') $out[$t] = $t;
    }
    return array_slice(array_values($out), 0, 20);
}

/** etichette in uso, con quante prove le portano */
function etichette_tutte(object $pdo): array
{
    $n = [];
    foreach ($pdo->query("SELECT tags FROM snapshots WHERE COALESCE(tags,'') <> ''")->fetchAll() as $r) {
        foreach (explode(',', (string)$r['tags']) as $t) $n[$t] = ($n[$t] ?? 0) + 1;
    }
    ksort($n, SORT_STRING);
    return $n;
}

/** collegamento che filtra per etichetta */
function etichetta_url(string $t): string
{
    return 'index.php?' . http_build_query(['q' => 'etichetta:' . (str_contains($t, ' ') ? "\"$t\"" : $t)]);
}
