<?php
// ============================================================
// laporan_export.php
// Handler export Excel & PDF untuk halaman Laporan Transaksi.
// Harus di-require SETELAH laporan_queries.php.
// Kalau tidak ada ?export=... di URL, file ini tidak melakukan
// apa-apa (return) dan halaman lanjut render normal.
//
// PDF di-generate LANGSUNG oleh server pakai Dompdf (bukan lewat
// "Print > Save as PDF" browser), supaya hasilnya konsisten di
// semua browser/OS dan tidak pernah blank.
//
// Untuk menjaga performa & memory di shared hosting, PDF dibatasi
// maksimal PDF_MAX_ROWS baris. Kalau lebih, arahkan ke Export Excel.
// ============================================================

define('PDF_MAX_ROWS', 500);

if (!isset($_GET['export'])) {
    return;
}

// Ambil semua data detail (tanpa LIMIT) khusus untuk export/print —
// hanya dijalankan kalau tabel detail memang mau disertakan ($include_detail)
if ($include_detail) {
    $stmt_export = $conn->prepare("SELECT * FROM transaksi WHERE $where ORDER BY $sort_column $sort_dir, id DESC");
    $stmt_export->bind_param($types, ...$params);
    $stmt_export->execute();
    $result = $stmt_export->get_result();
}

// Siapkan logo sebagai base64 data URI — dipakai untuk kop surat Excel & PDF.
// Base64 dipilih supaya tidak bergantung path relatif yang bisa beda-beda
// antara lokal & hosting.
$logo_path = __DIR__ . '/logo.png';
$logo_data_uri = '';
if (file_exists($logo_path)) {
    $logo_data_uri = 'data:image/png;base64,' . base64_encode(file_get_contents($logo_path));
}

// ===== EXPORT EXCEL =====
if ($_GET['export'] === 'excel') {
    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment;filename="Laporan_Transaksi_' . date('Ymd_His') . '.xls"');
    header('Cache-Control: max-age=0');

    echo '<html xmlns:x="urn:schemas-microsoft-com:office:excel">';
    echo '<head><meta charset="UTF-8"><style>table { border-collapse: collapse; } th, td { border: 1px solid black; padding: 8px; }</style></head>';
    echo '<body>';

    // ----- Kop Surat -----
    echo '<table style="border:none; margin: 0 auto;"><tr>';
    if ($logo_data_uri) {
        echo '<td style="border:none; padding:0 14px 0 0; vertical-align:middle;"><img src="' . $logo_data_uri . '" style="width:70px; height:auto;"></td>';
    }
    echo '<td style="border:none; padding:0; vertical-align:middle; text-align:center;">';
    echo '<div style="font-size:16px; font-weight:bold; color:#1B2A3A;">PT AMPUH LESTARI ENVIRO NUSANTARA</div>';
    echo '<div style="font-size:11px; color:#333;">Jl. Dr. Moch Hatta 249 Sukagalih, Kel. Sukamanah, Kec. Cipedes, Kota Tasikmalaya, Jawa Barat</div>';
    echo '<div style="font-size:11px; color:#333;">Telp: +62 82-129-957-574 | +62 82-274-908-441</div>';
    echo '<div style="font-size:11px; color:#333;">Email: ampuhlestarienvironusantara@gmail.com</div>';
    echo '</td></tr></table>';
    echo '<div style="border-bottom:2px solid #1B2A3A; margin:8px 0 16px;"></div>';

    echo '<h2>Laporan Transaksi</h2>';
    echo '<p>Periode: ' . date('d/m/Y', strtotime($date_from)) . ' - ' . date('d/m/Y', strtotime($date_to)) . '</p>';

    // ----- Tabel Rekap (satu tabel per grouping yang dicentang) -----
    foreach ($rekap_data as $rd) {
        echo '<h3>Rekap Per ' . htmlspecialchars($rd['label']) . '</h3>';
        echo '<table border="1">';
        echo '<thead><tr style="background-color: #1B2A3A; color: white; font-weight: bold;">';
        echo '<th>No</th><th>' . htmlspecialchars($rd['label']) . '</th><th>Jml Transaksi</th><th>Total Berat (kg)</th><th>Total Beli (Rp)</th><th>Total Jual (Rp)</th><th>Total Bongkar (Rp)</th><th>Total Laba (Rp)</th>';
        echo '</tr></thead><tbody>';
        $no_rekap = 1;
        foreach ($rd['rows_all'] as $row_rekap) {
            echo '<tr>';
            echo '<td>' . $no_rekap . '</td>';
            echo '<td>' . htmlspecialchars(format_group_label($row_rekap['group_key'], $rd['key'])) . '</td>';
            echo '<td align="right">' . number_format($row_rekap['jumlah_transaksi'] ?? 0) . '</td>';
            echo '<td align="right">' . number_format($row_rekap['total_berat'] ?? 0, 0) . '</td>';
            echo '<td align="right">' . number_format($row_rekap['total_beli'] ?? 0, 0) . '</td>';
            echo '<td align="right">' . number_format($row_rekap['total_jual'] ?? 0, 0) . '</td>';
            echo '<td align="right">' . number_format($row_rekap['total_bongkar'] ?? 0, 0) . '</td>';
            echo '<td align="right">' . number_format($row_rekap['total_laba'] ?? 0, 0) . '</td>';
            echo '</tr>';
            $no_rekap++;
        }
        echo '</tbody></table><br><br>';
    }

    // ----- Tabel Detail Transaksi -----
    if ($include_detail):
    echo '<h3>Detail Transaksi</h3>';
    echo '<table border="1">';
    echo '<thead><tr style="background-color: #1B2A3A; color: white; font-weight: bold;">';
    echo '<th>No</th><th>No. Transaksi</th><th>Tanggal</th><th>Nama</th><th>Jenis</th><th>Berat (kg)</th><th>Beli (Rp)</th><th>Jual (Rp)</th><th>Bongkar (Rp)</th><th>Laba (Rp)</th>';
    echo '</tr></thead><tbody>';
    $no = 1;
    while ($row = $result->fetch_assoc()) {
        echo '<tr>';
        echo '<td>' . $no . '</td>';
        echo '<td>' . ($row['nomor_transaksi'] ?? '-') . '</td>';
        echo '<td>' . date('d/m/Y', strtotime($row['tanggal'])) . '</td>';
        echo '<td>' . htmlspecialchars($row['nama']) . '</td>';
        echo '<td>' . htmlspecialchars($row['jenis']) . '</td>';
        echo '<td align="right">' . number_format($row['berat'] ?? 0, 2) . '</td>';
        echo '<td align="right">' . number_format($row['beli'] ?? 0, 0) . '</td>';
        echo '<td align="right">' . number_format($row['jual'] ?? 0, 0) . '</td>';
        echo '<td align="right">' . number_format($row['bongkar'] ?? 0, 0) . '</td>';
        echo '<td align="right">' . number_format($row['laba'] ?? 0, 0) . '</td>';
        echo '</tr>';
        $no++;
    }
    echo '<tr style="background-color: #f0f0f0; font-weight: bold;">';
    echo '<td colspan="6" align="right">TOTAL:</td>';
    echo '<td align="right">' . number_format($stats['total_beli'] ?? 0, 0) . '</td>';
    echo '<td align="right">' . number_format($stats['total_jual'] ?? 0, 0) . '</td>';
    echo '<td align="right">' . number_format($stats['total_bongkar'] ?? 0, 0) . '</td>';
    echo '<td align="right">' . number_format($stats['total_laba'] ?? 0, 0) . '</td>';
    echo '</tr>';
    echo '</tbody></table>';
    endif;
    echo '</body></html>';
    exit;
}

// ===== EXPORT PDF (Dompdf — generate PDF asli di server) =====
if ($_GET['export'] === 'pdf') {

    // ----- Guard: batasi jumlah baris supaya aman di shared hosting -----
    // $total_rows sudah dihitung di laporan_queries.php (COUNT query, ringan)
    // Guard ini cuma relevan kalau tabel detail memang mau disertakan; kalau
    // include_detail dimatikan, PDF cuma berisi rekap (jauh lebih ringan).
    if ($include_detail && $total_rows > PDF_MAX_ROWS) {
        http_response_code(400);
        $export_url = '?date_from=' . urlencode($date_from) . '&date_to=' . urlencode($date_to) . '&search=' . urlencode($search) . $group_by_qs . '&export=excel';
        $back_url = '?date_from=' . urlencode($date_from) . '&date_to=' . urlencode($date_to) . '&search=' . urlencode($search) . $group_by_qs;
        die(
            '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">' .
            '<title>Data Terlalu Banyak untuk PDF</title>' .
            '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">' .
            '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">' .
            '<style>body{font-family:"Segoe UI",sans-serif;background:#F6F7F8;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;}
            .box{background:#fff;border:1px solid #E1E5E9;border-radius:12px;padding:40px;max-width:480px;text-align:center;box-shadow:0 1px 3px rgba(27,42,58,0.06);}
            .box i{font-size:2.5rem;color:#92650F;margin-bottom:16px;}
            .box h4{color:#1B2A3A;margin-bottom:10px;}
            .box p{color:#6B7684;font-size:0.92rem;margin-bottom:24px;}
            .btn{padding:10px 22px;border-radius:6px;font-weight:600;text-decoration:none;font-size:0.9rem;margin:0 4px;display:inline-block;}
            .btn-excel{background:#EEF1E3;color:#55622F;}
            .btn-back{background:#F6F7F8;color:#3D4A57;border:1px solid #E1E5E9;}
            </style></head><body>' .
            '<div class="box">' .
            '<i class="bi bi-exclamation-triangle-fill"></i>' .
            '<h4>Data Terlalu Banyak untuk PDF</h4>' .
            '<p>Periode yang dipilih memiliki <strong>' . number_format($total_rows) . ' baris transaksi</strong>, melebihi batas ' . number_format(PDF_MAX_ROWS) . ' baris untuk cetak PDF. ' .
            'Gunakan <strong>Export Excel</strong> untuk data sebanyak ini, atau persempit rentang tanggalnya.</p>' .
            '<a href="' . $export_url . '" class="btn btn-excel"><i class="bi bi-file-earmark-excel"></i> Export Excel</a>' .
            '<a href="' . $back_url . '" class="btn btn-back">Kembali</a>' .
            '</div></body></html>'
        );
    }

    $autoload_path = __DIR__ . '/vendor/autoload.php';

    if (!file_exists($autoload_path)) {
        http_response_code(500);
        die(
            '<div style="font-family: sans-serif; max-width: 600px; margin: 60px auto; padding: 24px; border: 1px solid #e1e5e9; border-radius: 10px;">' .
            '<h3 style="color:#A23B32;">Dompdf belum terinstall</h3>' .
            '<p>Jalankan perintah berikut di folder project Anda melalui Terminal:</p>' .
            '<pre style="background:#f6f7f8; padding:12px; border-radius:6px;">composer require dompdf/dompdf</pre>' .
            '<p>Setelah selesai, refresh halaman ini kembali.</p>' .
            '</div>'
        );
    }

    require_once $autoload_path;

    // PDF dengan banyak baris butuh waktu & memori lebih — naikkan batasnya
    // (di beberapa shared hosting, nilai ini bisa saja dikunci oleh php.ini mereka)
    ini_set('memory_limit', '256M');
    set_time_limit(120);

    // Susun HTML nota ke dalam variabel (bukan langsung di-echo ke browser)
    ob_start();
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            body { font-family: Helvetica, Arial, sans-serif; font-size: 10px; color: #222; }
            .kop-surat { border-collapse: collapse; margin: 0 auto; }
            .kop-surat td { border: none; padding: 0; vertical-align: middle; }
            .kop-logo { width: 85px; padding-right: 14px; }
            .kop-logo img { width: 75px; height: auto; }
            .kop-info { text-align: center; }
            .kop-info .company-name { font-size: 15px; font-weight: bold; color: #1B2A3A; margin-bottom: 3px; }
            .kop-info .company-detail { font-size: 9.5px; color: #333; line-height: 1.5; }
            .kop-line { border-bottom: 2px solid #1B2A3A; margin: 8px 0 16px; }
            .header h2 { margin: 0 0 16px; color: #333; font-size: 15px; text-align: center; }
            .info { text-align: center; margin-bottom: 16px; color: #555; font-size: 10px; }
            table.data-table { width: 100%; border-collapse: collapse; margin-top: 14px; }
            th, td { border: 1px solid #ccc; padding: 6px 8px; text-align: left; }
            th { background-color: #1B2A3A; color: white; font-weight: bold; font-size: 9.5px; }
            .text-right { text-align: right; }
            .text-center { text-align: center; }
            .total-row { background-color: #f0f0f0; font-weight: bold; }
            .footer { margin-top: 24px; text-align: center; color: #777; font-size: 9px; }
            h3 { font-size: 12px; margin-top: 20px; margin-bottom: 6px; color: #1B2A3A; }
            /* Cegah baris tabel terpotong di tengah saat pindah halaman */
            tr { page-break-inside: avoid; }
            thead { display: table-header-group; }
        </style>
    </head>
    <body>
        <!-- Kop Surat -->
        <table class="kop-surat">
            <tr>
                <?php if ($logo_data_uri): ?>
                <td class="kop-logo">
                    <img src="<?= $logo_data_uri ?>" alt="Logo">
                </td>
                <?php endif; ?>
                <td class="kop-info">
                    <div class="company-name">PT AMPUH LESTARI ENVIRO NUSANTARA</div>
                    <div class="company-detail">
                        Jl. Dr. Moch Hatta 249 Sukagalih, Kel. Sukamanah, Kec. Cipedes, Kota Tasikmalaya, Jawa Barat<br>
                        Telp: +62 82-129-957-574 | +62 82-274-908-441<br>
                        Email: ampuhlestarienvironusantara@gmail.com
                    </div>
                </td>
            </tr>
        </table>
        <div class="kop-line"></div>

        <div class="header">
            <h2>NOTA TRANSAKSI</h2>
        </div>

        <div class="info">
            <strong>Periode:</strong> <?= date('d/m/Y', strtotime($date_from)) ?> - <?= date('d/m/Y', strtotime($date_to)) ?><br>
            <?php if (!empty($rekap_data)): ?>
            <strong>Dikelompokkan per:</strong> <?= htmlspecialchars(implode(', ', array_column($rekap_data, 'label'))) ?><br>
            <?php endif; ?>
            <strong>Tanggal Cetak:</strong> <?= date('d/m/Y H:i:s') ?>
        </div>

        <?php foreach ($rekap_data as $rd): ?>
        <h3>Rekap Per <?= htmlspecialchars($rd['label']) ?></h3>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 5%;">No</th>
                    <th><?= htmlspecialchars($rd['label']) ?></th>
                    <th class="text-right">Jml Transaksi</th>
                    <th class="text-right">Total Berat (kg)</th>
                    <th class="text-right">Total Beli (Rp)</th>
                    <th class="text-right">Total Jual (Rp)</th>
                    <th class="text-right">Total Bongkar (Rp)</th>
                    <th class="text-right">Total Laba (Rp)</th>
                </tr>
            </thead>
            <tbody>
                <?php $no_rekap = 1; foreach ($rd['rows_all'] as $row_rekap): ?>
                <tr>
                    <td><?= $no_rekap ?></td>
                    <td><?= htmlspecialchars(format_group_label($row_rekap['group_key'], $rd['key'])) ?></td>
                    <td class="text-right"><?= number_format($row_rekap['jumlah_transaksi'] ?? 0) ?></td>
                    <td class="text-right"><?= number_format($row_rekap['total_berat'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($row_rekap['total_beli'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($row_rekap['total_jual'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($row_rekap['total_bongkar'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($row_rekap['total_laba'] ?? 0, 0) ?></td>
                </tr>
                <?php $no_rekap++; endforeach; ?>
            </tbody>
        </table>
        <?php endforeach; ?>

        <?php if ($include_detail): ?>
        <h3>Detail Transaksi</h3>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 4%;" class="text-center">No</th>
                    <th style="width: 8%;" class="text-center">No. Trx</th>
                    <th style="width: 10%;" class="text-center">Tanggal</th>
                    <th style="width: 16%;">Nama</th>
                    <th style="width: 12%;">Jenis</th>
                    <th style="width: 8%;" class="text-right">Berat (kg)</th>
                    <th style="width: 12%;" class="text-right">Beli (Rp)</th>
                    <th style="width: 12%;" class="text-right">Jual (Rp)</th>
                    <th style="width: 12%;" class="text-right">Laba (Rp)</th>
                </tr>
            </thead>
            <tbody>
                <?php $no = 1; $has_data = false; while ($row = $result->fetch_assoc()): $has_data = true; ?>
                <tr>
                    <td class="text-center"><?= $no ?></td>
                    <td class="text-center">#<?= $row['nomor_transaksi'] ?? '-' ?></td>
                    <td class="text-center"><?= date('d/m/Y', strtotime($row['tanggal'])) ?></td>
                    <td><?= htmlspecialchars($row['nama']) ?></td>
                    <td><?= htmlspecialchars($row['jenis']) ?></td>
                    <td class="text-right"><?= number_format($row['berat'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($row['beli'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($row['jual'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($row['laba'] ?? 0, 0) ?></td>
                </tr>
                <?php $no++; endwhile; ?>

                <?php if (!$has_data): ?>
                <tr>
                    <td colspan="9" class="text-center" style="padding: 16px; color: #999;">Tidak ada transaksi pada periode ini</td>
                </tr>
                <?php endif; ?>

                <tr class="total-row">
                    <td colspan="5" class="text-right"><strong>TOTAL:</strong></td>
                    <td class="text-right"><?= number_format($stats['total_berat'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($stats['total_beli'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($stats['total_jual'] ?? 0, 0) ?></td>
                    <td class="text-right"><?= number_format($stats['total_laba'] ?? 0, 0) ?></td>
                </tr>
            </tbody>
        </table>
        <?php endif; ?>

        <div class="footer">
            <p>Terima kasih atas kepercayaan Anda</p>
            <p>PT AMPUH LESTARI ENVIRO NUSANTARA</p>
        </div>
    </body>
    </html>
    <?php
    $html = ob_get_clean();

    // ----- Generate PDF beneran pakai Dompdf, dibungkus try/catch -----
    // Tanpa try/catch, kalau Dompdf gagal (misal: font cache tidak writable,
    // memory limit kepotong oleh hosting) di server dengan display_errors=0
    // (kondisi production), hasilnya cuma halaman KOSONG tanpa pesan apapun.
    // Error tetap dicatat ke error_log supaya bisa ditelusuri, tapi user
    // dikasih tahu dengan jelas + tombol alternatif (Excel).
    try {
        $dompdf = new \Dompdf\Dompdf();
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->loadHtml($html);
        $dompdf->render();

        $filename = 'Nota_Transaksi_' . date('Ymd_His') . '.pdf';

        // "Attachment" => false supaya PDF langsung tampil di tab browser (bukan otomatis download)
        $dompdf->stream($filename, ["Attachment" => false]);
        exit;

    } catch (\Throwable $e) {
        // Catat detail error ke error_log (sudah diarahkan ke error.log lewat config.php)
        error_log("Dompdf render error (laporan_export.php): " . $e->getMessage());

        http_response_code(500);
        $export_url = '?date_from=' . urlencode($date_from) . '&date_to=' . urlencode($date_to) . '&search=' . urlencode($search) . $group_by_qs . '&export=excel';
        $back_url = '?date_from=' . urlencode($date_from) . '&date_to=' . urlencode($date_to) . '&search=' . urlencode($search) . $group_by_qs;

        die(
            '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">' .
            '<title>Gagal Membuat PDF</title>' .
            '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">' .
            '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">' .
            '<style>body{font-family:"Segoe UI",sans-serif;background:#F6F7F8;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;}
            .box{background:#fff;border:1px solid #E1E5E9;border-radius:12px;padding:40px;max-width:480px;text-align:center;box-shadow:0 1px 3px rgba(27,42,58,0.06);}
            .box i{font-size:2.5rem;color:#A23B32;margin-bottom:16px;}
            .box h4{color:#1B2A3A;margin-bottom:10px;}
            .box p{color:#6B7684;font-size:0.92rem;margin-bottom:24px;}
            .btn{padding:10px 22px;border-radius:6px;font-weight:600;text-decoration:none;font-size:0.9rem;margin:0 4px;display:inline-block;}
            .btn-excel{background:#EEF1E3;color:#55622F;}
            .btn-back{background:#F6F7F8;color:#3D4A57;border:1px solid #E1E5E9;}
            </style></head><body>' .
            '<div class="box">' .
            '<i class="bi bi-file-earmark-excel-fill"></i>' .
            '<h4>Gagal Membuat PDF</h4>' .
            '<p>Terjadi kesalahan saat membuat PDF di server. Silakan coba lagi, atau gunakan <strong>Export Excel</strong> sebagai alternatif. Detail error sudah dicatat untuk ditelusuri administrator.</p>' .
            '<a href="' . $export_url . '" class="btn btn-excel"><i class="bi bi-file-earmark-excel"></i> Export Excel</a>' .
            '<a href="' . $back_url . '" class="btn btn-back">Kembali</a>' .
            '</div></body></html>'
        );
    }
}