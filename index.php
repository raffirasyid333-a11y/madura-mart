<?php
require_once __DIR__ . '/fungsi.php';
require_once __DIR__ . '/barang.php';
require_once __DIR__ . '/laporan.php';
require_once __DIR__ . '/dashboard.php';
wajib_login();
$kepala = adalah_kepala();
$role   = user()['role'];
$saya   = user();

/* ---------- Export Excel .xlsx riwayat (semua user login) ---------- */
if (in_array($_GET['export'] ?? '', ['xlsx', 'csv'], true)) {
    $hdr  = ["No Invoice", "Waktu", "Petugas", "Daftar Barang", "Rak", "Jenis", "Metode Bayar", "Total Qty", "Total", "Dibayar", "Kembalian"];
    $data = [];
    foreach (fetchAll("SELECT * FROM riwayat ORDER BY waktu DESC, id DESC") as $r) {
        $data[] = [no_invoice($r), $r['waktu'], $r['karyawan'], $r['nama'], $r['rak'], $r['jenis'], $r['pembayaran'], (int)$r['jumlah'], (int)$r['total'], (int)$r['dibayar'], (int)$r['kembalian']];
    }
    $xlsx = xlsx_buat('Riwayat Transaksi', $hdr, $data);
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="riwayat_transaksi_minimarket.xlsx"');
    header('Content-Length: ' . strlen($xlsx));
    header('Cache-Control: no-store');
    echo $xlsx;
    exit;
}

/* ---------- Ekspor laporan Excel .xlsx (khusus Kepala Toko) ---------- */
if (in_array($_GET['export'] ?? '', ['lap_transaksi', 'lap_produk', 'lap_karyawan'], true)) {
    if (!$kepala) { http_response_code(403); exit("Akses ditolak. Laporan hanya untuk Kepala Toko."); }
    [$d1, $d2] = rentang_laporan();
    export_laporan(substr($_GET['export'], 4), $d1, $d2);
}

/* ---------- Proses transaksi (AJAX, mengembalikan JSON) ---------- */
function proses_transaksi(): int {
    $jenis   = $_POST['jenis'] ?? '';
    $metode  = $_POST['pembayaran'] ?? 'Tunai';
    $dibayar = (int)($_POST['dibayar'] ?? 0);
    $items   = json_decode($_POST['items'] ?? '[]', true);

    if (!in_array($jenis, ['Masuk', 'Keluar', 'Rusak'], true)) throw new Exception("Jenis transaksi tidak valid!");
    if (!in_array($metode, METODE, true)) throw new Exception("Metode pembayaran tidak valid!");
    if (!is_array($items) || !$items) throw new Exception("Daftar barang kosong!");

    /* Verifikasi PIN karyawan */
    cek_kunci('pin');
    $k = fetchOne("SELECT nama, jabatan, pin FROM karyawan WHERE id = ?", "i", (int)($_POST['karyawan'] ?? 0));
    if (!$k) throw new Exception("Pilih karyawan yang bertugas!");
    if (!preg_match('/^\d{4,6}$/', (string)($_POST['pin'] ?? '')) || !password_verify($_POST['pin'], (string)$k['pin'])) {
        catat_gagal('pin');
        throw new Exception("PIN salah. Periksa kembali PIN milik " . $k['nama'] . ".");
    }
    reset_gagal('pin');

    return trx(function () use ($items, $jenis, $metode, $dibayar, $k) {
        global $koneksi;
        $rows = [];
        $total = 0;
        $qty = 0;
        $kodeDipakai = [];

        foreach ($items as $it) {
            $kode = strtoupper(bersih($it['kode'] ?? ''));
            $jml  = (int)($it['jumlah'] ?? 0);
            if (!preg_match('/^[A-Z0-9]{2,10}$/', $kode)) throw new Exception("Kode barang \"$kode\" tidak valid!");
            if ($jml <= 0) throw new Exception("Jumlah barang $kode tidak valid!");

            $b = fetchOne("SELECT id, nama, rak, stok, harga FROM stok WHERE kode = ? FOR UPDATE", "s", $kode);

            if ($jenis === 'Masuk') {
                $harga = (int)($it['harga'] ?? 0);
                if ($harga <= 0) throw new Exception("Harga barang $kode tidak valid!");
                if ($b) {
                    $nama = $b['nama']; $rak = $b['rak'];
                    q("UPDATE stok SET stok = stok + ?, harga = ? WHERE id = ?", "iii", $jml, $harga, $b['id']);
                } else {
                    $nama = bersih($it['nama'] ?? '');
                    $rak  = (string)($it['rak'] ?? '');
                    if ($nama === '' || mb_strlen($nama) > 150) throw new Exception("Nama barang untuk kode $kode tidak valid!");
                    if (!in_array($rak, RAK_LIST, true)) throw new Exception("Rak untuk kode $kode tidak valid!");
                    $dup = fetchOne("SELECT kode FROM stok WHERE nama = ? AND rak = ?", "ss", $nama, $rak);
                    if ($dup) throw new Exception("Barang \"$nama\" sudah ada di $rak dengan kode " . $dup['kode'] . ".");
                    $nRak = (int)fetchOne("SELECT COUNT(*) c FROM stok WHERE rak = ?", "s", $rak)['c'];
                    if ($nRak >= MAKS_BARANG_PER_RAK) throw new Exception("$rak sudah penuh (maksimal " . MAKS_BARANG_PER_RAK . " barang per rak).");
                    q("INSERT INTO stok (kode, nama, rak, stok, harga) VALUES (?, ?, ?, ?, ?)", "sssii", $kode, $nama, $rak, $jml, $harga);
                }
            } else {
                if (!$b) throw new Exception("Kode barang $kode tidak ditemukan!");
                if ($b['stok'] < $jml) throw new Exception("Stok " . $b['nama'] . " ($kode) kurang! Sisa: " . $b['stok']);
                $nama = $b['nama']; $rak = $b['rak'];
                $harga = (int)$b['harga'];   // harga selalu dari database
                q("UPDATE stok SET stok = stok - ? WHERE id = ?", "ii", $jml, $b['id']);
            }
            $sub = $harga * $jml;
            $total += $sub;
            $qty += $jml;
            $rows[] = ['kode' => $kode, 'nama' => $nama, 'rak' => $rak, 'harga' => $harga, 'jumlah' => $jml, 'subtotal' => $sub];
        }

        $kembalian = 0;
        if ($jenis === 'Rusak') {
            $total = 0; $dibayar = 0; $metode = '-';
        } elseif ($jenis === 'Masuk') {
            $dibayar = 0; $metode = '-';
        } elseif ($metode === 'Paylater / Piutang') {
            $dibayar = 0;
        } elseif ($metode !== 'Tunai') {
            $dibayar = $total;
        } else {
            if ($dibayar < $total) throw new Exception("Uang yang dibayarkan pelanggan kurang!");
            $kembalian = $dibayar - $total;
        }

        $banyak = count($rows) > 1;
        $label  = $banyak ? implode(", ", array_map(fn($r) => $r['nama'] . " (x" . $r['jumlah'] . ")", $rows)) : $rows[0]['nama'];
        q("INSERT INTO riwayat (waktu, karyawan, nama, rak, jenis, pembayaran, harga, jumlah, total, dibayar, kembalian)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
          "ssssssiiiii",
          date("Y-m-d H:i:s"), $k['nama'] . " (" . $k['jabatan'] . ")", $label,
          $banyak ? "Multi-Rak" : $rows[0]['rak'], $jenis, $metode,
          $banyak ? 0 : $rows[0]['harga'], $qty, $total, $dibayar, $kembalian);
        $rid = mysqli_insert_id($koneksi);
        foreach ($rows as $r) {
            q("INSERT INTO riwayat_detail (riwayat_id, kode, nama, rak, harga, jumlah, subtotal) VALUES (?, ?, ?, ?, ?, ?, ?)",
              "isssiii", $rid, $r['kode'], $r['nama'], $r['rak'], $r['harga'], $r['jumlah'], $r['subtotal']);
        }
        return (int)$rid;
    });
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'transaksi') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        cek_csrf();
        $rid = proses_transaksi();
        echo json_encode(['ok' => true, 'redirect' => 'invoice.php?id=' . $rid . '&baru=1']);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => pesan_error($e)]);
    }
    exit;
}

/* ---------- Proses form lain (POST) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';
    $tab = 'beranda';
    try {
        cek_csrf();
        switch ($aksi) {

            case 'tambah_karyawan':
            case 'update_karyawan':
                $tab = 'karyawan';
                wajib_kepala($tab);
                $nama = bersih($_POST['nama'] ?? '');
                $username = strtolower(trim((string)($_POST['username'] ?? '')));
                $id = $aksi === 'update_karyawan' ? (int)($_POST['id'] ?? 0) : 0;
                if ($nama === '' || mb_strlen($nama) > 50) throw new Exception("Nama karyawan tidak valid!");
                if (!valid_username($username)) throw new Exception("Username 3-30 karakter: huruf kecil, angka, titik, atau garis bawah.");
                if (fetchOne("SELECT id FROM karyawan WHERE username = ? AND id <> ?", "si", $username, $id)) throw new Exception("Username \"$username\" sudah dipakai.");
                if ($aksi === 'tambah_karyawan') {
                    /* Akun baru selalu berjabatan Karyawan dengan password & PIN awal; Kepala Toko tidak menentukannya */
                    q("INSERT INTO karyawan (nama, username, jabatan, pin, password) VALUES (?, ?, 'Karyawan', ?, ?)", "ssss",
                      $nama, $username, password_hash(PIN_AWAL_KARYAWAN, PASSWORD_DEFAULT), password_hash(PASSWORD_AWAL_KARYAWAN, PASSWORD_DEFAULT));
                    flash('ok', "Karyawan ditambahkan. Username: $username, password awal: " . PASSWORD_AWAL_KARYAWAN . ", PIN awal: " . PIN_AWAL_KARYAWAN . ". Minta karyawan menggantinya di menu Akun Saya.", $tab);
                }
                /* Edit hanya nama & username. PIN, password, dan jabatan tidak bisa diubah dari sini. */
                if (!fetchOne("SELECT id FROM karyawan WHERE id = ?", "i", $id)) throw new Exception("Karyawan tidak ditemukan.");
                q("UPDATE karyawan SET nama = ?, username = ? WHERE id = ?", "ssi", $nama, $username, $id);
                flash('ok', "Data karyawan diperbarui.", $tab);
                break;

            case 'hapus_karyawan':
                $tab = 'karyawan';
                wajib_kepala($tab);
                $id = (int)($_POST['id'] ?? 0);
                if ($id === (int)$saya['id']) throw new Exception("Anda tidak bisa menghapus akun yang sedang dipakai.");
                $t = fetchOne("SELECT jabatan FROM karyawan WHERE id = ?", "i", $id);
                if ($t && $t['jabatan'] === 'Kepala Toko' && (int)fetchOne("SELECT COUNT(*) c FROM karyawan WHERE jabatan = 'Kepala Toko'")['c'] <= 1)
                    throw new Exception("Tidak bisa menghapus satu-satunya Kepala Toko.");
                q("DELETE FROM karyawan WHERE id = ?", "i", $id);
                flash('ok', "Karyawan dihapus. Riwayat transaksi lama tidak berubah.", $tab);
                break;

            case 'ganti_pin': /* karyawan mengganti PIN miliknya sendiri */
                $tab = 'akun';
                $lama = (string)($_POST['pin_lama'] ?? '');
                $baru = (string)($_POST['pin_baru'] ?? '');
                verifikasi_pin((int)$saya['id'], $lama);
                if (!preg_match('/^\d{4,6}$/', $baru)) throw new Exception("PIN baru harus 4-6 angka!");
                if ($baru !== (string)($_POST['pin_baru2'] ?? '')) throw new Exception("Konfirmasi PIN baru tidak sama!");
                if ($baru === $lama) throw new Exception("PIN baru tidak boleh sama dengan PIN lama.");
                q("UPDATE karyawan SET pin = ? WHERE id = ?", "si", password_hash($baru, PASSWORD_DEFAULT), (int)$saya['id']);
                flash('ok', "PIN berhasil diganti.", $tab);
                break;

            case 'ganti_password': /* karyawan mengganti password login miliknya sendiri */
                $tab = 'akun';
                cek_kunci('pwd');
                $a = fetchOne("SELECT password FROM karyawan WHERE id = ?", "i", (int)$saya['id']);
                $lama = (string)($_POST['pw_lama'] ?? '');
                $baru = (string)($_POST['pw_baru'] ?? '');
                if (!$a || !password_verify($lama, (string)$a['password'])) { catat_gagal('pwd'); throw new Exception("Password lama salah."); }
                reset_gagal('pwd');
                if (strlen($baru) < 6) throw new Exception("Password baru minimal 6 karakter!");
                if ($baru !== (string)($_POST['pw_baru2'] ?? '')) throw new Exception("Konfirmasi password baru tidak sama!");
                if ($baru === $lama) throw new Exception("Password baru tidak boleh sama dengan password lama.");
                q("UPDATE karyawan SET password = ? WHERE id = ?", "si", password_hash($baru, PASSWORD_DEFAULT), (int)$saya['id']);
                flash('ok', "Password berhasil diganti.", $tab);
                break;

            case 'tambah_barang':
                $tab = 'stok';
                $k = verifikasi_pin($_POST['karyawan'] ?? 0, $_POST['pin'] ?? '');
                $hasil = tambah_barang((string)($_POST['nama'] ?? ''), (string)($_POST['rak'] ?? ''),
                    (int)($_POST['harga'] ?? 0), (int)($_POST['jumlah'] ?? 0), $k['nama'] . " (" . $k['jabatan'] . ")");
                flash('ok', $hasil['baru']
                    ? "Barang \"" . $hasil['nama'] . "\" ditambahkan ke " . $hasil['rak'] . ($hasil['otomatis'] ? " (rak otomatis)" : "") . " dengan kode " . $hasil['kode'] . ", stok " . $hasil['jumlah'] . ". Tercatat di Riwayat sebagai barang masuk."
                    : "Barang \"" . $hasil['nama'] . "\" sudah ada di " . $hasil['rak'] . " (kode " . $hasil['kode'] . "): stok ditambah " . $hasil['jumlah'] . " dan harga diperbarui.", $tab);
                break;

            case 'tambah_rak':
                $tab = 'stok';
                [$namaRak, $pf] = tambah_rak($_POST['nama_rak'] ?? '');
                flash('ok', "Rak \"$namaRak\" ditambahkan. Kode barang di rak ini berawalan huruf $pf (mis. {$pf}01).", $tab);
                break;

            case 'hapus_rak':
                $tab = 'stok';
                wajib_kepala($tab);
                [$nm, $nb] = hapus_rak((string)($_POST['nama_rak'] ?? ''));
                flash('ok', "Rak \"$nm\" dihapus" . ($nb > 0 ? " beserta $nb barang di dalamnya." : "."), $tab);
                break;

            case 'hapus_semua_rak':
                $tab = 'stok';
                wajib_kepala($tab);
                [$jr, $jb] = hapus_semua_rak();
                flash('ok', "Semua rak ($jr rak) dan $jb barang di dalamnya dihapus.", $tab);
                break;

            case 'hapus_barang':
                $tab = 'stok';
                wajib_kepala($tab);
                $st = q("DELETE FROM stok WHERE id = ? AND stok <= 0", "i", (int)($_POST['id'] ?? 0));
                if (mysqli_stmt_affected_rows($st) < 1) throw new Exception("Hanya barang dengan stok 0 yang bisa dihapus.");
                flash('ok', "Barang dihapus dari daftar.", $tab);
                break;

            case 'hapus_riwayat':
                $tab = 'riwayat';
                wajib_kepala($tab);
                $id = (int)($_POST['id'] ?? 0);
                trx(function () use ($id) {
                    $r = fetchOne("SELECT jenis FROM riwayat WHERE id = ? FOR UPDATE", "i", $id);
                    if (!$r) throw new Exception("Riwayat tidak ditemukan!");
                    foreach (fetchAll("SELECT kode, nama, rak, harga, jumlah FROM riwayat_detail WHERE riwayat_id = ?", "i", $id) as $d) {
                        if (in_array($r['jenis'], ['Keluar', 'Rusak'], true)) {
                            $st = q("UPDATE stok SET stok = stok + ? WHERE nama = ? AND rak = ?", "iss", $d['jumlah'], $d['nama'], $d['rak']);
                            if (mysqli_stmt_affected_rows($st) < 1) {
                                $kode = $d['kode'] ?: kode_berikut($d['rak']);
                                if (fetchOne("SELECT id FROM stok WHERE kode = ?", "s", $kode)) $kode = kode_berikut($d['rak']);
                                q("INSERT INTO stok (kode, nama, rak, stok, harga) VALUES (?, ?, ?, ?, ?)", "sssii", $kode, $d['nama'], $d['rak'], $d['jumlah'], $d['harga']);
                            }
                        } else {
                            q("UPDATE stok SET stok = GREATEST(stok - ?, 0) WHERE nama = ? AND rak = ?", "iss", $d['jumlah'], $d['nama'], $d['rak']);
                        }
                    }
                    q("DELETE FROM riwayat WHERE id = ?", "i", $id);
                });
                flash('ok', "Riwayat dihapus dan stok dikembalikan.", $tab);
                break;

            case 'hapus_semua_riwayat':
                $tab = 'riwayat';
                wajib_kepala($tab);
                q("DELETE FROM riwayat");
                flash('ok', "Semua riwayat dihapus. Stok tidak diubah.", $tab);
                break;
        }
    } catch (Throwable $e) {
        flash('err', pesan_error($e), $tab);
    }
}

/* ---------- Data untuk tampilan ---------- */
$karyawan = fetchAll("SELECT id, nama, username, jabatan FROM karyawan ORDER BY jabatan = 'Kepala Toko' DESC, id");
$stok     = fetchAll("SELECT * FROM stok ORDER BY kode");
$riwayat  = fetchAll("SELECT * FROM riwayat ORDER BY waktu DESC, id DESC");
$kpiJenis = count($stok);
$kpiUnit  = array_sum(array_column($stok, 'stok'));
$tipisList = array_values(array_filter($stok, fn($s) => $s['stok'] <= 5));
$kpiTipis = count($tipisList);
$hariIni  = fetchOne("SELECT COALESCE(SUM(total),0) t, COUNT(*) c FROM riwayat WHERE jenis = 'Keluar' AND DATE(waktu) = ?", "s", date("Y-m-d"));
$terakhir = array_slice($riwayat, 0, 5);
$notif    = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$lapJenis = in_array($_GET['lap'] ?? '', ['transaksi', 'produk', 'karyawan'], true) ? $_GET['lap'] : 'transaksi';
[$lapDari, $lapSampai] = rentang_laporan();
$lap = null; $lapDetail = null; $kodeDetail = '';
if ($kepala) {
    $lap = $lapJenis === 'produk' ? lap_produk($lapDari, $lapSampai) : ($lapJenis === 'karyawan' ? lap_karyawan($lapDari, $lapSampai) : lap_transaksi($lapDari, $lapSampai));
    if ($lapJenis === 'produk' && is_string($_GET['produk'] ?? null) && trim($_GET['produk']) !== '') {
        $kodeDetail = strtoupper(trim($_GET['produk']));
        $lapDetail = lap_produk_detail($kodeDetail, $lapDari, $lapSampai);
    }
}
$dash = $kepala ? data_dashboard(30) : null;
$jmlPerRak = array_count_values(array_column($stok, 'rak'));

$tabs = $kepala ? ['beranda', 'akun', 'karyawan', 'laporan', 'stok', 'transaksi', 'riwayat'] : ['beranda', 'akun', 'stok', 'transaksi', 'riwayat'];
$jam = (int)date("G");
$salam = $jam < 11 ? "Selamat pagi" : ($jam < 15 ? "Selamat siang" : ($jam < 18 ? "Selamat sore" : "Selamat malam"));
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard <?= h(NAMA_TOKO) ?></title>
<script src="tema.js"></script>
<style>
:root{
  --navy:#2b4c4f; --pri:#367f7a; --pri2:#559f99; --pri-soft:#e9f3f2;
  --amber:#f59e0b; --bg:#f1f4f3; --teks:#243238; --abu:#64748b; --garis:#e2e8f0;
  --merah:#c85a54; --hijau:#4a9a6b; --radius:8px;
  --shadow:0 1px 2px rgba(43,76,79,.05),0 8px 24px rgba(43,76,79,.07);
}
*{box-sizing:border-box}
[hidden]{display:none !important}
body{margin:0;font-family:'Segoe UI',Tahoma,Verdana,sans-serif;background:var(--bg);color:var(--teks)}

/* Layout: sidebar + topbar */
.app{display:flex;min-height:100vh}
.side{width:236px;flex:none;background:#2f5558;color:#e6f0ef;position:sticky;top:0;height:100vh;overflow-y:auto;z-index:30;display:flex;flex-direction:column}
.brand{display:flex;align-items:center;gap:10px;padding:20px 20px 18px;color:#fff;text-decoration:none;font-size:19px;font-weight:700;letter-spacing:.3px}
.brand i{font-style:normal;background:rgba(255,255,255,.14);width:34px;height:34px;border-radius:9px;display:grid;place-items:center;font-size:18px}
.side nav{padding:6px 0 20px}
.side a.mi,.side button.mi{display:flex;align-items:center;gap:13px;width:100%;margin:0;padding:12px 20px;border:none;border-radius:0;background:none;color:#e6f0ef;text-decoration:none;font-size:14px;font-weight:500;text-align:left;cursor:pointer;border-left:3px solid transparent}
.side a.mi:hover,.side button.mi:hover{background:rgba(255,255,255,.07);filter:none}
.side a.mi.aktif{background:rgba(255,255,255,.1);border-left-color:var(--amber);color:#fff}
.side svg{width:19px;height:19px;flex:none;stroke:currentColor;fill:none;stroke-width:1.7;stroke-linecap:round;stroke-linejoin:round;opacity:.9}
.side .chev{margin-left:auto;width:15px;height:15px;transition:transform .2s}
.grp.buka>button .chev{transform:rotate(180deg)}
.sub-menu{display:none;background:#274a4d;padding:6px 0}
.grp.buka .sub-menu{display:block}
.sub-menu a{display:block;padding:9px 20px 9px 52px;color:#c9dcda;text-decoration:none;font-size:13.5px}
.sub-menu a:hover{color:#fff}
.sub-menu a.aktif{color:#e8c176;font-weight:600}
.main{flex:1;min-width:0}
.top{background:#fff;border-bottom:1px solid var(--garis);position:sticky;top:0;z-index:20;display:flex;align-items:center;gap:14px;padding:0 24px;min-height:58px}
.hamb{display:none;width:auto;margin:0;padding:7px 10px;background:var(--pri-soft);color:var(--pri);font-size:18px;line-height:1}
.crumb{font-size:13px;color:var(--abu)}
.crumb b{color:var(--pri);font-weight:600}
.top .sp{flex:1}
.top .tgl-top{font-size:13px;color:var(--abu);display:flex;align-items:center;gap:6px;border:1px solid var(--garis);border-radius:6px;padding:7px 12px;background:#fafbfb}
.user{display:flex;align-items:center;gap:10px;font-size:13.5px}
.user .av{width:34px;height:34px;border-radius:50%;background:var(--pri-soft);color:var(--pri);display:grid;place-items:center;font-size:16px}
.user .who{line-height:1.2}.user .who small{display:block;color:var(--abu);font-size:12px}
.user a{color:var(--abu);text-decoration:none;border:1px solid var(--garis);padding:6px 12px;border-radius:6px;font-weight:600;font-size:13px}
.user a:hover{background:var(--merah);border-color:var(--merah);color:#fff}
.lapisan{display:none}
.wrap{max-width:1240px;margin:0 auto;padding:30px 24px 20px}
h1{font-size:28px;margin:0 0 4px;letter-spacing:-.3px}
h2{font-size:17px;color:var(--navy);margin:0 0 14px}
.sub{color:var(--abu);margin:0 0 24px;line-height:1.6}
.card{background:#fff;border-radius:var(--radius);box-shadow:var(--shadow);padding:22px 24px;border:1px solid #eef2f7}
.tab{display:none} .tab.aktif{display:block;animation:fade .25s ease}
@keyframes fade{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}

/* Beranda */
.hero{background:linear-gradient(120deg,var(--navy) 0%,var(--pri) 60%,var(--pri2) 100%);color:#fff;border-radius:22px;padding:30px 34px;margin-bottom:22px;position:relative;overflow:hidden;box-shadow:0 14px 34px rgba(54,127,122,.28)}
.hero h1{color:#fff;font-size:30px}
.hero p{margin:6px 0 0;color:#d6e8e6}
.hero .tgl{display:inline-block;margin-top:14px;background:rgba(255,255,255,.16);padding:6px 14px;border-radius:999px;font-size:13px}
.kpi{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:22px}
.kpi .card{display:flex;gap:14px;align-items:center;padding:18px 20px}
.ico{width:48px;height:48px;border-radius:14px;display:grid;place-items:center;font-size:22px;background:var(--pri-soft);flex:none}
.ico.h{background:#ecfdf5}.ico.a{background:#fffbeb}.ico.m{background:#fef2f2}
.kpi b{display:block;font-size:24px;color:var(--navy);line-height:1.1}
.kpi span{color:var(--abu);font-size:13px}
.menu{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-bottom:22px}
.menu a{text-decoration:none;color:inherit}
.menu .card{height:100%;transition:.18s;border-top:4px solid var(--pri2)}
.menu a:hover .card{transform:translateY(-3px);box-shadow:0 14px 30px rgba(54,127,122,.16)}
.menu .em{font-size:28px}
.menu h3{margin:8px 0 4px;color:var(--navy);font-size:16px}
.menu p{margin:0;color:var(--abu);font-size:13px;line-height:1.5}
.dua{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.mini{list-style:none;padding:0;margin:0}
.mini li{display:flex;justify-content:space-between;gap:10px;padding:10px 0;border-bottom:1px solid var(--garis);font-size:14px;align-items:center}
.mini li:last-child{border:none}
.mini small{color:var(--abu)}

/* Form */
input,select,button,textarea{font:inherit}
.in,input:not([type=radio]):not([type=checkbox]),select{width:100%;padding:11px 13px;margin:5px 0 12px;border-radius:11px;border:1.5px solid #cbd5e1;background:#fff;color:var(--teks)}
input:focus,select:focus{outline:none;border-color:var(--pri);box-shadow:0 0 0 4px rgba(54,127,122,.14)}
input[readonly],select:disabled{background:#f1f4f3;color:#475569}
button{width:100%;padding:11px 14px;margin:5px 0 12px;border-radius:11px;border:none;background:var(--pri);color:#fff;font-weight:600;cursor:pointer;transition:.15s}
button:hover{filter:brightness(1.1)}
button:disabled{opacity:.6;cursor:wait}
button:focus-visible,a:focus-visible{outline:3px solid rgba(85,159,153,.55);outline-offset:2px}
.btn-abu{background:#64748b}.btn-bahaya{background:var(--merah)}.btn-edit{background:var(--pri2)}.btn-ok{background:var(--hijau)}
.kecil{width:auto;margin:0;padding:6px 12px;font-size:12px;border-radius:9px}
label.k{font-size:13px;font-weight:600;display:block;color:#334155}
.baris{display:flex;gap:10px}.baris>*{flex:1}
.link-btn{background:var(--pri);color:#fff;border-radius:10px;text-decoration:none;font-weight:600;font-size:13px;display:inline-block;padding:8px 14px}
.link-btn.o{background:var(--pri-soft);color:var(--pri)}

/* Tabel */
table{width:100%;border-collapse:collapse}
th,td{border-bottom:1px solid var(--garis);padding:10px 9px;text-align:left;font-size:13px;vertical-align:middle}
th{background:#f8fafc;color:var(--navy);position:sticky;top:0;font-size:12px;text-transform:uppercase;letter-spacing:.4px;z-index:1}
tbody tr:hover{background:#f5faf9}
.scroll{max-height:540px;overflow:auto;border:1px solid var(--garis);border-radius:12px}
.kanan{text-align:right}
.kosong{text-align:center;color:#94a3b8;padding:22px 8px}
.toolbar{display:flex;gap:10px;flex-wrap:wrap}
.toolbar input,.toolbar select{margin:0 0 12px;flex:1 1 160px;width:auto}
.badge{padding:3px 9px;border-radius:999px;font-size:11px;white-space:nowrap;font-weight:600}
.b-rak{background:#dcecea;color:var(--navy)}
.b-tipis{background:#fef3c7;color:#92400e}.b-habis{background:#fee2e2;color:#991b1b}
.kode{font-family:Consolas,'Courier New',monospace;background:var(--navy);color:#fff;padding:2px 8px;border-radius:6px;font-size:12px;font-weight:700;letter-spacing:.5px;white-space:nowrap}
.j-Masuk{background:#dcfce7;color:#166534}.j-Keluar{background:#d6e8e6;color:#2b6561}.j-Rusak{background:#fee2e2;color:#991b1b}
.head{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px}
.head h2{margin:0}
.head .aksi{display:flex;gap:10px;align-items:center}
.head .aksi form{margin:0}
.head .aksi button{width:auto;margin:0;padding:8px 14px;font-size:13px}

/* Karyawan */
.kar-grid{display:grid;grid-template-columns:minmax(320px,5fr) 7fr;gap:20px;align-items:start}
ul.daftar{list-style:none;padding:0;margin:0}
ul.daftar li{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:12px 14px;margin-bottom:10px;background:#f8fafc;border:1px solid var(--garis);border-radius:12px}
.avatar{width:40px;height:40px;border-radius:50%;background:linear-gradient(135deg,var(--pri),var(--pri2));color:#fff;display:grid;place-items:center;font-weight:700;flex:none}
.kar{display:flex;gap:12px;align-items:center}
.jab{font-size:11px;padding:2px 10px;border-radius:999px;display:inline-block;margin-top:3px;font-weight:600}
.jab.kt{background:#fef3c7;color:#92400e}.jab.kw{background:#dcecea;color:var(--navy)}
.aksi-k{display:flex;gap:6px}.aksi-k form{margin:0}
.catatan{background:#fffbeb;border:1px solid #fde68a;color:#92400e;border-radius:10px;padding:10px 14px;font-size:13px;line-height:1.5;margin-bottom:14px}

/* Transaksi */
.trx-grid{display:grid;grid-template-columns:minmax(380px,7fr) 5fr;gap:20px;align-items:start}
.seg{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:6px 0 14px}
.seg label{cursor:pointer}
.seg input{position:absolute;opacity:0}
.seg span{display:block;text-align:center;padding:10px 6px;border:1.5px solid var(--garis);border-radius:11px;font-size:13px;font-weight:600;color:var(--abu);transition:.15s}
.seg input:checked + span{background:var(--pri);border-color:var(--pri);color:#fff;box-shadow:0 6px 14px rgba(54,127,122,.28)}
.seg input:focus-visible + span{outline:3px solid rgba(85,159,153,.5)}
.panel{background:#f8fafc;border:1px solid var(--garis);border-radius:14px;padding:14px;margin-bottom:14px}
.kode-in{font-family:Consolas,'Courier New',monospace;font-size:20px !important;font-weight:700;letter-spacing:2px;text-transform:uppercase;text-align:center}
.info{border-radius:10px;padding:9px 12px;font-size:13px;margin:-2px 0 12px;background:#f1f4f3;color:var(--abu);line-height:1.5}
.info.ok{background:#ecfdf5;color:#166534}.info.err{background:#fef2f2;color:#991b1b}.info.baru{background:#fffbeb;color:#92400e}
.kasir{background:linear-gradient(180deg,#e9f3f2,#f5faf9);border:1px solid #bcdcd8;border-radius:14px;padding:16px;margin:14px 0}
.kasir h4{margin:0 0 8px;color:var(--navy)}
.total-big{font-size:26px;font-weight:800;color:var(--navy);letter-spacing:-.5px}
.kembalian{font-size:17px;font-weight:700;color:var(--hijau)}
.cepat{display:flex;gap:6px;flex-wrap:wrap;margin:-4px 0 10px}
.cepat button{width:auto;margin:0;padding:5px 11px;font-size:12px;background:#fff;color:var(--pri);border:1.5px solid #bcdcd8}
.pin-box{display:grid;grid-template-columns:1.6fr 1fr;gap:10px}
.pin-in{letter-spacing:6px;text-align:center;font-weight:700}
.err-box{background:#fef2f2;color:#991b1b;border:1px solid #fecaca;border-radius:10px;padding:10px 14px;font-size:14px;margin-bottom:12px}
.qty-in{width:64px !important;padding:6px 8px !important;margin:0 !important;text-align:center}
.katalog{max-height:560px;overflow:auto}
.kat-item{display:flex;gap:10px;align-items:center;padding:9px 10px;border:1px solid var(--garis);border-radius:11px;margin-bottom:8px;cursor:pointer;transition:.12s;background:#fff;width:100%;text-align:left;color:var(--teks);font-weight:400}
.kat-item:hover{border-color:var(--pri2);background:var(--pri-soft);filter:none}
.kat-item .nm{flex:1;font-size:13px;line-height:1.35}
.kat-item .nm small{color:var(--abu)}
.kat-item .hg{font-size:13px;font-weight:700;color:var(--navy);text-align:right;white-space:nowrap}
.kat-item .hg small{display:block;font-weight:500;color:var(--abu)}

.tb{display:grid;grid-template-columns:1fr 1fr;gap:10px;align-items:center;margin-bottom:12px}
.tb input,.tb select{margin:0}.tb .tb-nama,.tb .tb-preview,.tb .tb-btn{grid-column:1/-1}.tb .tb-btn{width:auto;justify-self:start;margin:0;padding:11px 26px}
.tb-preview{background:var(--pri-soft,#e9f3f2);border:1px dashed var(--pri2,#559f99);border-radius:8px;padding:10px 14px;font-size:13.5px;color:var(--abu)}
.tb-preview b{color:var(--navy)}.tb-preview.salah{border-color:var(--merah,#c85a54);color:var(--merah,#c85a54)}
@media (max-width:560px){.tb{grid-template-columns:1fr}}
.notif{padding:13px 18px;border-radius:12px;margin-bottom:20px;font-size:14px;font-weight:500}
.notif.ok{background:#ecfdf5;color:#166534;border:1px solid #a7f3d0}
.notif.err{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.footer{text-align:center;color:var(--abu);font-size:13px;padding:26px 0 34px}

@media (max-width:1000px){.kpi{grid-template-columns:repeat(2,1fr)}.trx-grid,.kar-grid,.dua{grid-template-columns:1fr}}
@media (max-width:560px){.kpi{grid-template-columns:1fr}.nav-in{padding:10px 14px}.wrap{padding:20px 14px}.hero{padding:22px}.hero:after{display:none}}

/* Gaya konten ala dashboard */
.wrap{max-width:1180px;padding:24px 26px 20px}
h1{font-size:22px}
.card{border-radius:8px;box-shadow:0 1px 2px rgba(43,76,79,.06);border:1px solid var(--garis)}
.hero{background:#fff;color:var(--teks);border:1px solid var(--garis);border-left:4px solid var(--amber);border-radius:8px;box-shadow:0 1px 2px rgba(43,76,79,.06);padding:20px 26px}
.hero:after{display:none}
.hero h1{color:var(--navy);font-size:22px}
.hero p{color:var(--abu)}
.hero .tgl{background:var(--pri-soft);color:var(--pri);border-radius:6px}
.kpi .card{display:block;padding:14px 18px;border-radius:6px;border:none;border-left:3px solid var(--pri);box-shadow:0 1px 2px rgba(43,76,79,.08)}
.kpi .card:nth-child(2){border-left-color:var(--pri2)}
.kpi .card:nth-child(3){border-left-color:var(--amber)}
.kpi .card:nth-child(4){border-left-color:var(--merah)}
.kpi .ico{display:none}
.kpi .card>div:last-child{display:flex;flex-direction:column}
.kpi span{order:-1;font-size:11px;font-weight:600;letter-spacing:.4px;text-transform:uppercase;margin-bottom:4px}
.kpi b{font-size:21px;font-weight:600}
.menu .card{border-top:none;border-left:3px solid var(--pri2);border-radius:6px}
.menu a:hover .card{box-shadow:0 6px 16px rgba(43,76,79,.12)}
th{background:#f4f7f6;color:var(--abu);font-weight:600;font-size:11.5px;text-transform:none;letter-spacing:0}
th,td{padding:12px 10px}
.scroll{border-radius:6px}
button,input:not([type=radio]):not([type=checkbox]),select,.link-btn{border-radius:6px}
.seg span,.panel,.kasir,.kat-item,ul.daftar li{border-radius:6px}
.badge,.jab{border-radius:4px}
.kode{background:var(--navy);border-radius:4px}
.b-tipis{background:#f6ecd2;color:#8a6a1f}.b-habis{background:#f5dedc;color:#9c3f3a}
.j-Masuk{background:#dcefe3;color:#2f6b49}.j-Keluar{background:#d8eae8;color:#2b6561}.j-Rusak{background:#f5dedc;color:#9c3f3a}
.catatan{background:#f9f3e1;border-color:#ecdca6;color:#7d6220}
.notif.ok{background:#e4f1ea;color:#2f6b49;border-color:#bfdccb}
.notif.err,.err-box{background:#f8e7e5;color:#9c3f3a;border-color:#ecc6c3}
.info.ok{background:#e4f1ea;color:#2f6b49}.info.err{background:#f8e7e5;color:#9c3f3a}.info.baru{background:#f9f3e1;color:#7d6220}
.kasir{background:#f1f7f6;border-color:#c9dedb}

.rak-chips{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px}
.rak-chip{background:var(--pri-soft);color:var(--navy);border-radius:6px;padding:5px 10px;font-size:12.5px;display:inline-flex;gap:7px;align-items:center}
.rak-form{display:grid;grid-template-columns:1fr auto;gap:10px;align-items:center;margin-bottom:10px}
.rak-form input,.rak-form button{margin:0}.rak-form button{width:auto;padding:11px 24px}
.kecil-ket{font-size:13px;color:var(--abu)}
@media (max-width:560px){.rak-form{grid-template-columns:1fr}}
@media (max-width:900px){
  .side{position:fixed;left:-250px;transition:left .2s;box-shadow:none}
  .side.buka{left:0;box-shadow:0 0 40px rgba(0,0,0,.3)}
  .hamb{display:block}
  .lapisan.buka{display:block;position:fixed;inset:0;background:rgba(20,35,36,.4);z-index:25}
  .top{padding:0 14px}.top .tgl-top,.user .who{display:none}
}
@media (max-width:560px){.wrap{padding:16px 12px}}
.rak-x{width:auto;margin:0;padding:0 6px;background:none;color:var(--merah);font-size:17px;line-height:1;font-weight:700}
.rak-x:disabled{color:#b8c4c2;cursor:not-allowed;opacity:1}
.lap-bar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:14px}
.lap-bar input,.lap-bar button{margin:0;width:auto}
.lap-bar .link-btn{margin:0}
.flt{display:flex;align-items:center;gap:8px;font-size:13px;color:var(--abu)}
</style>
<link rel="stylesheet" href="tema.css">
</head>
<body>

<div class="app">
<aside class="side" id="side">
  <a href="#beranda" class="brand"><?= h(NAMA_TOKO) ?></a>
  <nav>
    <a href="#beranda" class="mi" data-tab="beranda"><svg viewBox="0 0 24 24"><path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></svg> Beranda</a>
    <a href="#akun" class="mi" data-tab="akun"><svg viewBox="0 0 24 24"><rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/></svg> Akun Saya</a>
    <?php if ($kepala): ?><a href="#laporan" class="mi" data-tab="laporan"><svg viewBox="0 0 24 24"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg> Laporan</a><?php endif; ?>
    <?php if ($kepala): ?><a href="#karyawan" class="mi" data-tab="karyawan"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.6 3-6 6.5-6s6.5 2.4 6.5 6"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.3c2 .8 3.5 2.6 3.5 5.7"/></svg> Karyawan</a><?php endif; ?>
    <div class="grp" data-grp="stok">
      <button type="button" class="mi" onclick="this.parentNode.classList.toggle('buka')"><svg viewBox="0 0 24 24"><path d="M3 7.5L12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5l9 4.5 9-4.5M12 12v9"/></svg> Produk <svg class="chev" viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg></button>
      <div class="sub-menu"><a href="#stok" data-tab="stok">Stok Barang</a></div>
    </div>
    <div class="grp" data-grp="transaksi riwayat">
      <button type="button" class="mi" onclick="this.parentNode.classList.toggle('buka')"><svg viewBox="0 0 24 24"><path d="M3 4h2.5l2.2 10.5h10.3l2-7.5H6.5"/><circle cx="9.5" cy="19" r="1.4"/><circle cx="17" cy="19" r="1.4"/></svg> Penjualan <svg class="chev" viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg></button>
      <div class="sub-menu"><a href="#transaksi" data-tab="transaksi">Transaksi</a><a href="#riwayat" data-tab="riwayat">Riwayat</a></div>
    </div>
  </nav>
</aside>
<div class="lapisan" id="lapisan" onclick="menuSamping(false)"></div>
<div class="main">
<header class="top">
  <button type="button" class="hamb" onclick="menuSamping(true)" aria-label="Menu">☰</button>
  <div class="crumb"><?= h(NAMA_TOKO) ?> / <b id="crumb">Beranda</b></div>
  <div class="sp"></div>
  <span class="tgl-top"><?= h(tgl_indo()) ?></span>
  <button type="button" class="tema-btn" onclick="gantiTema()" aria-label="Ganti mode terang atau gelap">
    <svg class="matahari" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6l1.4 1.4M17 17l1.4 1.4M5.6 18.4L7 17M17 7l1.4-1.4"/></svg>
    <svg class="bulan" viewBox="0 0 24 24"><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"/></svg>
  </button>
  <div class="user">
    <div class="who"><?= h($saya['nama']) ?><small><?= $kepala ? '' : h(id_karyawan($saya['id'])) . ' · ' ?><?= h($role) ?></small></div>
    <a href="logout.php" onclick="return confirm('Keluar dari aplikasi?')">Keluar</a>
  </div>
</header>

<div class="wrap">
  <?php if ($notif): ?>
    <div class="notif <?= h($notif[0]) ?>" role="status"><?= h($notif[1]) ?></div>
  <?php endif; ?>

  <!-- ===== BERANDA ===== -->
  <section id="tab-beranda" class="tab aktif">
    <div class="hero">
    <h1><?= $kepala ? h($salam) . ', Kepala Toko!' : h($salam) . '! Selamat bertugas' ?></h1>      <p><?= $kepala ? "Pantau stok, kelola karyawan, dan lihat laporan transaksi toko." : "Siap melayani pelanggan hari ini? Mulai dari menu Transaksi." ?></p>
      <span class="tgl"><?= h(tgl_indo()) ?></span>
    </div>

    <div class="kpi">
      <div class="card"><div><b><?= h(rp($hariIni['t'])) ?></b><span>Penjualan hari ini (<?= (int)$hariIni['c'] ?> transaksi)</span></div></div>
      <div class="card"><div><b><?= $kpiJenis ?></b><span>Jenis barang</span></div></div>
      <div class="card"><div><b><?= (int)$kpiUnit ?></b><span>Total unit barang</span></div></div>
      <div class="card"><div><b style="color:var(--merah)"><?= $kpiTipis ?></b><span>Stok tipis (5 atau kurang)</span></div></div>
    </div>

    <?php if ($kepala): ?>
    <!-- Dashboard grafik (khusus Kepala Toko) -->
    <div class="dash-kepala">
      <div>
        <h2>Ringkasan penjualan</h2>
        <p>Data 30 hari terakhir, dihitung dari transaksi penjualan.</p>
      </div>
      <div class="minggu"><span class="kecil-ket">7 hari terakhir</span><b id="d-minggu">Rp 0</b><span class="delta" id="d-delta"></span></div>
    </div>
    <div class="dash-grid">
      <div class="card">
        <div class="head" style="margin-bottom:4px">
          <h2 class="g-judul">Tren penjualan harian</h2>
          <div class="seg-mini" role="group" aria-label="Rentang waktu">
            <button type="button" data-rentang="7">7 hari</button>
            <button type="button" data-rentang="14" class="on">14 hari</button>
            <button type="button" data-rentang="30">30 hari</button>
          </div>
        </div>
        <p class="g-ket" id="d-tren-ket"></p>
        <div class="g-wrap"><div id="g-tren"></div><div class="tip" id="tip-tren" hidden></div></div>
      </div>
      <div class="card">
        <h2 class="g-judul">Produk terlaris</h2>
        <p class="g-ket">Berdasarkan unit terjual, 30 hari terakhir.</p>
        <div id="g-terlaris"></div>
      </div>
    </div>
    <div class="dash-grid dasar">
      <div class="card">
        <h2 class="g-judul">Metode pembayaran</h2>
        <p class="g-ket">Porsi dari total nilai penjualan.</p>
        <div class="donat"><div id="g-metode"></div><ul class="leg" id="l-metode"></ul></div>
      </div>
      <div class="card">
        <h2 class="g-judul">Perlu perhatian</h2>
        <p class="g-ket">Barang yang stoknya 5 atau kurang.</p>
        <ul class="mini">
          <?php if (!$tipisList): ?><li style="color:#94a3b8">Semua stok aman </li><?php endif; ?>
          <?php foreach (array_slice($tipisList, 0, 5) as $s): ?>
            <li><div><span class="kode"><?= h($s['kode']) ?></span> <b><?= h($s['nama']) ?></b></div>
              <span class="badge <?= $s['stok'] == 0 ? 'b-habis' : 'b-tipis' ?>"><?= $s['stok'] == 0 ? 'Habis' : 'Sisa ' . (int)$s['stok'] ?></span></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
    <?php endif; ?>

    <div class="menu">
      <?php if ($kepala): ?>
      <a href="#karyawan"><div class="card"><h3>Karyawan</h3><p>Tambah, ubah, dan hapus akun karyawan.</p></div></a>
      <?php endif; ?>
      <?php if ($kepala): ?>
      <a href="<?= h(url_lap('transaksi', $lapDari, $lapSampai)) ?>"><div class="card"><h3>Laporan</h3><p>Laporan transaksi, per produk, dan kinerja karyawan.</p></div></a>
      <?php endif; ?>
      <a href="#stok"><div class="card"><h3>Stok Barang</h3><p>Lihat kode, harga, dan stok barang per rak.</p></div></a>
      <a href="#transaksi"><div class="card"><h3>Transaksi</h3><p>Kasir berbasis kode barang, aman dengan PIN, lengkap dengan struk.</p></div></a>
      <a href="#riwayat"><div class="card"><h3>Riwayat</h3><p>Semua transaksi dan cetak ulang struk.</p></div></a>
      <a href="#akun"><div class="card"><h3>Akun Saya</h3><p>Lihat akun Anda, ganti PIN dan password sendiri.</p></div></a>
    </div>


    <div class="dua">
      <div class="card">
        <h2>Transaksi terakhir</h2>
        <ul class="mini">
          <?php if (!$terakhir): ?><li style="color:#94a3b8">Belum ada transaksi.</li><?php endif; ?>
          <?php foreach ($terakhir as $r): ?>
            <li>
              <div><a href="invoice.php?id=<?= (int)$r['id'] ?>" style="color:var(--pri);font-weight:600;text-decoration:none"><?= h(no_invoice($r)) ?></a>
                <br><small><?= h($r['karyawan']) ?> · <?= h(date("d/m H:i", strtotime($r['waktu']))) ?></small></div>
              <div style="text-align:right"><span class="badge j-<?= h($r['jenis']) ?>"><?= h($r['jenis']) ?></span><br><b><?= h(rp($r['total'])) ?></b></div>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
      <div class="card">
        <h2>Perlu restock</h2>
        <ul class="mini">
          <?php if (!$tipisList): ?><li style="color:#94a3b8">Semua stok aman </li><?php endif; ?>
          <?php foreach (array_slice($tipisList, 0, 6) as $s): ?>
            <li>
              <div><span class="kode"><?= h($s['kode']) ?></span> <b><?= h($s['nama']) ?></b><br><small><?= h($s['rak']) ?></small></div>
              <span class="badge <?= $s['stok'] == 0 ? 'b-habis' : 'b-tipis' ?>"><?= $s['stok'] == 0 ? 'Habis' : 'Sisa ' . (int)$s['stok'] ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  </section>

  <?php if ($kepala): ?>
  <!-- ===== KARYAWAN (khusus Kepala Toko) ===== -->
  <section id="tab-karyawan" class="tab">
    <h1>Karyawan</h1>
    <p class="sub">Tambah akun karyawan baru. Password dan PIN awal diatur otomatis oleh sistem.</p>
    <div class="kar-grid">
      <div>
        <div class="card" style="margin-bottom:20px">
          <h2 id="k-judul">Tambah karyawan</h2>
          <form method="post" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="aksi" id="k-aksi" value="tambah_karyawan">
            <input type="hidden" name="id" id="k-id" value="">
            <input type="text" name="nama" id="k-nama" placeholder="Nama karyawan" maxlength="50" required>
            <input type="text" name="username" id="k-username" placeholder="Username login (huruf kecil/angka)" maxlength="30" pattern="[a-z0-9._]{3,30}" autocapitalize="none" required>
            <div class="catatan" id="k-info">Akun baru berjabatan <b>Karyawan</b> dengan password awal <code><?= h(PASSWORD_AWAL_KARYAWAN) ?></code> dan PIN awal <code><?= h(PIN_AWAL_KARYAWAN) ?></code>. Karyawan menggantinya sendiri lewat menu Akun Saya.</div>
            <button type="submit" id="k-simpan">Simpan karyawan</button>
            <button type="button" id="k-batal" class="btn-abu" onclick="batalK()" hidden>Batal edit</button>
          </form>
        </div>
      </div>

      <div class="card">
        <h2>Daftar karyawan</h2>
        <div class="catatan">PIN dipakai karyawan untuk mengesahkan setiap transaksi. Setiap karyawan masuk dengan username dan password sendiri. PIN dan password hanya bisa diganti oleh pemilik akun lewat menu Akun Saya; Kepala Toko tidak dapat melihat atau mengubahnya.</div>
        <ul class="daftar">
          <?php if (!$karyawan): ?><li style="color:#94a3b8">Belum ada karyawan.</li><?php endif; ?>
          <?php foreach ($karyawan as $k): ?>
            <li>
              <div class="kar">
                <div class="avatar"><?= h(mb_strtoupper(mb_substr(ltrim($k['nama'], '.'), 0, 1))) ?></div>
                <div><b><?= h($k['nama']) ?></b><?= $k['jabatan'] === 'Kepala Toko' ? '' : ' <small style="color:var(--abu)">' . h(id_karyawan($k['id'])) . '</small>' ?><br><span class="jab <?= $k['jabatan'] === 'Kepala Toko' ? 'kt' : 'kw' ?>"><?= h($k['jabatan']) ?></span> <small style="color:var(--abu)">· @<?= h($k['username']) ?> · PIN ••••</small></div>
              </div>
              <div class="aksi-k">
                <button type="button" class="btn-edit kecil" data-id="<?= h($k['id']) ?>" data-nama="<?= h($k['nama']) ?>" data-username="<?= h($k['username']) ?>" onclick="editK(this)">Edit</button>
                <form method="post" onsubmit="return confirm('Hapus karyawan ini?')">
                  <?= csrf_field() ?>
                  <input type="hidden" name="aksi" value="hapus_karyawan">
                  <input type="hidden" name="id" value="<?= h($k['id']) ?>">
                  <button class="btn-bahaya kecil">Hapus</button>
                </form>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($kepala): ?>
  <!-- ===== LAPORAN ===== -->
  <section id="tab-laporan" class="tab">
    <h1>Laporan</h1>
    <p class="sub">Laporan transaksi, produk, dan karyawan menurut rentang tanggal. Khusus Kepala Toko.</p>

    <div class="lap-bar">
      <?php foreach (['transaksi' => 'Transaksi', 'produk' => 'Produk', 'karyawan' => 'Karyawan'] as $kj => $lb): ?>
        <a class="link-btn <?= $kj === $lapJenis ? '' : 'o' ?>" href="<?= h(url_lap($kj, $lapDari, $lapSampai)) ?>"><?= $lb ?></a>
      <?php endforeach; ?>
    </div>

    <div class="card" style="margin-bottom:18px">
      <form method="get" action="index.php#laporan" class="lap-bar" autocomplete="off">
        <input type="hidden" name="lap" value="<?= h($lapJenis) ?>">
        <label class="flt">Dari <input type="date" name="dari" value="<?= h($lapDari) ?>" required></label>
        <label class="flt">Sampai <input type="date" name="sampai" value="<?= h($lapSampai) ?>" required></label>
        <button type="submit">Tampilkan</button>
        <a class="link-btn o" href="<?= h('index.php?' . http_build_query(['export' => 'lap_' . $lapJenis, 'dari' => $lapDari, 'sampai' => $lapSampai])) ?>">Ekspor Excel</a>
      </form>
      <div class="lap-bar" style="margin:0">
        <small style="color:var(--abu)">Cepat:</small>
        <?php foreach (['Hari ini' => [date('Y-m-d'), date('Y-m-d')], '7 hari' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')], 'Bulan ini' => [date('Y-m-01'), date('Y-m-d')], 'Semua' => ['2000-01-01', date('Y-m-d')]] as $lb => [$pa, $pb]): ?>
          <a class="link-btn o" style="padding:5px 12px;font-size:12px" href="<?= h(url_lap($lapJenis, $pa, $pb)) ?>"><?= h($lb) ?></a>
        <?php endforeach; ?>
      </div>
    </div>

    <?php if ($lapJenis === 'transaksi'): $s = $lap['s']; ?>
      <div class="kpi">
        <div class="card"><div><b><?= h(rp($s['jual'])) ?></b><span>Total penjualan (<?= (int)$s['n_jual'] ?> transaksi)</span></div></div>
        <div class="card"><div><b><?= h(rp($s['piutang'])) ?></b><span>Piutang belum lunas</span></div></div>
        <div class="card"><div><b><?= h(rp($s['nilai_masuk'])) ?></b><span>Nilai barang masuk (<?= (int)$s['n_masuk'] ?>)</span></div></div>
        <div class="card"><div><b><?= (int)$s['unit_rusak'] ?></b><span>Unit barang rusak (<?= (int)$s['n_rusak'] ?>)</span></div></div>
      </div>
      <div class="card" style="margin-bottom:18px">
        <h2>Penjualan per metode bayar</h2>
        <div class="scroll" style="max-height:none"><table>
          <thead><tr><th>Metode</th><th class="kanan">Transaksi</th><th class="kanan">Total</th></tr></thead>
          <tbody>
            <?php if (!$lap['metode']): ?><tr><td colspan="3" class="kosong">Belum ada penjualan pada rentang ini.</td></tr><?php endif; ?>
            <?php foreach ($lap['metode'] as $mt => $d): ?><tr><td><?= h($mt) ?></td><td class="kanan"><?= (int)$d['n'] ?></td><td class="kanan"><b><?= h(rp($d['total'])) ?></b></td></tr><?php endforeach; ?>
          </tbody>
        </table></div>
      </div>
      <div class="card">
        <h2>Daftar transaksi (<?= count($lap['rows']) ?>)</h2>
        <div class="scroll"><table>
          <thead><tr><th>Invoice</th><th>Waktu</th><th>Petugas</th><th>Barang</th><th>Jenis</th><th class="kanan">Total</th></tr></thead>
          <tbody>
            <?php if (!$lap['rows']): ?><tr><td colspan="6" class="kosong">Tidak ada transaksi pada rentang ini.</td></tr><?php endif; ?>
            <?php foreach ($lap['rows'] as $r): ?>
              <tr>
                <td><a href="invoice.php?id=<?= (int)$r['id'] ?>" style="color:var(--pri);font-weight:600;text-decoration:none;white-space:nowrap"><?= h(no_invoice($r)) ?></a></td>
                <td><small><?= h(date("d/m/Y H:i", strtotime($r['waktu']))) ?></small></td>
                <td><?= h($r['karyawan']) ?></td>
                <td><b><?= h($r['nama']) ?></b><?= $r['pembayaran'] !== '-' ? '<br><small style="color:var(--abu)">' . h($r['pembayaran']) . '</small>' : '' ?></td>
                <td><span class="badge j-<?= h($r['jenis']) ?>"><?= h($r['jenis']) ?></span></td>
                <td class="kanan"><b><?= $r['jenis'] === 'Rusak' ? '-' : h(rp($r['total'])) ?></b></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>

    <?php elseif ($lapJenis === 'produk'): $t = $lap['t']; ?>
      <div class="kpi">
        <div class="card"><div><b><?= h(rp($t['pendapatan'])) ?></b><span>Pendapatan penjualan</span></div></div>
        <div class="card"><div><b><?= (int)$t['terjual'] ?></b><span>Unit terjual</span></div></div>
        <div class="card"><div><b><?= (int)$t['masuk'] ?></b><span>Unit masuk</span></div></div>
        <div class="card"><div><b><?= (int)$t['rusak'] ?></b><span>Unit rusak</span></div></div>
      </div>

      <?php if ($lapDetail): $bd = $lapDetail['barang']; ?>
      <div class="card" style="margin-bottom:18px">
        <div class="head">
          <h2>Detail produk: <span class="kode"><?= h($kodeDetail) ?></span> <?= h($bd['nama'] ?? ($lapDetail['rows'][0]['nama'] ?? '')) ?></h2>
          <a class="link-btn o" href="<?= h(url_lap('produk', $lapDari, $lapSampai)) ?>">✕ Tutup</a>
        </div>
        <?php if ($bd): ?><div class="catatan" style="background:#e9f3f2;border-color:#cfe3e0;color:var(--navy)"><?= h($bd['rak']) ?> · Harga <?= h(rp($bd['harga'])) ?> · Stok saat ini <b><?= (int)$bd['stok'] ?></b></div><?php endif; ?>
        <div class="scroll"><table>
          <thead><tr><th>Invoice</th><th>Waktu</th><th>Petugas</th><th>Jenis</th><th class="kanan">Harga</th><th class="kanan">Jumlah</th><th class="kanan">Subtotal</th></tr></thead>
          <tbody>
            <?php if (!$lapDetail['rows']): ?><tr><td colspan="7" class="kosong">Tidak ada transaksi produk ini pada rentang tanggal.</td></tr><?php endif; ?>
            <?php foreach ($lapDetail['rows'] as $r): ?>
              <tr>
                <td><a href="invoice.php?id=<?= (int)$r['id'] ?>" style="color:var(--pri);font-weight:600;text-decoration:none;white-space:nowrap"><?= h(no_invoice($r)) ?></a></td>
                <td><small><?= h(date("d/m/Y H:i", strtotime($r['waktu']))) ?></small></td>
                <td><?= h($r['karyawan']) ?></td>
                <td><span class="badge j-<?= h($r['jenis']) ?>"><?= h($r['jenis']) ?></span></td>
                <td class="kanan"><?= h(rp($r['harga'])) ?></td>
                <td class="kanan"><?= (int)$r['jumlah'] ?></td>
                <td class="kanan"><b><?= $r['jenis'] === 'Rusak' ? '-' : h(rp($r['subtotal'])) ?></b></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>
      <?php endif; ?>

      <div class="card">
        <h2>Laporan per produk (<?= count($lap['rows']) ?>)</h2>
        <div class="catatan">Diurutkan dari yang paling banyak terjual. Klik <b>Detail</b> untuk melihat semua transaksi satu produk.</div>
        <div class="scroll"><table>
          <thead><tr><th>Kode</th><th>Produk</th><th class="kanan">Terjual</th><th class="kanan">Pendapatan</th><th class="kanan">Masuk</th><th class="kanan">Rusak</th><th class="kanan">Stok kini</th><th></th></tr></thead>
          <tbody>
            <?php if (!$lap['rows']): ?><tr><td colspan="8" class="kosong">Tidak ada pergerakan produk pada rentang ini.</td></tr><?php endif; ?>
            <?php foreach ($lap['rows'] as $r): ?>
              <tr>
                <td><span class="kode"><?= h($r['kode'] ?: '-') ?></span></td>
                <td><b><?= h($r['nama']) ?></b><br><small style="color:var(--abu)"><?= h($r['rak']) ?></small></td>
                <td class="kanan"><?= (int)$r['terjual'] ?></td>
                <td class="kanan"><b><?= h(rp($r['pendapatan'])) ?></b></td>
                <td class="kanan"><?= (int)$r['masuk'] ?></td>
                <td class="kanan"><?= (int)$r['rusak'] ?></td>
                <td class="kanan"><?= $r['stok_now'] === null ? '<small style="color:var(--abu)">dihapus</small>' : (int)$r['stok_now'] ?></td>
                <td><?php if ($r['kode']): ?><a class="link-btn o" style="padding:6px 12px;font-size:12px" href="<?= h(url_lap('produk', $lapDari, $lapSampai, ['produk' => $r['kode']])) ?>">Detail</a><?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>

    <?php else: $t = $lap['t']; ?>
      <div class="kpi">
        <div class="card"><div><b><?= h(rp($t['total_jual'])) ?></b><span>Total penjualan semua karyawan</span></div></div>
        <div class="card"><div><b><?= (int)$t['n_jual'] ?></b><span>Transaksi penjualan</span></div></div>
        <div class="card"><div><b><?= (int)$t['n_masuk'] ?></b><span>Transaksi barang masuk</span></div></div>
        <div class="card"><div><b><?= (int)$t['n_rusak'] ?></b><span>Transaksi barang rusak</span></div></div>
      </div>
      <div class="card">
        <h2>Kinerja karyawan</h2>
        <div class="scroll"><table>
          <thead><tr><th>ID</th><th>Karyawan</th><th class="kanan">Transaksi jual</th><th class="kanan">Unit terjual</th><th class="kanan">Total penjualan</th><th class="kanan">Barang masuk</th><th class="kanan">Barang rusak</th></tr></thead>
          <tbody>
            <?php if (!$lap['rows']): ?><tr><td colspan="7" class="kosong">Belum ada karyawan.</td></tr><?php endif; ?>
            <?php foreach ($lap['rows'] as $r): ?>
              <tr>
                <td><small><?= h($r['id']) ?></small></td>
                <td><b><?= h($r['nama']) ?></b><?= $r['jabatan'] ? '<br><span class="jab ' . ($r['jabatan'] === 'Kepala Toko' ? 'kt' : 'kw') . '">' . h($r['jabatan']) . '</span>' : '' ?></td>
                <td class="kanan"><?= (int)$r['n_jual'] ?></td>
                <td class="kanan"><?= (int)$r['unit_jual'] ?></td>
                <td class="kanan"><b><?= h(rp($r['total_jual'])) ?></b></td>
                <td class="kanan"><?= (int)$r['n_masuk'] ?> <small style="color:var(--abu)">(<?= (int)$r['unit_masuk'] ?> unit)</small></td>
                <td class="kanan"><?= (int)$r['n_rusak'] ?> <small style="color:var(--abu)">(<?= (int)$r['unit_rusak'] ?> unit)</small></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <!-- ===== STOK BARANG ===== -->
  <section id="tab-stok" class="tab">
    <h1>Stok Barang</h1>
    <p class="sub">Daftar barang beserta kode, rak, harga, dan sisa stok. Gunakan kode barang saat transaksi.</p>
    <div class="card" style="margin-bottom:20px">
      <div class="head"><h2>Rak barang</h2><span class="kecil-ket"><?= count(RAK_LIST) ?> rak</span></div>
      <div class="rak-chips">
        <?php foreach (RAK_PREFIX as $nmRak => $pfRak): $nBrg = (int)($jmlPerRak[$nmRak] ?? 0); ?><span class="rak-chip"><span class="kode"><?= h($pfRak) ?></span> <?= h($nmRak) ?> <small>(<?= $nBrg ?>)</small>
          <?php if ($kepala): ?><form method="post" style="margin:0;display:inline" data-pesan="<?= h($nBrg > 0 ? "Hapus " . $nmRak . " beserta $nBrg barang di dalamnya? Tindakan ini tidak bisa dibatalkan." : "Hapus " . $nmRak . "?") ?>" onsubmit="return confirm(this.dataset.pesan)"><?= csrf_field() ?><input type="hidden" name="aksi" value="hapus_rak"><input type="hidden" name="nama_rak" value="<?= h($nmRak) ?>"><button class="rak-x" title="Hapus rak ini<?= $nBrg > 0 ? ' beserta isinya' : '' ?>">×</button></form><?php endif; ?></span><?php endforeach; ?>
      </div>
      <form method="post" class="rak-form" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="aksi" value="tambah_rak">
        <input type="text" name="nama_rak" maxlength="40" placeholder="Nama rak baru, mis. Frozen Food" required>
        <button type="submit">+ Tambah rak</button>
      </form>
      <?php if ($kepala && RAK_LIST): ?>
      <form method="post" style="margin:0 0 10px" data-pesan="Hapus SEMUA <?= count(RAK_LIST) ?> rak beserta <?= count($stok) ?> barang di dalamnya? Tindakan ini tidak bisa dibatalkan." onsubmit="return confirm(this.dataset.pesan)">
        <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus_semua_rak">
        <button class="btn-bahaya kecil" type="submit">Hapus semua rak</button>
      </form>
      <?php endif; ?>
      <?php if (!RAK_LIST): ?><div class="catatan" style="margin:0 0 10px">Belum ada rak. Tambahkan rak dulu sebelum memasukkan barang.</div><?php endif; ?>
      <div class="catatan" style="margin:0">Menghapus rak juga menghapus barang di dalamnya (riwayat transaksi tidak berubah). Nama otomatis menjadi <b>Rak <?= count(RAK_LIST) + 1 ?> (Nama Anda)</b> dan mendapat huruf awalan kode barang sendiri. Rak baru langsung muncul di pilihan transaksi, filter stok, dan form tambah barang.</div>
    </div>
    <div class="card" style="margin-bottom:20px">
      <div class="head"><h2>Tambah barang</h2></div>
      <form method="post" class="tb" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="aksi" value="tambah_barang">
        <input type="text" name="nama" id="tb-nama" class="tb-nama" maxlength="150" placeholder="Nama barang, mis. Indomie Soto 70g" required oninput="previewBarang()">
        <select name="rak" id="tb-rak" onchange="previewBarang()">
          <option value="">Rak otomatis (sesuai nama barang)</option>
          <?php foreach (RAK_LIST as $r): ?><option value="<?= h($r) ?>"><?= h($r) ?></option><?php endforeach; ?>
        </select>
        <input type="number" name="harga" min="1" step="1" inputmode="numeric" placeholder="Harga satuan (Rp)" required>
        <input type="number" name="jumlah" min="1" step="1" inputmode="numeric" placeholder="Jumlah stok" required>
        <select name="karyawan" required>
          <option value="">-- Pilih karyawan --</option>
          <?php foreach ($karyawan as $k): ?><option value="<?= h($k['id']) ?>" <?= (int)$k['id'] === (int)$saya['id'] ? 'selected' : '' ?>><?= $k['jabatan'] === 'Kepala Toko' ? '' : h(id_karyawan($k['id'])) . ' · ' ?><?= h($k['nama']) ?> (<?= h($k['jabatan']) ?>)</option><?php endforeach; ?>
        </select>
        <input type="password" name="pin" class="pin-in" placeholder="PIN" inputmode="numeric" maxlength="6" required>
        <div class="tb-preview" id="tb-preview">Ketik nama barang untuk melihat rak dan kode otomatis.</div>
        <button type="submit" class="tb-btn">+ Tambah barang</button>
      </form>
      <div class="catatan" style="margin:0">
        Rak dan kode barang dibuat <b>otomatis</b>: sistem mengenali jenis barang dari namanya (mis. <i>Teh Pucuk</i> masuk Rak Minuman, <i>Chitato</i> masuk Rak Snack) lalu memberi kode berikutnya di rak itu (mis. B06). Jika rak salah atau tidak dikenali, pilih rak manual. Jika barang dengan nama yang sama sudah ada di rak tersebut, stoknya ditambah dan harganya diperbarui. Maks. <?= MAKS_BARANG_PER_RAK ?> barang per rak. Disahkan dengan <b>PIN karyawan</b>.
      </div>
    </div>
    <div class="card">
      <div class="toolbar">
        <input type="text" id="cari" placeholder="Cari kode atau nama barang..." oninput="filterStok()">
        <select id="filter-rak" onchange="filterStok()">
          <option value="">Semua rak</option>
          <?php foreach (RAK_LIST as $r): ?><option value="<?= h($r) ?>"><?= h($r) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="scroll">
        <table id="tabel-stok">
          <thead><tr><th>Kode</th><th>Barang</th><th>Rak</th><th class="kanan">Harga</th><th class="kanan">Stok</th><th class="kanan">Nilai</th><?php if ($kepala): ?><th></th><?php endif; ?></tr></thead>
          <tbody>
            <?php if (!$stok): ?><tr><td colspan="7" class="kosong">Belum ada barang. Catat pasokan masuk untuk menambahkan.</td></tr><?php endif; ?>
            <?php foreach ($stok as $s): $tipis = $s['stok'] <= 5; ?>
              <tr data-nama="<?= h($s['nama']) ?>" data-kode="<?= h($s['kode']) ?>" data-rak="<?= h($s['rak']) ?>">
                <td><span class="kode"><?= h($s['kode']) ?></span></td>
                <td><b><?= h($s['nama']) ?></b><?= $s['stok'] == 0 ? ' <span class="badge b-habis">Habis</span>' : ($tipis ? ' <span class="badge b-tipis">Stok tipis</span>' : '') ?></td>
                <td><span class="badge b-rak"><?= h($s['rak']) ?></span></td>
                <td class="kanan"><?= h(rp($s['harga'])) ?></td>
                <td class="kanan"><b style="color:<?= $tipis ? 'var(--merah)' : 'inherit' ?>"><?= (int)$s['stok'] ?></b></td>
                <td class="kanan"><?= h(rp($s['stok'] * $s['harga'])) ?></td>
                <?php if ($kepala): ?>
                <td>
                  <?php if ($s['stok'] == 0): ?>
                  <form method="post" style="margin:0" onsubmit="return confirm('Hapus barang ini dari daftar?')">
                    <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus_barang"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                    <button class="btn-bahaya kecil">Hapus</button>
                  </form>
                  <?php endif; ?>
                </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <!-- ===== TRANSAKSI ===== -->
  <section id="tab-transaksi" class="tab">
    <h1>Transaksi</h1>
    <p class="sub">Ketik kode barang (contoh <b>A01</b>) lalu tekan Enter. Setiap transaksi disahkan dengan PIN karyawan.</p>

    <div class="trx-grid">
      <div class="card">
        <h2>Kasir</h2>
        <form id="form-trx" onsubmit="return kirim(event)" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="aksi" value="transaksi">

          <label class="k">Jenis transaksi</label>
          <div class="seg">
            <label><input type="radio" name="jenis" value="Keluar" checked onchange="ubahJenis()"><span>Penjualan</span></label>
            <label><input type="radio" name="jenis" value="Masuk" onchange="ubahJenis()"><span>Barang masuk</span></label>
            <label><input type="radio" name="jenis" value="Rusak" onchange="ubahJenis()"><span>Rusak</span></label>
          </div>

          <div class="panel">
            <label class="k" for="t-kode">Kode barang</label>
            <div class="baris" style="align-items:flex-start">
              <input type="text" id="t-kode" class="kode-in" placeholder="A01" maxlength="10" list="dl-kode" oninput="cekKode()" onkeydown="enterTambah(event)" style="flex:3">
              <button type="button" id="btn-auto" class="btn-edit" style="flex:1.2;margin-top:5px" onclick="kodeOtomatis()" hidden>Kode baru</button>
            </div>
            <datalist id="dl-kode"><?php foreach ($stok as $s): ?><option value="<?= h($s['kode']) ?>"><?= h($s['nama']) ?></option><?php endforeach; ?></datalist>
            <div class="info" id="t-info">Ketik atau pilih kode barang dari daftar di sebelah kanan.</div>

            <div id="blok-masuk" hidden>
              <input type="text" id="t-nama" placeholder="Nama barang" maxlength="150">
              <select id="t-rak" onchange="cekKode()">
                <?php if (!RAK_LIST): ?><option value="">(Belum ada rak)</option><?php endif; ?>
                <?php foreach (RAK_LIST as $r): ?><option value="<?= h($r) ?>"><?= h($r) ?></option><?php endforeach; ?>
              </select>
              <input type="number" id="t-harga" placeholder="Harga satuan (Rp)" min="1">
            </div>

            <div class="baris">
              <input type="number" id="t-jumlah" placeholder="Jumlah" min="1" value="1" onkeydown="enterTambah(event)">
              <button type="button" onclick="tambah()">+ Tambah</button>
            </div>
          </div>

          <label class="k">Keranjang</label>
          <div class="scroll" style="max-height:300px;margin:6px 0 4px">
            <table>
              <thead><tr><th>Kode</th><th>Barang</th><th class="kanan">Harga</th><th>Qty</th><th class="kanan">Subtotal</th><th></th></tr></thead>
              <tbody id="cart"></tbody>
            </table>
          </div>

          <div class="kasir" id="kasir">
            <h4>Pembayaran</h4>
            <div>Total belanja</div>
            <div class="total-big" id="lbl-total">Rp 0</div>
            <label class="k" for="t-pembayaran" style="margin-top:10px">Metode pembayaran</label>
            <select name="pembayaran" id="t-pembayaran" onchange="hitung()">
              <?php foreach (METODE as $m): ?><option value="<?= h($m) ?>"><?= h($m) ?></option><?php endforeach; ?>
            </select>
            <input type="number" name="dibayar" id="t-dibayar" placeholder="Uang dibayar pelanggan (Rp)" min="0" oninput="hitung()">
            <div class="cepat" id="cepat">
              <button type="button" onclick="uang(0)">Uang pas</button>
              <button type="button" onclick="uang(50000)">50.000</button>
              <button type="button" onclick="uang(100000)">100.000</button>
            </div>
            <div class="kembalian">Kembalian: <span id="lbl-kembalian">Rp 0</span></div>
          </div>

          <div class="panel" style="margin-bottom:12px">
            <label class="k">Konfirmasi petugas</label>
            <div class="pin-box">
              <select name="karyawan" id="t-karyawan" required>
                <option value="">-- Pilih karyawan --</option>
                <?php foreach ($karyawan as $k): ?><option value="<?= h($k['id']) ?>" <?= (int)$k['id'] === (int)$saya['id'] ? 'selected' : '' ?>><?= $k['jabatan'] === 'Kepala Toko' ? '' : h(id_karyawan($k['id'])) . ' · ' ?><?= h($k['nama']) ?> (<?= h($k['jabatan']) ?>)</option><?php endforeach; ?>
              </select>
              <input type="password" name="pin" id="t-pin" class="pin-in" placeholder="PIN" inputmode="numeric" maxlength="6" required autocomplete="off">
            </div>
          </div>

          <div class="err-box" id="t-error" role="alert" hidden></div>
          <button type="submit" id="btn-proses" style="font-size:16px;padding:14px;margin-bottom:0">Proses transaksi &amp; buat struk</button>
        </form>
      </div>

      <div class="card">
        <div class="head"><h2>Daftar kode barang</h2></div>
        <input type="text" id="kat-cari" placeholder="Cari kode atau nama..." oninput="renderKatalog()" style="margin-top:0">
        <div class="katalog" id="katalog"></div>
      </div>
    </div>
  </section>

  <!-- ===== RIWAYAT ===== -->
  <section id="tab-riwayat" class="tab">
    <h1>Riwayat Transaksi</h1>
    <p class="sub">Semua transaksi tercatat di sini. Klik nomor invoice untuk melihat atau mencetak ulang struk.</p>
    <div class="card">
      <div class="head">
        <h2>Daftar transaksi</h2>
        <div class="aksi">
          <a class="link-btn" href="index.php?export=xlsx">Export Excel</a>
          <?php if ($kepala): ?>
          <form method="post" onsubmit="return confirm('Hapus seluruh riwayat transaksi? Stok tidak akan dikembalikan.')">
            <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus_semua_riwayat">
            <button class="btn-bahaya">Hapus semua</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
      <?php if ($kepala): ?><p style="margin:0 0 12px;color:var(--abu);font-size:13px">Menghapus satu riwayat akan mengembalikan stok barangnya. "Hapus semua" tidak mengubah stok.</p><?php endif; ?>
      <div class="toolbar">
        <input type="text" id="r-cari" placeholder="Cari invoice, petugas, atau barang..." oninput="filterRiwayat()">
        <select id="r-jenis" onchange="filterRiwayat()">
          <option value="">Semua jenis</option><option>Keluar</option><option>Masuk</option><option>Rusak</option>
        </select>
      </div>
      <div class="scroll">
        <table id="tabel-riwayat">
          <thead><tr><th>Invoice</th><th>Waktu</th><th>Petugas</th><th>Daftar barang</th><th>Jenis</th><th class="kanan">Total</th><th></th></tr></thead>
          <tbody>
            <?php if (!$riwayat): ?><tr><td colspan="7" class="kosong">Belum ada riwayat transaksi.</td></tr><?php endif; ?>
            <?php foreach ($riwayat as $r): $inv = no_invoice($r); ?>
              <tr data-jenis="<?= h($r['jenis']) ?>" data-cari="<?= h(strtolower($inv . ' ' . $r['karyawan'] . ' ' . $r['nama'])) ?>">
                <td><a href="invoice.php?id=<?= (int)$r['id'] ?>" style="color:var(--pri);font-weight:600;text-decoration:none;white-space:nowrap"><?= h($inv) ?></a></td>
                <td><small><?= h(date("d/m/Y H:i", strtotime($r['waktu']))) ?></small></td>
                <td><?= h($r['karyawan']) ?></td>
                <td><b><?= h($r['nama']) ?></b><br><small style="color:var(--abu)"><?= h($r['rak']) ?><?= $r['pembayaran'] !== '-' ? ' · ' . h($r['pembayaran']) : '' ?></small></td>
                <td><span class="badge j-<?= h($r['jenis']) ?>"><?= h($r['jenis']) ?></span></td>
                <td class="kanan"><b><?= h(rp($r['total'])) ?></b></td>
                <td style="white-space:nowrap">
                  <a class="link-btn o" href="invoice.php?id=<?= (int)$r['id'] ?>" style="padding:6px 12px;font-size:12px">Struk</a>
                  <?php if ($kepala): ?>
                  <form method="post" style="margin:0;display:inline" onsubmit="return confirm('Hapus riwayat ini? Stok barang akan dikembalikan.')">
                    <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus_riwayat"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <button class="btn-bahaya kecil">Hapus</button>
                  </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <section id="tab-akun" class="tab">
    <h1>Akun Saya</h1>
    <p class="sub">Masuk sebagai <b><?= h($saya['nama']) ?></b> (<?= h($role) ?>)<?php $un = fetchOne("SELECT username FROM karyawan WHERE id = ?", "i", (int)$saya['id']); ?> <?= $kepala ? '' : ' · ID <b>' . h(id_karyawan($saya['id'])) . '</b>' ?> · username <b><?= h($un['username'] ?? '-') ?></b></p>
    <div class="kar-grid">
      <div class="card">
        <h2>Ganti PIN transaksi</h2>
        <div class="catatan">PIN dipakai untuk mengesahkan transaksi atas nama Anda.</div>
        <form method="post" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="aksi" value="ganti_pin">
          <input type="password" name="pin_lama" placeholder="PIN lama" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required>
          <input type="password" name="pin_baru" placeholder="PIN baru (4-6 angka)" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required>
          <input type="password" name="pin_baru2" placeholder="Ulangi PIN baru" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required>
          <button type="submit">Simpan PIN baru</button>
        </form>
      </div>
      <div class="card">
        <h2>Ganti password login</h2>
        <div class="catatan">Password dipakai untuk masuk ke aplikasi bersama username Anda.</div>
        <form method="post" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="aksi" value="ganti_password">
          <input type="password" name="pw_lama" placeholder="Password lama" required>
          <input type="password" name="pw_baru" placeholder="Password baru (min. 6 karakter)" minlength="6" required>
          <input type="password" name="pw_baru2" placeholder="Ulangi password baru" minlength="6" required>
          <button type="submit">Simpan password baru</button>
        </form>
      </div>
    </div>
  </section>

  <div class="footer">© 2026 <?= h(NAMA_TOKO) ?></div>
</div>
</div><!-- /main -->
</div><!-- /app -->

<?php if ($kepala): ?>
<script>window.DASH = <?= json_encode($dash, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="dashboard.js"></script>
<?php endif; ?>
<script>
const STOK   = <?= json_encode($stok, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const PREFIX = <?= json_encode(RAK_PREFIX, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const MAKS_RAK = <?= (int)MAKS_BARANG_PER_RAK ?>;
const TABS   = <?= json_encode($tabs) ?>;
const MAP    = new Map(STOK.map(s => [s.kode.toUpperCase(), {...s, stok: +s.stok, harga: +s.harga}]));
let cart = [];
let kodeTerisi = '';
const $ = id => document.getElementById(id);
const rp = n => 'Rp ' + (n || 0).toLocaleString('id-ID');
const jenis = () => document.querySelector('input[name=jenis]:checked').value;
const kodeNow = () => $('t-kode').value.trim().toUpperCase();

/* ---------- Tab ---------- */
function tab() {
  let n = location.hash.slice(1);
  if (!TABS.includes(n)) n = 'beranda';
  document.querySelectorAll('.tab').forEach(s => s.classList.toggle('aktif', s.id === 'tab-' + n));
  document.querySelectorAll('.side a[data-tab]').forEach(a => {
    const on = a.dataset.tab === n;
    a.classList.toggle('aktif', on);
    if (on && a.closest('.grp')) a.closest('.grp').classList.add('buka');
  });
  const tl = document.querySelector('.side a[data-tab="' + n + '"]');
  if ($('crumb') && tl) $('crumb').textContent = tl.textContent.trim();
  menuSamping(false);
  window.scrollTo(0, 0);
  if (n === 'transaksi') setTimeout(() => $('t-kode').focus(), 50);
}
function menuSamping(b){ $('side').classList.toggle('buka', b); $('lapisan').classList.toggle('buka', b); }
addEventListener('hashchange', tab);

/* ---------- Karyawan ---------- */
function editK(b) {
  $('k-aksi').value = 'update_karyawan';
  $('k-id').value = b.dataset.id;
  $('k-nama').value = b.dataset.nama;
  $('k-username').value = b.dataset.username;
  $('k-info').hidden = true;
  $('k-judul').textContent = 'Edit karyawan';
  $('k-simpan').textContent = 'Simpan perubahan';
  $('k-batal').hidden = false;
  $('k-nama').focus();
}
function batalK() {
  $('k-aksi').value = 'tambah_karyawan';
  $('k-id').value = ''; $('k-nama').value = ''; $('k-username').value = '';
  $('k-info').hidden = false;
  $('k-judul').textContent = 'Tambah karyawan';
  $('k-simpan').textContent = 'Simpan karyawan';
  $('k-batal').hidden = true;
}

/* ---------- Transaksi: jenis & kode ---------- */
function setInfo(teks, kelas) { const i = $('t-info'); i.className = 'info ' + (kelas || ''); i.textContent = teks; }

function ubahJenis() {
  const j = jenis(), masuk = j === 'Masuk';
  $('blok-masuk').hidden = !masuk;
  $('btn-auto').hidden = !masuk;
  $('kasir').hidden = j !== 'Keluar';
  $('btn-proses').textContent = j === 'Keluar' ? 'Proses transaksi & buat struk' : (masuk ? 'Simpan barang masuk & buat bukti' : 'Catat barang rusak & buat berita acara');
  cart = [];
  kodeTerisi = '';
  renderCart();
  cekKode();
}

function cekKode() {
  const kode = kodeNow(), s = MAP.get(kode), masuk = jenis() === 'Masuk';
  if (masuk) {
    const nama = $('t-nama'), rak = $('t-rak'), harga = $('t-harga');
    if (s) {
      nama.value = s.nama; nama.readOnly = true;
      rak.value = s.rak; rak.disabled = true;
      if (kodeTerisi !== kode) { harga.value = s.harga; kodeTerisi = kode; }
      setInfo(`Barang lama: ${s.nama} · stok sekarang ${s.stok}. Jumlah akan ditambahkan.`, 'ok');
    } else {
      if (kodeTerisi) { nama.value = ''; harga.value = ''; kodeTerisi = ''; }
      nama.readOnly = false; rak.disabled = false;
      setInfo(kode ? 'Kode baru. Lengkapi nama, rak, dan harga barang.' : 'Ketik kode, atau tekan "Kode baru" untuk kode otomatis sesuai rak.', kode ? 'baru' : '');
    }
    return;
  }
  if (!kode) return setInfo('Ketik atau pilih kode barang dari daftar di sebelah kanan.');
  if (!s) return setInfo('Kode tidak ditemukan.', 'err');
  const habis = s.stok <= 0;
  setInfo(`${s.nama} · ${s.rak} · ${rp(s.harga)} · stok ${s.stok}${habis ? ' (HABIS)' : ''}`, habis ? 'err' : 'ok');
}

function kodeOtomatis() {
  const rak = $('t-rak').value, p = PREFIX[rak] || 'X';
  let max = 0;
  const pakai = k => { if (k.startsWith(p)) max = Math.max(max, parseInt(k.slice(1)) || 0); };
  MAP.forEach((_, k) => pakai(k));
  cart.forEach(c => pakai(c.kode));
  $('t-kode').value = p + String(max + 1).padStart(2, '0');
  $('t-rak').disabled = false;
  cekKode();
  $('t-nama').focus();
}

function enterTambah(e) { if (e.key === 'Enter') { e.preventDefault(); tambah(); } }

function tambah() {
  const kode = kodeNow(), j = jenis(), s = MAP.get(kode);
  let jml = parseInt($('t-jumlah').value) || 0;
  if (!kode) return setInfo('Isi kode barang terlebih dahulu.', 'err');
  if (jml <= 0) return setInfo('Jumlah harus lebih dari 0.', 'err');
  const ada = cart.find(c => c.kode === kode);
  let item;

  if (j === 'Masuk') {
    if (!/^[A-Z0-9]{2,10}$/.test(kode)) return setInfo('Kode hanya boleh huruf/angka (2-10 karakter).', 'err');
    const harga = parseInt($('t-harga').value) || 0;
    const nama = s ? s.nama : $('t-nama').value.trim();
    const rak = s ? s.rak : $('t-rak').value;
    if (!nama) return setInfo('Nama barang wajib diisi.', 'err');
    if (harga <= 0) return setInfo('Harga satuan wajib diisi.', 'err');
    if (!s) {
      const dup = [...MAP.values()].find(x => x.nama.toLowerCase() === nama.toLowerCase() && x.rak === rak);
      if (dup) return setInfo(`"${nama}" sudah ada di ${rak} dengan kode ${dup.kode}.`, 'err');
      const nRak = [...MAP.values()].filter(x => x.rak === rak).length + cart.filter(c => c.rak === rak && !MAP.has(c.kode)).length;
      if (nRak >= MAKS_RAK) return setInfo(`${rak} sudah penuh (maksimal ${MAKS_RAK} barang per rak).`, 'err');
      const dupCart = cart.find(c => c.kode !== kode && c.nama.toLowerCase() === nama.toLowerCase() && c.rak === rak);
      if (dupCart) return setInfo(`"${nama}" sudah ada di keranjang dengan kode ${dupCart.kode}.`, 'err');
    }
    item = {kode, nama, rak, harga, jumlah: jml};
  } else {
    if (!s) return setInfo('Kode tidak ditemukan.', 'err');
    const sudah = ada ? ada.jumlah : 0;
    if (sudah + jml > s.stok) return setInfo(`Stok ${s.nama} hanya ${s.stok} (di keranjang: ${sudah}).`, 'err');
    item = {kode, nama: s.nama, rak: s.rak, harga: s.harga, jumlah: jml};
  }

  if (ada) { ada.jumlah += item.jumlah; ada.harga = item.harga; } else cart.push(item);
  $('t-kode').value = ''; $('t-jumlah').value = 1;
  if (j === 'Masuk') { $('t-nama').value = ''; $('t-harga').value = ''; $('t-nama').readOnly = false; $('t-rak').disabled = false; kodeTerisi = ''; }
  renderCart();
  cekKode();
  $('t-kode').focus();
}

function renderCart() {
  const tb = $('cart');
  tb.innerHTML = '';
  if (!cart.length) tb.innerHTML = '<tr><td colspan="6" class="kosong">Keranjang kosong. Masukkan kode barang lalu tekan Enter.</td></tr>';
  cart.forEach((c, i) => {
    const tr = tb.insertRow();
    const k = document.createElement('span'); k.className = 'kode'; k.textContent = c.kode;
    tr.insertCell().appendChild(k);
    tr.insertCell().textContent = c.nama;
    const th = tr.insertCell(); th.className = 'kanan'; th.textContent = rp(c.harga);
    const q = document.createElement('input');
    q.type = 'number'; q.min = 1; q.value = c.jumlah; q.className = 'qty-in';
    q.onchange = () => {
      let v = parseInt(q.value) || 1;
      const s = MAP.get(c.kode);
      if (jenis() !== 'Masuk' && s && v > s.stok) { v = s.stok; setInfo(`Stok ${s.nama} hanya ${s.stok}.`, 'err'); }
      c.jumlah = Math.max(v, 1);
      renderCart();
    };
    tr.insertCell().appendChild(q);
    const ts = tr.insertCell(); ts.className = 'kanan'; ts.innerHTML = '<b></b>'; ts.firstChild.textContent = rp(c.harga * c.jumlah);
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'btn-bahaya kecil'; b.textContent = '✕';
    b.onclick = () => { cart.splice(i, 1); renderCart(); };
    tr.insertCell().appendChild(b);
  });
  hitung();
}

/* ---------- Pembayaran ---------- */
const totalNow = () => cart.reduce((a, c) => a + c.harga * c.jumlah, 0);
function uang(n) { $('t-pembayaran').value = 'Tunai'; hitung(); $('t-dibayar').value = n === 0 ? totalNow() : n; hitung(); }
function hitung() {
  const t = totalNow(), m = $('t-pembayaran').value, d = $('t-dibayar');
  $('lbl-total').textContent = rp(t);
  $('cepat').hidden = m !== 'Tunai';
  if (m === 'Tunai') d.readOnly = false;
  else { d.readOnly = true; d.value = m === 'Paylater / Piutang' ? 0 : t; }
  const kem = (parseInt(d.value) || 0) - t;
  $('lbl-kembalian').textContent = m === 'Paylater / Piutang' ? 'Rp 0 (dicatat sebagai piutang)' : rp(Math.max(kem, 0));
}

/* ---------- Kirim transaksi (AJAX, keranjang aman jika PIN salah) ---------- */
function tampilError(msg) { const e = $('t-error'); e.textContent = msg; e.hidden = !msg; if (msg) e.scrollIntoView({block: 'center', behavior: 'smooth'}); }

async function kirim(ev) {
  ev.preventDefault();
  tampilError('');
  if (!cart.length) { tampilError('Keranjang masih kosong. Tambahkan barang dengan kode barang.'); return false; }
  if (!$('t-karyawan').value) { tampilError('Pilih karyawan yang bertugas.'); return false; }
  if (!/^\d{4,6}$/.test($('t-pin').value)) { tampilError('Masukkan PIN karyawan (4-6 angka).'); $('t-pin').focus(); return false; }
  if (jenis() === 'Keluar' && $('t-pembayaran').value === 'Tunai' && (parseInt($('t-dibayar').value) || 0) < totalNow()) {
    tampilError('Uang yang dibayarkan pelanggan kurang.'); return false;
  }
  const fd = new FormData($('form-trx'));
  fd.append('items', JSON.stringify(cart.map(c => ({kode: c.kode, nama: c.nama, rak: c.rak, harga: c.harga, jumlah: c.jumlah}))));
  const btn = $('btn-proses'), lama = btn.textContent;
  btn.disabled = true; btn.textContent = 'Memproses...';
  try {
    const res = await fetch('index.php', {method: 'POST', body: fd});
    const j = await res.json();
    if (j.ok) { location.href = j.redirect; return false; }
    tampilError(j.msg || 'Transaksi gagal.');
    if (/PIN/.test(j.msg || '')) { $('t-pin').value = ''; $('t-pin').focus(); }
  } catch (e) {
    tampilError('Gagal memproses. Sesi mungkin habis, muat ulang halaman dan login lagi.');
  }
  btn.disabled = false; btn.textContent = lama;
  return false;
}

/* ---------- Katalog, filter ---------- */
function renderKatalog() {
  const c = $('kat-cari').value.toLowerCase().trim(), box = $('katalog');
  box.innerHTML = '';
  const list = [...MAP.values()].filter(s => !c || s.kode.toLowerCase().includes(c) || s.nama.toLowerCase().includes(c));
  if (!list.length) box.innerHTML = '<div class="kosong">Tidak ada barang.</div>';
  list.forEach(s => {
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'kat-item';
    const k = document.createElement('span'); k.className = 'kode'; k.textContent = s.kode;
    const nm = document.createElement('span'); nm.className = 'nm';
    nm.textContent = s.nama; nm.appendChild(document.createElement('br'));
    const sm = document.createElement('small'); sm.textContent = s.rak; nm.appendChild(sm);
    const hg = document.createElement('span'); hg.className = 'hg';
    hg.textContent = rp(s.harga);
    const st = document.createElement('small'); st.textContent = 'stok ' + s.stok; hg.appendChild(st);
    b.append(k, nm, hg);
    b.onclick = () => { $('t-kode').value = s.kode; cekKode(); $('t-jumlah').focus(); $('t-jumlah').select(); };
    box.appendChild(b);
  });
}
function filterStok() {
  const c = $('cari').value.toLowerCase(), r = $('filter-rak').value;
  document.querySelectorAll('#tabel-stok tbody tr[data-nama]').forEach(tr => {
    const cocok = !c || tr.dataset.nama.toLowerCase().includes(c) || tr.dataset.kode.toLowerCase().includes(c);
    tr.hidden = !((!r || tr.dataset.rak === r) && cocok);
  });
}
function filterRiwayat() {
  const c = $('r-cari').value.toLowerCase(), j = $('r-jenis').value;
  document.querySelectorAll('#tabel-riwayat tbody tr[data-jenis]').forEach(tr => {
    tr.hidden = !((!j || tr.dataset.jenis === j) && (!c || tr.dataset.cari.includes(c)));
  });
}

/* ---------- Tambah barang: pratinjau rak & kode otomatis (aturan sama dengan barang.php) ---------- */
const ATURAN = <?= json_encode(aturan_rak(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const escRe = t => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
function tebakRak(nama) {
  const n = nama.toLowerCase().replace(/\s+/g, ' ').trim();
  if (!n) return null;
  const ada = STOK.find(s => s.nama.toLowerCase() === n);
  if (ada) return ada.rak;
  let best = null, max = 0;
  for (const [rak, kws] of Object.entries(ATURAN)) {
    let skor = 0;
    for (const k of kws) if (new RegExp('(?<![\\p{L}\\p{N}])' + escRe(k), 'u').test(n)) skor += k.length;
    if (skor > max) { max = skor; best = rak; }
  }
  return best;
}
function kodeBerikutJS(rak) {
  const p = PREFIX[rak]; if (!p) return null;
  let m = 0;
  STOK.forEach(s => { if (s.kode.startsWith(p)) m = Math.max(m, parseInt(s.kode.slice(1), 10) || 0); });
  return m + 1 > MAKS_RAK ? null : p + String(m + 1).padStart(2, '0');
}
function previewBarang() {
  const box = $('tb-preview'), nama = $('tb-nama').value.trim(), pilih = $('tb-rak').value;
  box.classList.remove('salah');
  if (!nama) { box.textContent = 'Ketik nama barang untuk melihat rak dan kode otomatis.'; return; }
  const rak = pilih || tebakRak(nama);
  if (!rak) { box.classList.add('salah'); box.textContent = 'Rak tidak bisa dikenali dari nama ini. Pilih rak secara manual.'; return; }
  const ada = STOK.find(s => s.rak === rak && s.nama.toLowerCase() === nama.toLowerCase());
  box.innerHTML = '';
  const b = t => { const e = document.createElement('b'); e.textContent = t; return e; };
  if (ada) { box.append('Barang sudah ada di ', b(rak), ' dengan kode ', b(ada.kode), ': stok akan ditambah.'); return; }
  const kode = kodeBerikutJS(rak);
  if (!kode) { box.classList.add('salah'); box.textContent = rak + ' sudah penuh (maks. ' + MAKS_RAK + ' barang).'; return; }
  box.append(pilih ? 'Rak: ' : 'Rak otomatis: ', b(rak), ' · Kode: ', b(kode));
}

tab();
renderKatalog();
ubahJenis();
</script>
</body>
</html>