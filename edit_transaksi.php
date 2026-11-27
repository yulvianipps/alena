<?php
require_once 'config.php';
session_start();
checkSessionTimeout();

// Cek login
if (!isset($_SESSION['loggedin'])) {
    redirect('login.php');
}

$csrf_token = generateCSRFToken();

$error = '';
$row = null;

// Cek apakah ID transaksi ada
if (!isset($_GET['id'])) {
    redirect('dashboard.php', 'ID transaksi tidak valid!', 'error');
}

$id = filter_var($_GET['id'], FILTER_VALIDATE_INT);
if (!$id) {
    redirect('dashboard.php', 'ID transaksi tidak valid!', 'error');
}

// CEK APAKAH KOLOM SNAPSHOT SUDAH ADA
$check_column = $conn->query("SHOW COLUMNS FROM transaksi LIKE 'harga_beli_snapshot'");
$snapshot_exists = ($check_column->num_rows > 0);

// Ambil data transaksi berdasarkan ID
$stmt = $conn->prepare("SELECT * FROM transaksi WHERE id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows > 0) {
    $row = $result->fetch_assoc();
    
    // Jika kolom snapshot tidak ada, set default value dari harga referensi
    if (!$snapshot_exists || !isset($row['harga_beli_snapshot']) || $row['harga_beli_snapshot'] == 0) {
        $stmt_harga = $conn->prepare("SELECT harga_beli, harga_jual FROM harga_referensi WHERE jenis = ?");
        $stmt_harga->bind_param("s", $row['jenis']);
        $stmt_harga->execute();
        $result_harga = $stmt_harga->get_result();
        
        if ($result_harga->num_rows > 0) {
            $row_harga = $result_harga->fetch_assoc();
            $row['harga_beli_snapshot'] = $row_harga['harga_beli'];
            $row['harga_jual_snapshot'] = $row_harga['harga_jual'];
        }
        $stmt_harga->close();
    }
} else {
    redirect('dashboard.php', 'Data transaksi tidak ditemukan!', 'error');
}
$stmt->close();

// Proses update data transaksi
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_transaksi'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = "Sesi keamanan tidak valid, silakan coba lagi!";
    }

    $tanggal = sanitizeInput($_POST['tanggal'] ?? '');
    $nama = sanitizeInput($_POST['nama'] ?? '');
    $jenis = sanitizeInput($_POST['jenis'] ?? '');
    $berat = filter_var($_POST['berat'] ?? 0, FILTER_VALIDATE_FLOAT);
    $bongkar = filter_var($_POST['bongkar'] ?? 0, FILTER_VALIDATE_FLOAT);

    // Validasi input
    if (!empty($error)) {
        // CSRF sudah gagal di atas, jangan lanjut proses
    } elseif (!validateDate($tanggal)) {
        $error = "Format tanggal tidak valid!";
    } elseif (empty($nama) || strlen($nama) < 3) {
        $error = "Nama harus diisi minimal 3 karakter!";
    } elseif ($berat === false || $berat <= 0) {
        $error = "Berat harus berupa angka positif!";
    } elseif ($bongkar === false || $bongkar < 0) {
        $error = "Bongkar harus berupa angka positif atau 0!";
    } else {
        // Default: gunakan harga snapshot yang tersimpan (frozen)
        $harga_beli = $row['harga_beli_snapshot'] ?? 0;
        $harga_jual = $row['harga_jual_snapshot'] ?? 0;

        // Jika jenis produk berubah, ambil harga baru dari referensi
        if ($jenis !== $row['jenis']) {
            $stmt_harga = $conn->prepare("SELECT harga_beli, harga_jual FROM harga_referensi WHERE jenis = ?");
            $stmt_harga->bind_param("s", $jenis);
            $stmt_harga->execute();
            $result_harga = $stmt_harga->get_result();

            if ($result_harga->num_rows > 0) {
                $row_harga = $result_harga->fetch_assoc();
                $harga_beli = $row_harga['harga_beli'];
                $harga_jual = $row_harga['harga_jual'];
            } else {
                $error = "Jenis produk tidak ditemukan dalam daftar harga referensi!";
            }
            $stmt_harga->close();
        }

        // Jika harga masih 0, coba ambil dari referensi
        if (($harga_beli == 0 || $harga_jual == 0) && empty($error)) {
            $stmt_harga = $conn->prepare("SELECT harga_beli, harga_jual FROM harga_referensi WHERE jenis = ?");
            $stmt_harga->bind_param("s", $jenis);
            $stmt_harga->execute();
            $result_harga = $stmt_harga->get_result();

            if ($result_harga->num_rows > 0) {
                $row_harga = $result_harga->fetch_assoc();
                $harga_beli = $row_harga['harga_beli'];
                $harga_jual = $row_harga['harga_jual'];
            }
            $stmt_harga->close();
        }

        if (empty($error)) {
            // Hitung beli, jual, dan laba
            $beli = $harga_beli * $berat;
            $jual = $harga_jual * $berat;
            $laba = $jual - $beli + $bongkar;

            // Update - CEK APAKAH KOLOM SNAPSHOT ADA
            if ($snapshot_exists) {
                // DENGAN SNAPSHOT
                $stmt_update = $conn->prepare(
                    "UPDATE transaksi SET tanggal=?, nama=?, jenis=?, harga_beli_snapshot=?, harga_jual_snapshot=?, berat=?, beli=?, jual=?, laba=?, bongkar=? WHERE id=?"
                );
                $stmt_update->bind_param(
                    "sssdddddddi",
                    $tanggal, $nama, $jenis, $harga_beli, $harga_jual, $berat, $beli, $jual, $laba, $bongkar, $id
                );
            } else {
                // TANPA SNAPSHOT (Cara Lama)
                $stmt_update = $conn->prepare(
                    "UPDATE transaksi SET tanggal=?, nama=?, jenis=?, berat=?, beli=?, jual=?, laba=?, bongkar=? WHERE id=?"
                );
                $stmt_update->bind_param(
                    "sssddddi",
                    $tanggal, $nama, $jenis, $berat, $beli, $jual, $laba, $bongkar, $id
                );
            }

            if ($stmt_update->execute()) {
                redirect('dashboard.php', 'Transaksi berhasil diperbarui!', 'success');
            } else {
                $error = "Terjadi kesalahan saat memperbarui data. Silakan coba lagi.";
                error_log("Update error: " . $stmt_update->error);
            }
            $stmt_update->close();
        }
    }
}

// Ambil semua jenis produk dari harga referensi untuk dropdown
$sql_jenis = "SELECT jenis, harga_beli, harga_jual FROM harga_referensi ORDER BY jenis";
$result_jenis = $conn->query($sql_jenis);
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="logo.png">
    <title>Edit Transaksi - Sistem Transaksi ALENA</title>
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

<!-- Modal Konfirmasi Update Transaksi -->
<div class="modal fade" id="confirmUpdateTransaksiModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 15px; border: none; overflow: hidden;">
            <div class="modal-body text-center p-4">
                <div style="width: 70px; height: 70px; border-radius: 50%; background: linear-gradient(135deg, #6F7F3D 0%, #38ef7d 100%); display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                    <i class="bi bi-save-fill" style="font-size: 2rem; color: white;"></i>
                </div>
                <h5 class="mb-2">Update Transaksi?</h5>
                <p class="text-muted mb-4">Periksa kembali perubahan sebelum disimpan.</p>
                <div class="text-start mb-4" style="background: var(--paper); border-radius: 8px; padding: 14px 18px; font-size: 0.9rem;">
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Nama</span><strong id="confirmNamaEdit">-</strong></div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Jenis</span><strong id="confirmJenisEdit">-</strong></div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Berat</span><strong id="confirmBeratEdit">-</strong></div>
                    <div class="d-flex justify-content-between"><span class="text-muted">Estimasi Laba</span><strong id="confirmLabaEdit" style="color: var(--accent-dark);">-</strong></div>
                </div>
                <div class="d-flex gap-2 justify-content-center">
                    <button type="button" class="btn btn-cancel px-4" data-bs-dismiss="modal">
                        Batal
                    </button>
                    <button type="button" class="btn btn-submit px-4" id="confirmUpdateTransaksiBtn">
                        Ya, Update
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
        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="dashboard.php"><i class="bi bi-house"></i> Dashboard</a></li>
                <li class="breadcrumb-item active">Edit Transaksi</li>
            </ol>
        </nav>

        <div class="card">
            <div class="card-header">
                <h4><i class="bi bi-pencil-square"></i> Edit Transaksi #<?= $row['nomor_transaksi'] ?></h4>
            </div>
            <div class="card-body p-4">
                <!-- Info Box -->
                <?php if ($snapshot_exists): ?>
                <div class="info-box">
                    <i class="bi bi-lock-fill"></i>
                    <strong>Harga Terkunci:</strong> Transaksi ini menggunakan harga saat transaksi dibuat 
                    (Beli: <?= formatRupiah($row['harga_beli_snapshot']) ?> | 
                    Jual: <?= formatRupiah($row['harga_jual_snapshot']) ?>). 
                    Harga ini tidak akan berubah meskipun harga referensi diupdate. 
                    <em>Kecuali Anda mengganti jenis produk.</em>
                </div>
                <?php else: ?>
                <div class="alert alert-warning">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <strong>Perhatian:</strong> Fitur Price Snapshot belum aktif. Harga akan diambil dari harga referensi saat ini.
                </div>
                <?php endif; ?>

                <?php if (!empty($error)): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-exclamation-triangle-fill"></i> <?= $error ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <form method="POST" action="" id="editForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="tanggal" class="form-label">
                                <i class="bi bi-calendar3"></i> Tanggal
                            </label>
                            <input type="date" class="form-control" id="tanggal" name="tanggal" 
                                   value="<?= htmlspecialchars($row['tanggal']) ?>" required>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="nama" class="form-label">
                                <i class="bi bi-person"></i> Nama
                            </label>
                            <input type="text" class="form-control" id="nama" name="nama" 
                                   value="<?= htmlspecialchars($row['nama']) ?>" 
                                   placeholder="Masukkan nama pelanggan" required minlength="3">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="jenis" class="form-label">
                            <i class="bi bi-box-seam"></i> Jenis Produk
                        </label>
                        <select class="form-select" name="jenis" id="jenis" required>
                            <option value="">-- Pilih Jenis Produk --</option>
                            <?php
                            if ($result_jenis && $result_jenis->num_rows > 0) {
                                while ($row_jenis = $result_jenis->fetch_assoc()) {
                                    $selected = ($row_jenis['jenis'] == $row['jenis']) ? 'selected' : '';
                                    echo "<option value='" . htmlspecialchars($row_jenis['jenis']) . "' 
                                          data-beli='" . $row_jenis['harga_beli'] . "' 
                                          data-jual='" . $row_jenis['harga_jual'] . "' 
                                          data-original='" . ($row_jenis['jenis'] == $row['jenis'] ? 'true' : 'false') . "' $selected>" 
                                          . htmlspecialchars($row_jenis['jenis']) . "</option>";
                                }
                            }
                            ?>
                        </select>
                        <div id="productInfo" class="product-info">
                            <small>
                                <i class="bi bi-lock-fill text-success"></i> <strong>Harga Terkunci:</strong> 
                                <span id="hargaBeli"><?= formatRupiah($row['harga_beli_snapshot']) ?></span> | 
                                <strong>Jual:</strong> <span id="hargaJual"><?= formatRupiah($row['harga_jual_snapshot']) ?></span>
                            </small>
                        </div>
                        <div id="newPriceWarning" class="alert alert-warning mt-2" style="display: none;">
                            <i class="bi bi-exclamation-triangle-fill"></i> 
                            <strong>Perhatian!</strong> Anda mengganti jenis produk. Harga baru akan digunakan:
                            <strong>Beli:</strong> <span id="newHargaBeli">-</span> | 
                            <strong>Jual:</strong> <span id="newHargaJual">-</span>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="berat" class="form-label">
                                <i class="bi bi-speedometer"></i> Berat (kg)
                            </label>
                            <input type="number" class="form-control" id="berat" name="berat" 
                                   value="<?= htmlspecialchars($row['berat']) ?>" 
                                   placeholder="0" step="0.01" min="0.01" required>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="bongkar" class="form-label">
                                <i class="bi bi-truck"></i> Biaya Bongkar (Rp)
                            </label>
                            <input type="number" class="form-control" id="bongkar" name="bongkar" 
                                   value="<?= htmlspecialchars($row['bongkar']) ?>" 
                                   placeholder="0" step="0.01" min="0" required>
                        </div>
                    </div>

                    <!-- Calculation Preview -->
                    <div class="calculation-preview" id="calcPreview">
                        <h6 class="mb-3"><i class="bi bi-calculator"></i> Preview Perhitungan</h6>
                        <div class="calculation-row">
                            <span>Nilai Beli:</span>
                            <span id="previewBeli">Rp 0</span>
                        </div>
                        <div class="calculation-row">
                            <span>Nilai Jual:</span>
                            <span id="previewJual">Rp 0</span>
                        </div>
                        <div class="calculation-row">
                            <span>Biaya Bongkar:</span>
                            <span id="previewBongkar">Rp 0</span>
                        </div>
                        <div class="calculation-row">
                            <span>Estimasi Laba:</span>
                            <span id="previewLaba">Rp 0</span>
                        </div>
                    </div>

                    <input type="hidden" name="update_transaksi" value="1">
                    <div class="d-flex gap-2 mt-4">
                        <button type="button" class="btn btn-submit" id="btnSubmitUpdateTransaksi">
                            <i class="bi bi-save"></i> Update Transaksi
                        </button>
                        <a href="dashboard.php" class="btn btn-cancel">
                            <i class="bi bi-x-circle"></i> Batal
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Simpan harga original (frozen)
        const originalHargaBeli = <?= $row['harga_beli_snapshot'] ?? 0 ?>;
        const originalHargaJual = <?= $row['harga_jual_snapshot'] ?? 0 ?>;
        const originalJenis = '<?= htmlspecialchars($row['jenis']) ?>';

        // Format Rupiah
        function formatRupiah(angka) {
            return 'Rp ' + parseInt(angka).toLocaleString('id-ID');
        }

        // Update product info dan calculation preview
        function updateCalculation() {
            const jenisSelect = document.getElementById('jenis');
            const selected = jenisSelect.options[jenisSelect.selectedIndex];
            const selectedJenis = jenisSelect.value;
            const isOriginal = selected.getAttribute('data-original') === 'true';
            
            let hargaBeli, hargaJual;

            // Jika jenis sama dengan original, gunakan harga frozen
            if (isOriginal) {
                hargaBeli = originalHargaBeli;
                hargaJual = originalHargaJual;
                document.getElementById('newPriceWarning').style.display = 'none';
                document.getElementById('productInfo').innerHTML = `
                    <small>
                        <i class="bi bi-lock-fill text-success"></i> <strong>Harga Terkunci:</strong> 
                        <span id="hargaBeli">${formatRupiah(hargaBeli)}</span> | 
                        <strong>Jual:</strong> <span id="hargaJual">${formatRupiah(hargaJual)}</span>
                    </small>
                `;
            } else {
                // Jika jenis berubah, ambil harga baru dari data attribute
                hargaBeli = parseFloat(selected.getAttribute('data-beli')) || 0;
                hargaJual = parseFloat(selected.getAttribute('data-jual')) || 0;
                
                if (hargaBeli && hargaJual) {
                    document.getElementById('newPriceWarning').style.display = 'block';
                    document.getElementById('newHargaBeli').textContent = formatRupiah(hargaBeli);
                    document.getElementById('newHargaJual').textContent = formatRupiah(hargaJual);
                }
            }

            const berat = parseFloat(document.getElementById('berat').value) || 0;
            const bongkar = parseFloat(document.getElementById('bongkar').value) || 0;

            // Update product info
            if (hargaBeli && hargaJual) {
                document.getElementById('productInfo').style.display = 'block';
            } else {
                document.getElementById('productInfo').style.display = 'none';
            }

            // Update calculation preview
            if (berat > 0 && hargaBeli && hargaJual) {
                const nilaiBeli = hargaBeli * berat;
                const nilaiJual = hargaJual * berat;
                const laba = nilaiJual - nilaiBeli + bongkar;

                document.getElementById('previewBeli').textContent = formatRupiah(nilaiBeli);
                document.getElementById('previewJual').textContent = formatRupiah(nilaiJual);
                document.getElementById('previewBongkar').textContent = formatRupiah(bongkar);
                document.getElementById('previewLaba').textContent = formatRupiah(laba);
                document.getElementById('calcPreview').style.display = 'block';
            } else {
                document.getElementById('calcPreview').style.display = 'none';
            }
        }

        // Event listeners
        document.getElementById('jenis').addEventListener('change', updateCalculation);
        document.getElementById('berat').addEventListener('input', updateCalculation);
        document.getElementById('bongkar').addEventListener('input', updateCalculation);

        // Initial calculation on page load
        updateCalculation();

        // Auto-dismiss alerts
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert:not(#newPriceWarning)');
            alerts.forEach(alert => {
                if (alert.classList.contains('alert-dismissible')) {
                    const bsAlert = new bootstrap.Alert(alert);
                    bsAlert.close();
                }
            });
        }, 5000);

        // ===== Modal Konfirmasi Update Transaksi =====
        document.getElementById('btnSubmitUpdateTransaksi').addEventListener('click', function() {
            const form = document.getElementById('editForm');

            // Jalankan validasi HTML5 bawaan (required, minlength, dll) dulu
            if (!form.reportValidity()) {
                return;
            }

            document.getElementById('confirmNamaEdit').textContent = document.getElementById('nama').value;
            document.getElementById('confirmJenisEdit').textContent = document.getElementById('jenis').value;
            document.getElementById('confirmBeratEdit').textContent = document.getElementById('berat').value + ' kg';
            document.getElementById('confirmLabaEdit').textContent = document.getElementById('previewLaba').textContent;

            const confirmModal = new bootstrap.Modal(document.getElementById('confirmUpdateTransaksiModal'));
            confirmModal.show();
        });

        document.getElementById('confirmUpdateTransaksiBtn').addEventListener('click', function() {
            const btn = document.getElementById('btnSubmitUpdateTransaksi');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Menyimpan...';
            document.getElementById('editForm').submit();
        });
    </script>
</body>
</html>