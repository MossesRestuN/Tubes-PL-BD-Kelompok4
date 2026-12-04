<?php
class Pesanan extends Model
{
    protected string $table = 'pesanan';
    protected string $pk = 'id_pesanan';

    // Dasar query pesanan beserta nama kasir (JOIN ke pengguna)
    private function denganKasir(): QueryBuilder
    {
        return QueryBuilder::table('pesanan', 'p')
            ->select(['p.*', 'u.nama AS kasir', 'g.no_hp AS hp'])
            ->join('pengguna u', 'u.id_pengguna', 'p.id_pengguna')
            ->leftJoin('pelanggan g', 'g.id_pelanggan', 'p.id_pelanggan');
    }

    public function daftar(?int $userId): array
    {
        $q = $this->denganKasir()->orderBy('p.tanggal', 'DESC')->orderBy('p.id_pesanan', 'DESC')->limit(100);
        if ($userId !== null) $q->where('p.id_pengguna', '=', $userId);
        return $q->get();
    }

    public function detail(int $id): ?array
    {
        $h = $this->denganKasir()->where('p.id_pesanan', '=', $id)->first();
        if (!$h) return null;
        $items = QueryBuilder::table('detail_pesanan', 'd')
            ->select(['d.*', 'm.nama_menu'])
            ->join('menu m', 'm.id_menu', 'd.id_menu')
            ->where('d.id_pesanan', '=', $id)
            ->get();
        return ['header' => $h, 'items' => $items];
    }

    // Simpan header dan detail dalam satu transaksi; harga selalu diambil dari database
    public function buat(array $h, array $items): int
    {
        return Database::transaction(function () use ($h, $items) {
            $menus = []; $total = 0;
            foreach ($items as $idMenu => $qty) {
                $m = QueryBuilder::table('menu')->where('id_menu', '=', $idMenu)->first();
                if (!$m) throw new RuntimeException('Menu tidak ditemukan.');
                if ($m['status_ketersediaan'] !== 'Tersedia') throw new RuntimeException('Menu "' . $m['nama_menu'] . '" sedang kosong.');
                $menus[$idMenu] = $m;
                $total += (float)$m['harga'] * $qty;
            }
            // Pelanggan dicari lewat No HP. Jika belum ada, dibuat otomatis.
            // Tanpa No HP, nama hanya tersimpan di pesanan (id_pelanggan kosong).
            $nama = $h['nama_pelanggan'] !== '' ? $h['nama_pelanggan'] : null;
            $idPelanggan = null;
            $hp = $h['no_hp'] ?? '';
            if ($hp !== '') {
                $pel = QueryBuilder::table('pelanggan')->where('no_hp', '=', $hp)->first();
                if ($pel) {
                    $idPelanggan = (int)$pel['id_pelanggan'];
                    if ($nama === null) $nama = $pel['nama_pelanggan'];
                    elseif ($pel['nama_pelanggan'] === null) QueryBuilder::table('pelanggan')->where('id_pelanggan', '=', $idPelanggan)->update(['nama_pelanggan' => $nama]);
                } else {
                    $idPelanggan = QueryBuilder::table('pelanggan')->insert(['no_hp' => $hp, 'nama_pelanggan' => $nama]);
                }
            }
            $id = QueryBuilder::table('pesanan')->insert([
                'id_pengguna'       => $h['id_pengguna'],
                'id_pelanggan'      => $idPelanggan,
                'nama_pelanggan'    => $nama,
                'tanggal'           => date('Y-m-d H:i:s'),
                'mode_layanan'      => $h['mode_layanan'],
                'metode_pembayaran' => $h['metode_pembayaran'],
                'total'             => $total,
                'catatan'           => $h['catatan'] !== '' ? $h['catatan'] : null,
            ]);
            foreach ($items as $idMenu => $qty) {
                $harga = (float)$menus[$idMenu]['harga'];
                QueryBuilder::table('detail_pesanan')->insert([
                    'id_pesanan' => $id, 'id_menu' => $idMenu, 'jumlah' => $qty, 'harga_satuan' => $harga, 'subtotal' => $harga * $qty,
                ]);
            }
            return $id;
        });
    }

    // Ringkasan hari ini, bulan ini, tahun ini, dan seluruhnya (jumlah pesanan dan total penjualan)
    // Tetap SQL langsung karena memakai CASE WHEN dan fungsi tanggal
    public function ringkasan(?int $userId): array
    {
        $periode = [
            'hari'  => 'DATE(tanggal) = CURDATE()',
            'bulan' => 'YEAR(tanggal) = YEAR(CURDATE()) AND MONTH(tanggal) = MONTH(CURDATE())',
            'tahun' => 'YEAR(tanggal) = YEAR(CURDATE())',
        ];
        $kolom = [];
        foreach ($periode as $k => $cond) {
            $kolom[] = "COALESCE(SUM(CASE WHEN $cond THEN 1 END), 0) AS {$k}_n";
            $kolom[] = "COALESCE(SUM(CASE WHEN $cond THEN total END), 0) AS {$k}_t";
        }
        $sql = 'SELECT ' . implode(', ', $kolom) . ', COUNT(*) AS semua_n, COALESCE(SUM(total), 0) AS semua_t FROM pesanan'
             . ($userId !== null ? ' WHERE id_pengguna = :u' : '');
        return Database::query($sql, $userId !== null ? [':u' => $userId] : [])->fetch();
    }

    // Rekap penjualan per hari
    public function harian(string $a, string $b): array
    {
        return QueryBuilder::table('pesanan', 'p')
            ->selectRaw('DATE(p.tanggal) AS hari')
            ->selectRaw('COUNT(*) AS jumlah')
            ->selectRaw('SUM(p.total) AS total')
            ->where('p.tanggal', '>=', "$a 00:00:00")
            ->where('p.tanggal', '<=', "$b 23:59:59")
            ->groupBy(['hari'])
            ->orderBy('hari', 'DESC')
            ->get();
    }

    // Menu terlaris (JOIN detail_pesanan, pesanan, menu)
    public function terlaris(string $a, string $b): array
    {
        return QueryBuilder::table('detail_pesanan', 'd')
            ->select(['m.nama_menu'])
            ->selectRaw('SUM(d.jumlah) AS qty')
            ->selectRaw('SUM(d.subtotal) AS omzet')
            ->join('pesanan p', 'p.id_pesanan', 'd.id_pesanan')
            ->join('menu m', 'm.id_menu', 'd.id_menu')
            ->where('p.tanggal', '>=', "$a 00:00:00")
            ->where('p.tanggal', '<=', "$b 23:59:59")
            ->groupBy(['m.id_menu', 'm.nama_menu'])
            ->orderBy('qty', 'DESC')
            ->limit(50)
            ->get();
    }

    // Penjualan per pengguna (JOIN pesanan dan pengguna)
    public function perKasir(string $a, string $b): array
    {
        return QueryBuilder::table('pesanan', 'p')
            ->select(['u.nama', 'u.role'])
            ->selectRaw('COUNT(*) AS jumlah')
            ->selectRaw('SUM(p.total) AS total')
            ->join('pengguna u', 'u.id_pengguna', 'p.id_pengguna')
            ->where('p.tanggal', '>=', "$a 00:00:00")
            ->where('p.tanggal', '<=', "$b 23:59:59")
            ->groupBy(['u.id_pengguna', 'u.nama', 'u.role'])
            ->orderBy('total', 'DESC')
            ->get();
    }

    // Penjualan per bulan di satu tahun, dipisah Cash dan QRIS
    public function perBulan(int $tahun): array
    {
        $rows = Database::query('SELECT MONTH(tanggal) AS k, metode_pembayaran AS m, SUM(total) AS t FROM pesanan WHERE YEAR(tanggal) = :y GROUP BY MONTH(tanggal), metode_pembayaran', [':y' => $tahun])->fetchAll();
        $out = ['Cash' => array_fill(0, 12, 0), 'QRIS' => array_fill(0, 12, 0)];
        foreach ($rows as $r) $out[$r['m']][(int)$r['k'] - 1] = (float)$r['t'];
        return $out;
    }

    // Penjualan per tahun, dipisah Cash dan QRIS
    public function perTahun(): array
    {
        $rows = Database::query('SELECT YEAR(tanggal) AS k, metode_pembayaran AS m, SUM(total) AS t FROM pesanan GROUP BY YEAR(tanggal), metode_pembayaran')->fetchAll();
        $years = [(int)date('Y')];
        foreach ($rows as $r) $years[] = (int)$r['k'];
        $years = array_values(array_unique($years));
        sort($years);
        $out = ['Cash' => array_fill(0, count($years), 0), 'QRIS' => array_fill(0, count($years), 0)];
        foreach ($rows as $r) $out[$r['m']][array_search((int)$r['k'], $years, true)] = (float)$r['t'];
        return ['labels' => $years, 'series' => $out];
    }
}