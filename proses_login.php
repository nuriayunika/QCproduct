<?php
// 1. Memulai session
session_start();

// 2. Menghubungkan ke database & helper hak akses
include 'koneksi.php';
include_once 'auth.php';

// 3. Menangkap data yang dikirim dari form login.php
$nik      = trim($_POST['nik'] ?? '');
$password = (string)($_POST['password'] ?? '');

// 4. Cari user berdasarkan NIK (prepared statement -> aman dari SQL injection),
//    lalu cocokkan password di PHP (mendukung password ter-enkripsi maupun lama).
$data = null;
if ($nik !== '' && $password !== '') {
    $stmt = mysqli_prepare($koneksi,
        "SELECT id_user, NIK, password, nama_lengkap, role, level_akses FROM users WHERE NIK = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $nik);
    mysqli_stmt_execute($stmt);
    $data = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
}

if ($data && password_cocok($password, $data['password'])) {
    // Ganti session ID setelah login (mencegah session fixation)
    session_regenerate_id(true);

    // 5. Menyimpan data user ke dalam session global
    $_SESSION['id_user']      = $data['id_user'];
    $_SESSION['nik']          = $data['NIK'];
    $_SESSION['nama_lengkap'] = $data['nama_lengkap'];
    $_SESSION['role']         = $data['role'];        // jabatan (alur kerja QC)
    $_SESSION['level_akses']  = $data['level_akses']; // hak akses aplikasi
    $_SESSION['status']       = "login";

    // 6. Alihkan halaman ke dashboard utama QC
    header("location:index.php");
    exit();
}

// Jika gagal, kembalikan ke halaman login dengan pesan error
header("location:login.php?pesan=gagal");
exit();
