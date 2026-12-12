MADURA MART - UPDATE
====================
1. Salin semua file ke folder htdocs/minimarket/ (timpa file lama).
2. Buka http://localhost/minimarket/setup.php  (cukup sekali).
3. Login: Kepala Toko = kepala123 | Karyawan = karyawan123 | PIN karyawan awal = 123456
   (segera ganti lewat menu Karyawan)

Rak (9 rak): diatur di fungsi.php baris RAK_LIST dan RAK_PREFIX.
Import Excel: menu Stok Barang (khusus Kepala Toko).
  - template_import_barang.xlsx   : template kosong
  - import_barang_lengkap.xlsx    : contoh 100 barang di 9 rak
Butuh ekstensi PHP "zip" (aktif secara default di XAMPP). Alternatif: simpan sebagai CSV.

TAMBAHAN: DASHBOARD & MODE GELAP
================================
File baru : dashboard.php, dashboard.js, tema.css, tema.js  (salin ke folder yang sama)
File diubah: index.php, login.php  (timpa file lama)
- Dashboard grafik ada di tab Beranda, khusus Kepala Toko (tren 7/14/30 hari,
  produk terlaris, metode bayar, stok tipis). Tanpa library, jalan offline.
- Mode gelap: tombol matahari/bulan di topbar dan halaman login. Pilihan tersimpan di browser.
