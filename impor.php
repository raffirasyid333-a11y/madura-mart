<?php
/* =========================================================
   impor.php - baca file Excel (.xlsx) / CSV dan impor barang
   Tanpa library tambahan. Memakai ekstensi zip jika aktif; jika tidak,
   otomatis memakai pembaca ZIP bawaan di file ini (gzinflate).
   ========================================================= */

function xml_tanpa_ns($s) { return preg_replace('/\sxmlns="[^"]*"/', '', $s, 1); }

function indeks_kolom($huruf) {
    $n = 0;
    foreach (str_split($huruf) as $c) $n = $n * 26 + (ord($c) - 64);
    return $n - 1;
}

/* Pembaca ZIP cadangan (murni PHP) - dipakai jika ekstensi zip tidak aktif */
function zip_manual_index($path) {
    $d = @file_get_contents($path);
    if ($d === false) throw new Exception("File Excel tidak bisa dibaca.");
    $pos = strrpos($d, "PK\x05\x06");
    if ($pos === false || strlen($d) < $pos + 20) throw new Exception("File bukan .xlsx yang valid (rusak atau bukan file Excel).");
    $e = unpack('vdisk/vdc/ven/vet/Vsz/Voff', substr($d, $pos + 4, 16));
    $idx = [];
    $p = $e['off'];
    for ($i = 0; $i < $e['et']; $i++) {
        if (substr($d, $p, 4) !== "PK\x01\x02") break;
        $h = unpack('vver/vneed/vfl/vm/vt/vdt/Vcrc/Vcs/Vus/vnl/vel/vcl/vds/via/Vea/Vlo', substr($d, $p + 4, 42));
        $nama = substr($d, $p + 46, $h['nl']);
        $idx[$nama] = [$h['m'], $h['cs'], $h['lo']];
        $p += 46 + $h['nl'] + $h['el'] + $h['cl'];
    }
    return [$d, $idx];
}
function zip_manual_ambil($d, $idx, $nama) {
    if (!isset($idx[$nama])) return false;
    [$m, $cs, $lo] = $idx[$nama];
    if (substr($d, $lo, 4) !== "PK\x03\x04") return false;
    $l = unpack('vnl/vel', substr($d, $lo + 26, 4));
    $data = substr($d, $lo + 30 + $l['nl'] + $l['el'], $cs);
    if ($m === 0) return $data;
    if ($m === 8) return @gzinflate($data);
    return false;
}

function baca_xlsx($path) {
    /* Ambil isi file di dalam xlsx: pakai ZipArchive jika ada, jika tidak pakai pembaca manual */
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new Exception("File Excel tidak bisa dibuka. Pastikan formatnya .xlsx (bukan .xls).");
        $ambil = function ($nama) use ($zip) { return $zip->getFromName($nama); };
    } else {
        $zip = null;
        [$dataZip, $idxZip] = zip_manual_index($path);
        $ambil = function ($nama) use ($dataZip, $idxZip) { return zip_manual_ambil($dataZip, $idxZip, $nama); };
    }

    /* Teks bersama */
    $shared = [];
    $ss = $ambil('xl/sharedStrings.xml');
    if ($ss !== false) {
        $x = simplexml_load_string(xml_tanpa_ns($ss), 'SimpleXMLElement', LIBXML_NONET);
        if ($x) foreach ($x->si as $si) {
            $t = '';
            if (isset($si->t)) $t = (string)$si->t;
            else foreach ($si->r as $r) $t .= (string)$r->t;
            $shared[] = $t;
        }
    }

    /* Cari sheet pertama */
    $sheetPath = 'xl/worksheets/sheet1.xml';
    $wb = $ambil('xl/workbook.xml');
    $rels = $ambil('xl/_rels/workbook.xml.rels');
    if ($wb !== false && $rels !== false) {
        $w = simplexml_load_string(xml_tanpa_ns($wb), 'SimpleXMLElement', LIBXML_NONET);
        $rl = simplexml_load_string(xml_tanpa_ns($rels), 'SimpleXMLElement', LIBXML_NONET);
        if ($w && $rl && isset($w->sheets->sheet[0])) {
            $rid = (string)$w->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach ($rl->Relationship as $rel) {
                if ((string)$rel['Id'] === $rid) {
                    $tg = ltrim((string)$rel['Target'], '/');
                    $sheetPath = strpos($tg, 'xl/') === 0 ? $tg : 'xl/' . $tg;
                    break;
                }
            }
        }
    }
    $sx = $ambil($sheetPath);
    if ($zip) $zip->close();
    if ($sx === false) throw new Exception("Sheet pertama pada file Excel tidak ditemukan.");
    $s = simplexml_load_string(xml_tanpa_ns($sx), 'SimpleXMLElement', LIBXML_NONET);
    if (!$s || !isset($s->sheetData)) throw new Exception("Isi file Excel tidak terbaca.");

    $rows = [];
    foreach ($s->sheetData->row as $row) {
        $r = [];
        $next = 0;
        foreach ($row->c as $c) {
            $ci = $next;
            if (preg_match('/^([A-Z]+)/', (string)$c['r'], $m)) $ci = indeks_kolom($m[1]);
            $next = $ci + 1;
            $t = (string)$c['t'];
            if ($t === 's') $v = $shared[(int)$c->v] ?? '';
            elseif ($t === 'inlineStr') {
                $v = '';
                if (isset($c->is->t)) $v = (string)$c->is->t;
                else foreach ($c->is->r as $rr) $v .= (string)$rr->t;
            } else $v = (string)$c->v;
            $r[$ci] = trim($v);
        }
        $rows[] = $r;
    }
    return $rows;
}

function baca_csv($path) {
    $fh = fopen($path, 'r');
    if (!$fh) throw new Exception("File CSV tidak bisa dibuka.");
    $baris1 = fgets($fh);
    $d = substr_count((string)$baris1, ';') > substr_count((string)$baris1, ',') ? ';' : ',';
    rewind($fh);
    $rows = [];
    while (($line = fgetcsv($fh, 0, $d, '"', '')) !== false) {
        if ($rows === [] && isset($line[0])) $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', $line[0]);
        $rows[] = array_map('trim', $line);
    }
    fclose($fh);
    return $rows;
}

function norm_kepala($s) { return preg_replace('/[^a-z0-9]/', '', strtolower((string)$s)); }

function petakan_kolom(array $hdr) {
    $alias = [
        'kode'   => ['kode', 'kodebarang', 'sku', 'kodeproduk'],
        'nama'   => ['nama', 'namabarang', 'barang', 'produk', 'namaproduk'],
        'rak'    => ['rak', 'lokasi', 'kategori'],
        'harga'  => ['harga', 'hargasatuan', 'hargajual', 'hargabeli'],
        'jumlah' => ['stok', 'jumlah', 'qty', 'stock', 'jumlahstok'],
    ];
    $peta = [];
    foreach ($hdr as $i => $h) {
        $n = norm_kepala($h);
        foreach ($alias as $k => $list) if (!isset($peta[$k]) && in_array($n, $list, true)) $peta[$k] = $i;
    }
    $kurang = array_diff(['nama', 'rak', 'harga', 'jumlah'], array_keys($peta));
    if ($kurang) throw new Exception("Kolom wajib tidak ditemukan: " . implode(', ', $kurang) . ". Gunakan template yang disediakan (kolom: Kode, Nama, Rak, Harga, Stok).");
    return $peta;
}

function normalisasi_rak($in) {
    $t = strtolower(trim((string)$in));
    if ($t === '') return null;
    foreach (RAK_LIST as $r) if (strtolower($r) === $t) return $r;
    if (preg_match('/^(rak\s*)?(\d{1,2})$/', $t, $m) && isset(RAK_LIST[(int)$m[2] - 1])) return RAK_LIST[(int)$m[2] - 1];
    /* cocokkan nama di dalam kurung, mis. "snack" atau "Snack & Permen" */
    foreach (RAK_LIST as $r) {
        $label = preg_match('/\((.+)\)/', $r, $m) ? strtolower($m[1]) : strtolower($r);
        if ($t === $label || strpos($t, $label) !== false || (strlen($t) >= 4 && strpos($label, $t) !== false)) return $r;
    }
    return null;
}

function ke_angka($v) {
    $v = trim((string)$v);
    if ($v === '') return 0;
    if (is_numeric($v)) return (int)round((float)$v);
    return (int)preg_replace('/[^\d]/', '', $v);
}

/* Baca file upload -> daftar baris data [nomorBaris, kode, nama, rak, harga, jumlah] */
function baca_file_impor(array $file) {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $e = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        throw new Exception($e === UPLOAD_ERR_NO_FILE ? "Pilih file Excel terlebih dahulu." : ($e === UPLOAD_ERR_INI_SIZE || $e === UPLOAD_ERR_FORM_SIZE ? "File terlalu besar." : "Upload file gagal."));
    }
    if ($file['size'] > 2 * 1024 * 1024) throw new Exception("File terlalu besar (maks. 2 MB).");
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv'], true)) throw new Exception("Format file harus .xlsx atau .csv.");

    /* Deteksi format dari isi file: xlsx adalah ZIP (diawali "PK"), sehingga
       .xlsx yang salah ekstensi tetap terbaca dan CSV yang diberi ekstensi .xlsx tidak error */
    $kepala = (string)@file_get_contents($file['tmp_name'], false, null, 0, 4);
    $adalahZip = strncmp($kepala, "PK", 2) === 0;
    if ($ext === 'xlsx' && !$adalahZip && strncmp($kepala, "\xD0\xCF\x11\xE0", 4) === 0)
        throw new Exception("File ini berformat Excel lama (.xls). Buka di Excel lalu Save As ke format .xlsx.");
    $semua = $adalahZip ? baca_xlsx($file['tmp_name']) : baca_csv($file['tmp_name']);

    /* baris header = baris pertama yang tidak kosong */
    $idxHeader = null;
    foreach ($semua as $i => $r) { if (array_filter($r, fn($x) => $x !== '')) { $idxHeader = $i; break; } }
    if ($idxHeader === null) throw new Exception("File kosong.");
    $peta = petakan_kolom($semua[$idxHeader]);

    $out = [];
    foreach ($semua as $i => $r) {
        if ($i <= $idxHeader) continue;
        if (!array_filter($r, fn($x) => $x !== '')) continue;
        $g = fn($k) => isset($peta[$k]) ? ($r[$peta[$k]] ?? '') : '';
        $out[] = [$i + 1, strtoupper(bersih($g('kode'))), bersih($g('nama')), (string)$g('rak'), ke_angka($g('harga')), ke_angka($g('jumlah'))];
    }
    if (!$out) throw new Exception("Tidak ada data barang pada file.");
    if (count($out) > MAKS_BARIS_IMPOR) throw new Exception("Maksimal " . MAKS_BARIS_IMPOR . " baris per impor.");
    return $out;
}

/* Terapkan impor ke database (semua atau tidak sama sekali) */
function impor_barang(array $rows, $namaFile, $petugas) {
    return trx(function () use ($rows, $namaFile, $petugas) {
        global $koneksi;
        $err = [];
        $detail = [];
        $baru = 0; $tambah = 0; $total = 0; $qty = 0;

        foreach ($rows as [$no, $kode, $nama, $rakIn, $harga, $jml]) {
            $rak = normalisasi_rak($rakIn);
            if ($rak === null) { $err[] = "Baris $no: rak \"$rakIn\" tidak dikenal."; continue; }
            if ($harga <= 0)   { $err[] = "Baris $no: harga harus lebih dari 0."; continue; }
            if ($jml <= 0)     { $err[] = "Baris $no: stok harus lebih dari 0."; continue; }
            if ($kode !== '' && !preg_match('/^[A-Z][0-9]{2,3}$/', $kode)) { $err[] = "Baris $no: kode \"$kode\" tidak valid (format 1 huruf + 2 angka, mis. A01)."; continue; }
            if ($kode === '' && $nama === '') { $err[] = "Baris $no: kode dan nama sama-sama kosong."; continue; }
            if (mb_strlen($nama) > 150) { $err[] = "Baris $no: nama terlalu panjang."; continue; }

            $b = null;
            if ($kode !== '') $b = fetchOne("SELECT id, kode, nama, rak FROM stok WHERE kode = ? FOR UPDATE", "s", $kode);
            elseif ($nama !== '') $b = fetchOne("SELECT id, kode, nama, rak FROM stok WHERE nama = ? AND rak = ? FOR UPDATE", "ss", $nama, $rak);

            if ($b) {
                q("UPDATE stok SET stok = stok + ?, harga = ? WHERE id = ?", "iii", $jml, $harga, $b['id']);
                $kode = $b['kode']; $nama = $b['nama']; $rak = $b['rak'];
                $tambah++;
            } else {
                if ($nama === '') { $err[] = "Baris $no: kode $kode belum ada, nama barang wajib diisi."; continue; }
                $dup = fetchOne("SELECT kode FROM stok WHERE nama = ? AND rak = ?", "ss", $nama, $rak);
                if ($dup) { $err[] = "Baris $no: \"$nama\" sudah ada di $rak dengan kode " . $dup['kode'] . "."; continue; }
                $nRak = (int)fetchOne("SELECT COUNT(*) c FROM stok WHERE rak = ?", "s", $rak)['c'];
                if ($nRak >= MAKS_BARANG_PER_RAK) { $err[] = "Baris $no: $rak sudah penuh (maksimal " . MAKS_BARANG_PER_RAK . " barang per rak)."; continue; }
                if ($kode === '') $kode = kode_berikut($rak);
                q("INSERT INTO stok (kode, nama, rak, stok, harga) VALUES (?, ?, ?, ?, ?)", "sssii", $kode, $nama, $rak, $jml, $harga);
                $baru++;
            }
            $sub = $harga * $jml;
            $total += $sub; $qty += $jml;
            $detail[] = [$kode, $nama, $rak, $harga, $jml, $sub];
        }

        if ($err) {
            $lebih = count($err) > 8 ? " (+" . (count($err) - 8) . " kesalahan lain)" : "";
            throw new Exception("Impor dibatalkan, tidak ada data yang tersimpan. " . implode(" ", array_slice($err, 0, 8)) . $lebih);
        }

        $label = "Import Excel: " . count($detail) . " barang (" . mb_substr($namaFile, 0, 60) . ")";
        q("INSERT INTO riwayat (waktu, karyawan, nama, rak, jenis, pembayaran, harga, jumlah, total, dibayar, kembalian)
           VALUES (?, ?, ?, 'Multi-Rak', 'Masuk', '-', 0, ?, ?, 0, 0)",
          "sssii", date("Y-m-d H:i:s"), $petugas, $label, $qty, $total);
        $rid = mysqli_insert_id($koneksi);
        foreach ($detail as [$kd, $nm, $rk, $hg, $jm, $sb]) {
            q("INSERT INTO riwayat_detail (riwayat_id, kode, nama, rak, harga, jumlah, subtotal) VALUES (?, ?, ?, ?, ?, ?, ?)",
              "isssiii", $rid, $kd, $nm, $rk, $hg, $jm, $sb);
        }
        return ['baru' => $baru, 'tambah' => $tambah, 'qty' => $qty];
    });
}