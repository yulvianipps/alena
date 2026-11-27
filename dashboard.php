<?php
require_once 'config.php';
session_start();
checkSessionTimeout();

// Cek login dan role admin
if (!isset($_SESSION['loggedin']) || $_SESSION['role'] != 'admin') {
    redirect('login.php');
}

$csrf_token = generateCSRFToken();

// Tangkap flash message (dari login, hapus transaksi, dll) untuk ditampilkan sebagai modal
$flash_message = null;
$flash_type = null;
if (isset($_SESSION['flash_message'])) {
    $flash_message = $_SESSION['flash_message'];
    $flash_type = $_SESSION['flash_type'] ?? 'info';
    unset($_SESSION['flash_message']);
    unset($_SESSION['flash_type']);
}

// Filter periode (default: hari ini)
$filter = isset($_GET['filter']) ? $_GET['filter'] : 'today';

// Set tanggal berdasarkan filter — SEKALIGUS tentukan periode SEBELUMNYA
// untuk perbandingan (dipakai badge naik/turun di stats card)
switch($filter) {
    case 'today':
        $date_from = date('Y-m-d');
        $date_to = date('Y-m-d');
        $label = 'Hari Ini';
        $prev_date_from = date('Y-m-d', strtotime('-1 day'));
        $prev_date_to = $prev_date_from;
        $prev_label = 'kemarin';
        break;
    case 'week':
        $date_from = date('Y-m-d', strtotime('monday this week'));
        $date_to = date('Y-m-d', strtotime('sunday this week'));
        $label = 'Minggu Ini';
        $prev_date_from = date('Y-m-d', strtotime('monday this week -7 days'));
        $prev_date_to = date('Y-m-d', strtotime('sunday this week -7 days'));
        $prev_label = 'minggu lalu';
        break;
    case 'month':
        $date_from = date('Y-m-01');
        $date_to = date('Y-m-t');
        $label = 'Bulan Ini';
        $prev_date_from = date('Y-m-01', strtotime('first day of last month'));
        $prev_date_to = date('Y-m-t', strtotime('last day of last month'));
        $prev_label = 'bulan lalu';
        break;
    default:
        $date_from = date('Y-m-d');
        $date_to = date('Y-m-d');
        $label = 'Hari Ini';
        $prev_date_from = date('Y-m-d', strtotime('-1 day'));
        $prev_date_to = $prev_date_from;
        $prev_label = 'kemarin';
}

// Ambil statistik berdasarkan filter (+ total_berat, dipakai untuk rata-rata berat/transaksi)
$stmt_stats = $conn->prepare("SELECT 
    COUNT(*) as total_transaksi,
    SUM(laba) as total_laba,
    SUM(jual) as total_pendapatan,
    SUM(beli) as total_pengeluaran,
    SUM(bongkar) as total_bongkar,
    SUM(berat) as total_berat
FROM transaksi 
WHERE tanggal BETWEEN ? AND ?");
$stmt_stats->bind_param("ss", $date_from, $date_to);
$stmt_stats->execute();
$stats = $stmt_stats->get_result()->fetch_assoc();
$stmt_stats->close();

// Ambil statistik periode SEBELUMNYA (buat bahan bandingan % naik/turun)
$stmt_prev_stats = $conn->prepare("SELECT 
    COUNT(*) as total_transaksi,
    SUM(laba) as total_laba,
    SUM(jual) as total_pendapatan,
    SUM(beli) as total_pengeluaran
FROM transaksi 
WHERE tanggal BETWEEN ? AND ?");
$stmt_prev_stats->bind_param("ss", $prev_date_from, $prev_date_to);
$stmt_prev_stats->execute();
$prev_stats = $stmt_prev_stats->get_result()->fetch_assoc();
$stmt_prev_stats->close();

// Cetak badge kecil naik/turun (%) dibanding periode sebelumnya.
// Kalau periode sebelumnya 0 tapi sekarang ada isinya, tandai "Baru" (bukan infinity%).
// Kalau keduanya 0, tidak usah tampilkan badge sama sekali (tidak ada yang perlu dibandingkan).
function trendBadge($current, $previous) {
    $current = (float) $current;
    $previous = (float) $previous;

    if ($previous == 0 && $current == 0) {
        return '';
    }
    if ($previous == 0) {
        return '<span class="trend-badge trend-up"><i class="bi bi-arrow-up-short"></i> Baru</span>';
    }

    $change = (($current - $previous) / abs($previous)) * 100;
    $isUp = $change >= 0;
    $cls = $isUp ? 'trend-up' : 'trend-down';
    $icon = $isUp ? 'bi-arrow-up-short' : 'bi-arrow-down-short';
    $sign = $isUp ? '+' : '';

    return '<span class="trend-badge ' . $cls . '"><i class="bi ' . $icon . '"></i> ' . $sign . number_format($change, 1) . '%</span>';
}

// Tentukan warna & ikon kartu Total Laba — hijau kalau untung, merah kalau rugi
$total_laba_value = $stats['total_laba'] ?? 0;
$laba_card_class = $total_laba_value >= 0 ? 'stats-card-success' : 'stats-card-danger';
$laba_card_icon = $total_laba_value >= 0 ? 'bi-graph-up-arrow' : 'bi-graph-down-arrow';

// ===== Statistik turunan: margin laba (%) & rata-rata per transaksi =====
$total_transaksi_val = $stats['total_transaksi'] ?? 0;
$total_pendapatan_val = $stats['total_pendapatan'] ?? 0;
$total_berat_val = $stats['total_berat'] ?? 0;
$total_bongkar_val = $stats['total_bongkar'] ?? 0;

$margin_laba = $total_pendapatan_val > 0 ? ($total_laba_value / $total_pendapatan_val) * 100 : 0;
$avg_laba_per_transaksi = $total_transaksi_val > 0 ? $total_laba_value / $total_transaksi_val : 0;
$avg_berat_per_transaksi = $total_transaksi_val > 0 ? $total_berat_val / $total_transaksi_val : 0;

// PERBAIKAN: Ambil data untuk grafik SESUAI FILTER (bukan hardcode bulan ini)
// Sekalian ambil jumlah transaksi per jenis — dipakai untuk grafik komposisi (pie/donut)
$stmt_chart = $conn->prepare("SELECT jenis, SUM(laba) AS total_laba, COUNT(*) as jumlah 
    FROM transaksi 
    WHERE tanggal BETWEEN ? AND ?
    GROUP BY jenis 
    ORDER BY total_laba DESC");
$stmt_chart->bind_param("ss", $date_from, $date_to);
$stmt_chart->execute();
$result_chart = $stmt_chart->get_result();

$labels = [];
$data = [];
$pie_data = [];
while ($row = $result_chart->fetch_assoc()) {
    $labels[] = $row['jenis'];
    $data[] = $row['total_laba'];
    $pie_data[] = (int) $row['jumlah'];
}
$stmt_chart->close();

// ===== Tren Harian (line chart) — laba & pendapatan per hari selama periode filter =====
$stmt_trend = $conn->prepare("SELECT tanggal, SUM(laba) as laba, SUM(jual) as jual
    FROM transaksi 
    WHERE tanggal BETWEEN ? AND ?
    GROUP BY tanggal 
    ORDER BY tanggal ASC");
$stmt_trend->bind_param("ss", $date_from, $date_to);
$stmt_trend->execute();
$result_trend = $stmt_trend->get_result();

$trend_labels = [];
$trend_laba = [];
$trend_jual = [];
while ($row = $result_trend->fetch_assoc()) {
    $trend_labels[] = date('d/m', strtotime($row['tanggal']));
    $trend_laba[] = $row['laba'];
    $trend_jual[] = $row['jual'];
}
$stmt_trend->close();

// Ambil transaksi HARI INI saja untuk tabel (dengan pagination)
$today = date('Y-m-d');

// Kata kunci pencarian khusus tabel "Transaksi Hari Ini" (cari di nama atau jenis)
$today_search = isset($_GET['today_search']) ? sanitizeInput($_GET['today_search']) : '';

// ===== SORTING tabel "Transaksi Hari Ini" =====
// Kolom di-whitelist manual karena nama kolom tidak bisa di-bind_param seperti value
$today_allowed_sort = ['nomor_transaksi', 'nama', 'jenis', 'berat', 'beli', 'jual', 'bongkar', 'laba'];
$today_sort = isset($_GET['today_sort']) && in_array($_GET['today_sort'], $today_allowed_sort) ? $_GET['today_sort'] : 'id';
$today_sort_column = in_array($today_sort, $today_allowed_sort) ? $today_sort : 'id';
$today_dir = isset($_GET['today_dir']) && strtolower($_GET['today_dir']) === 'asc' ? 'ASC' : 'DESC';
$today_next_dir = ($today_dir === 'ASC') ? 'desc' : 'asc';

// Hitung dulu total transaksi hari ini (ringan, cuma COUNT) — ikut filter search
if (!empty($today_search)) {
    $today_search_param = "%$today_search%";
    $stmt_today_count = $conn->prepare("SELECT COUNT(*) as total FROM transaksi WHERE tanggal = ? AND (nama LIKE ? OR jenis LIKE ?)");
    $stmt_today_count->bind_param("sss", $today, $today_search_param, $today_search_param);
} else {
    $stmt_today_count = $conn->prepare("SELECT COUNT(*) as total FROM transaksi WHERE tanggal = ?");
    $stmt_today_count->bind_param("s", $today);
}
$stmt_today_count->execute();
$total_today = (int) $stmt_today_count->get_result()->fetch_assoc()['total'];
$stmt_today_count->close();

// Pagination khusus tabel "Transaksi Hari Ini"
$today_allowed_per_page = [10, 20, 30, 50];
$today_per_page = isset($_GET['today_per_page']) ? (int)$_GET['today_per_page'] : 10;
if (!in_array($today_per_page, $today_allowed_per_page)) {
    $today_per_page = 10;
}

$today_total_pages = max(1, ceil($total_today / $today_per_page));

$today_page = isset($_GET['today_page']) ? (int)$_GET['today_page'] : 1;
if ($today_page < 1) $today_page = 1;
if ($today_page > $today_total_pages) $today_page = $today_total_pages;

$today_offset = ($today_page - 1) * $today_per_page;

// $today_sort_column & $today_dir sudah di-whitelist di atas, aman disisipkan langsung ke SQL
if (!empty($today_search)) {
    $today_search_param = "%$today_search%";
    $stmt_today = $conn->prepare("SELECT * FROM transaksi WHERE tanggal = ? AND (nama LIKE ? OR jenis LIKE ?) ORDER BY $today_sort_column $today_dir LIMIT ? OFFSET ?");
    $stmt_today->bind_param("sssii", $today, $today_search_param, $today_search_param, $today_per_page, $today_offset);
} else {
    $stmt_today = $conn->prepare("SELECT * FROM transaksi WHERE tanggal = ? ORDER BY $today_sort_column $today_dir LIMIT ? OFFSET ?");
    $stmt_today->bind_param("sii", $today, $today_per_page, $today_offset);
}
$stmt_today->execute();
$result_today = $stmt_today->get_result();

// Helper link header sortable untuk tabel "Transaksi Hari Ini"
function todaySortLink($column, $label, $currentSort, $currentDir, $nextDir, $filter, $today_search, $today_per_page) {
    $isActive = ($currentSort === $column);
    if ($isActive) {
        $icon = $currentDir === 'ASC' ? ' <i class="bi bi-caret-up-fill"></i>' : ' <i class="bi bi-caret-down-fill"></i>';
    } else {
        $icon = ' <i class="bi bi-caret-up text-muted" style="opacity:0.3;"></i>';
    }
    $url = '?filter=' . urlencode($filter)
         . '&today_sort=' . urlencode($column)
         . '&today_dir=' . urlencode($nextDir)
         . '&today_search=' . urlencode($today_search)
         . '&today_per_page=' . urlencode($today_per_page);
    $activeClass = $isActive ? 'text-decoration-underline' : '';
    return "<a href=\"$url\" class=\"text-dark $activeClass\" style=\"cursor:pointer;\">$label$icon</a>";
}

// Ambil produk terlaris SESUAI FILTER
$stmt_terlaris = $conn->prepare("SELECT jenis, COUNT(*) as jumlah, SUM(berat) as total_berat 
    FROM transaksi 
    WHERE tanggal BETWEEN ? AND ?
    GROUP BY jenis 
    ORDER BY jumlah DESC 
    LIMIT 5");
$stmt_terlaris->bind_param("ss", $date_from, $date_to);
$stmt_terlaris->execute();
$result_terlaris = $stmt_terlaris->get_result();

// ===== Top Pelanggan SESUAI FILTER — ranking berdasarkan kontribusi laba =====
$stmt_pelanggan = $conn->prepare("SELECT nama, COUNT(*) as jumlah, SUM(laba) as total_laba, SUM(berat) as total_berat
    FROM transaksi 
    WHERE tanggal BETWEEN ? AND ?
    GROUP BY nama 
    ORDER BY total_laba DESC 
    LIMIT 5");
$stmt_pelanggan->bind_param("ss", $date_from, $date_to);
$stmt_pelanggan->execute();
$result_pelanggan = $stmt_pelanggan->get_result();

// Bagian query string yang harus ikut terbawa di semua tab filter periode,
// supaya pencarian/per_page/sort tabel "Transaksi Hari Ini" tidak ke-reset diam-diam
// saat filter periode (hari ini/minggu ini/bulan ini) diganti.
$filter_tab_carry = '&today_search=' . urlencode($today_search)
    . '&today_per_page=' . $today_per_page
    . '&today_sort=' . urlencode($today_sort_column)
    . '&today_dir=' . strtolower($today_dir);
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="logo.png">
    <title>Dashboard Admin - Sistem Transaksi ALENA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="style-v2.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        /* Badge kecil naik/turun (%) dibanding periode sebelumnya — khusus dashboard */
        .trend-badge {
            display: inline-flex;
            align-items: center;
            gap: 2px;
            font-size: 0.75rem;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 20px;
            margin-left: 8px;
            vertical-align: middle;
        }
        .trend-up {
            background: var(--success-soft);
            color: var(--accent-dark);
        }
        .trend-down {
            background: var(--danger-soft);
            color: var(--danger);
        }
        /* Card statistik turunan (margin, rata-rata) — sedikit lebih ringkas dari stats-card utama */
        .mini-stat-card {
            border: 1px solid var(--line);
            border-left: 3px solid var(--slate);
            border-radius: var(--radius);
            padding: 16px 18px;
            background: var(--surface);
            margin-bottom: 24px;
            box-shadow: var(--shadow-card);
        }
        .mini-stat-label {
            font-size: 0.78rem;
            color: var(--ink-500);
            font-weight: 500;
            margin-bottom: 4px;
        }
        .mini-stat-value {
            font-size: 1.2rem;
            font-weight: 700;
            color: var(--ink-900);
            font-variant-numeric: tabular-nums;
        }
        .chart-container-sm {
            position: relative;
            height: 280px;
            padding: 10px;
        }
    </style>
</head>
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
                    <li class="nav-item">
                        <a class="nav-link active" href="dashboard.php">
                            <i class="bi bi-speedometer2"></i> Dashboard
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="laporan_transaksi.php">
                            <i class="bi bi-file-text"></i> Laporan
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="index.php">
                            <i class="bi bi-plus-circle"></i> Input Transaksi
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="crud_harga_referensi.php">
                            <i class="bi bi-tag"></i> Harga Referensi
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#logoutModal">
                            <i class="bi bi-box-arrow-right"></i> Logout
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="container-main">
        <!-- Welcome Message -->
        <div class="mb-4">
        <h2>Selamat Datang, <?= htmlspecialchars($_SESSION['username']) ?>! 👋</h2>
            <p class="text-muted">Ringkasan transaksi <?= strtolower($label) ?></p>
        </div>

        <!-- Filter Tabs -->
        <div class="filter-tabs">
            <a href="?filter=today<?= $filter_tab_carry ?>" class="filter-btn <?= $filter == 'today' ? 'active' : '' ?>">
                <i class="bi bi-calendar-day"></i> Hari Ini
            </a>
            <a href="?filter=week<?= $filter_tab_carry ?>" class="filter-btn <?= $filter == 'week' ? 'active' : '' ?>">
                <i class="bi bi-calendar-week"></i> Minggu Ini
            </a>
            <a href="?filter=month<?= $filter_tab_carry ?>" class="filter-btn <?= $filter == 'month' ? 'active' : '' ?>">
                <i class="bi bi-calendar-month"></i> Bulan Ini
            </a>
        </div>

        <!-- Stats Cards Utama (dengan badge % naik/turun vs periode sebelumnya) -->
        <div class="row">
            <div class="col-lg-3 col-md-6">
                <div class="stats-card stats-card-primary">
                    <div class="stats-icon"><i class="bi bi-receipt"></i></div>
                    <div class="stats-label">Total Transaksi</div>
                    <div class="stats-value">
                        <?= number_format($stats['total_transaksi'] ?? 0) ?>
                        <?= trendBadge($stats['total_transaksi'] ?? 0, $prev_stats['total_transaksi'] ?? 0) ?>
                    </div>
                    <small class="period-label"><?= $label ?> vs <?= $prev_label ?></small>
                </div>
            </div>
            <div class="col-lg-3 col-md-6">
                <div class="stats-card <?= $laba_card_class ?>">
                    <div class="stats-icon"><i class="bi <?= $laba_card_icon ?>"></i></div>
                    <div class="stats-label">Total Laba</div>
                    <div class="stats-value" style="color: <?= $total_laba_value >= 0 ? 'var(--success)' : 'var(--danger)' ?>;">
                        <?= formatRupiah($total_laba_value) ?>
                        <?= trendBadge($total_laba_value, $prev_stats['total_laba'] ?? 0) ?>
                    </div>
                    <small class="period-label"><?= $label ?> vs <?= $prev_label ?></small>
                </div>
            </div>
            <div class="col-lg-3 col-md-6">
                <div class="stats-card stats-card-info">
                    <div class="stats-icon"><i class="bi bi-cash-stack"></i></div>
                    <div class="stats-label">Total Pendapatan</div>
                    <div class="stats-value">
                        <?= formatRupiah($total_pendapatan_val) ?>
                        <?= trendBadge($total_pendapatan_val, $prev_stats['total_pendapatan'] ?? 0) ?>
                    </div>
                    <small class="period-label"><?= $label ?> vs <?= $prev_label ?></small>
                </div>
            </div>
            <div class="col-lg-3 col-md-6">
                <div class="stats-card stats-card-warning">
                    <div class="stats-icon"><i class="bi bi-wallet2"></i></div>
                    <div class="stats-label">Total Pembelian</div>
                    <div class="stats-value">
                        <?= formatRupiah($stats['total_pengeluaran'] ?? 0) ?>
                        <?= trendBadge($stats['total_pengeluaran'] ?? 0, $prev_stats['total_pengeluaran'] ?? 0) ?>
                    </div>
                    <small class="period-label"><?= $label ?> vs <?= $prev_label ?></small>
                </div>
            </div>
        </div>

        <!-- Statistik Turunan: Margin Laba, Rata-rata per Transaksi, Biaya Bongkar -->
        <div class="row">
            <div class="col-lg-3 col-md-6">
                <div class="mini-stat-card" style="border-left-color: var(--accent);">
                    <div class="mini-stat-label"><i class="bi bi-percent"></i> Margin Laba</div>
                    <div class="mini-stat-value" style="color: var(--accent-dark);"><?= number_format($margin_laba, 1) ?>%</div>
                </div>
            </div>
            <div class="col-lg-3 col-md-6">
                <div class="mini-stat-card">
                    <div class="mini-stat-label"><i class="bi bi-graph-up"></i> Rata-rata Laba/Transaksi</div>
                    <div class="mini-stat-value"><?= formatRupiah($avg_laba_per_transaksi) ?></div>
                </div>
            </div>
            <div class="col-lg-3 col-md-6">
                <div class="mini-stat-card">
                    <div class="mini-stat-label"><i class="bi bi-speedometer"></i> Rata-rata Berat/Transaksi</div>
                    <div class="mini-stat-value"><?= number_format($avg_berat_per_transaksi, 1) ?> kg</div>
                </div>
            </div>
            <div class="col-lg-3 col-md-6">
                <div class="mini-stat-card" style="border-left-color: var(--danger);">
                    <div class="mini-stat-label"><i class="bi bi-truck"></i> Total Biaya Bongkar</div>
                    <div class="mini-stat-value"><?= formatRupiah($total_bongkar_val) ?></div>
                </div>
            </div>
        </div>

        <!-- Tren Harian -->
        <div class="card">
            <div class="card-header">
                <h5><i class="bi bi-graph-up-arrow"></i> Tren Harian — Laba & Pendapatan (<?= $label ?>)</h5>
            </div>
            <div class="card-body">
                <?php if (count($trend_labels) > 1): ?>
                    <div class="chart-container">
                        <canvas id="trendChart"></canvas>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <i class="bi bi-graph-up"></i>
                        <h5>Data Belum Cukup untuk Grafik Tren</h5>
                        <p>Pilih periode "Minggu Ini" atau "Bulan Ini" untuk melihat tren harian</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="row">
            <!-- Chart Section: Laba per Produk -->
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header">
                        <h5><i class="bi bi-bar-chart-fill"></i> Grafik Laba per Produk (<?= $label ?>)</h5>
                    </div>
                    <div class="card-body">
                        <?php if (count($labels) > 0): ?>
                            <div class="chart-container-sm">
                                <canvas id="labaChart"></canvas>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="bi bi-graph-up"></i>
                                <h5>Belum Ada Data Transaksi</h5>
                                <p>Belum ada transaksi pada periode <?= strtolower($label) ?></p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Chart Section: Komposisi Produk -->
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header">
                        <h5><i class="bi bi-pie-chart-fill"></i> Komposisi Transaksi per Produk (<?= $label ?>)</h5>
                    </div>
                    <div class="card-body">
                        <?php if (count($labels) > 0): ?>
                            <div class="chart-container-sm">
                                <canvas id="pieChart"></canvas>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="bi bi-pie-chart"></i>
                                <h5>Belum Ada Data Transaksi</h5>
                                <p>Belum ada transaksi pada periode <?= strtolower($label) ?></p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Top Products -->
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header">
                        <h5><i class="bi bi-trophy-fill"></i> Produk Terlaris (<?= $label ?>)</h5>
                    </div>
                    <div class="card-body">
                        <?php if ($result_terlaris->num_rows > 0): ?>
                            <?php 
                            $rank = 1;
                            while ($row = $result_terlaris->fetch_assoc()): 
                            ?>
                                <div class="product-rank">
                                    <div class="rank-number">#<?= $rank ?></div>
                                    <div class="rank-info">
                                        <div class="rank-name"><?= htmlspecialchars($row['jenis']) ?></div>
                                        <div class="rank-detail">
                                            <i class="bi bi-cart-check"></i> <?= $row['jumlah'] ?> transaksi • 
                                            <i class="bi bi-speedometer"></i> <?= number_format($row['total_berat']) ?> kg
                                        </div>
                                    </div>
                                </div>
                            <?php 
                            $rank++;
                            endwhile; 
                            ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="bi bi-inbox"></i>
                                <p>Belum ada data produk</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Top Pelanggan -->
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header">
                        <h5><i class="bi bi-people-fill"></i> Top Pelanggan (<?= $label ?>)</h5>
                    </div>
                    <div class="card-body">
                        <?php if ($result_pelanggan->num_rows > 0): ?>
                            <?php 
                            $rank_p = 1;
                            while ($row = $result_pelanggan->fetch_assoc()): 
                                $labaPelangganClass = $row['total_laba'] >= 0 ? 'color: var(--success);' : 'color: var(--danger);';
                            ?>
                                <div class="product-rank">
                                    <div class="rank-number">#<?= $rank_p ?></div>
                                    <div class="rank-info">
                                        <div class="rank-name"><?= htmlspecialchars($row['nama']) ?></div>
                                        <div class="rank-detail">
                                            <i class="bi bi-cart-check"></i> <?= $row['jumlah'] ?> transaksi • 
                                            <i class="bi bi-speedometer"></i> <?= number_format($row['total_berat']) ?> kg •
                                            <strong style="<?= $labaPelangganClass ?>"><?= formatRupiah($row['total_laba']) ?></strong>
                                        </div>
                                    </div>
                                </div>
                            <?php 
                            $rank_p++;
                            endwhile; 
                            ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="bi bi-inbox"></i>
                                <p>Belum ada data pelanggan</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Today's Transactions -->
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h5 class="mb-0"><i class="bi bi-clock-history"></i> Transaksi Hari Ini (<?= date('d/m/Y') ?>) — <?= $total_today ?> data</h5>
                    <div class="d-flex align-items-center gap-2 mt-2 mt-md-0 flex-wrap">
                        <form method="GET" action="" class="d-flex align-items-center gap-2" id="todaySearchForm">
                            <input type="hidden" name="filter" value="<?= htmlspecialchars($filter) ?>">
                            <input type="hidden" name="today_per_page" value="<?= $today_per_page ?>">
                            <input type="hidden" name="today_sort" value="<?= htmlspecialchars($today_sort_column) ?>">
                            <input type="hidden" name="today_dir" value="<?= strtolower($today_dir) ?>">
                            <div class="input-group input-group-sm" style="width:auto;">
                                <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                                <input type="text" name="today_search" id="todaySearchInput" class="form-control" style="min-width:160px;"
                                       placeholder="Cari nama/jenis..." value="<?= htmlspecialchars($today_search) ?>">
                            </div>
                            <button type="submit" class="btn btn-sm btn-submit" id="btnSearchToday">Cari</button>
                            <?php if (!empty($today_search)): ?>
                                <a href="?filter=<?= urlencode($filter) ?>" class="btn btn-sm btn-cancel">
                                    <i class="bi bi-x-circle"></i>
                                </a>
                            <?php endif; ?>
                        </form>
                        <form method="GET" action="" class="d-flex align-items-center gap-2" id="todayPerPageForm">
                            <input type="hidden" name="filter" value="<?= htmlspecialchars($filter) ?>">
                            <input type="hidden" name="today_search" value="<?= htmlspecialchars($today_search) ?>">
                            <input type="hidden" name="today_sort" value="<?= htmlspecialchars($today_sort_column) ?>">
                            <input type="hidden" name="today_dir" value="<?= strtolower($today_dir) ?>">
                            <label class="mb-0 small">Tampilkan:</label>
                            <select name="today_per_page" class="form-select form-select-sm" style="width:auto;" onchange="document.getElementById('todayPerPageForm').submit()">
                                <?php foreach ($today_allowed_per_page as $opt): ?>
                                    <option value="<?= $opt ?>" <?= $today_per_page == $opt ? 'selected' : '' ?>><?= $opt ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                        <a href="index.php" class="btn btn-light btn-sm">
                            <i class="bi bi-plus-circle"></i> Tambah Transaksi
                        </a>
                    </div>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th width="5%">No</th>
                                <th><?= todaySortLink('nomor_transaksi', 'No. Transaksi', $today_sort_column, $today_dir, $today_next_dir, $filter, $today_search, $today_per_page) ?></th>
                                <th><?= todaySortLink('nama', 'Nama', $today_sort_column, $today_dir, $today_next_dir, $filter, $today_search, $today_per_page) ?></th>
                                <th><?= todaySortLink('jenis', 'Jenis', $today_sort_column, $today_dir, $today_next_dir, $filter, $today_search, $today_per_page) ?></th>
                                <th><?= todaySortLink('berat', 'Berat', $today_sort_column, $today_dir, $today_next_dir, $filter, $today_search, $today_per_page) ?></th>
                                <th><?= todaySortLink('beli', 'Beli', $today_sort_column, $today_dir, $today_next_dir, $filter, $today_search, $today_per_page) ?></th>
                                <th><?= todaySortLink('jual', 'Jual', $today_sort_column, $today_dir, $today_next_dir, $filter, $today_search, $today_per_page) ?></th>
                                <th><?= todaySortLink('bongkar', 'Bongkar', $today_sort_column, $today_dir, $today_next_dir, $filter, $today_search, $today_per_page) ?></th>
                                <th><?= todaySortLink('laba', 'Laba', $today_sort_column, $today_dir, $today_next_dir, $filter, $today_search, $today_per_page) ?></th>
                                <th width="15%" class="text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            if ($result_today && $result_today->num_rows > 0) {
                                $no = $today_offset + 1;
                                while ($row = $result_today->fetch_assoc()) {
                                    $labaClass = $row['laba'] >= 0 ? 'badge-laba' : 'badge-rugi';
                                    echo "<tr>
                                            <td><strong>$no</strong></td>
                                            <td><span class='badge-laba' style='background: var(--slate-soft); color: var(--slate-dark);'>#" . $row['nomor_transaksi'] . "</span></td>
                                            <td>" . htmlspecialchars($row['nama']) . "</td>
                                            <td><i class='bi bi-box-seam text-primary'></i> " . htmlspecialchars($row['jenis']) . "</td>
                                            <td>" . number_format($row['berat']) . " kg</td>
                                            <td>" . formatRupiah($row['beli']) . "</td>
                                            <td>" . formatRupiah($row['jual']) . "</td>
                                            <td>" . formatRupiah($row['bongkar']) . "</td>
                                            <td><span class='$labaClass'>" . formatRupiah($row['laba']) . "</span></td>
                                            <td class='text-center'>
                                                <a href='edit_transaksi.php?id=" . $row['id'] . "' 
                                                   class='btn btn-edit btn-action' title='Edit'>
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
                                if (!empty($today_search)) {
                                    echo "<tr>
                                            <td colspan='10'>
                                                <div class='empty-state'>
                                                    <i class='bi bi-search'></i>
                                                    <h5>Tidak Ditemukan</h5>
                                                    <p>Tidak ada transaksi hari ini yang cocok dengan pencarian '" . htmlspecialchars($today_search) . "'</p>
                                                </div>
                                            </td>
                                        </tr>";
                                } else {
                                    echo "<tr>
                                            <td colspan='10'>
                                                <div class='empty-state'>
                                                    <i class='bi bi-inbox'></i>
                                                    <h5>Belum Ada Transaksi Hari Ini</h5>
                                                    <p>Mulai tambahkan transaksi pertama Anda hari ini</p>
                                                    <a href='index.php' class='btn btn-primary mt-3'>
                                                        <i class='bi bi-plus-circle'></i> Tambah Transaksi
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>";
                                }
                            }
                            ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($today_total_pages > 1): ?>
                <div class="d-flex justify-content-between align-items-center p-3 flex-wrap gap-2">
                    <small class="text-muted">
                        Menampilkan <?= $today_offset + 1 ?>–<?= min($today_offset + $today_per_page, $total_today) ?> dari <?= $total_today ?> data
                    </small>
                    <?php
                    $today_base_url = '?filter=' . urlencode($filter) . '&today_per_page=' . $today_per_page
                        . '&today_search=' . urlencode($today_search)
                        . '&today_sort=' . urlencode($today_sort_column)
                        . '&today_dir=' . strtolower($today_dir);
                    render_pagination($today_page, $today_total_pages, $today_base_url, 'today_page');
                    ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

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

    <!-- Modal Flash Message (notifikasi login berhasil, hapus transaksi, dll) -->
    <?php if ($flash_message): ?>
    <?php
        $iconMap = [
            'success' => ['bi-check-circle-fill', 'linear-gradient(135deg, #11998e 0%, #38ef7d 100%)'],
            'error'   => ['bi-x-circle-fill', 'linear-gradient(135deg, #fa709a 0%, #fee140 100%)'],
            'warning' => ['bi-exclamation-triangle-fill', 'linear-gradient(135deg, #f093fb 0%, #f5576c 100%)'],
            'info'    => ['bi-info-circle-fill', 'linear-gradient(135deg, #4facfe 0%, #00f2fe 100%)'],
        ];
        [$flashIcon, $flashBg] = $iconMap[$flash_type] ?? $iconMap['info'];
        $flashTitle = $flash_type === 'success' ? 'Berhasil!' : ($flash_type === 'error' ? 'Gagal!' : ($flash_type === 'warning' ? 'Perhatian!' : 'Info'));
    ?>
    <div class="modal fade" id="flashModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="border-radius: 15px; border: none; overflow: hidden;">
                <div class="modal-body text-center p-4">
                    <div style="width: 70px; height: 70px; border-radius: 50%; background: <?= $flashBg ?>; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                        <i class="bi <?= $flashIcon ?>" style="font-size: 2rem; color: white;"></i>
                    </div>
                    <h5 class="mb-2"><?= $flashTitle ?></h5>
                    <p class="text-muted mb-4"><?= htmlspecialchars($flash_message) ?></p>
                    <button type="button" class="btn btn-submit px-4" data-bs-dismiss="modal">
                        OK
                    </button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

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

        // ===== Loading state saat form pencarian "Transaksi Hari Ini" disubmit =====
        document.getElementById('todaySearchForm').addEventListener('submit', function() {
            const btn = document.getElementById('btnSearchToday');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
        });

        // ===== Auto-search: submit otomatis 500ms setelah berhenti mengetik =====
        // Tombol "Cari" tetap ada untuk yang lebih suka klik manual / aksesibilitas.
        (function() {
            const todaySearchInput = document.getElementById('todaySearchInput');
            const todaySearchForm = document.getElementById('todaySearchForm');
            let debounceTimer = null;

            todaySearchInput.addEventListener('input', function() {
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(function() {
                    todaySearchForm.requestSubmit ? todaySearchForm.requestSubmit() : todaySearchForm.submit();
                }, 500);
            });
        })();

        <?php if ($flash_message): ?>
        // Tampilkan modal flash message otomatis saat halaman dimuat
        var flashModal = new bootstrap.Modal(document.getElementById('flashModal'));
        flashModal.show();
        <?php endif; ?>

        <?php if (count($trend_labels) > 1): ?>
        // ===== Grafik Tren Harian (line chart: laba & pendapatan per hari) =====
        const trendLabels = <?= json_encode($trend_labels) ?>;
        const trendLaba = <?= json_encode($trend_laba) ?>;
        const trendJual = <?= json_encode($trend_jual) ?>;

        const trendCtx = document.getElementById('trendChart').getContext('2d');
        new Chart(trendCtx, {
            type: 'line',
            data: {
                labels: trendLabels,
                datasets: [
                    {
                        label: 'Laba',
                        data: trendLaba,
                        borderColor: 'rgba(111, 127, 61, 1)',
                        backgroundColor: 'rgba(111, 127, 61, 0.1)',
                        tension: 0.3,
                        fill: true,
                        borderWidth: 2,
                        pointRadius: 3
                    },
                    {
                        label: 'Pendapatan',
                        data: trendJual,
                        borderColor: 'rgba(139, 146, 152, 1)',
                        backgroundColor: 'rgba(139, 146, 152, 0.08)',
                        tension: 0.3,
                        fill: true,
                        borderWidth: 2,
                        pointRadius: 3
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'top' },
                    tooltip: {
                        backgroundColor: 'rgba(0, 0, 0, 0.8)',
                        padding: 12,
                        cornerRadius: 8,
                        callbacks: {
                            label: function(context) {
                                return context.dataset.label + ': Rp ' + context.parsed.y.toLocaleString('id-ID');
                            }
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function(value) {
                                return 'Rp ' + value.toLocaleString('id-ID');
                            }
                        },
                        grid: { color: 'rgba(0, 0, 0, 0.05)' }
                    },
                    x: {
                        grid: { display: false }
                    }
                }
            }
        });
        <?php endif; ?>

        <?php if (count($labels) > 0): ?>
        // Data untuk grafik laba per jenis produk
        const labels = <?= json_encode($labels) ?>;
        const data = <?= json_encode($data) ?>;
        const pieData = <?= json_encode($pie_data) ?>;

        const chartColors = [
            'rgba(102, 126, 234, 0.8)',
            'rgba(118, 75, 162, 0.8)',
            'rgba(240, 147, 251, 0.8)',
            'rgba(245, 87, 108, 0.8)',
            'rgba(79, 172, 254, 0.8)',
            'rgba(0, 242, 254, 0.8)'
        ];
        const chartBorders = [
            'rgba(102, 126, 234, 1)',
            'rgba(118, 75, 162, 1)',
            'rgba(240, 147, 251, 1)',
            'rgba(245, 87, 108, 1)',
            'rgba(79, 172, 254, 1)',
            'rgba(0, 242, 254, 1)'
        ];

        // Membuat grafik menggunakan Chart.js
        const ctx = document.getElementById('labaChart').getContext('2d');
        const labaChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Total Laba',
                    data: data,
                    backgroundColor: chartColors,
                    borderColor: chartBorders,
                    borderWidth: 2,
                    borderRadius: 8
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        display: false
                    },
                    tooltip: {
                        backgroundColor: 'rgba(0, 0, 0, 0.8)',
                        padding: 12,
                        cornerRadius: 8,
                        callbacks: {
                            label: function(context) {
                                return 'Laba: Rp ' + context.parsed.y.toLocaleString('id-ID');
                            }
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function(value) {
                                return 'Rp ' + value.toLocaleString('id-ID');
                            }
                        },
                        grid: {
                            color: 'rgba(0, 0, 0, 0.05)'
                        }
                    },
                    x: {
                        grid: {
                            display: false
                        }
                    }
                }
            }
        });

        // ===== Grafik Komposisi Transaksi per Produk (donut chart) =====
        const pieCtx = document.getElementById('pieChart').getContext('2d');
        new Chart(pieCtx, {
            type: 'doughnut',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Jumlah Transaksi',
                    data: pieData,
                    backgroundColor: chartColors,
                    borderColor: '#ffffff',
                    borderWidth: 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'right',
                        labels: { boxWidth: 14, padding: 12 }
                    },
                    tooltip: {
                        backgroundColor: 'rgba(0, 0, 0, 0.8)',
                        padding: 12,
                        cornerRadius: 8,
                        callbacks: {
                            label: function(context) {
                                const total = context.dataset.data.reduce((a, b) => a + b, 0);
                                const pct = total > 0 ? ((context.parsed / total) * 100).toFixed(1) : 0;
                                return context.label + ': ' + context.parsed + ' transaksi (' + pct + '%)';
                            }
                        }
                    }
                }
            }
        });
        <?php endif; ?>
    </script>
</body>
</html>