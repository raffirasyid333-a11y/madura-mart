<?php
/* =========================================================
   setup.php - migrasi database (aman dijalankan berulang)
   Buka sekali: http://localhost/minimarket/setup.php
   ========================================================= */
define('SETUP', true);
require_once __DIR__ . '/fungsi.php';

const PASS_DEFAULT = ['Kepala Toko' => 'kepala123', 'Karyawan' => 'karyawan123'];
const PIN_DEFAULT  = '123456';

function kolom_ada($t, $k) {
    return (bool)fetchOne("SELECT 1 x FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?", "ss", $t, $k);
}
function indeks_ada($t, $i) {
    return (bool)fetchOne("SELECT 1 x FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?", "ss", $t, $i);
}

$log = [];
$baru = !skema_siap();
try {
    /* 1. Tabel akun login (2 role) */
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS akun (
        role ENUM('Kepala Toko','Karyawan') NOT NULL PRIMARY KEY,
        password VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach (PASS_DEFAULT as $role => $pw) {
        if (!fetchOne("SELECT role FROM akun WHERE role = ?", "s", $role)) {
            q("INSERT INTO akun (role, password) VALUES (?, ?)", "ss", $role, password_hash($pw, PASSWORD_DEFAULT));
            $log[] = "Akun login <b>$role</b> dibuat.";
        }
    }

    /* 2. Karyawan: hanya 2 jabatan + kolom PIN */
    if (!kolom_ada('karyawan', 'pin')) {
        mysqli_query($koneksi, "ALTER TABLE karyawan ADD COLUMN pin VARCHAR(255) NULL");
        $log[] = "Kolom PIN ditambahkan ke tabel karyawan.";
    }
    mysqli_query($koneksi, "ALTER TABLE karyawan MODIFY jabatan VARCHAR(20) NOT NULL");
    q("UPDATE karyawan SET jabatan = 'Karyawan' WHERE jabatan <> 'Kepala Toko'");
    mysqli_query($koneksi, "ALTER TABLE karyawan MODIFY jabatan ENUM('Kepala Toko','Karyawan') NOT NULL DEFAULT 'Karyawan'");
    mysqli_query($koneksi, "DELETE k1 FROM karyawan k1 JOIN karyawan k2 ON k1.nama = k2.nama AND k1.jabatan = k2.jabatan AND k1.id > k2.id");
    q("UPDATE riwayat SET karyawan = REPLACE(REPLACE(karyawan, '(Kasir)', '(Karyawan)'), '(Pramuniaga)', '(Karyawan)')");
    $tanpaPin = fetchAll("SELECT id FROM karyawan WHERE pin IS NULL OR pin = ''");
    foreach ($tanpaPin as $k) {
        q("UPDATE karyawan SET pin = ? WHERE id = ?", "si", password_hash(PIN_DEFAULT, PASSWORD_DEFAULT), $k['id']);
    }
    if ($tanpaPin) $log[] = count($tanpaPin) . " karyawan diberi PIN default <b>" . PIN_DEFAULT . "</b>.";

    /* 3. Stok: kode barang unik */
    if (!kolom_ada('stok', 'kode')) {
        mysqli_query($koneksi, "ALTER TABLE stok ADD COLUMN kode VARCHAR(10) NULL AFTER id");
    }
    $tanpaKode = fetchAll("SELECT id, rak FROM stok WHERE kode IS NULL OR kode = '' ORDER BY id");
    foreach ($tanpaKode as $s) {
        q("UPDATE stok SET kode = ? WHERE id = ?", "si", kode_berikut($s['rak']), $s['id']);
    }
    if ($tanpaKode) $log[] = count($tanpaKode) . " barang diberi kode otomatis (A001, B001, C001, ...).";
    mysqli_query($koneksi, "ALTER TABLE stok MODIFY kode VARCHAR(10) NOT NULL");
    if (!indeks_ada('stok', 'uq_kode')) mysqli_query($koneksi, "ALTER TABLE stok ADD UNIQUE KEY uq_kode (kode)");

    /* 4. Detail riwayat: simpan kode barang */
    if (!kolom_ada('riwayat_detail', 'kode')) {
        mysqli_query($koneksi, "ALTER TABLE riwayat_detail ADD COLUMN kode VARCHAR(10) NULL AFTER riwayat_id");
        mysqli_query($koneksi, "UPDATE riwayat_detail d JOIN stok s ON s.nama = d.nama AND s.rak = d.rak SET d.kode = s.kode");
        $log[] = "Kolom kode ditambahkan ke detail riwayat.";
    }
    /* 5. Tabel rak (rak bisa ditambah dari menu Stok Barang) */
    $rakBaru = !rak_tabel_ada();
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS rak (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nama VARCHAR(80) NOT NULL,
        prefix CHAR(1) NOT NULL,
        UNIQUE KEY uq_rak_nama (nama),
        UNIQUE KEY uq_rak_prefix (prefix)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ($rakBaru) { /* rak bawaan hanya diisi saat tabel pertama kali dibuat */
        foreach (RAK_DEFAULT as $nm => $pf) q("INSERT INTO rak (nama, prefix) VALUES (?, ?)", "ss", $nm, $pf);
        $log[] = "Tabel rak dibuat dan diisi " . count(RAK_DEFAULT) . " rak bawaan.";
    }
    /* 5b. Kode barang: format 2 digit (mis. A01), maksimal 99 barang per rak */
    foreach (fetchAll("SELECT id, kode FROM stok WHERE kode REGEXP '^[A-Z][0-9]{3,}$'") as $b) {
        $pr = $b['kode'][0]; $no = (int)substr($b['kode'], 1);
        if ($no <= 99) q("UPDATE stok SET kode = ? WHERE id = ?", "si", $pr . str_pad((string)$no, 2, "0", STR_PAD_LEFT), $b['id']);
    }
    foreach (fetchAll("SELECT id, kode FROM riwayat_detail WHERE kode REGEXP '^[A-Z][0-9]{3,}$'") as $b) {
        $pr = $b['kode'][0]; $no = (int)substr($b['kode'], 1);
        if ($no <= 99) q("UPDATE riwayat_detail SET kode = ? WHERE id = ?", "si", $pr . str_pad((string)$no, 2, "0", STR_PAD_LEFT), $b['id']);
    }

    /* 6. Akun login per karyawan (username + password masing-masing) */
    if (!kolom_ada('karyawan', 'username')) mysqli_query($koneksi, "ALTER TABLE karyawan ADD COLUMN username VARCHAR(30) NULL AFTER nama");
    if (!kolom_ada('karyawan', 'password')) mysqli_query($koneksi, "ALTER TABLE karyawan ADD COLUMN password VARCHAR(255) NULL");
    $tanpaAkun = fetchAll("SELECT id, nama FROM karyawan WHERE username IS NULL OR username = '' ORDER BY id");
    foreach ($tanpaAkun as $k) {
        $dasar = substr(preg_replace('/[^a-z0-9]/', '', strtolower($k['nama'])), 0, 20);
        if (strlen($dasar) < 3) $dasar = 'user' . $k['id'];
        $u = $dasar; $i = 2;
        while (fetchOne("SELECT id FROM karyawan WHERE username = ?", "s", $u)) { $u = $dasar . $i++; }
        q("UPDATE karyawan SET username = ? WHERE id = ?", "si", $u, $k['id']);
        $log[] = "Akun <b>" . h($k['nama']) . "</b>: username <code>" . h($u) . "</code>";
    }
    $tanpaPw = fetchAll("SELECT id, jabatan FROM karyawan WHERE password IS NULL OR password = ''");
    foreach ($tanpaPw as $k) {
        q("UPDATE karyawan SET password = ? WHERE id = ?", "si", password_hash(PASS_DEFAULT[$k['jabatan']] ?? 'karyawan123', PASSWORD_DEFAULT), $k['id']);
    }
    if ($tanpaPw) $log[] = count($tanpaPw) . " akun diberi password awal sesuai jabatan.";
    if (!indeks_ada('karyawan', 'uq_username')) mysqli_query($koneksi, "ALTER TABLE karyawan ADD UNIQUE KEY uq_username (username)");
    $ok = true;
} catch (Throwable $e) {
    $ok = false;
    $log[] = "<b style='color:#b91c1c'>Gagal:</b> " . h($e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="id"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Setup Database</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#eef2f9;font-family:'Segoe UI',Tahoma,sans-serif;color:#1a2236}
.box{background:#fff;max-width:520px;width:92%;padding:32px;border-radius:16px;box-shadow:0 10px 30px rgba(15,42,92,.12)}
h1{margin:0 0 6px;font-size:22px} p{color:#5b6577;line-height:1.6}
li{margin:6px 0;line-height:1.5} code{background:#eef2f9;padding:2px 8px;border-radius:6px}
a.btn{display:block;text-align:center;background:#1d4ed8;color:#fff;text-decoration:none;padding:12px;border-radius:10px;font-weight:600;margin-top:20px}
.kuning{background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:12px 16px;margin-top:14px;font-size:14px}
</style></head><body><div class="box">
<h1><?= $ok ? "Database siap" : "Setup bermasalah" ?></h1>
<?php if ($log): ?><ul><?php foreach ($log as $l): ?><li><?= $l ?></li><?php endforeach; ?></ul>
<?php else: ?><p>Database sudah menggunakan struktur terbaru. Tidak ada yang perlu diubah.</p><?php endif; ?>
<?php if ($ok && $baru): ?>
<div class="kuning"><b>Login awal</b> (masuk dengan username masing-masing; segera ganti di menu Akun Saya):<br>
Password awal Kepala Toko: <code><?= h(PASS_DEFAULT['Kepala Toko']) ?></code><br>
Password awal Karyawan: <code><?= h(PASS_DEFAULT['Karyawan']) ?></code><br>
PIN karyawan: <code><?= PIN_DEFAULT ?></code></div>
<?php endif; ?>
<?php if ($ok): ?><a class="btn" href="login.php">Ke halaman login</a><?php endif; ?>
</div></body></html>