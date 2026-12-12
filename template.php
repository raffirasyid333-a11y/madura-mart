<?php
/* =========================================================
   template.php - membuat template import Excel (.xlsx) otomatis.
   Daftar rak mengikuti data terbaru di database, jadi template
   selalu ikut ter-update ketika rak baru ditambahkan.
   Tanpa library dan tanpa ekstensi zip (file ZIP dibuat manual).
   ========================================================= */
require_once __DIR__ . '/fungsi.php';
wajib_login();

function xm($s) { return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
function sel($ref, $teks, $gaya = 0) {
    return '<c r="' . $ref . '"' . ($gaya ? ' s="' . $gaya . '"' : '') . ' t="inlineStr"><is><t>' . xm($teks) . '</t></is></c>';
}
function lembar($views, $cols, $rows, $sesudah = '') {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $views . '<sheetFormatPr defaultRowHeight="15"/>'
        . '<cols>' . $cols . '</cols><sheetData>' . $rows . '</sheetData>' . $sesudah
        . '<pageMargins left="0.75" right="0.75" top="1" bottom="1" header="0.5" footer="0.5"/></worksheet>';
}
function kolom($n, $lebar, $gaya = 0) {
    return '<col min="' . $n . '" max="' . $n . '" width="' . $lebar . '" customWidth="1"' . ($gaya ? ' style="' . $gaya . '"' : '') . '/>';
}

/* Penulis ZIP sederhana (metode deflate bila tersedia, jika tidak disimpan apa adanya) */
function zip_buat(array $files) {
    $out = ''; $cd = ''; $n = 0;
    $t = ((int)date('G') << 11) | ((int)date('i') << 5) | ((int)date('s') >> 1);
    $d = (((int)date('Y') - 1980) << 9) | ((int)date('n') << 5) | (int)date('j');
    foreach ($files as $nama => $isi) {
        $crc = crc32($isi);
        $m = 0; $data = $isi;
        if (function_exists('gzdeflate')) {
            $z = gzdeflate($isi, 6);
            if ($z !== false && strlen($z) < strlen($isi)) { $m = 8; $data = $z; }
        }
        $cs = strlen($data); $us = strlen($isi); $nl = strlen($nama);
        $off = strlen($out);
        $out .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, $m, $t, $d, $crc, $cs, $us, $nl, 0) . $nama . $data;
        $cd  .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, $m, $t, $d, $crc, $cs, $us, $nl, 0, 0, 0, 0, 0, $off) . $nama;
        $n++;
    }
    return $out . $cd . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($cd), strlen($out), 0);
}

/* ---------- Data rak terbaru ---------- */
$rak   = RAK_PREFIX;              /* [nama rak => huruf awalan] */
$jml   = count($rak);
$akhir = $jml + 1;

/* ---------- Sheet 1: Barang ---------- */
$hdr = '<row r="1">' . sel('A1', 'Kode', 1) . sel('B1', 'Nama', 1) . sel('C1', 'Rak', 1) . sel('D1', 'Harga', 1) . sel('E1', 'Stok', 1) . '</row>';
$validasi = $jml === 0 ? '' : '<dataValidations count="1"><dataValidation type="list" allowBlank="1" showErrorMessage="0" sqref="C2:C1000"><formula1>Rak!$A$2:$A$' . $akhir . '</formula1></dataValidation></dataValidations>';
$sheet1 = lembar(
    '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>',
    kolom(1, 12) . kolom(2, 42) . kolom(3, 34) . kolom(4, 14, 2) . kolom(5, 10, 3),
    $hdr, $validasi
);

/* ---------- Sheet 2: Petunjuk ---------- */
$baris = [
    ['PETUNJUK IMPORT BARANG', 4],
    ['', 0],
    ["1. Isi data di sheet 'Barang' mulai baris 2. Jangan ubah judul kolom.", 0],
    ["2. Kode: boleh dikosongkan, sistem membuat otomatis sesuai rak (lihat sheet 'Rak').", 0],
    ["3. Rak: pilih dari dropdown, atau tulis angka 1-$jml, atau sebagian nama (mis. snack).", 0],
    ['4. Harga dan Stok: angka saja, harus lebih dari 0.', 0],
    ['5. Jika kode (atau nama + rak) sudah ada, stok ditambahkan dan harga diperbarui.', 0],
    ['6. Jika ada satu baris salah, seluruh impor dibatalkan.', 0],
    ["7. Daftar rak di sheet 'Rak' diambil dari aplikasi pada " . date('d/m/Y H:i') . ". Jika ada rak baru, unduh ulang template ini.", 0],
];
$r2 = '';
foreach ($baris as $i => [$teks, $gaya]) {
    $no = $i + 1;
    $r2 .= '<row r="' . $no . '">' . ($teks === '' ? '' : sel('A' . $no, $teks, $gaya)) . '</row>';
}
$sheet2 = lembar('<sheetViews><sheetView workbookViewId="0"/></sheetViews>', kolom(1, 100), $r2);

/* ---------- Sheet 3: Rak ---------- */
$r3 = '<row r="1">' . sel('A1', 'Nama Rak (pilihan untuk kolom Rak)', 5) . sel('B1', 'Prefix Kode', 5) . '</row>';
$no = 2;
foreach ($rak as $nama => $pf) {
    $r3 .= '<row r="' . $no . '">' . sel('A' . $no, $nama) . sel('B' . $no, $pf . '001, ' . $pf . '002, ...') . '</row>';
    $no++;
}
$sheet3 = lembar('<sheetViews><sheetView workbookViewId="0"/></sheetViews>', kolom(1, 40) . kolom(2, 22), $r3);

/* ---------- Susun & kirim file ---------- */
$zip = zip_buat([
    '[Content_Types].xml'        => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
    '_rels/.rels'                => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
    'xl/workbook.xml'            => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Barang" sheetId="1" r:id="rId1"/><sheet name="Petunjuk" sheetId="2" r:id="rId2"/><sheet name="Rak" sheetId="3" r:id="rId3"/></sheets></workbook>',
    'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/><Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
    'xl/styles.xml'              => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF2B4C4F"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center"/></xf><xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="1" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
    'xl/worksheets/sheet1.xml'   => $sheet1,
    'xl/worksheets/sheet2.xml'   => $sheet2,
    'xl/worksheets/sheet3.xml'   => $sheet3,
]);

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="template_import_barang.xlsx"');
header('Content-Length: ' . strlen($zip));
header('Cache-Control: no-store');
echo $zip;
exit;
