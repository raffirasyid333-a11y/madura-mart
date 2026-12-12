-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: localhost:3306
-- Generation Time: Nov 09, 2026 at 03:24 PM
-- Server version: 8.4.3
-- PHP Version: 8.3.33

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `minimarket`
--

-- --------------------------------------------------------

--
-- Table structure for table `karyawan`
--

CREATE TABLE `karyawan` (
  `id` int NOT NULL,
  `nama` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `jabatan` enum('Kasir','Pramuniaga','Kepala Toko') COLLATE utf8mb4_unicode_ci NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `karyawan`
--

INSERT INTO `karyawan` (`id`, `nama`, `jabatan`) VALUES
(1, 'Sendi', 'Kepala Toko'),
(2, '.yuli', 'Kasir'),
(3, 'hfy', 'Pramuniaga'),
(4, 'rappi', 'Kasir'),
(5, 'rappi', 'Kasir');

-- --------------------------------------------------------

--
-- Table structure for table `riwayat`
--

CREATE TABLE `riwayat` (
  `id` int NOT NULL,
  `waktu` datetime NOT NULL,
  `karyawan` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nama` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `rak` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `jenis` enum('Masuk','Keluar','Rusak') COLLATE utf8mb4_unicode_ci NOT NULL,
  `pembayaran` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '-',
  `harga` int NOT NULL DEFAULT '0',
  `jumlah` int NOT NULL DEFAULT '0',
  `total` bigint NOT NULL DEFAULT '0',
  `dibayar` bigint NOT NULL DEFAULT '0',
  `kembalian` bigint NOT NULL DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `riwayat`
--

INSERT INTO `riwayat` (`id`, `waktu`, `karyawan`, `nama`, `rak`, `jenis`, `pembayaran`, `harga`, `jumlah`, `total`, `dibayar`, `kembalian`) VALUES
(1, '2026-10-07 08:30:12', 'Sendi (Kepala Toko)', 'Indomie Goreng Original 85g', 'Rak 1 (Makanan)', 'Masuk', '-', 3100, 100, 310000, 0, 0),
(2, '2026-10-07 09:15:45', '.yuli (Kasir)', 'Teh Botol Sosro PET 450ml (x2)', 'Rak 2 (Minuman)', 'Keluar', 'QRIS', 4000, 2, 8000, 8000, 0),
(3, '2026-10-26 20:36:41', 'hfy (Pramuniaga)', 'Teh Botol Sosro PET 450ml', 'Rak 2 (Minuman)', 'Keluar', 'Tunai', 4000, 3, 12000, 12000, 0),
(4, '2026-10-26 20:38:08', 'rappi (Kasir)', 'beras', 'Rak 3 (Kebutuhan Rumah)', 'Masuk', '-', 12000, 1, 12000, 0, 0),
(5, '2026-10-26 20:41:31', 'rappi (Kasir)', 'citato', 'Rak 1 (Makanan)', 'Masuk', '-', 12000, 1, 12000, 0, 0);

-- --------------------------------------------------------

--
-- Table structure for table `riwayat_detail`
--

CREATE TABLE `riwayat_detail` (
  `id` int NOT NULL,
  `riwayat_id` int NOT NULL,
  `nama` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rak` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `harga` int NOT NULL,
  `jumlah` int NOT NULL,
  `subtotal` bigint NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `riwayat_detail`
--

INSERT INTO `riwayat_detail` (`id`, `riwayat_id`, `nama`, `rak`, `harga`, `jumlah`, `subtotal`) VALUES
(1, 1, 'Indomie Goreng Original 85g', 'Rak 1 (Makanan)', 3100, 100, 310000),
(2, 2, 'Teh Botol Sosro PET 450ml', 'Rak 2 (Minuman)', 4000, 2, 8000),
(3, 3, 'Teh Botol Sosro PET 450ml', 'Rak 2 (Minuman)', 4000, 3, 12000),
(4, 4, 'beras', 'Rak 3 (Kebutuhan Rumah)', 12000, 1, 12000),
(5, 5, 'citato', 'Rak 1 (Makanan)', 12000, 1, 12000);

-- --------------------------------------------------------

--
-- Table structure for table `stok`
--

CREATE TABLE `stok` (
  `id` int NOT NULL,
  `nama` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rak` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stok` int NOT NULL DEFAULT '0',
  `harga` int NOT NULL DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `stok`
--

INSERT INTO `stok` (`id`, `nama`, `rak`, `stok`, `harga`) VALUES
(1, 'Indomie Goreng Original 85g', 'Rak 1 (Makanan)', 120, 3100),
(2, 'Sedap Mie Goreng Spesial 90g', 'Rak 1 (Makanan)', 95, 3000),
(3, 'Chitato Sapi Panggang 68g', 'Rak 1 (Makanan)', 4, 11500),
(4, 'Teh Botol Sosro PET 450ml', 'Rak 2 (Minuman)', 72, 4000),
(5, 'Teh Pucuk Harum 350ml', 'Rak 2 (Minuman)', 3, 3500),
(6, 'Sunlight Liquid Jeruk Nipis 750ml', 'Rak 3 (Kebutuhan Rumah)', 24, 15500),
(7, 'beras', 'Rak 3 (Kebutuhan Rumah)', 1, 12000),
(8, 'citato', 'Rak 1 (Makanan)', 1, 12000);

--
-- Indexes for dumped tables
--

--
-- Indexes for table `karyawan`
--
ALTER TABLE `karyawan`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `riwayat`
--
ALTER TABLE `riwayat`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `riwayat_detail`
--
ALTER TABLE `riwayat_detail`
  ADD PRIMARY KEY (`id`),
  ADD KEY `riwayat_id` (`riwayat_id`);

--
-- Indexes for table `stok`
--
ALTER TABLE `stok`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_barang_rak` (`nama`,`rak`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `karyawan`
--
ALTER TABLE `karyawan`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `riwayat`
--
ALTER TABLE `riwayat`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `riwayat_detail`
--
ALTER TABLE `riwayat_detail`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `stok`
--
ALTER TABLE `stok`
  MODIFY `id` int NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `riwayat_detail`
--
ALTER TABLE `riwayat_detail`
  ADD CONSTRAINT `riwayat_detail_ibfk_1` FOREIGN KEY (`riwayat_id`) REFERENCES `riwayat` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
