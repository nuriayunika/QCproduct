<?php
/**
 * Helper hak akses aplikasi QC Product.
 *
 * Tabel users punya DUA kolom dengan fungsi berbeda:
 *   - role        = JABATAN di alur kerja QC (operator_test, foreman, supervisor, ...).
 *                   Menentukan form yang diisi & level approval yang boleh di-approve.
 *   - level_akses = HAK AKSES aplikasi (superadmin / admin / user).
 *                   Menentukan siapa boleh kelola akun, melihat semua modul, Batch PDF, dst.
 *
 * Pembagian hak akses:
 *   superadmin : kelola SEMUA akun (termasuk admin), atur level akses, hapus akun,
 *                monitoring semua modul, Batch PDF & export.
 *   admin      : kelola akun level "user" (tambah, ubah, reset password),
 *                Batch PDF & export, approval sesuai jabatannya.
 *   user       : input data & approval sesuai jabatannya saja.
 */

const LEVEL_AKSES = [
    'superadmin' => 'Superadmin',
    'admin'      => 'Admin',
    'user'       => 'User',
];

const DAFTAR_JABATAN = [
    'operator_test'             => 'Operator Test Running',
    'operator_final_inspection' => 'Operator Final Inspection',
    'operator_packing'          => 'Operator Packing',
    'foreman'                   => 'Foreman',
    'supervisor'                => 'Supervisor',
    'assistant_manager'         => 'Assistant Manager',
    'manager'                   => 'Manager',
    'admin_sistem'              => 'Admin Sistem',
];

// Jabatan yang boleh diberikan oleh Admin (bukan Superadmin) ke akun level "user".
const JABATAN_UNTUK_ADMIN = [
    'operator_test',
    'operator_final_inspection',
    'operator_packing',
    'foreman',
];

const PASSWORD_MIN_LENGTH = 6;

// Reset password lewat email ("Lupa password?" di halaman login).
// Level lain (admin/user) di-reset oleh atasannya lewat Kelola User.
const LEVEL_RESET_VIA_EMAIL   = ['superadmin'];
const RESET_TOKEN_MENIT       = 30;  // link reset berlaku 30 menit
const RESET_MAKS_PER_15_MENIT = 3;   // batas permintaan link per akun

/** Isi file .env (kosong kalau tidak ada). */
function baca_env() {
    static $env = null;
    if ($env === null) {
        $file = __DIR__ . '/.env';
        $env  = is_file($file) ? (parse_ini_file($file) ?: []) : [];
    }
    return $env;
}

/**
 * Alamat dasar aplikasi untuk link di email.
 * Diambil dari APP_URL di .env; TIDAK dari header Host request, supaya link reset
 * tidak bisa dibelokkan ke situs lain (password reset poisoning).
 */
function app_url() {
    $url = trim((string)(baca_env()['APP_URL'] ?? ''));
    return rtrim($url !== '' ? $url : 'http://localhost/QCproduct', '/');
}

/** Yang disimpan di DB hanya hash token, bukan token aslinya. */
function hash_token_reset($token) {
    return hash('sha256', (string)$token);
}

/**
 * Cari token reset yang masih berlaku. Mengembalikan baris user (id_user, NIK, nama_lengkap)
 * plus reset_id, atau null kalau token salah / kedaluwarsa / sudah dipakai.
 */
function cari_token_reset($koneksi, $token) {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $hash = hash_token_reset($token);
    $stmt = mysqli_prepare($koneksi,
        "SELECT r.id AS reset_id, u.id_user, u.NIK, u.nama_lengkap
           FROM password_reset r
           JOIN users u ON u.id_user = r.id_user
          WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW()
          LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $hash);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

/**
 * Level akses user yang sedang login, dibaca ulang dari DB setiap request
 * supaya perubahan level dari halaman Kelola User langsung berlaku tanpa logout.
 * Akun yang sudah dihapus dianggap level terendah ("user").
 */
function level_akses_saat_ini($koneksi) {
    static $cache = null;
    if ($cache !== null) return $cache;

    $level = 'user';
    $id    = (int)($_SESSION['id_user'] ?? 0);
    if ($id > 0) {
        $stmt = mysqli_prepare($koneksi, "SELECT level_akses FROM users WHERE id_user = ?");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_bind_result($stmt, $lv);
        if (mysqli_stmt_fetch($stmt) && isset(LEVEL_AKSES[$lv])) $level = $lv;
        mysqli_stmt_close($stmt);
    }
    $_SESSION['level_akses'] = $level;
    return $cache = $level;
}

function is_superadmin($koneksi) {
    return level_akses_saat_ini($koneksi) === 'superadmin';
}

/** Superadmin atau Admin. */
function is_admin_ke_atas($koneksi) {
    return in_array(level_akses_saat_ini($koneksi), ['superadmin', 'admin'], true);
}

/**
 * Cek password. Mendukung password ter-enkripsi (password_hash) maupun
 * password lama yang masih tersimpan polos di DB.
 */
function password_cocok($input, $tersimpan) {
    $tersimpan = (string)$tersimpan;
    if ($tersimpan === '') return false;
    if (password_terenkripsi($tersimpan)) {
        return password_verify((string)$input, $tersimpan);
    }
    return hash_equals($tersimpan, (string)$input);
}

/** true kalau password tersimpan sebagai hash (bukan teks polos). */
function password_terenkripsi($tersimpan) {
    $algo = password_get_info((string)$tersimpan)['algo'];
    return $algo !== null && $algo !== 0;
}

function label_jabatan($role) {
    return DAFTAR_JABATAN[$role] ?? ucwords(str_replace('_', ' ', (string)$role));
}

function label_level($level) {
    return LEVEL_AKSES[$level] ?? ucfirst((string)$level);
}
