<?php
// Query Builder sederhana: nama tabel dan kolom divalidasi, nilai selalu di-bind
class QueryBuilder
{
    private array $cols = [];
    private string $alias = '';
    private array $joins = [];
    private array $wheres = [];
    private array $binds = [];
    private array $groups = [];
    private array $orders = [];
    private ?int $limit = null;
    private int $offset = 0;

    private function __construct(private string $table) {}

    public static function table(string $t, ?string $alias = null): self
    {
        $q = new self(self::ident($t));
        if ($alias !== null) $q->alias = ' ' . self::ident($alias);
        return $q;
    }

    // Nama tabel atau alias: huruf, angka, garis bawah
    private static function ident(string $n): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/i', $n)) throw new InvalidArgumentException('Nama kolom/tabel tidak valid');
        return $n;
    }

    // Nama kolom, boleh berawalan tabel atau alias (contoh: p.id_pesanan)
    private static function kolom(string $n): string
    {
        if (!preg_match('/^([a-z_][a-z0-9_]*\.)?[a-z_][a-z0-9_]*$/i', $n)) throw new InvalidArgumentException('Nama kolom tidak valid');
        return $n;
    }

    // Kolom untuk SELECT: boleh p.*, dan boleh diberi alias (contoh: u.nama AS kasir)
    private static function kolomSelect(string $n): string
    {
        if (!preg_match('/^([a-z_][a-z0-9_]*\.)?([a-z_][a-z0-9_]*|\*)(\s+AS\s+[a-z_][a-z0-9_]*)?$/i', $n)) throw new InvalidArgumentException('Kolom select tidak valid');
        return $n;
    }

    public function select(array $cols): self { $this->cols = array_map([self::class, 'kolomSelect'], $cols); return $this; }

    // Untuk fungsi agregat seperti SUM atau COUNT. Isi hanya dengan teks tetap dari kode, jangan dari input pengguna.
    public function selectRaw(string $expr): self { $this->cols[] = $expr; return $this; }

    // Tabel ditulis "nama alias", contoh: join('pengguna u', 'u.id_pengguna', 'p.id_pengguna')
    public function join(string $tabel, string $kiri, string $kanan, string $tipe = 'INNER'): self
    {
        $tipe = strtoupper($tipe);
        if (!in_array($tipe, ['INNER', 'LEFT'], true)) throw new InvalidArgumentException('Jenis join tidak valid');
        $p = preg_split('/\s+/', trim($tabel));
        if (count($p) > 2) throw new InvalidArgumentException('Format tabel join tidak valid');
        $this->joins[] = " $tipe JOIN " . self::ident($p[0]) . (isset($p[1]) ? ' ' . self::ident($p[1]) : '')
                       . ' ON ' . self::kolom($kiri) . ' = ' . self::kolom($kanan);
        return $this;
    }

    public function leftJoin(string $tabel, string $kiri, string $kanan): self { return $this->join($tabel, $kiri, $kanan, 'LEFT'); }

    public function where(string $col, string $op, $val): self
    {
        if (!in_array($op, ['=', '!=', '<', '>', '<=', '>=', 'LIKE'], true)) throw new InvalidArgumentException('Operator tidak valid');
        $key = ':w' . count($this->binds);
        $this->wheres[] = self::kolom($col) . " $op $key";
        $this->binds[$key] = $val;
        return $this;
    }

    public function groupBy(array $cols): self { $this->groups = array_map([self::class, 'kolom'], $cols); return $this; }

    public function orderBy(string $col, string $dir = 'ASC'): self
    {
        $this->orders[] = self::kolom($col) . (strtoupper($dir) === 'DESC' ? ' DESC' : ' ASC');
        return $this;
    }

    public function limit(int $n, int $offset = 0): self { $this->limit = $n; $this->offset = $offset; return $this; }

    private function fromSql(): string { return $this->table . $this->alias . implode('', $this->joins); }
    private function whereSql(): string { return $this->wheres ? ' WHERE ' . implode(' AND ', $this->wheres) : ''; }

    public function get(): array
    {
        $sql = 'SELECT ' . ($this->cols ? implode(', ', $this->cols) : '*') . ' FROM ' . $this->fromSql() . $this->whereSql();
        if ($this->groups) $sql .= ' GROUP BY ' . implode(', ', $this->groups);
        if ($this->orders) $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        if ($this->limit !== null) $sql .= " LIMIT {$this->limit} OFFSET {$this->offset}";
        return Database::query($sql, $this->binds)->fetchAll();
    }

    public function first(): ?array { $rows = $this->limit(1)->get(); return $rows[0] ?? null; }

    public function count(): int
    {
        return (int) Database::query('SELECT COUNT(*) FROM ' . $this->fromSql() . $this->whereSql(), $this->binds)->fetchColumn();
    }

    // insert, update, delete tetap untuk satu tabel tanpa join dan tanpa alias
    public function insert(array $data): int
    {
        $cols = $ph = $b = []; $i = 0;
        foreach ($data as $c => $v) { $cols[] = self::ident($c); $ph[] = ":i$i"; $b[":i$i"] = $v; $i++; }
        Database::query("INSERT INTO {$this->table} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $ph) . ')', $b);
        return (int) Database::connect()->lastInsertId();
    }

    public function update(array $data): int
    {
        if (!$this->wheres) throw new LogicException('UPDATE tanpa WHERE ditolak');
        $set = []; $b = $this->binds; $i = 0;
        foreach ($data as $c => $v) { $set[] = self::ident($c) . " = :s$i"; $b[":s$i"] = $v; $i++; }
        return Database::query("UPDATE {$this->table} SET " . implode(', ', $set) . $this->whereSql(), $b)->rowCount();
    }

    public function delete(): int
    {
        if (!$this->wheres) throw new LogicException('DELETE tanpa WHERE ditolak');
        return Database::query("DELETE FROM {$this->table}" . $this->whereSql(), $this->binds)->rowCount();
    }
}