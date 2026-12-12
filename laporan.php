<?php
/* =========================================================
   laporan.php - query & helper laporan (khusus Kepala Toko)
   Laporan: transaksi, produk (per produk), karyawan
   ========================================================= */

function tgl_valid($s) {
    if (!is_string($s)) return false;
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}
/* Rentang tanggal dari ?dari=&sampai= (bawaan: awal bulan ini s/d hari ini) */
function rentang_laporan() {
    $dari   = tgl_valid($_GET['dari'] ?? null)   ? $_GET['dari']   : date('Y-m-01');
    $sampai = tgl_valid($_GET['sampai'] ?? null) ? $_GET['sampai'] : date('Y-m-d');
    if ($dari > $sampai) [$dari, $sampai] = [$sampai, $dari];
    return [$dari, $sampai];
}
function url_lap($lap, $dari, $sampai, array $x = []) {
    return 'index.php?' . http_build_query(['lap' => $lap, 'dari' => $dari, 'sampai' => $sampai] + $x) . '#laporan';
}
function csv_aman($v) {
    return (is_string($v) && preg_match('/^[=+\-@\t\r]/', $v)) ? "'" . $v : $v;
}

/* ---------- Laporan transaksi ---------- */
function lap_transaksi($dari, $sampai) {
    $rows = fetchAll("SELECT * FROM riwayat WHERE DATE(waktu) BETWEEN ? AND ? ORDER BY waktu DESC, id DESC", "ss", $dari, $sampai);
    $s = ['jual' => 0, 'n_jual' => 0, 'piutang' => 0, 'n_masuk' => 0, 'nilai_masuk' => 0, 'n_rusak' => 0, 'unit_rusak' => 0];
    $metode = [];
    foreach ($rows as $r) {
        if ($r['jenis'] === 'Keluar') {
            $s['jual'] += (int)$r['total']; $s['n_jual']++;
            $m = $r['pembayaran'];
            $metode[$m] = $metode[$m] ?? ['n' => 0, 'total' => 0];
            $metode[$m]['n']++; $metode[$m]['total'] += (int)$r['total'];
            if ($m === 'Paylater / Piutang') $s['piutang'] += (int)$r['total'];
        } elseif ($r['jenis'] === 'Masuk') {
            $s['n_masuk']++; $s['nilai_masuk'] += (int)$r['total'];
        } else {
            $s['n_rusak']++; $s['unit_rusak'] += (int)$r['jumlah'];
        }
    }
    uasort($metode, fn($a, $b) => $b['total'] <=> $a['total']);
    return ['rows' => $rows, 's' => $s, 'metode' => $metode];
}

/* ---------- Laporan produk (per produk) ---------- */
function lap_produk($dari, $sampai) {
    $rows = fetchAll("SELECT d.kode, d.nama, d.rak,
            SUM(CASE WHEN r.jenis = 'Keluar' THEN d.jumlah ELSE 0 END)   AS terjual,
            SUM(CASE WHEN r.jenis = 'Keluar' THEN d.subtotal ELSE 0 END) AS pendapatan,
            SUM(CASE WHEN r.jenis = 'Masuk'  THEN d.jumlah ELSE 0 END)   AS masuk,
            SUM(CASE WHEN r.jenis = 'Rusak'  THEN d.jumlah ELSE 0 END)   AS rusak,
            MAX(s.stok) AS stok_now
        FROM riwayat_detail d
        JOIN riwayat r ON r.id = d.riwayat_id
        LEFT JOIN stok s ON s.kode = d.kode
        WHERE DATE(r.waktu) BETWEEN ? AND ?
        GROUP BY d.kode, d.nama, d.rak
        ORDER BY terjual DESC, d.nama", "ss", $dari, $sampai);
    $t = ['terjual' => 0, 'pendapatan' => 0, 'masuk' => 0, 'rusak' => 0];
    foreach ($rows as &$r) {
        foreach (['terjual', 'pendapatan', 'masuk', 'rusak'] as $k) { $r[$k] = (int)$r[$k]; $t[$k] += $r[$k]; }
        $r['stok_now'] = $r['stok_now'] === null ? null : (int)$r['stok_now'];
    }
    unset($r);
    return ['rows' => $rows, 't' => $t];
}
function lap_produk_detail($kode, $dari, $sampai) {
    $b = fetchOne("SELECT kode, nama, rak, stok, harga FROM stok WHERE kode = ?", "s", $kode);
    $rows = fetchAll("SELECT r.id, r.waktu, r.karyawan, r.jenis, r.pembayaran, d.nama, d.harga, d.jumlah, d.subtotal
        FROM riwayat_detail d JOIN riwayat r ON r.id = d.riwayat_id
        WHERE d.kode = ? AND DATE(r.waktu) BETWEEN ? AND ?
        ORDER BY r.waktu DESC, r.id DESC", "sss", $kode, $dari, $sampai);
    return ['barang' => $b, 'rows' => $rows];
}

/* ---------- Laporan karyawan ---------- */
function lap_karyawan($dari, $sampai) {
    $stat = [];
    foreach (fetchAll("SELECT karyawan,
            SUM(jenis = 'Keluar') AS n_jual,
            SUM(CASE WHEN jenis = 'Keluar' THEN jumlah ELSE 0 END) AS unit_jual,
            SUM(CASE WHEN jenis = 'Keluar' THEN total ELSE 0 END)  AS total_jual,
            SUM(jenis = 'Masuk') AS n_masuk,
            SUM(CASE WHEN jenis = 'Masuk' THEN jumlah ELSE 0 END)  AS unit_masuk,
            SUM(jenis = 'Rusak') AS n_rusak,
            SUM(CASE WHEN jenis = 'Rusak' THEN jumlah ELSE 0 END)  AS unit_rusak
        FROM riwayat WHERE DATE(waktu) BETWEEN ? AND ? GROUP BY karyawan", "ss", $dari, $sampai) as $r) {
        $stat[$r['karyawan']] = $r;
    }
    $kosong = ['n_jual' => 0, 'unit_jual' => 0, 'total_jual' => 0, 'n_masuk' => 0, 'unit_masuk' => 0, 'n_rusak' => 0, 'unit_rusak' => 0];
    $rows = [];
    foreach (fetchAll("SELECT id, nama, username, jabatan FROM karyawan ORDER BY jabatan = 'Kepala Toko' DESC, id") as $k) {
        $key = $k['nama'] . ' (' . $k['jabatan'] . ')';
        $rows[] = ['id' => $k['jabatan'] === 'Kepala Toko' ? '-' : id_karyawan($k['id']), 'nama' => $k['nama'], 'jabatan' => $k['jabatan']] + array_map('intval', $stat[$key] ?? $kosong) ;
        unset($stat[$key]);
    }
    foreach ($stat as $nm => $r) { /* petugas yang akunnya sudah dihapus */
        $rows[] = ['id' => '-', 'nama' => $nm . ' [akun dihapus]', 'jabatan' => ''] + array_map('intval', array_intersect_key($r, $kosong));
    }
    usort($rows, fn($a, $b) => $b['total_jual'] <=> $a['total_jual']);
    $t = array_fill_keys(array_keys($kosong), 0);
    foreach ($rows as $r) foreach ($t as $k => $_) $t[$k] += $r[$k];
    return ['rows' => $rows, 't' => $t];
}

/* ---------- Ekspor Excel (.xlsx) ----------
   Tanpa library & tanpa ekstensi zip: file ZIP/XLSX dibuat manual. */
function xlsx_xml($s) {
    $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string)$s); /* buang karakter tak valid di XML */
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}
function xlsx_huruf($n) { /* 0 => A, 25 => Z, 26 => AA */
    $h = '';
    for ($n++; $n > 0; $n = intdiv($n - 1, 26)) $h = chr(65 + ($n - 1) % 26) . $h;
    return $h;
}
function xlsx_zip(array $files) {
    $out = ''; $cd = ''; $n = 0;
    $t = ((int)date('G') << 11) | ((int)date('i') << 5) | ((int)date('s') >> 1);
    $d = (((int)date('Y') - 1980) << 9) | ((int)date('n') << 5) | (int)date('j');
    foreach ($files as $nama => $isi) {
        $crc = crc32($isi);
        $m = 0; $data = $isi;
        if (function_exists('gzdeflate')) {
            $z = gzdeflate($isi, 6);
            if ($z !== false && strlen($z) < strlen($isi)) { $m = 8; $data = $z; }
        }
        $cs = strlen($data); $us = strlen($isi); $nl = strlen($nama);
        $off = strlen($out);
        $out .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, $m, $t, $d, $crc, $cs, $us, $nl, 0) . $nama . $data;
        $cd  .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, $m, $t, $d, $crc, $cs, $us, $nl, 0, 0, 0, 0, 0, $off) . $nama;
        $n++;
    }
    return $out . $cd . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($cd), strlen($out), 0);
}
/* $header = array judul kolom, $data = array baris. Angka (int/float) menjadi sel angka berformat 1.000; selain itu teks. */
function xlsx_buat($namaSheet, array $header, array $data) {
    $kolom = count($header);
    $lebar = [];
    foreach ($header as $i => $hd) $lebar[$i] = mb_strlen((string)$hd) + 4;
    $rows = '<row r="1">';
    foreach ($header as $i => $hd)
        $rows .= '<c r="' . xlsx_huruf($i) . '1" s="1" t="inlineStr"><is><t>' . xlsx_xml($hd) . '</t></is></c>';
    $rows .= '</row>';
    $no = 2;
    foreach ($data as $r) {
        $rows .= '<row r="' . $no . '">';
        $i = 0;
        foreach ($r as $v) {
            $ref = xlsx_huruf($i) . $no;
            if (is_int($v) || is_float($v)) {
                $rows .= '<c r="' . $ref . '" s="2"><v>' . $v . '</v></c>';
                $len = strlen(number_format($v, 0, ',', '.'));
            } else {
                $v = (string)$v;
                if ($v !== '') $rows .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . xlsx_xml($v) . '</t></is></c>';
                $len = mb_strlen($v);
            }
            if ($len + 2 > ($lebar[$i] ?? 0)) $lebar[$i] = $len + 2;
            $i++;
        }
        $rows .= '</row>';
        $no++;
    }
    $cols = '';
    foreach ($lebar as $i => $w) $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . min(max($w, 8), 60) . '" customWidth="1"/>';
    $akhir = xlsx_huruf($kolom - 1) . ($no - 1);
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/><cols>' . $cols . '</cols><sheetData>' . $rows . '</sheetData>'
        . '<autoFilter ref="A1:' . $akhir . '"/>'
        . '<pageMargins left="0.75" right="0.75" top="1" bottom="1" header="0.5" footer="0.5"/></worksheet>';

    return xlsx_zip([
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . xlsx_xml($namaSheet) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF2B4C4F"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center"/></xf><xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        'xl/worksheets/sheet1.xml' => $sheet,
    ]);
}

function export_laporan($jenis, $dari, $sampai) {
    if ($jenis === 'transaksi') {
        $judul = 'Transaksi';
        $hdr = ["No Invoice", "Waktu", "Petugas", "Jenis", "Metode Bayar", "Daftar Barang", "Total Qty", "Total"];
        $data = [];
        foreach (lap_transaksi($dari, $sampai)['rows'] as $r)
            $data[] = [no_invoice($r), $r['waktu'], $r['karyawan'], $r['jenis'], $r['pembayaran'], $r['nama'], (int)$r['jumlah'], $r['jenis'] === 'Rusak' ? 0 : (int)$r['total']];
    } elseif ($jenis === 'produk') {
        $judul = 'Produk';
        $hdr = ["Kode", "Nama", "Rak", "Terjual", "Pendapatan", "Masuk", "Rusak", "Stok Saat Ini"];
        $data = [];
        foreach (lap_produk($dari, $sampai)['rows'] as $r)
            $data[] = [$r['kode'] ?? '-', $r['nama'], $r['rak'], $r['terjual'], $r['pendapatan'], $r['masuk'], $r['rusak'], $r['stok_now'] ?? '-'];
    } else {
        $jenis = 'karyawan';
        $judul = 'Karyawan';
        $hdr = ["ID", "Nama", "Jabatan", "Transaksi Penjualan", "Unit Terjual", "Total Penjualan", "Transaksi Barang Masuk", "Unit Masuk", "Transaksi Rusak", "Unit Rusak"];
        $data = [];
        foreach (lap_karyawan($dari, $sampai)['rows'] as $r)
            $data[] = [$r['id'], $r['nama'], $r['jabatan'], $r['n_jual'], $r['unit_jual'], $r['total_jual'], $r['n_masuk'], $r['unit_masuk'], $r['n_rusak'], $r['unit_rusak']];
    }
    $xlsx = xlsx_buat('Laporan ' . $judul, $hdr, $data);
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="laporan_' . $jenis . '_' . $dari . '_sd_' . $sampai . '.xlsx"');
    header('Content-Length: ' . strlen($xlsx));
    header('Cache-Control: no-store');
    echo $xlsx;
    exit;
}
