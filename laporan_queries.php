<?php
// ============================================================
// laporan_queries.php
// Semua logic query & filter untuk halaman Laporan Transaksi.
// File ini di-require dari laporan_transaksi.php, SEBELUM
// laporan_export.php. Variabel di sini dipakai ulang di kedua
// file tersebut.
// ============================================================

// Default filter: bulan ini
$default_date_from = date('Y-m-01');
$default_date_to = date('Y-m-d');

$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : $default_date_from;
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : $default_date_to;

// Validasi format tanggal — cegah nilai aneh/berbahaya dari URL dipakai lebih lanjut
// (baik untuk keamanan tampilan/XSS maupun supaya strtotime() tidak dikasih sampah)
if (!validateDate($date_from)) {
    $date_from = $default_date_from;
}
if (!validateDate($date_to)) {
    $date_to = $default_date_to;
}

$search = isset($_GET['search']) ? sanitizeInput($_GET['search']) : '';

// Deteksi filter cepat aktif (untuk styling tombol)
$active_filter = '';
if ($date_from == date('Y-m-d') && $date_to == date('Y-m-d')) {
    $active_filter = 'today';
} elseif ($date_from == date('Y-m-d', strtotime('monday this week')) && $date_to == date('Y-m-d', strtotime('sunday this week'))) {
    $active_filter = 'week';
} elseif ($date_from == date('Y-m-01') && $date_to == date('Y-m-t')) {
    $active_filter = 'month';
} elseif ($date_from == date('Y-01-01') && $date_to == date('Y-12-31')) {
    $active_filter = 'year';
}

// ===== Pilihan pengelompokan untuk rekap & print — sekarang bisa pilih lebih dari satu (checkbox) =====
$group_options = [
    'jenis' => ['label' => 'Jenis Produk',   'column' => 'jenis'],
    'nama'  => ['label' => 'Nama Pelanggan', 'column' => 'nama'],
    'bulan' => ['label' => 'Bulan',          'column' => "DATE_FORMAT(tanggal, '%Y-%m')"],
];

// Terima format baru (array dari checkbox: group_by[]=jenis&group_by[]=nama)
// maupun format lama (string tunggal) supaya link/bookmark lama tetap jalan.
//
// Default "Jenis Produk" HANYA dipakai saat halaman pertama kali dibuka (belum ada
// filter apapun di URL — ditandai belum ada date_from). Begitu user submit filter,
// checkbox kosong = sengaja gak mau rekap sama sekali (cuma butuh Data Transaksi polos).
$is_first_load = !isset($_GET['date_from']);
$raw_group_by = $_GET['group_by'] ?? ($is_first_load ? ['jenis'] : []);
if (!is_array($raw_group_by)) {
    $raw_group_by = [$raw_group_by];
}
$selected_groups = array_values(array_intersect($raw_group_by, array_keys($group_options)));

// Sama seperti $selected_groups — apakah tabel "Data Transaksi" (detail) ikut
// disertakan saat export/print. Default: ikut, di kunjungan pertama.
$include_detail = $is_first_load ? true : isset($_GET['include_detail']);

// Dipakai form/URL untuk merepresentasikan pilihan group_by[] sebagai query string
$group_by_qs = '';
foreach ($selected_groups as $g) {
    $group_by_qs .= '&group_by[]=' . urlencode($g);
}

// Ubah key rekap jadi label yang enak dibaca (khusus "bulan" diterjemahkan)
function format_group_label($key, $group_by) {
    if ($group_by === 'bulan' && strpos((string)$key, '-') !== false) {
        $bulan_indo = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
        ];
        [$y, $m] = explode('-', $key);
        return ($bulan_indo[(int)$m] ?? $m) . ' ' . $y;
    }
    return (string) $key;
}

// Cetak tombol Prev/Next + nomor halaman — sekarang ada di config.php (dipakai bareng dengan halaman lain juga)


// ===== Bangun kondisi WHERE sekali, dipakai ulang untuk semua query di bawah =====
$where = "tanggal BETWEEN ? AND ?";
$params = [$date_from, $date_to];
$types = "ss";

if (!empty($search)) {
    $where .= " AND (nama LIKE ? OR jenis LIKE ?)";
    $search_param = "%$search%";
    $params[] = $search_param;
    $params[] = $search_param;
    $types .= "ss";
}

// ===== Hitung total data (ringan, cuma COUNT, tidak fetch semua baris) =====
$stmt_count = $conn->prepare("SELECT COUNT(*) as total FROM transaksi WHERE $where");
$stmt_count->bind_param($types, ...$params);
$stmt_count->execute();
$total_rows = (int) $stmt_count->get_result()->fetch_assoc()['total'];
$stmt_count->close();

// ===== PAGINATION =====
$allowed_per_page = [10, 20, 30, 50, 100];
$per_page = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10;
if (!in_array($per_page, $allowed_per_page)) {
    $per_page = 10;
}

$total_pages = max(1, ceil($total_rows / $per_page));

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
if ($page > $total_pages) $page = $total_pages;

$offset = ($page - 1) * $per_page;

// ===== SORTIR TABEL DETAIL (klik header kolom) =====
$sortable_columns = [
    'tanggal' => 'tanggal',
    'nama'    => 'nama',
    'jenis'   => 'jenis',
    'berat'   => 'berat',
    'beli'    => 'beli',
    'jual'    => 'jual',
    'bongkar' => 'bongkar',
    'laba'    => 'laba',
];
$sort_by = isset($_GET['sort_by']) ? $_GET['sort_by'] : 'tanggal';
if (!array_key_exists($sort_by, $sortable_columns)) {
    $sort_by = 'tanggal';
}
$sort_dir = (isset($_GET['sort_dir']) && strtolower($_GET['sort_dir']) === 'asc') ? 'ASC' : 'DESC';
$sort_column = $sortable_columns[$sort_by];

// ===== Query untuk tampilan tabel detail (dengan LIMIT & OFFSET) =====
$sql_page = "SELECT * FROM transaksi WHERE $where ORDER BY $sort_column $sort_dir, id DESC LIMIT ? OFFSET ?";
$params_page = $params;
$types_page = $types . "ii";
$params_page[] = $per_page;
$params_page[] = $offset;

$stmt_page = $conn->prepare($sql_page);
$stmt_page->bind_param($types_page, ...$params_page);
$stmt_page->execute();
$result_page = $stmt_page->get_result();

// ===== PAGINATION khusus tabel rekap (berlaku sama untuk semua grouping yang dipilih) =====
$rekap_allowed_per_page = [10, 20, 30, 50];
$rekap_per_page = isset($_GET['rekap_per_page']) ? (int)$_GET['rekap_per_page'] : 10;
if (!in_array($rekap_per_page, $rekap_allowed_per_page)) {
    $rekap_per_page = 10;
}

// ===== Rekap sesuai SEMUA pengelompokan yang dicentang (jenis / nama / bulan) =====
// $rekap_data berisi satu entri per grouping yang dipilih, masing-masing dengan
// pagination sendiri-sendiri (param URL beda tiap grouping: rekap_page_jenis, dst)
$rekap_data = [];
foreach ($selected_groups as $grp) {
    $col = $group_options[$grp]['column'];
    $label = $group_options[$grp]['label'];

    $stmt_rekap = $conn->prepare("SELECT $col as group_key,
        COUNT(*) as jumlah_transaksi,
        SUM(berat) as total_berat,
        SUM(beli) as total_beli,
        SUM(jual) as total_jual,
        SUM(bongkar) as total_bongkar,
        SUM(laba) as total_laba
    FROM transaksi WHERE $where GROUP BY group_key ORDER BY total_laba DESC");
    $stmt_rekap->bind_param($types, ...$params);
    $stmt_rekap->execute();
    $rows_all = $stmt_rekap->get_result()->fetch_all(MYSQLI_ASSOC); // semua baris (dipakai penuh untuk export)
    $stmt_rekap->close();

    $page_param = 'rekap_page_' . $grp;
    $total_rows_grp = count($rows_all);
    $total_pages_grp = max(1, ceil($total_rows_grp / $rekap_per_page));

    $page_grp = isset($_GET[$page_param]) ? (int)$_GET[$page_param] : 1;
    if ($page_grp < 1) $page_grp = 1;
    if ($page_grp > $total_pages_grp) $page_grp = $total_pages_grp;

    $offset_grp = ($page_grp - 1) * $rekap_per_page;

    $rekap_data[$grp] = [
        'key'         => $grp,
        'label'       => $label,
        'rows_all'    => $rows_all,
        'rows_page'   => array_slice($rows_all, $offset_grp, $rekap_per_page),
        'total_rows'  => $total_rows_grp,
        'total_pages' => $total_pages_grp,
        'page'        => $page_grp,
        'offset'      => $offset_grp,
        'page_param'  => $page_param,
    ];
}

// Query string gabungan halaman aktif SEMUA grouping — dipakai supaya pas pindah
// halaman rekap "Jenis", posisi halaman rekap "Nama"/"Bulan" yang lain tidak reset ke 1
$rekap_page_params_qs = '';
foreach ($rekap_data as $d) {
    $rekap_page_params_qs .= '&' . $d['page_param'] . '=' . $d['page'];
}

// ===== Statistik ringkasan total (bukan per grup) =====
$stmt_stats = $conn->prepare("SELECT 
    COUNT(*) as total_transaksi,
    SUM(berat) as total_berat,
    SUM(beli) as total_beli,
    SUM(jual) as total_jual,
    SUM(bongkar) as total_bongkar,
    SUM(laba) as total_laba
FROM transaksi WHERE $where");
$stmt_stats->bind_param($types, ...$params);
$stmt_stats->execute();
$stats = $stmt_stats->get_result()->fetch_assoc();
$stmt_stats->close();