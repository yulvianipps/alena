<?php
require_once 'config.php';
session_start();
checkSessionTimeout();

// Cek login
if (!isset($_SESSION['loggedin'])) {
    redirect('login.php');
}

$csrf_token = generateCSRFToken();

require_once 'laporan_queries.php'; // semua logic query, filter, pagination, rekap
require_once 'laporan_export.php';  // langsung exit kalau ada ?export=excel / ?export=pdf

// Query string dasar (date_from, date_to, search, group_by[]) yang sudah di-urlencode,
// dipakai berulang di semua link/form supaya aman dari XSS dan tidak salah parsing
// kalau ada karakter spesial (&, ", <, dll) di dalamnya.
$qs_date_from = urlencode($date_from);
$qs_date_to = urlencode($date_to);
$qs_search = urlencode($search);
$include_detail_qs = $include_detail ? '&include_detail=1' : '';
$base_query = "date_from=$qs_date_from&date_to=$qs_date_to&search=$qs_search" . $group_by_qs . $include_detail_qs;

// Query string dasar untuk link sortir kolom — ikut per_page & rekap_per_page,
// TAPI sengaja tidak bawa "page" supaya tiap ganti sortir otomatis balik ke halaman 1.
$sort_query = "$base_query&per_page=$per_page&rekap_per_page=$rekap_per_page";

// Cetak link header kolom yang bisa diklik untuk sortir, lengkap ikon panah arah sortir aktif
function sort_link($column, $label, $sort_by, $sort_dir, $sort_query) {
    $new_dir = ($sort_by === $column && $sort_dir === 'ASC') ? 'desc' : 'asc';
    if ($sort_by === $column) {
        $icon = $sort_dir === 'ASC' ? '<i class="bi bi-caret-up-fill"></i>' : '<i class="bi bi-caret-down-fill"></i>';
    } else {
        $icon = '<i class="bi bi-caret-down" style="opacity:0.35;"></i>';
    }
    return '<a href="?' . $sort_query . '&sort_by=' . urlencode($column) . '&sort_dir=' . $new_dir . '" class="text-white text-decoration-none">' . htmlspecialchars($label) . ' ' . $icon . '</a>';
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="logo.png">
    <title>Laporan Transaksi - Sistem Transaksi ALENA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="style-v2.css">
    <style>
        .container-main { padding: 20px; }
        .stats-summary { display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap; }
        .stat-box { background: #f8f9fa; border-left: 5px solid #667eea; padding: 15px 20px; flex: 1; min-width: 150px; border-radius: 5px; }
        .stat-label { font-size: 14px; color: #666; }
        .stat-value { font-size: 22px; font-weight: bold; margin-top: 5px; }
        .filter-section { background: #f1f1f1; padding: 15px 20px; border-radius: 5px; margin-bottom: 20px; }
        .quick-filter { margin-bottom: 15px; }
        .quick-filter-btn { margin-right: 10px; padding: 8px 15px; border-radius: 20px; border: 1px solid #667eea; color: #667eea; text-decoration: none; font-size: 14px; }
        .quick-filter-btn.active, .quick-filter-btn:hover { background: #667eea; color: white; }
        .btn-export { margin-left: 10px; }
        .btn-excel { background-color: #28a745; color: white; }
        .btn-pdf { background-color: #dc3545; color: white; }
        .table thead th { background-color: #667eea; color: white; }
        .badge-laba { background-color: #38ef7d; color: white; padding: 5px 10px; border-radius: 5px; }
        .badge-rugi { background-color: #ff6b6b; color: white; padding: 5px 10px; border-radius: 5px; }
        .empty-state { text-align: center; padding: 40px 0 }
    </style>
</head>

<!-- Modal Konfirmasi Logout -->
<div class="modal fade" id="logoutModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 15px; border: none; overflow: hidden;">
            <div class="modal-body text-center p-4">
                <div style="width: 70px; height: 70px; border-radius: 50%; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                    <i class="bi bi-box-arrow-right" style="font-size: 2rem; color: white;"></i>
                </div>
                <h5 class="mb-2">Apakah Anda ingin logout?</h5>
                <p class="text-muted mb-4">Anda akan keluar dari Sistem Transaksi ALENA.</p>
                <div class="d-flex gap-2 justify-content-center">
                    <button type="button" class="btn btn-cancel px-4" data-bs-dismiss="modal">
                        Batal
                    </button>
                    <a href="logout.php" class="btn btn-submit px-4">
                        Ya, Logout
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal Konfirmasi Hapus Transaksi -->
<div class="modal fade" id="deleteTransaksiModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 15px; border: none; overflow: hidden;">
            <div class="modal-body text-center p-4">
                <div style="width: 70px; height: 70px; border-radius: 50%; background: linear-gradient(135deg, #f5576c 0%, #f093fb 100%); display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                    <i class="bi bi-trash-fill" style="font-size: 2rem; color: white;"></i>
                </div>
                <h5 class="mb-2">Hapus Transaksi?</h5>
                <p class="text-muted mb-4">Yakin ingin menghapus transaksi milik <strong id="deleteTransaksiName">ini</strong>? Tindakan ini tidak bisa dibatalkan.</p>
                <div class="d-flex gap-2 justify-content-center">
                    <button type="button" class="btn btn-cancel px-4" data-bs-dismiss="modal">
                        Batal
                    </button>
                    <button type="button" class="btn btn-submit px-4" style="background: var(--danger);" id="confirmDeleteTransaksiBtn">
                        Ya, Hapus
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<body>
    <!-- Navbar -->
    <nav class="navbar navbar-expand-lg navbar-dark">
        <div class="container-fluid">
            <a class="navbar-brand d-flex align-items-center gap-2" href="#">
                <span class="navbar-logo">
                    <img src="logo.png" alt="Logo ALENA">
                </span>
                <span class="navbar-brand-text">Sistem Transaksi ALENA</span>
            </a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item"><a class="nav-link" href="dashboard.php"><i class="bi bi-speedometer2"></i> Dashboard</a></li>
                    <li class="nav-item"><a class="nav-link active" href="laporan_transaksi.php"><i class="bi bi-file-text"></i> Laporan</a></li>
                    <li class="nav-item"><a class="nav-link" href="index.php"><i class="bi bi-plus-circle"></i> Input Transaksi</a></li>
                    <li class="nav-item"><a class="nav-link" href="crud_harga_referensi.php"><i class="bi bi-tag"></i> Harga Referensi</a></li>
                    <li class="nav-item"><a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#logoutModal"><i class="bi bi-box-arrow-right"></i> Logout</a></li>                </ul>
            </div>
        </div>
    </nav>

    <div class="container-main">
        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="dashboard.php"><i class="bi bi-house"></i> Dashboard</a></li>
                <li class="breadcrumb-item active">Laporan Transaksi</li>
            </ol>
        </nav>

        <!-- Page Header -->
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap">
            <div>
                <h2><i class="bi bi-file-text"></i> Laporan Transaksi</h2>
                <p class="text-muted mb-0">Periode: <?= htmlspecialchars(date('d/m/Y', strtotime($date_from))) ?> - <?= htmlspecialchars(date('d/m/Y', strtotime($date_to))) ?></p>
            </div>
            <div class="d-flex gap-2">
                <a href="?<?= $sort_query ?>&export=excel" class="btn btn-excel btn-export">
                    <i class="bi bi-file-earmark-excel"></i> Export Excel
                </a>
                <a href="?<?= $sort_query ?>&export=pdf" class="btn btn-pdf btn-export" target="_blank" id="btnExportPdf">
                    <i class="bi bi-file-earmark-pdf"></i> Print Nota
                </a>
            </div>
        </div>

        <!-- Stats Summary -->
        <div class="stats-summary">
            <div class="stat-box">
                <div class="stat-label"><i class="bi bi-receipt"></i> Total Transaksi</div>
                <div class="stat-value"><?= number_format($stats['total_transaksi'] ?? 0) ?></div>
            </div>
            <div class="stat-box">
                <div class="stat-label"><i class="bi bi-speedometer"></i> Total Berat</div>
                <div class="stat-value"><?= number_format($stats['total_berat'] ?? 0) ?> kg</div>
            </div>
            <div class="stat-box">
                <div class="stat-label"><i class="bi bi-cash-stack"></i> Total Jual</div>
                <div class="stat-value"><?= formatRupiah($stats['total_jual'] ?? 0) ?></div>
            </div>
            <div class="stat-box">
                <div class="stat-label"><i class="bi bi-wallet2"></i> Total Beli</div>
                <div class="stat-value"><?= formatRupiah(($stats['total_beli'] ?? 0) + ($stats['total_bongkar'] ?? 0)) ?></div>
            </div>
            <?php
                $total_laba_value = $stats['total_laba'] ?? 0;
                $laba_color = $total_laba_value >= 0 ? '#38ef7d' : '#ff6b6b';
                $laba_icon = $total_laba_value >= 0 ? 'bi-graph-up-arrow' : 'bi-graph-down-arrow';
            ?>
            <div class="stat-box" style="border-left-color: <?= $laba_color ?>;">
                <div class="stat-label"><i class="bi <?= $laba_icon ?>"></i> Total Laba</div>
                <div class="stat-value" style="color: <?= $laba_color ?>;"><?= formatRupiah($total_laba_value) ?></div>
            </div>
        </div>

        <!-- Filter Section -->
        <div class="filter-section">
            <h6 class="mb-3"><i class="bi bi-funnel"></i> Filter & Pencarian</h6>

            <!-- Quick Filters -->
            <?php
                // Bagian query string yang harus ikut terbawa di semua quick filter,
                // supaya search/per_page/rekap_per_page/include_detail tidak ke-reset saat filter tanggal diganti.
                $quick_filter_carry = '&search=' . urlencode($search) . '&per_page=' . $per_page . '&rekap_per_page=' . $rekap_per_page . $include_detail_qs;
            ?>
            <div class="quick-filter">
                <a href="?date_from=<?= date('Y-m-d') ?>&date_to=<?= date('Y-m-d') ?><?= $group_by_qs ?><?= $quick_filter_carry ?>"
                   class="quick-filter-btn <?= $active_filter == 'today' ? 'active' : '' ?>">
                    <i class="bi bi-calendar-day"></i> Hari Ini
                </a>
                <a href="?date_from=<?= date('Y-m-d', strtotime('monday this week')) ?>&date_to=<?= date('Y-m-d', strtotime('sunday this week')) ?><?= $group_by_qs ?><?= $quick_filter_carry ?>"
                   class="quick-filter-btn <?= $active_filter == 'week' ? 'active' : '' ?>">
                    <i class="bi bi-calendar-week"></i> Minggu Ini
                </a>
                <a href="?date_from=<?= date('Y-m-01') ?>&date_to=<?= date('Y-m-t') ?><?= $group_by_qs ?><?= $quick_filter_carry ?>"
                   class="quick-filter-btn <?= $active_filter == 'month' ? 'active' : '' ?>">
                    <i class="bi bi-calendar-month"></i> Bulan Ini
                </a>
                <a href="?date_from=<?= date('Y-01-01') ?>&date_to=<?= date('Y-12-31') ?><?= $group_by_qs ?><?= $quick_filter_carry ?>"
                   class="quick-filter-btn <?= $active_filter == 'year' ? 'active' : '' ?>">
                    <i class="bi bi-calendar4"></i> Tahun Ini
                </a>
            </div>

            <!-- Custom Filter Form -->
            <form method="GET" action="" class="row g-3" id="filterForm">
                <div class="col-md-3">
                    <label class="form-label">Dari Tanggal</label>
                    <input type="date" class="form-control" name="date_from" value="<?= htmlspecialchars($date_from) ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label">Sampai Tanggal</label>
                    <input type="date" class="form-control" name="date_to" value="<?= htmlspecialchars($date_to) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">Pencarian</label>
                    <input type="text" class="form-control" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Cari nama atau jenis...">
                </div>
                <div class="col-md-2 d-flex gap-1">
                    <div class="w-100">
                        <label class="form-label d-none d-md-block">&nbsp;</label>
                        <button type="submit" class="btn btn-primary w-100" title="Terapkan filter">
                            <i class="bi bi-search"></i> Terapkan
                        </button>
                    </div>
                </div>

                <div class="col-12">
                    <label class="form-label mb-2">Yang Ditampilkan Saat Print/Export</label>
                    <div class="d-flex flex-wrap gap-4">
                        <?php foreach ($group_options as $key => $opt): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="group_by[]"
                                       value="<?= htmlspecialchars($key) ?>" id="grp_<?= htmlspecialchars($key) ?>"
                                       <?= in_array($key, $selected_groups) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="grp_<?= htmlspecialchars($key) ?>">
                                    Rekap per <?= htmlspecialchars($opt['label']) ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="include_detail"
                                   value="1" id="grp_detail"
                                   <?= $include_detail ? 'checked' : '' ?>>
                            <label class="form-check-label" for="grp_detail">
                                Data Transaksi (Detail)
                            </label>
                        </div>
                    </div>
                    <small class="text-muted d-block mt-1">Centang yang mau ikut di-print/export. Kosongkan grouping kalau cuma butuh Data Transaksi polos, atau sebaliknya.</small>
                </div>

                <?php
                    // Tombol Reset cuma ditampilkan kalau ada filter yang aktif diubah dari default
                    // (bulan ini, tanpa pencarian, kelompok default), biar tidak mengganggu tampilan
                    // kalau memang belum ada yang difilter.
                    $is_default_view = ($date_from === date('Y-m-01')) && ($date_to === date('Y-m-d'))
                        && empty($search) && ($selected_groups === ['jenis']) && $include_detail;
                ?>
                <?php if (!$is_default_view): ?>
                <div class="col-12">
                    <a href="laporan_transaksi.php" class="btn btn-cancel btn-sm">
                        <i class="bi bi-arrow-counterclockwise"></i> Reset Filter
                    </a>
                </div>
                <?php endif; ?>
            </form>
        </div>

        <!-- Rekap Sesuai Pengelompokan yang Dicentang (bisa lebih dari satu) -->
        <?php foreach ($rekap_data as $rd): ?>
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center flex-wrap">
                    <h5 class="mb-0"><i class="bi bi-pie-chart-fill"></i> Rekap Per <?= htmlspecialchars($rd['label']) ?> (<?= $rd['total_rows'] ?>)</h5>
                    <form method="GET" action="" class="d-flex align-items-center gap-2 mt-2 mt-md-0" id="rekapPerPageForm_<?= $rd['key'] ?>">
                        <input type="hidden" name="date_from" value="<?= htmlspecialchars($date_from) ?>">
                        <input type="hidden" name="date_to" value="<?= htmlspecialchars($date_to) ?>">
                        <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">
                        <?php foreach ($selected_groups as $g): ?>
                            <input type="hidden" name="group_by[]" value="<?= htmlspecialchars($g) ?>">
                        <?php endforeach; ?>
                        <?php if ($include_detail): ?>
                        <input type="hidden" name="include_detail" value="1">
                        <?php endif; ?>
                        <input type="hidden" name="per_page" value="<?= $per_page ?>">
                        <label class="mb-0 text-white small">Tampilkan:</label>
                        <select name="rekap_per_page" class="form-select form-select-sm" style="width:auto;" onchange="document.getElementById('rekapPerPageForm_<?= $rd['key'] ?>').submit()">
                            <?php foreach ($rekap_allowed_per_page as $opt): ?>
                                <option value="<?= $opt ?>" <?= $rekap_per_page == $opt ? 'selected' : '' ?>><?= $opt ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th style="width: 50px;">No</th>
                                <th><?= htmlspecialchars($rd['label']) ?></th>
                                <th class="text-end">Jml Transaksi</th>
                                <th class="text-end">Total Berat (kg)</th>
                                <th class="text-end">Total Beli (Rp)</th>
                                <th class="text-end">Total Jual (Rp)</th>
                                <th class="text-end">Total Bongkar (Rp)</th>
                                <th class="text-end">Total Laba (Rp)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($rd['rows_page'])): ?>
                                <?php $no_rekap = $rd['offset'] + 1; foreach ($rd['rows_page'] as $row_rekap): ?>
                                    <tr>
                                        <td><?= $no_rekap ?></td>
                                        <td><strong><?= htmlspecialchars(format_group_label($row_rekap['group_key'], $rd['key'])) ?></strong></td>
                                        <td class="text-end"><?= number_format($row_rekap['jumlah_transaksi'] ?? 0) ?></td>
                                        <td class="text-end"><?= number_format($row_rekap['total_berat'] ?? 0, 0) ?></td>
                                        <td class="text-end"><?= number_format($row_rekap['total_beli'] ?? 0, 0) ?></td>
                                        <td class="text-end"><?= number_format($row_rekap['total_jual'] ?? 0, 0) ?></td>
                                        <td class="text-end"><?= number_format($row_rekap['total_bongkar'] ?? 0, 0) ?></td>
                                        <td class="text-end"><strong><?= number_format($row_rekap['total_laba'] ?? 0, 0) ?></strong></td>
                                    </tr>
                                    <?php $no_rekap++; ?>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="8" class="text-center text-muted py-4">Belum ada data</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($rd['total_pages'] > 1): ?>
                <div class="d-flex justify-content-between align-items-center p-3 flex-wrap gap-2">
                    <small class="text-muted">
                        Menampilkan <?= $rd['offset'] + 1 ?>–<?= min($rd['offset'] + $rekap_per_page, $rd['total_rows']) ?> dari <?= $rd['total_rows'] ?> <?= strtolower($rd['label']) ?>
                    </small>
                    <?php
                    $rekap_base_url = '?' . $base_query . '&per_page=' . $per_page . '&rekap_per_page=' . $rekap_per_page . $rekap_page_params_qs;
                    render_pagination($rd['page'], $rd['total_pages'], $rekap_base_url, $rd['page_param']);
                    ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <!-- Table Detail -->
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center flex-wrap">
                    <h5 class="mb-0"><i class="bi bi-table"></i> Data Transaksi (<?= $total_rows ?> data)</h5>
                    <form method="GET" action="" class="d-flex align-items-center gap-2 mt-2 mt-md-0" id="perPageForm">
                        <input type="hidden" name="date_from" value="<?= htmlspecialchars($date_from) ?>">
                        <input type="hidden" name="date_to" value="<?= htmlspecialchars($date_to) ?>">
                        <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">
                        <?php foreach ($selected_groups as $g): ?>
                            <input type="hidden" name="group_by[]" value="<?= htmlspecialchars($g) ?>">
                        <?php endforeach; ?>
                        <?php if ($include_detail): ?>
                        <input type="hidden" name="include_detail" value="1">
                        <?php endif; ?>
                        <input type="hidden" name="rekap_per_page" value="<?= $rekap_per_page ?>">
                        <input type="hidden" name="sort_by" value="<?= htmlspecialchars($sort_by) ?>">
                        <input type="hidden" name="sort_dir" value="<?= strtolower($sort_dir) ?>">
                        <label class="mb-0 text-white small">Tampilkan:</label>
                        <select name="per_page" class="form-select form-select-sm" style="width:auto;" onchange="document.getElementById('perPageForm').submit()">
                            <?php foreach ($allowed_per_page as $opt): ?>
                                <option value="<?= $opt ?>" <?= $per_page == $opt ? 'selected' : '' ?>><?= $opt ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th style="width: 50px;">No</th>
                                <th style="width: 90px;">No. Transaksi</th>
                                <th style="width: 110px;"><?= sort_link('tanggal', 'Tanggal', $sort_by, $sort_dir, $sort_query) ?></th>
                                <th style="width: 180px;"><?= sort_link('nama', 'Nama', $sort_by, $sort_dir, $sort_query) ?></th>
                                <th style="width: 150px;"><?= sort_link('jenis', 'Jenis', $sort_by, $sort_dir, $sort_query) ?></th>
                                <th style="width: 100px;" class="text-end"><?= sort_link('berat', 'Berat (kg)', $sort_by, $sort_dir, $sort_query) ?></th>
                                <th style="width: 120px;" class="text-end"><?= sort_link('beli', 'Beli (Rp)', $sort_by, $sort_dir, $sort_query) ?></th>
                                <th style="width: 120px;" class="text-end"><?= sort_link('jual', 'Jual (Rp)', $sort_by, $sort_dir, $sort_query) ?></th>
                                <th style="width: 120px;" class="text-end"><?= sort_link('bongkar', 'Bongkar (Rp)', $sort_by, $sort_dir, $sort_query) ?></th>
                                <th style="width: 120px;" class="text-end"><?= sort_link('laba', 'Laba (Rp)', $sort_by, $sort_dir, $sort_query) ?></th>
                                <th style="width: 100px;" class="text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            if ($result_page && $result_page->num_rows > 0) {
                                $no = $offset + 1;
                                while ($row = $result_page->fetch_assoc()) {
                                    $labaClass = $row['laba'] >= 0 ? 'badge-laba' : 'badge-rugi';
                                    echo "<tr>
                                            <td><strong>$no</strong></td>
                                            <td><span class='badge-laba' style='background: var(--slate-soft); color: var(--slate-dark);'>#" . $row['nomor_transaksi'] . "</span></td>
                                            <td>" . date('d/m/Y', strtotime($row['tanggal'])) . "</td>
                                            <td>" . htmlspecialchars($row['nama']) . "</td>
                                            <td><i class='bi bi-box-seam text-primary'></i> " . htmlspecialchars($row['jenis']) . "</td>
                                            <td class='text-end'>" . number_format($row['berat'], 0) . "</td>
                                            <td class='text-end'>" . number_format($row['beli'], 0) . "</td>
                                            <td class='text-end'>" . number_format($row['jual'], 0) . "</td>
                                            <td class='text-end'>" . number_format($row['bongkar'], 0) . "</td>
                                            <td class='text-end'><span class='$labaClass'>" . number_format($row['laba'], 0) . "</span></td>
                                            <td class='text-center'>
                                                <a href='edit_transaksi.php?id=" . $row['id'] . "' 
                                                   class='btn btn-edit btn-action' 
                                                   title='Edit'>
                                                    <i class='bi bi-pencil'></i>
                                                </a>
                                                    <form method='POST' action='delete_transaksi.php' style='display:inline;'>
                                                        <input type='hidden' name='id' value='" . $row['id'] . "'>
                                                        <input type='hidden' name='csrf_token' value='" . htmlspecialchars($csrf_token) . "'>
                                                        <button type='button' class='btn btn-delete btn-action' title='Hapus' onclick='confirmDeleteTransaksi(this, \"" . htmlspecialchars(addslashes($row['nama']), ENT_QUOTES) . "\")'>
                                                            <i class='bi bi-trash'></i>
                                                        </button>
                                                    </form>
                                            </td>
                                        </tr>";
                                    $no++;
                                }
                            } else {
                                echo "<tr>
                                        <td colspan='11'>
                                            <div class='empty-state'>
                                                <i class='bi bi-inbox'></i>
                                                <h5>Tidak Ada Data</h5>
                                                <p>Tidak ada transaksi pada periode yang dipilih</p>
                                            </div>
                                        </td>
                                    </tr>";
                            }
                            ?>
                        </tbody>
                        <?php if ($total_rows > 0): ?>
                        <tfoot>
                            <tr>
                                <td colspan="5" class="text-end"><strong>TOTAL:</strong></td>
                                <td class="text-end"><strong><?= number_format($stats['total_berat'] ?? 0, 0) ?></strong></td>
                                <td class="text-end"><strong><?= number_format($stats['total_beli'] ?? 0, 0) ?></strong></td>
                                <td class="text-end"><strong><?= number_format($stats['total_jual'] ?? 0, 0) ?></strong></td>
                                <td class="text-end"><strong><?= number_format($stats['total_bongkar'] ?? 0, 0) ?></strong></td>
                                <td class="text-end"><strong><?= number_format($stats['total_laba'] ?? 0, 0) ?></strong></td>
                                <td></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>

                <?php if ($total_pages > 1): ?>
                <div class="d-flex justify-content-between align-items-center p-3 flex-wrap gap-2">
                    <small class="text-muted">
                        Menampilkan <?= $offset + 1 ?>–<?= min($offset + $per_page, $total_rows) ?> dari <?= $total_rows ?> data
                    </small>
                    <?php
                    $base_url = '?' . $base_query . '&per_page=' . $per_page . '&rekap_per_page=' . $rekap_per_page . '&sort_by=' . urlencode($sort_by) . '&sort_dir=' . strtolower($sort_dir) . $rekap_page_params_qs;
                    render_pagination($page, $total_pages, $base_url, 'page');
                    ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // ===== Modal Konfirmasi Hapus Transaksi =====
        let formToDeleteTransaksi = null;

        function confirmDeleteTransaksi(button, namaTransaksi) {
            formToDeleteTransaksi = button.closest('form');
            document.getElementById('deleteTransaksiName').textContent = namaTransaksi;
            const deleteTransaksiModal = new bootstrap.Modal(document.getElementById('deleteTransaksiModal'));
            deleteTransaksiModal.show();
        }

        document.getElementById('confirmDeleteTransaksiBtn').addEventListener('click', function() {
            if (formToDeleteTransaksi) {
                formToDeleteTransaksi.submit();
            }
        });

        // ===== Indikator loading saat generate PDF (target=_blank, tab baru) =====
        document.getElementById('btnExportPdf').addEventListener('click', function() {
            const btn = this;
            const originalHTML = btn.innerHTML;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Memproses...';
            btn.style.pointerEvents = 'none';
            setTimeout(function() {
                btn.innerHTML = originalHTML;
                btn.style.pointerEvents = 'auto';
            }, 4000);
        });
    </script>
</body>
</html>