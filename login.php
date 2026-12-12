<?php
require_once __DIR__ . '/fungsi.php';
if (user()) { header("Location: index.php"); exit; }

$error = "";
$username = strtolower(trim((string)($_POST['username'] ?? '')));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        cek_csrf();
        cek_kunci('login');
        $a = fetchOne("SELECT id, nama, jabatan, password FROM karyawan WHERE username = ?", "s", $username);
        if (!$a || !password_verify((string)($_POST['password'] ?? ''), (string)$a['password'])) {
            catat_gagal('login');
            throw new Exception("Username atau password salah.");
        }
        reset_gagal('login');
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => (int)$a['id'], 'nama' => $a['nama'], 'role' => $a['jabatan']];
        header("Location: index.php");
        exit;
    } catch (Throwable $e) {
        $error = pesan_error($e);
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Masuk - <?= h(NAMA_TOKO) ?></title>
<script src="tema.js"></script>
<style>
:root{--navy:#2b4c4f;--pri:#367f7a;--pri2:#559f99;--soft:#e9f3f2;--amber:#d9a441;--bg:#f4f6f5;--teks:#243238;--abu:#6b7a80;--garis:#dde5e4}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;font-family:'Segoe UI',Tahoma,Verdana,sans-serif;color:var(--teks);background:var(--bg);display:grid;grid-template-columns:1.05fr 1fr}

/* Panel kiri */
.hero{position:relative;overflow:hidden;background:linear-gradient(155deg,#35625f 0%,#2b4c4f 55%,#223d40 100%);color:#e6f0ef;padding:56px 56px 40px;display:flex;flex-direction:column;justify-content:space-between}
.hero:before,.hero:after{content:"";position:absolute;border-radius:50%;background:rgba(255,255,255,.05)}
.hero:before{width:420px;height:420px;right:-140px;top:-120px}
.hero:after{width:300px;height:300px;left:-100px;bottom:-90px;background:rgba(217,164,65,.09)}
.hero>*{position:relative;z-index:1}
.brand{display:flex;align-items:center;gap:12px;font-size:20px;font-weight:700;color:#fff;letter-spacing:.3px}
.brand i{font-style:normal;width:42px;height:42px;border-radius:12px;background:rgba(255,255,255,.14);display:grid;place-items:center;font-size:22px}
.hero h2{font-size:34px;line-height:1.25;margin:0 0 14px;color:#fff;letter-spacing:-.3px;max-width:430px}
.hero h2 span{color:#e8c176}
.hero p.lead{margin:0 0 30px;color:#c9dcda;line-height:1.7;max-width:420px}
.fitur{list-style:none;margin:0;padding:0;display:grid;gap:14px}
.fitur li{display:flex;gap:14px;align-items:center;font-size:14.5px}
.fitur .ic{width:38px;height:38px;border-radius:10px;background:rgba(255,255,255,.1);display:grid;place-items:center;flex:none}
.fitur svg{width:19px;height:19px;stroke:#e8c176;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.fitur b{display:block;color:#fff;font-weight:600}
.fitur small{color:#a9c4c1;font-size:12.5px}
.hero .kaki{font-size:12.5px;color:#8fb0ad}

/* Panel kanan */
.sisi{display:grid;place-items:center;padding:32px 24px}
.box{width:100%;max-width:400px}
.mini-brand{display:none;align-items:center;gap:10px;font-weight:700;font-size:19px;color:var(--navy);margin-bottom:22px}
.mini-brand i{font-style:normal;width:38px;height:38px;border-radius:11px;background:var(--soft);display:grid;place-items:center}
.box h1{margin:0 0 6px;font-size:28px;color:var(--navy);letter-spacing:-.4px}
.sub{margin:0 0 26px;color:var(--abu);font-size:14.5px;line-height:1.6}
.err{background:#f8e7e5;color:#9c3f3a;border:1px solid #ecc6c3;padding:11px 14px;border-radius:8px;font-size:14px;margin-bottom:18px;display:flex;gap:8px;align-items:flex-start}
.lbl{font-size:12.5px;font-weight:600;color:var(--abu);text-transform:uppercase;letter-spacing:.6px;display:block;margin-bottom:8px}
.roles{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:22px}
.roles label{cursor:pointer;position:relative}
.roles input{position:absolute;opacity:0}
.roles .r{border:1.5px solid var(--garis);border-radius:10px;padding:16px 10px 14px;text-align:center;background:#fff;transition:.15s}
.roles .r svg{width:28px;height:28px;stroke:var(--abu);fill:none;stroke-width:1.6;stroke-linecap:round;stroke-linejoin:round;display:block;margin:0 auto 8px;transition:.15s}
.roles .r b{font-size:14px;font-weight:600}
.roles label:hover .r{border-color:var(--pri2)}
.roles input:checked + .r{border-color:var(--pri);background:var(--soft);box-shadow:0 0 0 3px rgba(54,127,122,.14)}
.roles input:checked + .r svg{stroke:var(--pri)}
.roles input:checked + .r:after{content:"✓";position:absolute;top:8px;right:10px;width:19px;height:19px;border-radius:50%;background:var(--pri);color:#fff;font-size:11px;display:grid;place-items:center}
.roles input:focus-visible + .r{outline:3px solid rgba(85,159,153,.55);outline-offset:2px}
.pw{position:relative}
.pw svg.k{position:absolute;left:14px;top:50%;transform:translateY(-50%);width:18px;height:18px;stroke:#93a3a8;fill:none;stroke-width:1.7;stroke-linecap:round;stroke-linejoin:round}
.pw input{width:100%;padding:13px 76px 13px 42px;border:1.5px solid var(--garis);border-radius:10px;font:inherit;background:#fff;color:var(--teks)}
.pw input:focus{outline:none;border-color:var(--pri);box-shadow:0 0 0 3px rgba(54,127,122,.15)}
.pw button{position:absolute;right:8px;top:50%;transform:translateY(-50%);background:none;border:none;color:var(--pri);font:inherit;font-weight:600;font-size:13px;cursor:pointer;padding:6px 8px;border-radius:6px}
.pw button:hover{background:var(--soft)}
.go{width:100%;margin-top:22px;padding:14px;border:none;border-radius:10px;background:var(--pri);color:#fff;font:inherit;font-weight:700;font-size:15.5px;cursor:pointer;box-shadow:0 6px 16px rgba(54,127,122,.28);transition:.15s}
.go:hover{background:#2f736e;transform:translateY(-1px)}
.go:active{transform:none}
.go:focus-visible{outline:3px solid rgba(85,159,153,.55);outline-offset:2px}
.foot{text-align:center;color:#93a3a8;font-size:12.5px;margin-top:24px}

@media (max-width:860px){
  body{grid-template-columns:1fr}
  .hero{display:none}
  .mini-brand{display:flex}
  .sisi{padding:28px 18px;align-items:start;padding-top:48px}
}
/* mode gelap halaman login */
html[data-tema="gelap"]{color-scheme:dark;--bg:#101718;--teks:#e2ebe9;--abu:#8fa5a3;--garis:#2a3a3c;--navy:#cde6e3;--soft:#1e3436;--pri:#4aa9a1;--pri2:#5fb7af}
html[data-tema="gelap"] .roles .r,html[data-tema="gelap"] .pw input{background:#182324;border-color:#2a3a3c;color:var(--teks)}
html[data-tema="gelap"] .err{background:#381f1e;color:#f0a8a3;border-color:#5a3231}
html[data-tema="gelap"] .go{color:#0d1a1b}
.tema-btn{position:fixed;top:16px;right:16px;z-index:50;width:38px;height:38px;margin:0;padding:0;border-radius:9px;background:#fff;border:1px solid var(--garis);color:var(--abu);display:grid;place-items:center;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.08)}
html[data-tema="gelap"] .tema-btn{background:#182324}
.tema-btn svg{width:18px;height:18px;stroke:currentColor;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.tema-btn .bulan{display:none}html[data-tema="gelap"] .tema-btn .matahari{display:none}html[data-tema="gelap"] .tema-btn .bulan{display:block}
</style>
</head>
<body>
<button type="button" class="tema-btn" onclick="gantiTema()" aria-label="Ganti mode terang atau gelap">
  <svg class="matahari" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6l1.4 1.4M17 17l1.4 1.4M5.6 18.4L7 17M17 7l1.4-1.4"/></svg>
  <svg class="bulan" viewBox="0 0 24 24"><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"/></svg>
</button>

<section class="hero">
  <div class="brand"><?= h(NAMA_TOKO) ?></div>
  <div>
    <h2>Kelola toko lebih <span>rapi</span> dan cepat.</h2>
    <p class="lead">Satu aplikasi untuk stok, kasir, dan laporan harian toko Anda.</p>
    <ul class="fitur">
      <li><span class="ic"><svg viewBox="0 0 24 24"><path d="M3 7.5L12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5l9 4.5 9-4.5M12 12v9"/></svg></span><div><b>Stok per rak</b><small>Kode barang otomatis, peringatan stok tipis</small></div></li>
      <li><span class="ic"><svg viewBox="0 0 24 24"><path d="M3 4h2.5l2.2 10.5h10.3l2-7.5H6.5"/><circle cx="9.5" cy="19" r="1.4"/><circle cx="17" cy="19" r="1.4"/></svg></span><div><b>Kasir &amp; struk</b><small>Aman dengan PIN karyawan, cetak struk 80mm</small></div></li>
      <li><span class="ic"><svg viewBox="0 0 24 24"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg></span><div><b>Riwayat &amp; laporan</b><small>Semua transaksi tercatat, bisa diekspor</small></div></li>
    </ul>
  </div>
  <div class="kaki">© 2026 <?= h(NAMA_TOKO) ?></div>
</section>

<main class="sisi">
  <form class="box" method="post" autocomplete="off">
    <div class="mini-brand"><?= h(NAMA_TOKO) ?></div>
    <h1>Selamat datang</h1>
    <h1>Siap untuk bekerja hari ini?</h1>
    <p class="sub">Masuk untuk mengelola stok dan transaksi toko.</p>

    <?php if ($error): ?><div class="err" role="alert"><span><?= h($error) ?></span></div><?php endif; ?>
    <?= csrf_field() ?>

    <label class="lbl" for="un">Username</label>
    <div class="pw" style="margin-bottom:18px">
      <svg class="k" viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.8"/><path d="M4.5 20.5c0-4 3.4-6.5 7.5-6.5s7.5 2.5 7.5 6.5"/></svg>
      <input type="text" name="username" id="un" placeholder="Masukkan username" value="<?= h($username) ?>" style="padding-right:14px" autocapitalize="none" required autofocus>
    </div>

    <label class="lbl" for="pw">Password</label>
    <div class="pw">
      <svg class="k" viewBox="0 0 24 24"><rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/></svg>
      <input type="password" name="password" id="pw" placeholder="Masukkan password" required>
      <button type="button" onclick="const p=document.getElementById('pw');p.type=p.type==='password'?'text':'password';this.textContent=p.type==='password'?'Lihat':'Sembunyi'">Lihat</button>
    </div>
    <button class="go" type="submit">Masuk</button>
    <div class="foot">Lupa username atau password? Hubungi pengelola sistem.</div>
  </form>
</main>

</body>
</html>