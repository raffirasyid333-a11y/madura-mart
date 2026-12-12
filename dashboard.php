<?php
/* =========================================================
   dashboard.php - data grafik untuk tab Dashboard (khusus Kepala Toko)
   Hanya berisi fungsi pengambil data; tampilan ada di index.php + dashboard.js
   ========================================================= */

function data_dashboard($hari = 30) {
    $hari  = max(7, min(90, (int)$hari));
    $mulai = date('Y-m-d', strtotime('-' . ($hari - 1) . ' days'));
    $akhir = date('Y-m-d');

    /* 1. Tren harian (hari tanpa transaksi tetap muncul dengan nilai 0) */
    $peta = [];
    foreach (fetchAll("SELECT DATE(waktu) tgl, SUM(total) t, COUNT(*) n
                       FROM riwayat WHERE jenis = 'Keluar' AND DATE(waktu) BETWEEN ? AND ?
                       GROUP BY DATE(waktu)", "ss", $mulai, $akhir) as $r) {
        $peta[$r['tgl']] = [(int)$r['t'], (int)$r['n']];
    }
    $tren = [];
    for ($i = $hari - 1; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $tren[] = ['tgl' => $d, 'total' => $peta[$d][0] ?? 0, 'n' => $peta[$d][1] ?? 0];
    }

    /* 2. Produk terlaris (berdasarkan unit terjual) */
    $terlaris = fetchAll("SELECT d.kode, d.nama, SUM(d.jumlah) unit, SUM(d.subtotal) omzet
        FROM riwayat_detail d JOIN riwayat r ON r.id = d.riwayat_id
        WHERE r.jenis = 'Keluar' AND DATE(r.waktu) BETWEEN ? AND ?
        GROUP BY d.kode, d.nama ORDER BY unit DESC, omzet DESC LIMIT 6", "ss", $mulai, $akhir);
    foreach ($terlaris as &$t) { $t['unit'] = (int)$t['unit']; $t['omzet'] = (int)$t['omzet']; }
    unset($t);

    /* 3. Komposisi metode pembayaran */
    $metode = fetchAll("SELECT pembayaran m, COUNT(*) n, SUM(total) t
        FROM riwayat WHERE jenis = 'Keluar' AND DATE(waktu) BETWEEN ? AND ?
        GROUP BY pembayaran ORDER BY t DESC", "ss", $mulai, $akhir);
    foreach ($metode as &$m) { $m['n'] = (int)$m['n']; $m['t'] = (int)$m['t']; }
    unset($m);

    /* 4. Perbandingan 7 hari terakhir vs 7 hari sebelumnya */
    $ambil = fn($a, $b) => (int)(fetchOne("SELECT COALESCE(SUM(total),0) t FROM riwayat
        WHERE jenis = 'Keluar' AND DATE(waktu) BETWEEN ? AND ?", "ss", $a, $b)['t']);
    $now  = $ambil(date('Y-m-d', strtotime('-6 days')), $akhir);
    $prev = $ambil(date('Y-m-d', strtotime('-13 days')), date('Y-m-d', strtotime('-7 days')));

    return ['tren' => $tren, 'terlaris' => $terlaris, 'metode' => $metode,
            'minggu_ini' => $now, 'minggu_lalu' => $prev, 'hari' => $hari];
}
