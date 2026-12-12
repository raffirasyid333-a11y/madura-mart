/* tema.js - ganti mode terang/gelap. Pilihan disimpan di localStorage.
   Dimuat di <head> agar tema langsung benar tanpa kedip. */
(function () {
  var K = 'madura_tema', r = document.documentElement;
  function simpan() { try { return localStorage.getItem(K); } catch (e) { return null; } }
  var awal = simpan() || (matchMedia('(prefers-color-scheme: dark)').matches ? 'gelap' : 'terang');
  r.setAttribute('data-tema', awal);
  window.gantiTema = function () {
    var baru = r.getAttribute('data-tema') === 'gelap' ? 'terang' : 'gelap';
    r.classList.add('ganti-tema');
    r.setAttribute('data-tema', baru);
    try { localStorage.setItem(K, baru); } catch (e) {}
    document.querySelectorAll('.tema-btn').forEach(function (b) { b.setAttribute('aria-pressed', baru === 'gelap'); b.title = baru === 'gelap' ? 'Ganti ke mode terang' : 'Ganti ke mode gelap'; });
    setTimeout(function () { r.classList.remove('ganti-tema'); }, 300);
  };
  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.tema-btn').forEach(function (b) { b.setAttribute('aria-pressed', r.getAttribute('data-tema') === 'gelap'); b.title = r.getAttribute('data-tema') === 'gelap' ? 'Ganti ke mode terang' : 'Ganti ke mode gelap'; });
  });
})();
