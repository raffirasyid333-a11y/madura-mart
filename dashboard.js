/* dashboard.js - grafik SVG murni (tanpa library, jalan offline) */
(function () {
  const D = window.DASH; if (!D) return;
  const $ = id => document.getElementById(id);
  const rp = n => 'Rp ' + Math.round(n || 0).toLocaleString('id-ID');
  const singkat = n => n >= 1e6 ? (n / 1e6).toFixed(n % 1e6 ? 1 : 0).replace('.', ',') + ' jt' : n >= 1e3 ? Math.round(n / 1e3) + ' rb' : String(n);
  const NS = 'http://www.w3.org/2000/svg';
  const el = (t, a = {}, txt) => { const e = document.createElementNS(NS, t); for (const k in a) e.setAttribute(k, a[k]); if (txt != null) e.textContent = txt; return e; };
  const BLN = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
  const fmtTgl = s => { const [y, m, d] = s.split('-'); return +d + ' ' + BLN[+m - 1]; };

  /* ---- Ringkasan minggu ---- */
  (function () {
    const n = D.minggu_ini, p = D.minggu_lalu;
    $('d-minggu').textContent = rp(n);
    const t = $('d-delta');
    if (!p && !n) { t.textContent = 'Belum ada penjualan.'; return; }
    if (!p) { t.textContent = 'Minggu lalu belum ada penjualan.'; return; }
    const pct = Math.round((n - p) / p * 100);
    t.textContent = (pct >= 0 ? '▲ ' : '▼ ') + Math.abs(pct) + '% dibanding 7 hari sebelumnya';
    t.className = 'delta ' + (pct >= 0 ? 'naik' : 'turun');
  })();

  /* ---- Tren penjualan ---- */
  let rentang = 14;
  function gambarTren() {
    const data = D.tren.slice(-rentang);
    const host = $('g-tren'); host.innerHTML = '';
    const W = 640, H = 250, ml = 46, mr = 12, mt = 14, mb = 28;
    const svg = el('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-label': 'Grafik penjualan harian' });
    const max = Math.max(...data.map(d => d.total), 1);
    const kasar = max / 4, mag = Math.pow(10, Math.floor(Math.log10(kasar)));
    const top = [1, 2, 2.5, 5, 10].map(m => m * mag).find(v => v >= kasar) * 4;
    const x = i => ml + (data.length === 1 ? (W - ml - mr) / 2 : i * (W - ml - mr) / (data.length - 1));
    const y = v => mt + (H - mt - mb) * (1 - v / top);
    for (let g = 0; g <= 4; g++) {
      const v = top * g / 4;
      svg.append(el('line', { x1: ml, x2: W - mr, y1: y(v), y2: y(v), class: 'g-grid' }));
      svg.append(el('text', { x: ml - 8, y: y(v) + 4, class: 'g-sumbu', 'text-anchor': 'end' }, singkat(v)));
    }
    const jarak = Math.ceil(data.length / 7);
    data.forEach((d, i) => { if (i % jarak === 0 || i === data.length - 1) svg.append(el('text', { x: x(i), y: H - 8, class: 'g-sumbu', 'text-anchor': 'middle' }, fmtTgl(d.tgl))); });
    const pts = data.map((d, i) => [x(i), y(d.total)]);
    const garis = pts.map((p, i) => (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1)).join(' ');
    svg.append(el('path', { d: garis + ` L${pts[pts.length-1][0]} ${y(0)} L${pts[0][0]} ${y(0)} Z`, class: 'g-area' }));
    svg.append(el('path', { d: garis, class: 'g-garis' }));
    /* titik terakhir ditonjolkan */
    const last = pts[pts.length - 1];
    svg.append(el('circle', { cx: last[0], cy: last[1], r: 5, class: 'g-titik' }));
    /* hover */
    const kursor = el('line', { y1: mt, y2: H - mb, class: 'g-kursor', opacity: 0 });
    const dot = el('circle', { r: 4.5, class: 'g-titik', opacity: 0 });
    svg.append(kursor, dot);
    const tip = $('tip-tren');
    const tunjuk = ev => {
      const r = svg.getBoundingClientRect();
      const px = (ev.clientX - r.left) / r.width * W;
      let k = 0, b = 1e9; pts.forEach((p, i) => { const j = Math.abs(p[0] - px); if (j < b) { b = j; k = i; } });
      kursor.setAttribute('x1', pts[k][0]); kursor.setAttribute('x2', pts[k][0]); kursor.setAttribute('opacity', 1);
      dot.setAttribute('cx', pts[k][0]); dot.setAttribute('cy', pts[k][1]); dot.setAttribute('opacity', 1);
      tip.innerHTML = '<b>' + fmtTgl(data[k].tgl) + '</b><br>' + rp(data[k].total) + '<br><small>' + data[k].n + ' transaksi</small>';
      tip.hidden = false;
      const kiri = Math.min(Math.max(pts[k][0] / W * r.width - 55, 0), r.width - 120);
      tip.style.left = kiri + 'px'; tip.style.top = Math.max(pts[k][1] / H * r.height - 70, 0) + 'px';
    };
    const sembunyi = () => { kursor.setAttribute('opacity', 0); dot.setAttribute('opacity', 0); tip.hidden = true; };
    svg.addEventListener('pointermove', tunjuk); svg.addEventListener('pointerleave', sembunyi);
    host.append(svg);
    const tot = data.reduce((a, d) => a + d.total, 0);
    $('d-tren-ket').textContent = rp(tot) + ' dalam ' + rentang + ' hari · rata-rata ' + rp(tot / rentang) + '/hari';
  }
  document.querySelectorAll('[data-rentang]').forEach(b => b.addEventListener('click', () => {
    rentang = +b.dataset.rentang;
    document.querySelectorAll('[data-rentang]').forEach(x => x.classList.toggle('on', x === b));
    gambarTren();
  }));

  /* ---- Produk terlaris ---- */
  (function () {
    const host = $('g-terlaris');
    if (!D.terlaris.length) { host.innerHTML = '<div class="kosong">Belum ada barang terjual.</div>'; return; }
    const max = Math.max(...D.terlaris.map(t => t.unit));
    D.terlaris.forEach((t, i) => {
      const row = document.createElement('div'); row.className = 'bar-row';
      row.innerHTML = '<div class="bar-nama"><span class="kode"></span><span class="nm"></span></div>' +
        '<div class="bar-trek"><div class="bar-isi" style="width:0"></div></div><div class="bar-nilai"></div>';
      row.querySelector('.kode').textContent = t.kode || '-';
      row.querySelector('.nm').textContent = t.nama;
      row.querySelector('.bar-nilai').innerHTML = '<b>' + t.unit + '</b> unit<small>' + rp(t.omzet) + '</small>';
      host.append(row);
      requestAnimationFrame(() => requestAnimationFrame(() => row.querySelector('.bar-isi').style.width = (t.unit / max * 100) + '%'));
    });
  })();

  /* ---- Metode pembayaran (donat) ---- */
  (function () {
    const host = $('g-metode'), leg = $('l-metode');
    if (!D.metode.length) { host.innerHTML = '<div class="kosong">Belum ada penjualan.</div>'; return; }
    const warna = ['#367f7a', '#d9a441', '#559f99', '#c85a54', '#7a8f94', '#8bbcb7', '#b98a2c'];
    const total = D.metode.reduce((a, m) => a + m.t, 0) || 1;
    const svg = el('svg', { viewBox: '0 0 120 120', role: 'img', 'aria-label': 'Komposisi metode pembayaran' });
    const R = 46, C = 2 * Math.PI * R; let off = 0;
    svg.append(el('circle', { cx: 60, cy: 60, r: R, class: 'dn-dasar' }));
    D.metode.forEach((m, i) => {
      const len = m.t / total * C;
      const c = el('circle', { cx: 60, cy: 60, r: R, class: 'dn-seg', stroke: warna[i % warna.length],
        'stroke-dasharray': `${Math.max(len - 1.5, 0)} ${C}`, 'stroke-dashoffset': -off, transform: 'rotate(-90 60 60)' });
      svg.append(c); off += len;
    });
    svg.append(el('text', { x: 60, y: 58, class: 'dn-angka', 'text-anchor': 'middle' }, D.metode.reduce((a, m) => a + m.n, 0)));
    svg.append(el('text', { x: 60, y: 72, class: 'dn-ket', 'text-anchor': 'middle' }, 'transaksi'));
    host.append(svg);
    D.metode.forEach((m, i) => {
      const li = document.createElement('li');
      li.innerHTML = '<i style="background:' + warna[i % warna.length] + '"></i><span></span><b>' + Math.round(m.t / total * 100) + '%</b>';
      li.querySelector('span').textContent = m.m;
      leg.append(li);
    });
  })();

  gambarTren();
})();
