<?php
/* Solo per i test, dove manca l'estensione pdo_sqlite: db() via sqlite3 di Python. */
class ShimSt implements IteratorAggregate
{
    private array $r = [];
    private int $n = 0;
    private array $b = [];
    public function __construct(private string $sql) {}
    public function bindValue(int|string $k, mixed $v): bool { $this->b[is_int($k) ? $k - 1 : ltrim($k, ':')] = $v; return true; }
    public function execute(?array $p = null): bool
    {
        $p ??= $this->b;
        $h = proc_open(['python3', '-I', '-c', 'import sqlite3,sys,json
q=json.load(sys.stdin); c=sqlite3.connect(q["db"],timeout=10); c.row_factory=sqlite3.Row
x=c.execute(q["sql"],q["p"]); r=[dict(i) for i in x.fetchall()]; c.commit(); print(json.dumps([r,x.rowcount]))'],
            [['pipe', 'r'], ['pipe', 'w']], $io);
        fwrite($io[0], json_encode(['db' => DB_PATH, 'sql' => $this->sql, 'p' => array_map(fn($x) => $x === null ? null : (is_bool($x) ? (string)(int)$x : (string)$x), $p ?? [])]));
        fclose($io[0]);
        $j = json_decode((string)stream_get_contents($io[1]), true);
        if (proc_close($h) !== 0 || !is_array($j)) throw new RuntimeException('SQL: ' . $this->sql);
        [$this->r, $this->n] = $j;
        return true;
    }
    public function fetch() { return array_shift($this->r) ?? false; }
    public function fetchAll(): array { return $this->r; }
    public function rowCount(): int { return $this->n; }
    public function closeCursor(): bool { return true; }
    public function getIterator(): Iterator { return new ArrayIterator($this->r); }
}
class ShimDb
{
    public function prepare(string $s): ShimSt { return new ShimSt($s); }
    public function query(string $s): ShimSt { $x = new ShimSt($s); $x->execute(); return $x; }
    public function exec(string $s): int { return $this->query($s)->rowCount(); }
    public function beginTransaction(): bool { return true; }
    public function commit(): bool { return true; }
    public function inTransaction(): bool { return false; }
}
if (!function_exists('mb_substr')) {
    function mb_substr(string $s, int $a, ?int $n = null): string
    {
        return implode('', array_slice(preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [], $a, $n));
    }
}
if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $s): string { return strtr(strtolower($s), ['À' => 'à', 'È' => 'è', 'É' => 'é', 'Ì' => 'ì', 'Ò' => 'ò', 'Ù' => 'ù']); }
}
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $s): int { return count(preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: []); }
}
