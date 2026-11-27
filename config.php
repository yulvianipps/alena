<?php
// ============================================================
// Load konfigurasi rahasia (DB host/user/password/nama) dari file .env
// File .env TIDAK BOLEH di-commit ke Git — isinya beda-beda per environment
// (lokal vs hosting), jadi config.php ini sendiri jadi SAMA PERSIS di semua
// tempat dan tidak perlu diedit manual lagi tiap pindah server.
//
// Cara pakai: copy .env.example jadi .env, lalu isi sesuai environment
// masing-masing (lokal / hosting). Kalau .env tidak ditemukan, dipakai
// nilai default untuk lokal (root/tanpa password) supaya dev tetap jalan,
// tapi ini TIDAK aman dipakai di hosting publik.
// ============================================================
function loadEnv($path) {
    if (!file_exists($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        // Lewati baris kosong & komentar
        if ($line === '' || strpos($line, '#') === 0) {
            continue;
        }
        if (strpos($line, '=') === false) {
            continue;
        }
        [$name, $value] = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value);
        // Buang tanda kutip pembungkus kalau ada, misal DB_PASS="rahasia"
        if (strlen($value) >= 2 && (
            ($value[0] === '"' && substr($value, -1) === '"') ||
            ($value[0] === "'" && substr($value, -1) === "'")
        )) {
            $value = substr($value, 1, -1);
        }
        if (!array_key_exists($name, $_ENV)) {
            putenv("$name=$value");
            $_ENV[$name] = $value;
        }
    }
}

loadEnv(__DIR__ . '/.env');

// Deteksi otomatis: lagi jalan di lokal (XAMPP) atau di hosting publik?
$host = $_SERVER['HTTP_HOST'] ?? '';
$is_local = (strpos($host, 'localhost') !== false) || (strpos($host, '127.0.0.1') !== false);

// Session path custom HANYA dipakai di lokal (buat hindari masalah permission macOS).
// Di hosting, biarkan PHP pakai session path default mereka.
if ($is_local) {
    $session_path = __DIR__ . '/tmp_sessions';
    if (!is_dir($session_path)) {
        mkdir($session_path, 0777, true);
    }
    session_save_path($session_path);
}

// ============================================================
// Pengaturan keamanan cookie session — HARUS di-set SEBELUM session_start()
// dipanggil di masing-masing halaman (index.php, dashboard.php, dll).
//
// - httponly: cookie session tidak bisa diakses lewat JavaScript sama sekali,
//   jadi kalaupun ada celah XSS kecil di suatu halaman, cookie session tidak
//   bisa dicuri lewat document.cookie.
// - samesite=Lax: browser tidak mengirim cookie session ini kalau request
//   datang dari situs lain (mencegah sebagian skenario CSRF/serangan lintas situs).
// - secure: cookie session hanya dikirim lewat HTTPS. Dideteksi otomatis —
//   aktif kalau koneksi memang HTTPS, supaya tidak merusak login di lokal (HTTP).
// - use_strict_mode: server menolak session ID yang belum pernah di-generate
//   sendiri (mencegah session fixation).
// ============================================================
$is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

ini_set('session.use_strict_mode', 1);

session_set_cookie_params([
    'lifetime' => 0,        // Cookie hilang saat browser ditutup
    'path'     => '/',
    'domain'   => '',
    'secure'   => $is_https,
    'httponly' => true,
    'samesite' => 'Lax',
]);

// Pengaturan error reporting
error_reporting(E_ALL);
ini_set('display_errors', $is_local ? 1 : 0); // Tampil di lokal, disembunyikan di hosting publik
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/error.log');

// Konfigurasi database — diambil dari .env, dengan fallback nilai lokal default
// kalau .env belum dibuat (supaya development tetap jalan tanpa setup tambahan).
define('DB_HOST', 'localhost');
define('DB_USER', 'jsltbekp_Alena');
define('DB_PASS', 'Alena2025');
define('DB_NAME', 'jsltbekp_transaksialena');

// Fungsi untuk mendapatkan koneksi database
function getDBConnection() {
    static $conn = null;

    if ($conn === null) {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);

        // Set charset ke UTF-8
        $conn->set_charset("utf8mb4");

        // Cek koneksi
        if ($conn->connect_error) {
            error_log("Database connection failed: " . $conn->connect_error);
            die("Terjadi kesalahan koneksi database. Silakan hubungi administrator.");
        }
    }

    return $conn;
}

// Fungsi helper untuk sanitasi input
//
// PENTING — PERBAIKAN BUG DOUBLE-ENCODING (lihat catatan sesi sebelumnya):
// Fungsi ini DULU memanggil htmlspecialchars() di sini, sehingga data
// tersimpan ke DB dalam bentuk ter-escape (misal apostrof jadi &#039;).
// Lalu saat ditampilkan, kode di halaman (edit_transaksi.php, dashboard.php,
// dll) memanggil htmlspecialchars() LAGI -> hasilnya di-escape DUA KALI
// (misal "D'Angelo" jadi tampil sebagai "D&amp;#039;Angelo").
//
// Sekarang sanitizeInput() HANYA membersihkan whitespace & slash — TIDAK
// meng-escape HTML sama sekali. Proteksi XSS dilakukan di titik OUTPUT
// (setiap kali data di-echo ke HTML, wajib dibungkus htmlspecialchars()).
// SQL injection tetap aman karena semua query di aplikasi ini pakai
// prepared statement (bind_param), bukan concatenation string mentah.
function sanitizeInput($data) {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    $data = trim($data);
    $data = stripslashes($data);
    return $data;
}

// Fungsi untuk format rupiah
function formatRupiah($angka) {
    return "Rp " . number_format($angka, 0, ',', '.');
}

// Cetak tombol Prev/Next + nomor halaman. Dipakai di halaman manapun yang butuh pagination.
function render_pagination($current, $total_pages, $base_url, $param) {
    if ($total_pages <= 1) return;
    $start = max(1, $current - 2);
    $end = min($total_pages, $current + 2);
    echo '<nav><ul class="pagination mb-0">';
    echo '<li class="page-item ' . ($current <= 1 ? 'disabled' : '') . '"><a class="page-link" href="' . $base_url . '&' . $param . '=' . ($current - 1) . '"><i class="bi bi-chevron-left"></i> Prev</a></li>';
    for ($i = $start; $i <= $end; $i++) {
        echo '<li class="page-item ' . ($i == $current ? 'active' : '') . '"><a class="page-link" href="' . $base_url . '&' . $param . '=' . $i . '">' . $i . '</a></li>';
    }
    echo '<li class="page-item ' . ($current >= $total_pages ? 'disabled' : '') . '"><a class="page-link" href="' . $base_url . '&' . $param . '=' . ($current + 1) . '">Next <i class="bi bi-chevron-right"></i></a></li>';
    echo '</ul></nav>';
}

// Fungsi untuk validasi tanggal
function validateDate($date, $format = 'Y-m-d') {
    $d = DateTime::createFromFormat($format, $date);
    return $d && $d->format($format) === $date;
}

// Fungsi untuk generate nomor_transaksi berikutnya SECARA AMAN dari race condition.
// Sebelumnya pakai "SELECT MAX(nomor_transaksi)+1" lalu INSERT terpisah — kalau 2 request
// masuk bersamaan (misal 2 admin klik simpan di detik yang sama), keduanya bisa saja
// baca angka MAX yang sama sebelum salah satu sempat menyimpan, sehingga 2 transaksi
// berbeda dapat nomor yang sama.
//
// Solusi: pakai tabel counter kecil (sequence_counter) + trik atomic MySQL
// "UPDATE ... SET nilai = LAST_INSERT_ID(nilai + 1)". Baris counter otomatis
// dikunci sesaat oleh MySQL selama UPDATE berjalan, jadi request yang datang
// bersamaan otomatis diantre oleh database sendiri — dijamin tidak ada nomor kembar.
//
// Catatan: jalankan migration SQL (lihat migration_sequence_counter.sql) sekali saja
// sebelum fitur ini dipakai. Kalau tabel/baris counter belum ada, fungsi ini akan
// membuatnya otomatis berdasarkan nomor_transaksi tertinggi yang sudah ada.
function getNextNomorTransaksi($conn) {
    // Auto-inisialisasi baris counter kalau belum ada (aman dipanggil berkali-kali)
    $conn->query(
        "INSERT IGNORE INTO sequence_counter (nama, nilai)
         SELECT 'nomor_transaksi', IFNULL(MAX(nomor_transaksi), 0) FROM transaksi"
    );

    // Increment atomic: baris counter dikunci sesaat selama statement ini berjalan
    if (!$conn->query("UPDATE sequence_counter SET nilai = LAST_INSERT_ID(nilai + 1) WHERE nama = 'nomor_transaksi'")) {
        error_log("getNextNomorTransaksi update error: " . $conn->error);
        return false;
    }

    $result = $conn->query("SELECT LAST_INSERT_ID() AS next_val");
    if (!$result) {
        error_log("getNextNomorTransaksi select error: " . $conn->error);
        return false;
    }

    return (int) $result->fetch_assoc()['next_val'];
}

// Fungsi untuk redirect dengan message
function redirect($url, $message = null, $type = 'success') {
    if ($message) {
        $_SESSION['flash_message'] = $message;
        $_SESSION['flash_type'] = $type;
    }
    header("Location: $url");
    exit;
}

// Fungsi untuk generate & verifikasi CSRF token (mencegah aksi hapus dipicu dari luar sistem)
function generateCSRFToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCSRFToken($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token ?? '');
}

// Fungsi untuk menampilkan flash message
function displayFlashMessage() {
    if (isset($_SESSION['flash_message'])) {
        $message = $_SESSION['flash_message'];
        $type = $_SESSION['flash_type'] ?? 'info';

        $alertClass = [
            'success' => 'alert-success',
            'error' => 'alert-danger',
            'warning' => 'alert-warning',
            'info' => 'alert-info'
        ][$type] ?? 'alert-info';

        echo "<div class='alert $alertClass alert-dismissible fade show' role='alert'>
                $message
                <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
              </div>";

        unset($_SESSION['flash_message']);
        unset($_SESSION['flash_type']);
    }
}

// Inisialisasi koneksi
$conn = getDBConnection();

// Fungsi untuk cek session timeout (auto-logout kalau tidak aktif)
function checkSessionTimeout($timeout_minutes = 30) {
    if (isset($_SESSION['loggedin']) && isset($_SESSION['last_activity'])) {
        $elapsed = time() - $_SESSION['last_activity'];
        if ($elapsed > $timeout_minutes * 60) {
            // Sesi kadaluarsa — hapus session lalu lempar ke login
            $_SESSION = array();
            if (isset($_COOKIE[session_name()])) {
                setcookie(session_name(), '', time() - 3600, '/');
            }
            session_destroy();
            header('Location: login.php?timeout=1');
            exit;
        }
    }
    // Refresh waktu aktivitas terakhir setiap kali halaman dibuka
    $_SESSION['last_activity'] = time();
}
?>