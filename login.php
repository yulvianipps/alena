<?php
require_once 'config.php';
session_start();

// ============================================================
// Konfigurasi proteksi brute-force
// ============================================================
define('LOGIN_MAX_ATTEMPTS', 5);      // Maksimal percobaan gagal
define('LOGIN_LOCKOUT_MINUTES', 5);   // Lama dikunci (menit)

// Jika sudah login, redirect ke dashboard
if (isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === true) {
    redirect('dashboard.php');
}

// Ambil alamat IP pengunjung
$ip_address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

// Bersihkan catatan percobaan yang sudah lama (lebih dari 1 hari), biar tabel tidak membengkak
$conn->query("DELETE FROM login_attempts WHERE attempt_time < NOW() - INTERVAL 1 DAY");

// Hitung berapa kali gagal dari IP ini dalam beberapa menit terakhir.
// Sisa waktu kunci dihitung LANGSUNG oleh MySQL (bukan strtotime() di PHP),
// supaya tidak kacau kalau timezone PHP & MySQL server beda.
$lockout_minutes = LOGIN_LOCKOUT_MINUTES;
$stmt_attempts = $conn->prepare("SELECT COUNT(*) as jumlah,
        GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(attempt_time), INTERVAL ? MINUTE))) as sisa_detik
    FROM login_attempts 
    WHERE ip_address = ? AND attempt_time > NOW() - INTERVAL ? MINUTE");
$stmt_attempts->bind_param("isi", $lockout_minutes, $ip_address, $lockout_minutes);
$stmt_attempts->execute();
$attempt_data = $stmt_attempts->get_result()->fetch_assoc();
$stmt_attempts->close();

$is_locked = $attempt_data['jumlah'] >= LOGIN_MAX_ATTEMPTS;
$error = '';
$sisa_menit = 0;

// Tampilkan pesan kalau logout terjadi karena session timeout
if (isset($_GET['timeout'])) {
    $error = 'Sesi Anda telah berakhir karena tidak ada aktivitas. Silakan login kembali.';
}

if ($is_locked) {
    $sisa_detik = (int) ($attempt_data['sisa_detik'] ?? 0);
    $sisa_menit = max(1, ceil($sisa_detik / 60));
    $error = "Terlalu banyak percobaan gagal. Silakan coba lagi dalam $sisa_menit menit.";
}

if (!$is_locked && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = sanitizeInput($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (empty($username) || empty($password)) {
        $error = "Username dan password harus diisi!";
    } else {
        // Gunakan prepared statement untuk keamanan
        $stmt = $conn->prepare("SELECT id, username, password, role FROM users WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $login_berhasil = false;

        if ($result->num_rows === 1) {
            $user = $result->fetch_assoc();
            
            if (password_verify($password, $user['password'])) {
                $login_berhasil = true;

                // Regenerate session ID untuk mencegah session fixation
                session_regenerate_id(true);
                
                $_SESSION['loggedin'] = true;
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['last_activity'] = time();

                // Login berhasil — hapus riwayat percobaan gagal untuk IP ini
                $stmt_clear = $conn->prepare("DELETE FROM login_attempts WHERE ip_address = ?");
                $stmt_clear->bind_param("s", $ip_address);
                $stmt_clear->execute();
                $stmt_clear->close();
                
                redirect('dashboard.php', 'Selamat datang, ' . $user['username'] . '!');
            }
        }
        $stmt->close();

        if (!$login_berhasil) {
            // Catat percobaan gagal
            $stmt_log = $conn->prepare("INSERT INTO login_attempts (ip_address, attempt_time) VALUES (?, NOW())");
            $stmt_log->bind_param("s", $ip_address);
            $stmt_log->execute();
            $stmt_log->close();

            $error = "Username atau password salah!";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="logo.png">
    <title>Login - Sistem Transaksi Alena</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Playfair+Display:wght@700&display=swap" rel="stylesheet">
    <style>
        :root {
            --ink-900: #1B2A3A;
            --ink-700: #3D4A57;
            --ink-500: #6B7684;
            --line: #E1E5E9;
            --paper: #F6F7F8;
            --accent: #6F7F3D;
            --accent-dark: #55622F;
            --accent-soft: #EEF1E3;
            --danger: #A23B32;
            --danger-soft: #FBEAE8;
            --warning: #92650F;
            --warning-soft: #FBF1DF;
        }

        body {
            background: var(--paper);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            color: var(--ink-700);
        }

        .login-container {
            background: #ffffff;
            border: 1px solid var(--line);
            border-radius: 12px;
            box-shadow: 0 1px 3px rgba(27, 42, 58, 0.06);
            overflow: hidden;
            max-width: 380px;
            width: 100%;
        }

        .login-header {
            padding: 40px 32px 26px;
            text-align: center;
            border-bottom: 1px solid var(--line);
        }

        .login-header .mark {
            width: 54px;
            height: 54px;
            border-radius: 10px;
            background: var(--ink-900);
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 20px;
            position: relative;
            overflow: hidden;
        }

        .login-header .mark::after {
            content: '';
            position: absolute;
            right: 0;
            bottom: 0;
            width: 60%;
            height: 60%;
            background: var(--accent);
            border-top-left-radius: 100%;
        }

        .login-header .mark i {
            font-size: 1.5rem;
            color: white;
            z-index: 1;
        }

        .login-header h3 {
            margin: 0 0 6px;
            font-family: 'Playfair Display', serif;
            font-weight: 700;
            font-size: 1.4rem;
            color: var(--ink-900);
            letter-spacing: 0.03em;
        }

        .login-header p {
            margin: 0;
            font-size: 0.85rem;
            color: var(--ink-500);
        }

        .login-body {
            padding: 28px 32px 32px;
        }

        .form-label {
            font-weight: 500;
            font-size: 0.85rem;
            color: var(--ink-700);
            margin-bottom: 6px;
        }

        .form-control {
            border-radius: 7px;
            border: 1px solid var(--line);
            padding: 10px 14px;
            font-size: 0.92rem;
        }

        .form-control:focus {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px var(--accent-soft);
        }

        .input-group-text {
            background-color: var(--paper);
            border: 1px solid var(--line);
            border-right: none;
            color: var(--ink-500);
        }

        .input-group .form-control {
            border-left: none;
        }

        .btn-login {
            background: var(--ink-900);
            border: none;
            padding: 11px;
            font-weight: 600;
            font-size: 0.92rem;
            border-radius: 7px;
            color: white;
            transition: background 0.15s ease;
        }

        .btn-login:hover {
            background: var(--accent-dark);
            color: white;
        }

        .btn-login:disabled {
            background: var(--ink-500);
            cursor: not-allowed;
        }

        .alert-danger {
            background: var(--danger-soft);
            color: var(--danger);
            border: 1px solid var(--danger);
            border-radius: 7px;
            font-size: 0.88rem;
            padding: 12px 14px;
        }

        .alert-warning {
            background: var(--warning-soft);
            color: var(--warning);
            border: 1px solid var(--warning);
            border-radius: 7px;
            font-size: 0.88rem;
            padding: 12px 14px;
        }
    </style>
</head>
<body>
    <div class="login-container">
        <div class="login-header">
            <img src="logo.png" alt="Logo ALENA" style="height: 64px; width: auto; margin: 0 auto 20px; display: block; object-fit: contain;">
            <h3>ALENA</h3>
            <p>PT Ampuh Lestari Enviro Nusantara</p>
        </div>
        <div class="login-body">
            <?php if (!empty($error)): ?>
                <div class="alert <?= $is_locked ? 'alert-warning' : 'alert-danger' ?> alert-dismissible fade show" role="alert">
                    <i class="bi <?= $is_locked ? 'bi-lock-fill' : 'bi-exclamation-triangle-fill' ?>"></i> <?= $error ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            
            <form method="POST" action="">
                <div class="mb-3">
                    <label class="form-label">Username</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person"></i></span>
                        <input type="text" class="form-control" name="username" 
                               placeholder="Masukkan username" required autofocus <?= $is_locked ? 'disabled' : '' ?>>
                    </div>
                </div>
                
                <div class="mb-4">
                    <label class="form-label">Password</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-lock"></i></span>
                        <input type="password" class="form-control" name="password" 
                               placeholder="Masukkan password" required <?= $is_locked ? 'disabled' : '' ?>>
                    </div>
                </div>
                
                <button type="submit" class="btn btn-login w-100" <?= $is_locked ? 'disabled' : '' ?>>
                    <?= $is_locked ? 'Terkunci Sementara' : 'Login' ?>
                </button>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>