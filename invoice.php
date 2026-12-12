<?php
require_once __DIR__ . '/fungsi.php';
wajib_login();

$id = (int)($_GET['id'] ?? 0);
$r  = fetchOne("SELECT * FROM riwayat WHERE id = ?", "i", $id);
if (!$r) { http_response_code(404); exit("Transaksi tidak ditemukan."); }
$items = fetchAll("SELECT * FROM riwayat_detail WHERE riwayat_id = ? ORDER BY id", "i", $id);

$judul = ['Keluar' => 'STRUK PENJUALAN', 'Masuk' => 'BUKTI BARANG MASUK', 'Rusak' => 'BERITA ACARA BARANG RUSAK'][$r['jenis']] ?? 'STRUK';
$totalQty = array_sum(array_column($items, 'jumlah'));
$baru = isset($_GET['baru']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h(no_invoice($r)) ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;background:#eef2f1;font-family:'Segoe UI',Tahoma,sans-serif;color:#243238;padding:24px 12px 40px}
.bar{max-width:380px;margin:0 auto 16px;display:flex;gap:8px;flex-wrap:wrap}
.bar a,.bar button{flex:1 1 auto;text-align:center;text-decoration:none;border:none;cursor:pointer;font:inherit;font-weight:600;font-size:14px;padding:11px 14px;border-radius:10px;background:#fff;color:#367f7a;box-shadow:0 2px 6px rgba(43,76,79,.1)}
.bar .utama{background:#367f7a;color:#fff}
.ok{max-width:380px;margin:0 auto 14px;background:#e6f6ec;color:#166534;border:1px solid #b7e2c6;padding:10px 14px;border-radius:10px;font-size:14px}
.struk{max-width:380px;margin:0 auto;background:#fff;padding:26px 22px 22px;font-family:'Courier New',Consolas,monospace;font-size:13px;line-height:1.5;
  box-shadow:0 12px 30px rgba(43,76,79,.15);
  -webkit-mask:radial-gradient(circle 7px at 50% 100%,transparent 98%,#000) 0 0/16px 100% repeat-x;}
.tengah{text-align:center}
.toko{font-size:19px;font-weight:700;letter-spacing:1px}
.kecil{font-size:12px;color:#475569}
.garis{border:none;border-top:1.5px dashed #94a3b8;margin:10px 0}
.baris{display:flex;justify-content:space-between;gap:10px}
.item{margin-bottom:7px}
.item .nm{font-weight:700;word-break:break-word}
.item .kd{display:inline-block;background:#243238;color:#fff;padding:0 6px;border-radius:3px;font-size:11px;margin-right:6px}
.total{font-size:16px;font-weight:700}
.judul{font-weight:700;letter-spacing:.5px;margin:8px 0 2px}
.terima{margin-top:6px}
@media print{
  body{background:#fff;padding:0}
  .bar,.ok{display:none}
  .struk{box-shadow:none;max-width:none;width:80mm;margin:0;-webkit-mask:none;mask:none;padding:4mm}
  @page{size:80mm auto;margin:0}
}
</style>
</head>
<body>
<?php if ($baru): ?><div class="ok">Transaksi berhasil disimpan.</div><?php endif; ?>
<div class="bar">
  <button class="utama" onclick="window.print()">Cetak struk</button>
  <a href="index.php#transaksi">Transaksi baru</a>
  <a href="index.php#riwayat">Riwayat</a>
</div>

<div class="struk">
  <div class="tengah">
    <div class="toko"><?= h(strtoupper(NAMA_TOKO)) ?></div>
    <div class="kecil"><?= h(ALAMAT_TOKO) ?></div>
    <div class="kecil"><?= h(TELP_TOKO) ?></div>
  </div>
  <hr class="garis">
  <div class="tengah judul"><?= h($judul) ?></div>
  <hr class="garis">
  <div class="baris"><span>No. Invoice</span><span><?= h(no_invoice($r)) ?></span></div>
  <div class="baris"><span>Tanggal</span><span><?= h(date("d/m/Y H:i", strtotime($r['waktu']))) ?></span></div>
  <div class="baris"><span>Petugas</span><span><?= h($r['karyawan']) ?></span></div>
  <hr class="garis">

  <?php foreach ($items as $it): ?>
    <div class="item">
      <div class="nm"><span class="kd"><?= h($it['kode'] ?: '-') ?></span><?= h($it['nama']) ?></div>
      <div class="baris">
        <span><?= (int)$it['jumlah'] ?> x <?= number_format((int)$it['harga'], 0, ',', '.') ?></span>
        <span><?= $r['jenis'] === 'Rusak' ? '-' : number_format((int)$it['subtotal'], 0, ',', '.') ?></span>
      </div>
    </div>
  <?php endforeach; ?>

  <hr class="garis">
  <div class="baris"><span>Total Kode Barang</span><span><?= count($items) ?></span></div>
  <div class="baris"><span>Total Jumlah Barang</span><span><?= (int)$totalQty ?></span></div>

  <?php if ($r['jenis'] === 'Keluar'): ?>
    <hr class="garis">
    <div class="baris total"><span>TOTAL</span><span><?= h(rp($r['total'])) ?></span></div>
    <div class="baris"><span>Metode Bayar</span><span><?= h($r['pembayaran']) ?></span></div>
    <?php if ($r['pembayaran'] === 'Paylater / Piutang'): ?>
      <div class="baris"><span>Status</span><span>BELUM LUNAS (Piutang)</span></div>
    <?php else: ?>
      <div class="baris"><span>Dibayar</span><span><?= h(rp($r['dibayar'])) ?></span></div>
      <div class="baris"><span>Kembalian</span><span><?= h(rp($r['kembalian'])) ?></span></div>
    <?php endif; ?>
  <?php elseif ($r['jenis'] === 'Masuk'): ?>
    <hr class="garis">
    <div class="baris total"><span>TOTAL NILAI</span><span><?= h(rp($r['total'])) ?></span></div>
  <?php endif; ?>

  <hr class="garis">
  <div class="tengah terima">
    <?php if ($r['jenis'] === 'Keluar'): ?>
      Terima kasih sudah berbelanja!<br><span class="kecil">Barang yang sudah dibeli tidak dapat ditukar.</span>
    <?php else: ?>
      <span class="kecil">Dokumen internal toko.</span>
    <?php endif; ?>
  </div>
</div>
</body>
</html>