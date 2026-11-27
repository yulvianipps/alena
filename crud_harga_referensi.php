<?php
require_once 'config.php';
session_start();
checkSessionTimeout();

// Cek login dan role admin
if (!isset($_SESSION['loggedin']) || $_SESSION['role'] != 'admin') {
    redirect('login.php');
}

$csrf_token = generateCSRFToken();

// Bersihkan angka desimal dari MySQL (misal "123.00") jadi "123" biar rapi di form,
// tapi tetap tampilkan desimal kalau memang ada isinya (misal "123.50" tetap "123.5")
function cleanNumber($value) {
    if ($value === '' || $value === null) return '';
    return rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.');
}

$error = '';
$success = '';
$isEdit = false;
$editData = null;

// Menambahkan harga referensi
if (isset($_POST['add'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = "Sesi keamanan tidak valid, silakan coba lagi!";
    }

    $jenis = sanitizeInput($_POST['jenis'] ?? '');
    $harga_beli = filter_var($_POST['harga_beli'] ?? 0, FILTER_VALIDATE_FLOAT);
    $harga_jual = filter_var($_POST['harga_jual'] ?? 0, FILTER_VALIDATE_FLOAT);

    // Validasi
    if (!empty($error)) {
        // CSRF sudah gagal di atas, jangan lanjut proses
    } elseif (empty($jenis) || strlen($jenis) < 3) {
        $error = "Jenis produk harus diisi minimal 3 karakter!";
    } elseif ($harga_beli === false || $harga_beli <= 0) {
        $error = "Harga beli harus berupa angka positif!";
    } elseif ($harga_jual === false || $harga_jual <= 0) {
        $error = "Harga jual harus berupa angka positif!";
    } elseif ($harga_jual <= $harga_beli) {
        $error = "Harga jual harus lebih besar dari harga beli!";
    } else {
        // Cek duplikasi jenis
        $stmt_check = $conn->prepare("SELECT id FROM harga_referensi WHERE jenis = ?");
        $stmt_check->bind_param("s", $jenis);
        $stmt_check->execute();
        $result_check = $stmt_check->get_result();
        
        if ($result_check->num_rows > 0) {
            $error = "Jenis produk '$jenis' sudah ada!";
        } else {
            $stmt = $conn->prepare("INSERT INTO harga_referensi (jenis, harga_beli, harga_jual) VALUES (?, ?, ?)");
            $stmt->bind_param("sdd", $jenis, $harga_beli, $harga_jual);
            
            if ($stmt->execute()) {
                $success = "Harga referensi berhasil ditambahkan!";
            } else {
                $error = "Terjadi kesalahan saat menyimpan data!";
                error_log("Insert error: " . $stmt->error);
            }
            $stmt->close();
        }
        $stmt_check->close();
    }
}

// Menghapus harga referensi
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = "Sesi keamanan tidak valid, silakan coba lagi!";
    } else {
        $id = filter_var($_POST['delete_id'], FILTER_VALIDATE_INT);

        if ($id) {
            // Cek apakah ada transaksi yang menggunakan jenis ini
            $stmt_check = $conn->prepare("SELECT COUNT(*) as count FROM transaksi t 
                                           JOIN harga_referensi hr ON t.jenis = hr.jenis 
                                           WHERE hr.id = ?");
            $stmt_check->bind_param("i", $id);
            $stmt_check->execute();
            $result_check = $stmt_check->get_result();
            $row_check = $result_check->fetch_assoc();

            if ($row_check['count'] > 0) {
                $error = "Tidak dapat menghapus! Masih ada " . $row_check['count'] . " transaksi yang menggunakan jenis produk ini.";
            } else {
                $stmt = $conn->prepare("DELETE FROM harga_referensi WHERE id = ?");
                $stmt->bind_param("i", $id);

                if ($stmt->execute()) {
                    $stmt->close();
                    $stmt_check->close();
                    header("Location: crud_harga_referensi.php?success=deleted");
                    exit;
                } else {
                    $error = "Terjadi kesalahan saat menghapus data!";
                    $stmt->close();
                }
            }
            $stmt_check->close();
        }
    }
}

// Mengambil data harga referensi untuk edit
if (isset($_GET['edit'])) {
    $id = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
    
    if ($id) {
        $stmt = $conn->prepare("SELECT * FROM harga_referensi WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            $editData = $result->fetch_assoc();
            $isEdit = true;
        }
        $stmt->close();
    }
}

// Update harga referensi setelah edit
if (isset($_POST['update'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = "Sesi keamanan tidak valid, silakan coba lagi!";
    }

    $id = filter_var($_POST['id'], FILTER_VALIDATE_INT);
    $jenis = sanitizeInput($_POST['jenis'] ?? '');
    $harga_beli = filter_var($_POST['harga_beli'] ?? 0, FILTER_VALIDATE_FLOAT);
    $harga_jual = filter_var($_POST['harga_jual'] ?? 0, FILTER_VALIDATE_FLOAT);

    // Supaya kalau validasi gagal di bawah, form tetap tampil dalam mode Edit
    // dengan nilai yang baru saja diketik user (bukan kosong, bukan data lama dari DB)
    $isEdit = true;
    $editData = [
        'id' => $id,
        'jenis' => $jenis,
        'harga_beli' => $_POST['harga_beli'] ?? '',
        'harga_jual' => $_POST['harga_jual'] ?? '',
    ];

    // Validasi
    if (!empty($error)) {
        // CSRF sudah gagal di atas, jangan lanjut proses
    } elseif (empty($jenis) || strlen($jenis) < 3) {
        $error = "Jenis produk harus diisi minimal 3 karakter!";
    } elseif ($harga_beli === false || $harga_beli <= 0) {
        $error = "Harga beli harus berupa angka positif!";
    } elseif ($harga_jual === false || $harga_jual <= 0) {
        $error = "Harga jual harus berupa angka positif!";
    } elseif ($harga_jual <= $harga_beli) {
        $error = "Harga jual harus lebih besar dari harga beli!";
    } else {
        // Cek duplikasi jenis (kecuali data yang sedang diedit)
        $stmt_check = $conn->prepare("SELECT id FROM harga_referensi WHERE jenis = ? AND id != ?");
        $stmt_check->bind_param("si", $jenis, $id);
        $stmt_check->execute();
        $result_check = $stmt_check->get_result();
        
        if ($result_check->num_rows > 0) {
            $error = "Jenis produk '$jenis' sudah ada!";
        } else {
            $stmt = $conn->prepare("UPDATE harga_referensi SET jenis=?, harga_beli=?, harga_jual=? WHERE id=?");
            $stmt->bind_param("sddi", $jenis, $harga_beli, $harga_jual, $id);

            if ($stmt->execute()) {
                $success = "Harga referensi berhasil diperbarui!";
                $isEdit = false;
                $editData = null;
                // Redirect untuk clear URL
                header("Location: crud_harga_referensi.php?success=updated");
                exit;
            } else {
                $error = "Terjadi kesalahan saat memperbarui data!";
                error_log("Update harga_referensi error: " . $stmt->error);
            }
            $stmt->close();
        }
        $stmt_check->close();
    }
}

// Ambil kata kunci pencarian (filter berdasarkan nama jenis produk)
$search = isset($_GET['search']) ? sanitizeInput($_GET['search']) : '';

// ===== SORTING =====
// Kolom yang boleh dipakai untuk sort — di-whitelist supaya aman dari SQL injection
// (nama kolom tidak bisa di-bind_param seperti value biasa, jadi validasi manual)
$allowed_sort = ['jenis', 'harga_beli', 'harga_jual'];
$sort = isset($_GET['sort']) && in_array($_GET['sort'], $allowed_sort) ? $_GET['sort'] : 'jenis';
$dir = isset($_GET['dir']) && strtolower($_GET['dir']) === 'desc' ? 'DESC' : 'ASC';
$next_dir = ($dir === 'ASC') ? 'desc' : 'asc'; // dipakai di link header, biar klik lagi = kebalikannya

// Mengambil total data (buat stats card & hitung total halaman) — ikut filter search
if (!empty($search)) {
    $search_param = "%$search%";
    $stmt_total = $conn->prepare("SELECT COUNT(*) as total FROM harga_referensi WHERE jenis LIKE ?");
    $stmt_total->bind_param("s", $search_param);
    $stmt_total->execute();
    $total_produk = $stmt_total->get_result()->fetch_assoc()['total'];
    $stmt_total->close();
} else {
    $total_produk = $conn->query("SELECT COUNT(*) as total FROM harga_referensi")->fetch_assoc()['total'];
}

// ===== PAGINATION =====
$allowed_per_page = [10, 20, 30, 50];
$per_page = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10;
if (!in_array($per_page, $allowed_per_page)) {
    $per_page = 10;
}

$total_pages = max(1, ceil($total_produk / $per_page));

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
if ($page > $total_pages) $page = $total_pages;

$offset = ($page - 1) * $per_page;

// Mengambil data harga referensi (sesuai halaman & sort yang aktif) — ikut filter search
// $sort & $dir sudah di-whitelist di atas, aman untuk disisipkan langsung ke SQL
if (!empty($search)) {
    $search_param = "%$search%";
    $stmt_list = $conn->prepare("SELECT * FROM harga_referensi WHERE jenis LIKE ? ORDER BY $sort $dir LIMIT ? OFFSET ?");
    $stmt_list->bind_param("sii", $search_param, $per_page, $offset);
} else {
    $stmt_list = $conn->prepare("SELECT * FROM harga_referensi ORDER BY $sort $dir LIMIT ? OFFSET ?");
    $stmt_list->bind_param("ii", $per_page, $offset);
}
$stmt_list->execute();
$result = $stmt_list->get_result();

// Handle success message dari redirect
if (isset($_GET['success']) && $_GET['success'] === 'updated') {
    $success = "Harga referensi berhasil diperbarui!";
} elseif (isset($_GET['success']) && $_GET['success'] === 'deleted') {
    $success = "Harga referensi berhasil dihapus!";
}

// Helper untuk bikin link header sortable — mempertahankan search & per_page,
// tapi selalu balik ke halaman 1 kalau urutan sort diganti
function sortLink($column, $label, $currentSort, $currentDir, $nextDir, $search, $per_page) {
    $isActive = ($currentSort === $column);
    $icon = '';
    if ($isActive) {
        $icon = $currentDir === 'ASC' ? ' <i class="bi bi-caret-up-fill"></i>' : ' <i class="bi bi-caret-down-fill"></i>';
    } else {
        $icon = ' <i class="bi bi-caret-up text-muted" style="opacity:0.3;"></i>';
    }
    $url = '?sort=' . urlencode($column) . '&dir=' . urlencode($nextDir)
         . '&search=' . urlencode($search) . '&per_page=' . urlencode($per_page);
    $activeClass = $isActive ? 'text-decoration-underline' : '';
    return "<a href=\"$url\" class=\"text-dark $activeClass\" style=\"cursor:pointer;\">$label$icon</a>";
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="logo.png">
    <title>Manajemen Harga Referensi - Sistem Transaksi ALENA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="style-v2.css">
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

<!-- Modal Konfirmasi Hapus Harga Referensi -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 15px; border: none; overflow: hidden;">
            <div class="modal-body text-center p-4">
                <div style="width: 70px; height: 70px; border-radius: 50%; background: linear-gradient(135deg, #f5576c 0%, #f093fb 100%); display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                    <i class="bi bi-trash-fill" style="font-size: 2rem; color: white;"></i>
                </div>
                <h5 class="mb-2">Hapus Harga Referensi?</h5>
                <p class="text-muted mb-4">Yakin ingin menghapus <strong id="deleteItemName">item ini</strong>? Tindakan ini tidak bisa dibatalkan.</p>
                <div class="d-flex gap-2 justify-content-center">
                    <button type="button" class="btn btn-cancel px-4" data-bs-dismiss="modal">
                        Batal
                    </button>
                    <button type="button" class="btn btn-submit px-4" style="background: var(--danger);" id="confirmDeleteBtn">
                        Ya, Hapus
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>


<!-- Modal Konfirmasi Simpan Harga Referensi -->
<div class="modal fade" id="confirmSaveHargaModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 15px; border: none; overflow: hidden;">
            <div class="modal-body text-center p-4">
                <div style="width: 70px; height: 70px; border-radius: 50%; background: linear-gradient(135deg, #6F7F3D 0%, #38ef7d 100%); display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                    <i class="bi bi-<?= $isEdit ? 'save-fill' : 'plus-circle-fill' ?>" style="font-size: 2rem; color: white;"></i>
                </div>
                <h5 class="mb-2"><?= $isEdit ? 'Update Harga Referensi?' : 'Tambah Harga Referensi?' ?></h5>
                <p class="text-muted mb-4">
                    Konfirmasi <?= $isEdit ? 'perubahan' : 'penambahan' ?> harga untuk jenis produk berikut:
                </p>
                <div class="text-start mb-4" style="background: var(--paper); border-radius: 8px; padding: 14px 18px; font-size: 0.9rem;">
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Jenis Produk</span><strong id="confirmJenis">-</strong></div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Harga Beli</span><strong id="confirmHargaBeli">-</strong></div>
                    <div class="d-flex justify-content-between"><span class="text-muted">Harga Jual</span><strong id="confirmHargaJual">-</strong></div>
                </div>
                <div class="d-flex gap-2 justify-content-center">
                    <button type="button" class="btn btn-cancel px-4" data-bs-dismiss="modal">
                        Batal
                    </button>
                    <button type="button" class="btn btn-submit px-4" id="confirmSaveHargaBtn">
                        <?= $isEdit ? 'Ya, Update' : 'Ya, Tambah' ?>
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
                    <li class="nav-item">
                        <a class="nav-link" href="dashboard.php">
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
                        <a class="nav-link active" href="crud_harga_referensi.php">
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
        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="dashboard.php"><i class="bi bi-house"></i> Dashboard</a></li>
                <li class="breadcrumb-item active">Harga Referensi</li>
            </ol>
        </nav>

        <!-- Stats Card -->
        <div class="row">
            <div class="col-md-4">
                <div class="stats-card stats-card-primary">
                    <div class="stats-icon"><i class="bi bi-tag-fill"></i></div>
                    <div class="stats-label">Total Produk</div>
                    <div class="stats-value"><?= $total_produk ?></div>
                </div>
            </div>
        </div>

        <!-- Form Card -->
        <div class="card">
            <div class="card-header">
                <h4>
                    <i class="bi bi-<?= $isEdit ? 'pencil-square' : 'plus-circle' ?>"></i>
                    <?= $isEdit ? 'Edit' : 'Tambah' ?> Harga Referensi
                </h4>
            </div>
            <div class="card-body p-4">
                <?php if (!empty($error)): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-exclamation-triangle-fill"></i> <?= $error ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>
                
                <?php if (!empty($success)): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="bi bi-check-circle-fill"></i> <?= $success ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <?php if ($isEdit): ?>
                    <div class="edit-mode-indicator">
                        <span><i class="bi bi-pencil-square"></i> Mode Edit: <?= htmlspecialchars($editData['jenis']) ?></span>
                        <a href="crud_harga_referensi.php" class="btn btn-sm btn-light">
                            <i class="bi bi-x-circle"></i> Batal
                        </a>
                    </div>
                <?php endif; ?>

                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <?php if ($isEdit): ?>
                        <input type="hidden" name="id" value="<?= $editData['id'] ?>">
                    <?php endif; ?>
                    
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label for="jenis" class="form-label">
                                <i class="bi bi-box-seam"></i> Jenis Produk
                            </label>
                            <input type="text" class="form-control" id="jenis" name="jenis" 
                                   value="<?= $isEdit ? htmlspecialchars($editData['jenis']) : '' ?>" 
                                   placeholder="Contoh: Kayu Bakar, Batako" required minlength="3">
                        </div>
                        
                        <div class="col-md-4 mb-3">
                            <label for="harga_beli" class="form-label">
                                <i class="bi bi-cash-stack"></i> Harga Beli (Rp/kg)
                            </label>
                            <input type="number" class="form-control" id="harga_beli" name="harga_beli" 
                                   value="<?= $isEdit ? htmlspecialchars(cleanNumber($editData['harga_beli'])) : '' ?>" 
                                   placeholder="0" step="0.01" min="1" required>
                        </div>
                        
                        <div class="col-md-4 mb-3">
                            <label for="harga_jual" class="form-label">
                                <i class="bi bi-cash-coin"></i> Harga Jual (Rp/kg)
                            </label>
                            <input type="number" class="form-control" id="harga_jual" name="harga_jual" 
                                   value="<?= $isEdit ? htmlspecialchars(cleanNumber($editData['harga_jual'])) : '' ?>" 
                                   placeholder="0" step="0.01" min="1" required>
                        </div>
                    </div>

                    <div class="d-flex gap-2">
                        <?php if ($isEdit): ?>
                            <input type="hidden" name="update" value="1">
                            <button type="button" class="btn btn-submit" id="btnSubmitHarga">
                                <i class="bi bi-save"></i> Update Harga Referensi
                            </button>
                            <a href="crud_harga_referensi.php" class="btn btn-cancel">
                                <i class="bi bi-x-circle"></i> Batal
                            </a>
                        <?php else: ?>
                            <input type="hidden" name="add" value="1">
                            <button type="button" class="btn btn-submit" id="btnSubmitHarga">
                                <i class="bi bi-plus-circle"></i> Tambah Harga Referensi
                            </button>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>

        <!-- Table Card -->
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h4 class="mb-0"><i class="bi bi-list-ul"></i> Daftar Harga Referensi (<?= $total_produk ?>)</h4>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <form method="GET" action="" class="d-flex align-items-center gap-2" id="searchForm">
                            <input type="hidden" name="per_page" value="<?= $per_page ?>">
                            <input type="hidden" name="sort" value="<?= htmlspecialchars($sort) ?>">
                            <input type="hidden" name="dir" value="<?= strtolower($dir) ?>">
                            <div class="input-group input-group-sm" style="width:auto;">
                                <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                                <input type="text" name="search" id="searchInput" class="form-control" style="min-width:180px;"
                                       placeholder="Cari jenis produk..." value="<?= htmlspecialchars($search) ?>">
                            </div>
                            <button type="submit" class="btn btn-sm btn-submit" id="btnSearchHarga">Cari</button>
                            <?php if (!empty($search)): ?>
                                <a href="crud_harga_referensi.php" class="btn btn-sm btn-cancel">
                                    <i class="bi bi-x-circle"></i>
                                </a>
                            <?php endif; ?>
                        </form>
                        <form method="GET" action="" class="d-flex align-items-center gap-2" id="perPageForm">
                            <input type="hidden" name="search" value="<?= htmlspecialchars($search) ?>">
                            <input type="hidden" name="sort" value="<?= htmlspecialchars($sort) ?>">
                            <input type="hidden" name="dir" value="<?= strtolower($dir) ?>">
                            <label class="mb-0 small">Tampilkan:</label>
                            <select name="per_page" class="form-select form-select-sm" style="width:auto;" onchange="document.getElementById('perPageForm').submit()">
                                <?php foreach ($allowed_per_page as $opt): ?>
                                    <option value="<?= $opt ?>" <?= $per_page == $opt ? 'selected' : '' ?>><?= $opt ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    </div>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th width="10%">No</th>
                                <th width="30%"><?= sortLink('jenis', 'Jenis Produk', $sort, $dir, $next_dir, $search, $per_page) ?></th>
                                <th width="25%"><?= sortLink('harga_beli', 'Harga Beli', $sort, $dir, $next_dir, $search, $per_page) ?></th>
                                <th width="25%"><?= sortLink('harga_jual', 'Harga Jual', $sort, $dir, $next_dir, $search, $per_page) ?></th>
                                <th width="10%" class="text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            if ($result && $result->num_rows > 0) {
                                $no = $offset + 1;
                                while ($row = $result->fetch_assoc()) {
                                    $jenisJsSafe = htmlspecialchars(addslashes($row['jenis']), ENT_QUOTES);
                                    echo "<tr>
                                            <td><strong>$no</strong></td>
                                            <td>
                                                <i class='bi bi-box-seam text-primary'></i> 
                                                <strong>" . htmlspecialchars($row['jenis']) . "</strong>
                                            </td>
                                            <td>" . formatRupiah($row['harga_beli']) . "</td>
                                            <td>" . formatRupiah($row['harga_jual']) . "</td>
                                            <td class='text-center'>
                                                <a href='crud_harga_referensi.php?edit=" . $row['id'] . "' 
                                                   class='btn btn-edit btn-action' 
                                                   title='Edit'>
                                                    <i class='bi bi-pencil'></i>
                                                </a>
                                                <form method='POST' action='crud_harga_referensi.php' style='display:inline;' class='deleteForm'>
                                                    <input type='hidden' name='delete_id' value='" . $row['id'] . "'>
                                                    <input type='hidden' name='csrf_token' value='" . htmlspecialchars($csrf_token) . "'>
                                                    <button type='button' class='btn btn-delete btn-action' title='Hapus' onclick='confirmDelete(this, \"$jenisJsSafe\")'>
                                                        <i class='bi bi-trash'></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>";
                                    $no++;
                                }
                            } else {
                                if (!empty($search)) {
                                    echo "<tr>
                                            <td colspan='5'>
                                                <div class='empty-state'>
                                                    <i class='bi bi-search'></i>
                                                    <h5>Tidak Ditemukan</h5>
                                                    <p>Tidak ada jenis produk yang cocok dengan pencarian '" . htmlspecialchars($search) . "'</p>
                                                </div>
                                            </td>
                                        </tr>";
                                } else {
                                    echo "<tr>
                                            <td colspan='5'>
                                                <div class='empty-state'>
                                                    <i class='bi bi-inbox'></i>
                                                    <h5>Belum Ada Data</h5>
                                                    <p>Silakan tambahkan harga referensi produk Anda</p>
                                                </div>
                                            </td>
                                        </tr>";
                                }
                            }
                            ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($total_pages > 1): ?>
                <div class="d-flex justify-content-between align-items-center p-3 flex-wrap gap-2">
                    <small class="text-muted">
                        Menampilkan <?= $offset + 1 ?>–<?= min($offset + $per_page, $total_produk) ?> dari <?= $total_produk ?> produk
                    </small>
                    <?php
                    $base_url = '?per_page=' . $per_page . '&search=' . urlencode($search) . '&sort=' . urlencode($sort) . '&dir=' . strtolower($dir);
                    render_pagination($page, $total_pages, $base_url, 'page');
                    ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Auto-dismiss alerts after 5 seconds
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                const bsAlert = new bootstrap.Alert(alert);
                bsAlert.close();
            });
        }, 5000);

        // ===== Modal Konfirmasi Simpan Harga Referensi =====
        const btnSubmitHarga = document.getElementById('btnSubmitHarga');
        if (btnSubmitHarga) {
            btnSubmitHarga.addEventListener('click', function() {
                const form = btnSubmitHarga.closest('form');
                const jenisInput = document.getElementById('jenis');
                const hargaBeliInput = document.getElementById('harga_beli');
                const hargaJualInput = document.getElementById('harga_jual');

                // Jalankan validasi HTML5 bawaan (required, minlength, dll) dulu
                if (!form.reportValidity()) {
                    return;
                }

                const hargaBeli = parseFloat(hargaBeliInput.value);
                const hargaJual = parseFloat(hargaJualInput.value);

                if (hargaJual <= hargaBeli) {
                    alert('Harga jual harus lebih besar dari harga beli!');
                    hargaJualInput.focus();
                    return;
                }

                // Isi ringkasan di modal konfirmasi
                document.getElementById('confirmJenis').textContent = jenisInput.value;
                document.getElementById('confirmHargaBeli').textContent = formatRupiahHarga(hargaBeli);
                document.getElementById('confirmHargaJual').textContent = formatRupiahHarga(hargaJual);

                const confirmModal = new bootstrap.Modal(document.getElementById('confirmSaveHargaModal'));
                confirmModal.show();
            });

            document.getElementById('confirmSaveHargaBtn').addEventListener('click', function() {
                btnSubmitHarga.disabled = true;
                btnSubmitHarga.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Menyimpan...';
                btnSubmitHarga.closest('form').submit();
            });
        }

        function formatRupiahHarga(angka) {
            return 'Rp ' + Math.round(angka).toLocaleString('id-ID');
        }

        // Smooth scroll to form when edit
        <?php if ($isEdit): ?>
        window.scrollTo({
            top: 0,
            behavior: 'smooth'
        });
        <?php endif; ?>

        // ===== Modal Konfirmasi Hapus =====
        let formToDelete = null;

        function confirmDelete(button, itemName) {
            formToDelete = button.closest('form');
            document.getElementById('deleteItemName').textContent = itemName;
            const deleteModal = new bootstrap.Modal(document.getElementById('deleteModal'));
            deleteModal.show();
        }

        document.getElementById('confirmDeleteBtn').addEventListener('click', function() {
            if (formToDelete) {
                formToDelete.submit();
            }
        });

        // ===== Loading state saat form pencarian harga referensi disubmit =====
        document.getElementById('searchForm').addEventListener('submit', function() {
            const btn = document.getElementById('btnSearchHarga');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
        });

        // ===== Auto-search: submit otomatis 500ms setelah berhenti mengetik =====
        // Tombol "Cari" tetap ada untuk yang lebih suka klik manual / aksesibilitas.
        (function() {
            const searchInput = document.getElementById('searchInput');
            const searchForm = document.getElementById('searchForm');
            let debounceTimer = null;

            searchInput.addEventListener('input', function() {
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(function() {
                    searchForm.requestSubmit ? searchForm.requestSubmit() : searchForm.submit();
                }, 500);
            });
        })();
    </script>
</body>
</html>