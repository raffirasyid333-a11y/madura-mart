<?php
/* =========================================================
   fungsi.php  - helper bersama (session, DB, login, CSRF)
   ========================================================= */
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
    session_start();
}
date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/koneksi.php';
mysqli_set_charset($koneksi, "utf8mb4");

/* ---------- Konfigurasi toko (ubah sesuai kebutuhan) ---------- */
const NAMA_TOKO   = "Madura Mart";
const ALAMAT_TOKO = "Jl. Raya Rongawi Kuno No. 123, Madura, Jawa Timur";
const TELP_TOKO   = "Telp. 0812-420-6767";

/* Rak bawaan (dipakai untuk mengisi tabel rak saat setup). Rak tambahan disimpan di database. */
const RAK_DEFAULT = [
    "Rak 1 (Makanan)" => "A",
    "Rak 2 (Minuman)" => "B",
    "Rak 3 (Kebutuhan Rumah)" => "C",
    "Rak 4 (Snack & Permen)" => "D",
    "Rak 5 (Bumbu & Sembako)" => "E",
    "Rak 6 (Susu & Bayi)" => "F",
    "Rak 7 (Perawatan Tubuh)" => "G",
    "Rak 8 (Obat & Kesehatan)" => "H",
    "Rak 9 (Alat Tulis & Elektronik)" => "I"
];
const JABATAN    = ["Kepala Toko", "Karyawan"];
/* Password & PIN awal untuk karyawan baru (Kepala Toko tidak bisa mengisi/mengubahnya; karyawan menggantinya sendiri di menu Akun Saya) */
const PASSWORD_AWAL_KARYAWAN = "karyawan123";
const PIN_AWAL_KARYAWAN      = "123456";
const MAKS_BARANG_PER_RAK = 100;   /* batas jumlah jenis barang per rak */
const MAKS_BARIS_IMPOR     = 100;   /* batas baris per sekali import */
const METODE     = ["Tunai", "QRIS", "GoPay", "OVO", "ShopeePay", "DANA", "Transfer Bank", "Kartu Debit/Kredit", "Paylater / Piutang"];

/* ---------- Helper umum ---------- */
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function rp($n) { return "Rp " . number_format((int)$n, 0, ',', '.'); }
function bersih($s) { return trim(preg_replace('/\s+/', ' ', (string)$s)); }

function q($sql, $types = "", ...$p) {
    global $koneksi;
    $st = mysqli_prepare($koneksi, $sql);
    if ($types !== "") mysqli_stmt_bind_param($st, $types, ...$p);
    mysqli_stmt_execute($st);
    return $st;
}
function fetchAll($sql, $types = "", ...$p) {
    return mysqli_fetch_all(mysqli_stmt_get_result(q($sql, $types, ...$p)), MYSQLI_ASSOC);
}
function fetchOne($sql, $types = "", ...$p) {
    $r = fetchAll($sql, $types, ...$p);
    return $r[0] ?? null;
}
function trx(callable $fn) {
    global $koneksi;
    mysqli_begin_transaction($koneksi);
    try {
        $r = $fn();
        mysqli_commit($koneksi);
        return $r;
    } catch (Throwable $e) {
        mysqli_rollback($koneksi);
        throw $e;
    }
}
function pesan_error(Throwable $e) {
    return $e instanceof mysqli_sql_exception ? "Terjadi kesalahan database. Coba lagi." : $e->getMessage();
}
function flash($tipe, $pesan, $tab) {
    $_SESSION['flash'] = [$tipe, $pesan];
    header("Location: index.php#" . $tab);
    exit;
}


/* ---------- Rak barang (dinamis, disimpan di tabel `rak`) ---------- */
function rak_tabel_ada() {
    global $koneksi;
    $t = mysqli_query($koneksi, "SHOW TABLES LIKE 'rak'");
    return $t && mysqli_num_rows($t) > 0;
}
function muat_rak() {
    $peta = RAK_DEFAULT;
    if (rak_tabel_ada()) {
        $rows = fetchAll("SELECT nama, prefix FROM rak ORDER BY id");
        /* Tabel rak sudah ada: ikuti isinya apa adanya (boleh kosong, rak bawaan juga bisa dihapus) */
        $peta = []; foreach ($rows as $r) $peta[$r['nama']] = $r['prefix'];
    }
    return $peta;
}
$_petaRak = muat_rak();
define('RAK_PREFIX', $_petaRak);
define('RAK_LIST', array_keys($_petaRak));
unset($_petaRak);

/* Tambah rak baru. Nama otomatis "Rak N (Nama)", awalan kode = huruf kosong berikutnya (A-Z, tanpa X). */
function tambah_rak($label) {
    $label = bersih($label);
    if ($label === '') throw new Exception("Nama rak wajib diisi!");
    if (mb_strlen($label) > 40) throw new Exception("Nama rak terlalu panjang (maks. 40 karakter).");
    if (!preg_match('/^[\p{L}\p{N} &\/.,\-]+$/u', $label))
        throw new Exception("Nama rak hanya boleh huruf, angka, spasi, dan tanda & / . , -");
    return trx(function () use ($label) {
        $rows = fetchAll("SELECT nama, prefix FROM rak ORDER BY id FOR UPDATE");
        $pakai = []; $maxNo = 0;
        foreach ($rows as $r) {
            $pakai[] = $r['prefix'];
            if (preg_match('/^Rak\s+(\d+)/i', $r['nama'], $m)) $maxNo = max($maxNo, (int)$m[1]);
            $isi = preg_match('/\((.+)\)\s*$/', $r['nama'], $m) ? $m[1] : $r['nama'];
            if (mb_strtolower($isi) === mb_strtolower($label)) throw new Exception("Rak \"$label\" sudah ada.");
        }
        /* Awalan yang pernah dipakai riwayat/stok tidak dipakai ulang (kode lama tetap unik walau rak dihapus) */
        foreach (fetchAll("SELECT DISTINCT UPPER(LEFT(kode, 1)) p FROM riwayat_detail WHERE kode IS NOT NULL AND kode <> ''
                           UNION SELECT DISTINCT UPPER(LEFT(kode, 1)) FROM stok WHERE kode <> ''") as $pp) $pakai[] = $pp['p'];
        $prefix = null;
        foreach (range('A', 'Z') as $c) {
            if ($c !== 'X' && !in_array($c, $pakai, true)) { $prefix = $c; break; }
        }
        if ($prefix === null) throw new Exception("Jumlah rak sudah maksimal (25 rak).");
        $nama = "Rak " . ($maxNo + 1) . " (" . $label . ")";
        q("INSERT INTO rak (nama, prefix) VALUES (?, ?)", "ss", $nama, $prefix);
        return [$nama, $prefix];
    });
}

/* Hapus rak beserta semua barang di dalamnya. Rak bawaan (1-9) juga boleh dihapus.
   Riwayat transaksi lama tidak berubah (nama barang & rak tersimpan sebagai teks). */
function hapus_rak($nama) {
    return trx(function () use ($nama) {
        $r = fetchOne("SELECT id FROM rak WHERE nama = ? FOR UPDATE", "s", $nama);
        if (!$r) throw new Exception("Rak tidak ditemukan.");
        $n = (int)fetchOne("SELECT COUNT(*) c FROM stok WHERE rak = ?", "s", $nama)['c'];
        q("DELETE FROM stok WHERE rak = ?", "s", $nama);
        q("DELETE FROM rak WHERE id = ?", "i", $r['id']);
        return [$nama, $n];
    });
}

/* Hapus SEMUA rak beserta semua barang di dalamnya */
function hapus_semua_rak() {
    return trx(function () {
        $jmlRak = (int)fetchOne("SELECT COUNT(*) c FROM rak FOR UPDATE")['c'];
        if ($jmlRak === 0) throw new Exception("Tidak ada rak untuk dihapus.");
        $jmlBarang = (int)fetchOne("SELECT COUNT(*) c FROM stok")['c'];
        q("DELETE FROM stok");
        q("DELETE FROM rak");
        return [$jmlRak, $jmlBarang];
    });
}

/* ---------- Kode barang & nomor invoice ---------- */
function kode_berikut($rak, array $tambahan = []) {
    $prefix = RAK_PREFIX[$rak] ?? "X";
    $r = fetchOne("SELECT MAX(CAST(SUBSTRING(kode, 2) AS UNSIGNED)) m FROM stok WHERE kode LIKE ?", "s", $prefix . "%");
    $max = (int)($r['m'] ?? 0);
    foreach ($tambahan as $k) {
        if (strpos($k, $prefix) === 0) $max = max($max, (int)substr($k, 1));
    }
    if ($max + 1 > MAKS_BARANG_PER_RAK) throw new Exception("Rak \"$rak\" sudah penuh (maksimal " . MAKS_BARANG_PER_RAK . " barang per rak).");
    return $prefix . str_pad((string)($max + 1), 2, "0", STR_PAD_LEFT);
}
function no_invoice($r) {
    return "INV-" . date("Ymd", strtotime($r['waktu'])) . "-" . str_pad((string)$r['id'], 4, "0", STR_PAD_LEFT);
}
function tgl_indo($ts = null) {
    $ts = $ts ?? time();
    $hari  = ["Minggu", "Senin", "Selasa", "Rabu", "Kamis", "Jumat", "Sabtu"];
    $bulan = [1 => "Januari", "Februari", "Maret", "April", "Mei", "Juni", "Juli", "Agustus", "September", "Oktober", "November", "Desember"];
    return $hari[(int)date("w", $ts)] . ", " . date("j", $ts) . " " . $bulan[(int)date("n", $ts)] . " " . date("Y", $ts);
}

/* ---------- CSRF ---------- */
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
function csrf_field() { return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'; }
function cek_csrf() {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? '')))
        throw new Exception("Sesi tidak valid. Muat ulang halaman lalu coba lagi.");
}

/* ---------- Pembatasan percobaan salah (login / PIN) ---------- */
function cek_kunci($kunci) {
    $sampai = $_SESSION["kunci_$kunci"] ?? 0;
    if ($sampai > time()) throw new Exception("Terlalu banyak percobaan salah. Coba lagi dalam " . ($sampai - time()) . " detik.");
}
function catat_gagal($kunci, $maks = 5, $detik = 60) {
    $_SESSION["gagal_$kunci"] = ($_SESSION["gagal_$kunci"] ?? 0) + 1;
    if ($_SESSION["gagal_$kunci"] >= $maks) {
        $_SESSION["kunci_$kunci"] = time() + $detik;
        $_SESSION["gagal_$kunci"] = 0;
    }
}
function reset_gagal($kunci) { unset($_SESSION["gagal_$kunci"], $_SESSION["kunci_$kunci"]); }

/* ---------- Login & role ---------- */
function user() { return $_SESSION['user'] ?? null; }
function adalah_kepala() { return (user()['role'] ?? '') === 'Kepala Toko'; }
function wajib_login() {
    $u = user();
    if (!$u) { header("Location: login.php"); exit; }
    /* Pastikan akun masih ada & segarkan nama/jabatan dari database */
    $k = fetchOne("SELECT id, nama, jabatan FROM karyawan WHERE id = ?", "i", (int)($u['id'] ?? 0));
    if (!$k) { $_SESSION = []; session_destroy(); header("Location: login.php"); exit; }
    $_SESSION['user'] = ['id' => (int)$k['id'], 'nama' => $k['nama'], 'role' => $k['jabatan']];
}
/* ID karyawan tampilan, mis. KRY-001 (dari id database) */
function id_karyawan($id) { return 'KRY-' . str_pad((string)(int)$id, 3, '0', STR_PAD_LEFT); }
function valid_username($u) { return (bool)preg_match('/^[a-z0-9._]{3,30}$/', (string)$u); }
function wajib_kepala($tab = 'beranda') {
    if (!adalah_kepala()) flash('err', "Akses ditolak. Menu ini hanya untuk Kepala Toko.", $tab);
}

/* Verifikasi PIN karyawan; mengembalikan data karyawan jika benar */
function verifikasi_pin($id, $pin) {
    cek_kunci('pin');
    $k = fetchOne("SELECT nama, jabatan, pin FROM karyawan WHERE id = ?", "i", (int)$id);
    if (!$k) throw new Exception("Pilih karyawan yang bertugas!");
    if (!preg_match('/^\d{4,6}$/', (string)$pin) || !password_verify((string)$pin, (string)$k['pin'])) {
        catat_gagal('pin');
        throw new Exception("PIN salah. Periksa kembali PIN milik " . $k['nama'] . ".");
    }
    reset_gagal('pin');
    return $k;
}

/* ---------- Cek apakah migrasi database sudah dijalankan ---------- */
function skema_siap() {
    global $koneksi;
    $r = mysqli_query($koneksi, "SELECT COUNT(*) AS c FROM information_schema.columns
        WHERE table_schema = DATABASE() AND (
          (table_name='karyawan' AND column_name IN ('pin','username','password')) OR
          (table_name='stok' AND column_name='kode') OR
          (table_name='riwayat_detail' AND column_name='kode'))");
    $c = (int)mysqli_fetch_assoc($r)['c'];
    $t = mysqli_query($koneksi, "SHOW TABLES LIKE 'akun'");
    return $c === 5 && mysqli_num_rows($t) > 0;
}
if (!defined('SETUP') && (!skema_siap() || !rak_tabel_ada())) {
    header("Location: setup.php");
    exit;
}