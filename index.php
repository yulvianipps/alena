<?php
require_once 'config.php';
session_start();
checkSessionTimeout();

// Cek login dan role admin
// (disamakan dengan dashboard.php & crud_harga_referensi.php — sebelumnya
// halaman ini cuma cek 'loggedin' tanpa cek role, jadi tidak konsisten)
if (!isset($_SESSION['loggedin']) || $_SESSION['role'] != 'admin') {
    redirect('login.php');
}

$csrf_token = generateCSRFToken();

$error = '';
$success = '';
$success_nomor = null;

// CEK APAKAH KOLOM SNAPSHOT SUDAH ADA
$check_column = $conn->query("SHOW COLUMNS FROM transaksi LIKE 'harga_beli_snapshot'");
$snapshot_exists = ($check_column->num_rows > 0);

// Cek jika ada success dari redirect
if (isset($_GET['success']) && isset($_SESSION['success_nomor'])) {
    $success_nomor = $_SESSION['success_nomor'];
    unset($_SESSION['success_nomor']);
}

// Proses input transaksi
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_transaksi'])) {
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
        // Ambil harga dari referensi
        $stmt = $conn->prepare("SELECT harga_beli, harga_jual FROM harga_referensi WHERE jenis = ?");
        $stmt->bind_param("s", $jenis);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $harga_beli = $row['harga_beli'];
            $harga_jual = $row['harga_jual'];

            // Perhitungan
            $beli = $harga_beli * $berat;
            $jual = $harga_jual * $berat;
            $laba = ($jual - $beli) + $bongkar;

            // Ambil nomor transaksi berikutnya secara ATOMIC (anti race-condition)
            // Lihat fungsi getNextNomorTransaksi() di config.php untuk detailnya.
            $nomor_transaksi = getNextNomorTransaksi($conn);

            if ($nomor_transaksi === false) {
                $error = "Terjadi kesalahan saat menyiapkan nomor transaksi. Silakan coba lagi.";
            } else {

            // Insert - CEK JIKA KOLOM SNAPSHOT ADA
            if ($snapshot_exists) {
                // DENGAN SNAPSHOT (Fitur Baru)
                $stmt_insert = $conn->prepare(
                    "INSERT INTO transaksi (tanggal, nama, jenis, harga_beli_snapshot, harga_jual_snapshot, berat, beli, jual, laba, bongkar, nomor_transaksi) 
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt_insert->bind_param(
                    "sssdddddddi", 
                    $tanggal, $nama, $jenis, $harga_beli, $harga_jual, $berat, $beli, $jual, $laba, $bongkar, $nomor_transaksi
                );
            } else {
                // TANPA SNAPSHOT (Cara Lama - Backward Compatible)
                $stmt_insert = $conn->prepare(
                    "INSERT INTO transaksi (tanggal, nama, jenis, berat, beli, jual, laba, bongkar, nomor_transaksi) 
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt_insert->bind_param(
                    "sssddddi", 
                    $tanggal, $nama, $jenis, $berat, $beli, $jual, $laba, $bongkar, $nomor_transaksi
                );
            }
            
            if ($stmt_insert->execute()) {
                $_SESSION['success_nomor'] = $nomor_transaksi;
                $stmt_insert->close();
                header("Location: index.php?success=1");
                exit;
            } else {
                $error = "Terjadi kesalahan saat menyimpan data. Silakan coba lagi.";
                error_log("Insert error: " . $stmt_insert->error);
            }
            $stmt_insert->close();
            }
        } else {
            $error = "Jenis produk tidak ditemukan dalam daftar harga referensi!";
        }
        $stmt->close();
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
    <title>Input Transaksi - Sistem Transaksi ALENA</title>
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

<!-- Modal Berhasil Simpan Transaksi -->
<?php if ($success_nomor !== null): ?>
<div class="modal fade" id="successModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 15px; border: none; overflow: hidden;">
            <div class="modal-body text-center p-4">
                <div style="width: 70px; height: 70px; border-radius: 50%; background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                    <i class="bi bi-check-circle-fill" style="font-size: 2rem; color: white;"></i>
                </div>
                <h5 class="mb-2">Berhasil!</h5>
                <p class="text-muted mb-4">
                    Transaksi <strong>#<?= $success_nomor ?></strong> berhasil disimpan!
                    <?php if ($snapshot_exists): ?>
                        <br><small class="text-muted">Harga telah tersimpan permanen</small>
                    <?php endif; ?>
                </p>
                <div class="d-flex gap-2 justify-content-center">
                    <a href="index.php" class="btn btn-cancel px-4">
                        <i class="bi bi-plus-circle"></i> Tambah Lagi
                    </a>
                    <a href="dashboard.php" class="btn btn-submit px-4">
                        <i class="bi bi-speedometer2"></i> Ke Dashboard
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Modal Konfirmasi Simpan Transaksi -->
<div class="modal fade" id="confirmSaveTransaksiModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 15px; border: none; overflow: hidden;">
            <div class="modal-body text-center p-4">
                <div style="width: 70px; height: 70px; border-radius: 50%; background: linear-gradient(135deg, #6F7F3D 0%, #38ef7d 100%); display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;">
                    <i class="bi bi-save-fill" style="font-size: 2rem; color: white;"></i>
                </div>
                <h5 class="mb-2">Simpan Transaksi?</h5>
                <p class="text-muted mb-4">Periksa kembali detail transaksi sebelum disimpan.</p>
                <div class="text-start mb-4" style="background: var(--paper); border-radius: 8px; padding: 14px 18px; font-size: 0.9rem;">
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Nama</span><strong id="confirmNama">-</strong></div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Jenis</span><strong id="confirmJenisTransaksi">-</strong></div>
                    <div class="d-flex justify-content-between mb-1"><span class="text-muted">Berat</span><strong id="confirmBerat">-</strong></div>
                    <div class="d-flex justify-content-between"><span class="text-muted">Estimasi Laba</span><strong id="confirmLaba" style="color: var(--accent-dark);">-</strong></div>
                </div>
                <div class="d-flex gap-2 justify-content-center">
                    <button type="button" class="btn btn-cancel px-4" data-bs-dismiss="modal">
                        Batal
                    </button>
                    <button type="button" class="btn btn-submit px-4" id="confirmSaveTransaksiBtn">
                        Ya, Simpan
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
                        <a class="nav-link active" href="index.php">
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
                <li class="breadcrumb-item active">Input Transaksi</li>
            </ol>
        </nav>

        <div class="card">
            <div class="card-header">
                <h4><i class="bi bi-file-earmark-plus"></i> Form Input Transaksi</h4>
            </div>
            <div class="card-body p-4">
                <?php if (!$snapshot_exists): ?>
                    <!-- Warning jika belum jalankan migration -->
                    <div class="alert alert-warning" role="alert">
                        <i class="bi bi-exclamation-triangle-fill"></i> 
                        <strong>Info:</strong> Fitur Price Snapshot belum aktif. 
                        <a href="#" data-bs-toggle="modal" data-bs-target="#migrationModal">Klik di sini</a> untuk panduan aktivasi.
                    </div>
                <?php else: ?>
                    <!-- Info jika sudah ada fitur snapshot -->
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="bi bi-check-circle-fill"></i> 
                        <strong>Fitur Price Snapshot Aktif!</strong> Harga akan tersimpan permanen untuk transaksi ini.
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <?php if (!empty($error)): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-exclamation-triangle-fill"></i> <?= $error ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <form method="POST" action="" id="transaksiForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="tanggal" class="form-label">
                                <i class="bi bi-calendar3"></i> Tanggal
                            </label>
                            <input type="date" class="form-control" id="tanggal" name="tanggal" 
                                   value="<?= date('Y-m-d') ?>" required>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="nama" class="form-label">
                                <i class="bi bi-person"></i> Nama
                            </label>
                            <input type="text" class="form-control" id="nama" name="nama" 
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
                                while ($row = $result_jenis->fetch_assoc()) {
                                    echo "<option value='" . htmlspecialchars($row['jenis']) . "' 
                                          data-beli='" . $row['harga_beli'] . "' 
                                          data-jual='" . $row['harga_jual'] . "'>" 
                                          . htmlspecialchars($row['jenis']) . "</option>";
                                }
                            } else {
                                echo "<option value='' disabled>Tidak ada produk tersedia</option>";
                            }
                            ?>
                        </select>
                        <div id="productInfo" class="product-info">
                            <small>
                                <i class="bi bi-tag-fill"></i> <strong>Harga Beli:</strong> <span id="hargaBeli">-</span> | 
                                <strong>Harga Jual:</strong> <span id="hargaJual">-</span>
                                <?php if ($snapshot_exists): ?>
                                <span class="badge bg-success ms-2">
                                    <i class="bi bi-lock-fill"></i> Harga akan tersimpan permanen
                                </span>
                                <?php endif; ?>
                            </small>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="berat" class="form-label">
                                <i class="bi bi-speedometer"></i> Berat (kg)
                            </label>
                            <input type="number" class="form-control" id="berat" name="berat" 
                                   placeholder="0" step="0.01" min="0.01" required>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="bongkar" class="form-label">
                                <i class="bi bi-truck"></i> Biaya Bongkar (Rp)
                            </label>
                            <input type="number" class="form-control" id="bongkar" name="bongkar" 
                                   placeholder="0" value="0" step="0.01" min="0" required>
                        </div>
                    </div>

                    <input type="hidden" name="submit_transaksi" value="1">
                    <div class="d-grid gap-2 mt-4">
                        <button type="button" class="btn btn-primary btn-submit" id="btnSubmitTransaksi">
                            <i class="bi bi-save"></i> Simpan Transaksi
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal Panduan Migration -->
    <div class="modal fade" id="migrationModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="bi bi-info-circle"></i> Cara Aktifkan Fitur Price Snapshot</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <h6>Langkah-langkah:</h6>
                    <ol>
                        <li>Buka <strong>phpMyAdmin</strong></li>
                        <li>Pilih database <code>transaksi_db</code></li>
                        <li>Klik tab <strong>SQL</strong></li>
                        <li>Jalankan script berikut:</li>
                    </ol>
                    <pre class="bg-light p-3 rounded"><code>ALTER TABLE `transaksi` 
ADD COLUMN `harga_beli_snapshot` DECIMAL(15,2) DEFAULT 0 AFTER `jenis`,
ADD COLUMN `harga_jual_snapshot` DECIMAL(15,2) DEFAULT 0 AFTER `harga_beli_snapshot`;

UPDATE transaksi t
JOIN harga_referensi hr ON t.jenis = hr.jenis
SET t.harga_beli_snapshot = hr.harga_beli,
    t.harga_jual_snapshot = hr.harga_jual
WHERE t.harga_beli_snapshot = 0;</code></pre>
                    <div class="alert alert-info mt-3">
                        <i class="bi bi-lightbulb"></i> Setelah selesai, refresh halaman ini.
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        <?php if ($success_nomor !== null): ?>
        var successModal = new bootstrap.Modal(document.getElementById('successModal'), { backdrop: 'static' });
        successModal.show();
        <?php endif; ?>

        // Tampilkan info harga
        document.getElementById('jenis').addEventListener('change', function() {
            const selected = this.options[this.selectedIndex];
            const hargaBeli = selected.getAttribute('data-beli');
            const hargaJual = selected.getAttribute('data-jual');
            
            if (hargaBeli && hargaJual) {
                document.getElementById('hargaBeli').textContent = formatRupiah(hargaBeli);
                document.getElementById('hargaJual').textContent = formatRupiah(hargaJual);
                document.getElementById('productInfo').style.display = 'block';
            } else {
                document.getElementById('productInfo').style.display = 'none';
            }
        });

        function formatRupiah(angka) {
            return 'Rp ' + parseInt(angka).toLocaleString('id-ID');
        }

        // ===== Modal Konfirmasi Simpan Transaksi =====
        document.getElementById('btnSubmitTransaksi').addEventListener('click', function() {
            const form = document.getElementById('transaksiForm');

            // Jalankan validasi HTML5 bawaan (required, minlength, dll) dulu
            if (!form.reportValidity()) {
                return;
            }

            const jenisSelect = document.getElementById('jenis');
            const selected = jenisSelect.options[jenisSelect.selectedIndex];
            const hargaBeli = parseFloat(selected.getAttribute('data-beli')) || 0;
            const hargaJual = parseFloat(selected.getAttribute('data-jual')) || 0;
            const berat = parseFloat(document.getElementById('berat').value) || 0;
            const bongkar = parseFloat(document.getElementById('bongkar').value) || 0;
            const laba = (hargaJual * berat) - (hargaBeli * berat) + bongkar;

            document.getElementById('confirmNama').textContent = document.getElementById('nama').value;
            document.getElementById('confirmJenisTransaksi').textContent = jenisSelect.value;
            document.getElementById('confirmBerat').textContent = berat.toLocaleString('id-ID') + ' kg';
            document.getElementById('confirmLaba').textContent = formatRupiah(laba);

            const confirmModal = new bootstrap.Modal(document.getElementById('confirmSaveTransaksiModal'));
            confirmModal.show();
        });

        document.getElementById('confirmSaveTransaksiBtn').addEventListener('click', function() {
            const btn = document.getElementById('btnSubmitTransaksi');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Menyimpan...';
            document.getElementById('transaksiForm').submit();
        });

        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert-dismissible');
            alerts.forEach(alert => {
                const bsAlert = new bootstrap.Alert(alert);
                bsAlert.close();
            });
        }, 5000);
    </script>
</body>
</html>