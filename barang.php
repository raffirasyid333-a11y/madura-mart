<?php
/* =========================================================
   barang.php - tambah barang langsung dari web (tanpa Excel)
   - Rak ditentukan OTOMATIS dari nama barang (atau dipilih manual)
   - Kode barang dibuat OTOMATIS sesuai rak (A01, B07, ...)
   Aturan pencocokan dipakai bersama oleh PHP (server) dan JavaScript (pratinjau).
   ========================================================= */

/* Kata kunci per kategori rak bawaan (kunci = isi di dalam kurung nama rak, huruf kecil).
   Cocok jika nama barang memiliki kata yang DIAWALI kata kunci. Kata kunci lebih panjang = lebih spesifik = skor lebih tinggi. */
const KATA_KUNCI_RAK = [
    'makanan' => ['mie', 'mi instan', 'indomie', 'sedap', 'supermi', 'pop mie', 'bihun', 'soun', 'sosis', 'nugget', 'bakso', 'roti',
        'bubur', 'sarden', 'kornet', 'abon', 'nasi', 'lontong', 'ayam', 'ikan', 'keju', 'selai', 'sereal', 'oatmeal', 'frozen', 'makanan'],
    'minuman' => ['teh', 'kopi', 'air mineral', 'aqua', 'le minerale', 'cleo', 'vit ', 'sosro', 'pucuk', 'jus', 'soda', 'cola', 'coca',
        'sprite', 'fanta', 'pocari', 'mizone', 'isotonik', 'sirup', 'marjan', 'nutrisari', 'good day', 'kapal api', 'fruit tea', 'tea', 'milo',
        'minuman', 'minum', 'energen', 'extra joss', 'kratingdaeng', 'cincau'],
    'kebutuhan rumah' => ['sunlight', 'rinso', 'detergen', 'deterjen', 'sabun cuci', 'sabun cair cuci', 'pembersih', 'pel ', 'wipol', 'pewangi', 'molto',
        'soklin', 'daia', 'attack', 'baygon', 'hit ', 'obat nyamuk', 'tisu', 'tissue', 'kantong', 'plastik', 'sapu', 'sikat', 'spons',
        'karbol', 'bayclin', 'pemutih', 'lilin', 'korek', 'piring', 'gelas', 'ember', 'rumah', 'pengharum', 'kamper', 'stella'],
    'snack & permen' => ['chitato', 'lays', 'taro', 'cheetos', 'qtela', 'kerupuk', 'keripik', 'biskuit', 'wafer', 'coklat', 'cokelat',
        'silverqueen', 'permen', 'kopiko', 'relaxa', 'mentos', 'nano nano', 'chocolatos', 'oreo', 'roma', 'tango', 'beng', 'good time',
        'pilus', 'kacang', 'popcorn', 'snack', 'jelly', 'agar', 'chiki', 'cookies', 'malkist', 'gery', 'regal', 'sari gandum'],
    'bumbu & sembako' => ['beras', 'gula', 'minyak goreng', 'minyak', 'garam', 'tepung', 'telur', 'bawang', 'cabai', 'cabe', 'kecap', 'saus', 'sambal',
        'terigu', 'bumbu', 'royco', 'masako', 'merica', 'lada', 'ketumbar', 'santan', 'kara', 'bango', 'sasa', 'ladaku', 'kunyit', 'jahe',
        'mentega', 'margarin', 'blue band', 'maizena', 'tomat', 'sembako', 'kacang hijau', 'kacang tanah'],
    'susu & bayi' => ['susu', 'dancow', 'bendera', 'frisian', 'ultra milk', 'indomilk', 'sgm', 'bebelac', 'nutrilon', 'lactogen', 'popok',
        'pampers', 'mamypoko', 'sweety', 'bayi', 'baby', 'telon', 'cussons baby', 'zwitsal', 'cerelac', 'nestle', 'mpasi', 'dot ', 'balita', 'anak'],
    'perawatan tubuh' => ['sabun mandi', 'sabun', 'lifebuoy', 'lux', 'dettol', 'shampo', 'shampoo', 'sunsilk', 'pantene', 'clear', 'rejoice',
        'pasta gigi', 'pepsodent', 'closeup', 'sikat gigi', 'ciptadent', 'deodoran', 'rexona', 'parfum', 'body lotion', 'lotion', 'handbody',
        'citra', 'vaseline', 'pembalut', 'charm', 'laurier', 'softex', 'cukur', 'gillette', 'facial', 'masker wajah', 'bedak', 'lipstik',
        'pelembab', 'garnier', 'ponds', 'pond\'s', 'perawatan'],
    'obat & kesehatan' => ['paracetamol', 'panadol', 'bodrex', 'paramex', 'promag', 'mylanta', 'antangin', 'tolak angin', 'obat', 'vitamin',
        'enervon', 'redoxon', 'betadine', 'plester', 'hansaplast', 'perban', 'kapas', 'alkohol', 'kayu putih', 'balsem', 'counterpain',
        'salonpas', 'oralit', 'decolgen', 'neozep', 'komix', 'obh', 'termometer', 'masker medis', 'hand sanitizer', 'antiseptik', 'batuk',
        'flu', 'kesehatan', 'herbal'],
    'alat tulis & elektronik' => ['pulpen', 'pena', 'pensil', 'buku', 'penghapus', 'penggaris', 'spidol', 'kertas', 'amplop', 'isolasi', 'lem ',
        'gunting', 'stapler', 'staples', 'map ', 'binder', 'tipe-x', 'tipex', 'kalkulator', 'baterai', 'batre', 'charger', 'kabel',
        'earphone', 'headset', 'lampu', 'stop kontak', 'colokan', 'flashdisk', 'mouse', 'powerbank', 'senter', 'voucher', 'pulsa',
        'alat tulis', 'elektronik'],
];

/* Kata kunci untuk setiap rak yang ada sekarang: rak bawaan (daftar di atas) + kata dari nama rak itu sendiri
   (sehingga rak buatan sendiri, mis. "Frozen Food", ikut dikenali). Hasil: [nama rak => [kata kunci...]] */
function aturan_rak() {
    $hasil = [];
    foreach (RAK_LIST as $rak) {
        $isi = preg_match('/\((.+)\)\s*$/', $rak, $m) ? $m[1] : $rak;
        $isi = mb_strtolower(bersih($isi));
        $kw = KATA_KUNCI_RAK[$isi] ?? [];
        $kw[] = $isi;
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $isi, -1, PREG_SPLIT_NO_EMPTY) as $w) {
            if (mb_strlen($w) >= 4 && !in_array($w, ['dan', 'rak'], true)) $kw[] = $w;
        }
        $hasil[$rak] = array_values(array_unique($kw));
    }
    return $hasil;
}

/* Tebak rak dari nama barang. Urutan:
   1) Barang dengan nama yang sama sudah ada -> pakai rak barang itu
   2) Kata kunci terbanyak/terpanjang yang cocok
   Mengembalikan nama rak, atau null jika tidak dikenali. */
function tebak_rak($nama) {
    $n = mb_strtolower(bersih($nama));
    if ($n === '') return null;
    $ada = fetchOne("SELECT rak FROM stok WHERE nama = ? ORDER BY id LIMIT 1", "s", $n);
    if ($ada) return $ada['rak'];
    $terbaik = null; $skorMax = 0;
    foreach (aturan_rak() as $rak => $kws) {
        $skor = 0;
        foreach ($kws as $k) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($k, '/') . '/u', $n)) $skor += mb_strlen($k);
        }
        if ($skor > $skorMax) { $skorMax = $skor; $terbaik = $rak; }
    }
    return $terbaik;
}

/* Tambah satu barang baru. $rakPilih kosong = otomatis.
   Jika barang yang sama (nama + rak) sudah ada, stok ditambah dan harga diperbarui.
   Setiap penambahan tercatat di Riwayat sebagai "Masuk". */
function tambah_barang($nama, $rakPilih, $harga, $jumlah, $petugas) {
    $nama = bersih($nama);
    if ($nama === '') throw new Exception("Nama barang wajib diisi!");
    if (mb_strlen($nama) > 150) throw new Exception("Nama barang terlalu panjang (maks. 150 karakter).");
    if ($harga <= 0) throw new Exception("Harga harus lebih dari 0!");
    if ($jumlah <= 0) throw new Exception("Jumlah stok harus lebih dari 0!");
    if (!RAK_LIST) throw new Exception("Belum ada rak. Tambahkan rak dulu sebelum memasukkan barang.");

    $otomatis = ($rakPilih === '' || $rakPilih === null);
    if ($otomatis) {
        $rak = tebak_rak($nama);
        if ($rak === null) throw new Exception("Rak untuk \"$nama\" tidak bisa dikenali otomatis. Pilih rak secara manual.");
    } else {
        $rak = (string)$rakPilih;
        if (!in_array($rak, RAK_LIST, true)) throw new Exception("Rak tidak valid!");
    }

    return trx(function () use ($nama, $rak, $harga, $jumlah, $petugas, $otomatis) {
        global $koneksi;
        /* kunci baris rak supaya dua penambahan bersamaan tidak mendapat kode yang sama */
        if (!fetchOne("SELECT id FROM rak WHERE nama = ? FOR UPDATE", "s", $rak)) throw new Exception("Rak tidak ditemukan.");

        $b = fetchOne("SELECT id, kode, nama FROM stok WHERE nama = ? AND rak = ? FOR UPDATE", "ss", $nama, $rak);
        if ($b) {
            q("UPDATE stok SET stok = stok + ?, harga = ? WHERE id = ?", "iii", $jumlah, $harga, $b['id']);
            $kode = $b['kode']; $namaFinal = $b['nama']; $baru = false;
        } else {
            $nRak = (int)fetchOne("SELECT COUNT(*) c FROM stok WHERE rak = ?", "s", $rak)['c'];
            if ($nRak >= MAKS_BARANG_PER_RAK) throw new Exception("$rak sudah penuh (maksimal " . MAKS_BARANG_PER_RAK . " barang per rak).");
            $kode = kode_berikut($rak);
            $namaFinal = $nama; $baru = true;
            q("INSERT INTO stok (kode, nama, rak, stok, harga) VALUES (?, ?, ?, ?, ?)", "sssii", $kode, $namaFinal, $rak, $jumlah, $harga);
        }

        $sub = $harga * $jumlah;
        q("INSERT INTO riwayat (waktu, karyawan, nama, rak, jenis, pembayaran, harga, jumlah, total, dibayar, kembalian)
           VALUES (?, ?, ?, ?, 'Masuk', '-', ?, ?, ?, 0, 0)",
          "ssssiii", date("Y-m-d H:i:s"), $petugas, $namaFinal, $rak, $harga, $jumlah, $sub);
        $rid = mysqli_insert_id($koneksi);
        q("INSERT INTO riwayat_detail (riwayat_id, kode, nama, rak, harga, jumlah, subtotal) VALUES (?, ?, ?, ?, ?, ?, ?)",
          "isssiii", $rid, $kode, $namaFinal, $rak, $harga, $jumlah, $sub);

        return ['kode' => $kode, 'nama' => $namaFinal, 'rak' => $rak, 'baru' => $baru, 'otomatis' => $otomatis, 'jumlah' => $jumlah];
    });
}