<?php
/**
 * Kelola User — khusus level Admin & Superadmin.
 *
 *   Superadmin : lihat & ubah SEMUA akun, atur level akses & jabatan apa pun,
 *                reset password, hapus akun (kecuali akun sendiri).
 *   Admin      : tambah/ubah/reset password akun level "user" dengan jabatan
 *                Operator atau Foreman; ubah data & password akun sendiri.
 *                Tidak bisa mengubah akun Admin/Superadmin lain dan tidak bisa menghapus.
 *
 * Level akses sendiri tidak bisa diubah (mencegah superadmin terkunci keluar).
 */
session_start();
if (!isset($_SESSION['status']) || $_SESSION['status'] != "login") {
    header("location:login.php");
    exit();
}
include 'koneksi.php';
include_once 'auth.php';

$level_akses   = level_akses_saat_ini($koneksi);
$is_superadmin = ($level_akses === 'superadmin');
if (!in_array($level_akses, ['superadmin', 'admin'], true)) {
    http_response_code(403);
    die('<div style="font-family:Arial;padding:40px;text-align:center;color:#7B1D1D;">Akses ditolak. Halaman ini hanya untuk Admin dan Superadmin.<br><br><a href="index.php">Kembali ke Dashboard</a></div>');
}
$my_id = (int)$_SESSION['id_user'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($s) { return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }

function ambil_user($koneksi, $id) {
    $stmt = mysqli_prepare($koneksi,
        "SELECT id_user, NIK, password, nama_lengkap, email, role, level_akses FROM users WHERE id_user = ?");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

/** Superadmin: semua akun. Admin: akun level "user" + akun sendiri. */
function boleh_ubah($is_superadmin, $my_id, $target) {
    if ($is_superadmin) return true;
    return $target['level_akses'] === 'user' || (int)$target['id_user'] === $my_id;
}

/** Hanya Superadmin, dan tidak bisa menghapus akun sendiri. */
function boleh_hapus($is_superadmin, $my_id, $target) {
    return $is_superadmin && (int)$target['id_user'] !== $my_id;
}

function selesai($tipe, $pesan) {
    $_SESSION['flash'] = ['tipe' => $tipe, 'pesan' => $pesan];
    header('location:kelola_user.php');
    exit();
}

// =====================================================================
// PROSES FORM (POST)
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        selesai('danger', 'Sesi formulir kedaluwarsa. Silakan coba lagi.');
    }
    $aksi = $_POST['aksi'] ?? '';

    // ---------- TAMBAH / UBAH ----------
    if ($aksi === 'simpan') {
        $id      = (int)($_POST['id_user'] ?? 0);
        $nik     = trim((string)($_POST['nik'] ?? ''));
        $nama    = trim((string)($_POST['nama_lengkap'] ?? ''));
        $email   = trim((string)($_POST['email'] ?? ''));
        $jabatan = (string)($_POST['role'] ?? '');
        $level   = (string)($_POST['level_akses'] ?? 'user');
        $pw      = (string)($_POST['password'] ?? '');

        $target = null;
        if ($id > 0) {
            $target = ambil_user($koneksi, $id);
            if (!$target) selesai('danger', 'Akun tidak ditemukan.');
            if (!boleh_ubah($is_superadmin, $my_id, $target)) {
                selesai('danger', 'Anda tidak berhak mengubah akun ini.');
            }
        }
        $is_self = $target && (int)$target['id_user'] === $my_id;

        // Aturan level akses & jabatan
        if ($is_self) {
            $level = $target['level_akses'];                  // level sendiri tidak bisa diubah
            if (!$is_superadmin) $jabatan = $target['role'];   // admin tidak bisa ubah jabatan sendiri
        } elseif (!$is_superadmin) {
            $level = 'user';                                   // admin hanya mengelola akun level user
            if (!in_array($jabatan, JABATAN_UNTUK_ADMIN, true)) {
                selesai('danger', 'Admin hanya bisa memberi jabatan Operator atau Foreman.');
            }
        }

        $err = [];
        if ($nik === '' || mb_strlen($nik) > 50)   $err[] = 'NIK wajib diisi (maks. 50 karakter).';
        if ($nama === '' || mb_strlen($nama) > 100) $err[] = 'Nama lengkap wajib diisi (maks. 100 karakter).';
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 100)) {
            $err[] = 'Format email tidak valid.';
        }
        if (!isset(DAFTAR_JABATAN[$jabatan])) $err[] = 'Jabatan tidak valid.';
        if (!isset(LEVEL_AKSES[$level]))      $err[] = 'Level akses tidak valid.';
        if (($id === 0 || $pw !== '') && mb_strlen($pw) < PASSWORD_MIN_LENGTH) {
            $err[] = 'Password minimal ' . PASSWORD_MIN_LENGTH . ' karakter.';
        }

        $stmt = mysqli_prepare($koneksi, "SELECT id_user FROM users WHERE NIK = ? AND id_user <> ?");
        mysqli_stmt_bind_param($stmt, 'si', $nik, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_store_result($stmt);
        if (mysqli_stmt_num_rows($stmt) > 0) $err[] = "NIK $nik sudah dipakai akun lain.";
        mysqli_stmt_close($stmt);

        if ($err) selesai('danger', implode(' ', $err));

        $email_db = ($email === '') ? null : $email;
        try {
            if ($id === 0) {
                $hash = password_hash($pw, PASSWORD_DEFAULT);
                $stmt = mysqli_prepare($koneksi,
                    "INSERT INTO users (NIK, password, nama_lengkap, email, role, level_akses) VALUES (?, ?, ?, ?, ?, ?)");
                mysqli_stmt_bind_param($stmt, 'ssssss', $nik, $hash, $nama, $email_db, $jabatan, $level);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                selesai('success', "Akun $nama ($nik) berhasil ditambahkan sebagai " . label_level($level) . '.');
            }

            if ($pw !== '') {
                $hash = password_hash($pw, PASSWORD_DEFAULT);
                $stmt = mysqli_prepare($koneksi,
                    "UPDATE users SET NIK = ?, nama_lengkap = ?, email = ?, role = ?, level_akses = ?, password = ? WHERE id_user = ?");
                mysqli_stmt_bind_param($stmt, 'ssssssi', $nik, $nama, $email_db, $jabatan, $level, $hash, $id);
            } else {
                $stmt = mysqli_prepare($koneksi,
                    "UPDATE users SET NIK = ?, nama_lengkap = ?, email = ?, role = ?, level_akses = ? WHERE id_user = ?");
                mysqli_stmt_bind_param($stmt, 'sssssi', $nik, $nama, $email_db, $jabatan, $level, $id);
            }
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        } catch (mysqli_sql_exception $ex) {
            selesai('danger', 'Gagal menyimpan ke database: ' . $ex->getMessage());
        }

        if ($is_self) {
            $_SESSION['nik']          = $nik;
            $_SESSION['nama_lengkap'] = $nama;
            $_SESSION['role']         = $jabatan;
        }
        selesai('success', "Akun $nama ($nik) berhasil diperbarui." . ($pw !== '' ? ' Password sudah diganti.' : ''));
    }

    // ---------- HAPUS ----------
    if ($aksi === 'hapus') {
        $id     = (int)($_POST['id_user'] ?? 0);
        $target = ambil_user($koneksi, $id);
        if (!$target) selesai('danger', 'Akun tidak ditemukan.');
        if (!boleh_hapus($is_superadmin, $my_id, $target)) {
            selesai('danger', 'Hanya Superadmin yang bisa menghapus akun, dan akun sendiri tidak bisa dihapus.');
        }
        try {
            $stmt = mysqli_prepare($koneksi, "DELETE FROM users WHERE id_user = ?");
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        } catch (mysqli_sql_exception $ex) {
            selesai('danger', 'Gagal menghapus: ' . $ex->getMessage());
        }
        selesai('success', "Akun {$target['nama_lengkap']} ({$target['NIK']}) sudah dihapus.");
    }

    selesai('danger', 'Aksi tidak dikenal.');
}

// =====================================================================
// DATA UNTUK TAMPILAN
// =====================================================================
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$users  = [];
$jumlah = ['superadmin' => 0, 'admin' => 0, 'user' => 0];
$q = mysqli_query($koneksi,
    "SELECT id_user, NIK, password, nama_lengkap, email, role, level_akses
       FROM users
      ORDER BY FIELD(level_akses, 'superadmin', 'admin', 'user'), nama_lengkap");
while ($r = mysqli_fetch_assoc($q)) {
    $r['pw_terenkripsi'] = password_terenkripsi($r['password']);
    unset($r['password']);
    $users[] = $r;
    if (isset($jumlah[$r['level_akses']])) $jumlah[$r['level_akses']]++;
}

$tugas_level = [
    'superadmin' => [
        'ikon'  => 'fa-crown',
        'tugas' => [
            'Kelola semua akun, termasuk Admin',
            'Mengatur level akses & jabatan siapa pun',
            'Reset password & hapus akun',
            'Monitoring approval semua modul',
            'Batch PDF & export data',
        ],
    ],
    'admin' => [
        'ikon'  => 'fa-user-shield',
        'tugas' => [
            'Tambah & ubah akun Operator / Foreman',
            'Reset password akun level User',
            'Batch PDF & export data',
            'Approval sesuai jabatan (mis. Supervisor)',
        ],
    ],
    'user' => [
        'ikon'  => 'fa-user',
        'tugas' => [
            'Input data sesuai area jabatan (Test Running / Final Inspection / Packing)',
            'Approval sesuai jabatan (Foreman)',
            'Tidak bisa mengelola akun',
        ],
    ],
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kelola User - QC Product</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --maroon: #7B1D1D; --maroon-dk: #5a1414; --maroon-lt: #a83232; --maroon-xlt: #f5e6e6;
        }
        body { background-color: #ebebeb; font-family: 'Segoe UI', sans-serif; font-size: 13px; }
        .top-navbar {
            background: linear-gradient(135deg, var(--maroon-dk) 0%, var(--maroon) 60%, var(--maroon-lt) 100%);
            padding: 10px 24px; box-shadow: 0 4px 15px rgba(123,29,29,0.25); margin-bottom: 16px;
            position: sticky; top: 0; z-index: 1000;
        }
        .nav-btn {
            font-size: 12px; font-weight: 600; border-radius: 6px; padding: 6px 14px;
            border: 1.5px solid rgba(255,255,255,0.4); background: rgba(255,255,255,0.15); color: #fff;
        }
        .nav-btn:hover { background: #fff; color: var(--maroon); }
        .user-pill {
            background: rgba(255,255,255,0.15); border: 1px solid rgba(255,255,255,0.25);
            border-radius: 8px; padding: 5px 12px; display: flex; align-items: center; gap: 8px; color: #fff;
        }
        .user-pill .user-name { font-size: 12px; font-weight: 700; }
        .lvl-badge {
            font-size: 10px; font-weight: 700; padding: 3px 8px; border-radius: 4px;
            text-transform: uppercase; letter-spacing: .5px; display: inline-block;
        }
        .lvl-superadmin { background: #f5c518; color: #3d1010; }
        .lvl-admin      { background: var(--maroon); color: #fff; }
        .lvl-user       { background: #e2e3e5; color: #41464b; }
        .page-card { border: none; border-radius: 12px; box-shadow: 0 2px 12px rgba(123,29,29,0.1); }
        .page-card > .card-header {
            background: linear-gradient(135deg, var(--maroon-dk) 0%, var(--maroon) 60%, var(--maroon-lt) 100%);
            color: #fff; border-radius: 12px 12px 0 0;
        }
        .level-card { border: none; border-left: 4px solid var(--maroon); border-radius: 10px; height: 100%; }
        .level-card.superadmin { border-left-color: #f5c518; }
        .level-card.user       { border-left-color: #adb5bd; }
        .level-card ul { padding-left: 18px; margin-bottom: 0; font-size: 12px; color: #444; }
        .level-card .jumlah { font-size: 22px; font-weight: 800; color: var(--maroon); line-height: 1; }
        .table-user th { background: var(--maroon-xlt); color: var(--maroon-dk); font-size: 12px; white-space: nowrap; }
        .table-user td { vertical-align: middle; font-size: 12.5px; }
        .btn-maroon { background: var(--maroon); color: #fff; font-weight: 600; }
        .btn-maroon:hover { background: var(--maroon-dk); color: #fff; }
        .row-self { background: #fffbea; }
    </style>
</head>
<body>

<div class="top-navbar d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div class="d-flex align-items-center gap-2">
        <a href="index.php" class="btn nav-btn"><i class="fa-solid fa-arrow-left me-1"></i>Dashboard</a>
        <span class="text-white fw-bold ms-2" style="letter-spacing:1px;"><i class="fa-solid fa-users-gear me-1"></i>KELOLA USER</span>
    </div>
    <div class="d-flex align-items-center gap-2">
        <div class="user-pill">
            <i class="fa-solid fa-user-gear opacity-75"></i>
            <span class="user-name"><?php echo e($_SESSION['nama_lengkap']); ?></span>
            <span class="lvl-badge lvl-<?php echo e($level_akses); ?>"><?php echo e(label_level($level_akses)); ?></span>
        </div>
        <a href="ganti_password.php" class="btn nav-btn" title="Ganti Password"><i class="fa-solid fa-key"></i></a>
        <a href="logout.php" class="btn nav-btn" onclick="return confirm('Yakin ingin keluar?')">
            <i class="fa-solid fa-right-from-bracket me-1"></i>LOG OUT
        </a>
    </div>
</div>

<div class="container-fluid pb-4" style="max-width:1400px;">

    <?php if ($flash): ?>
    <div class="alert alert-<?php echo e($flash['tipe']); ?> alert-dismissible fade show py-2" role="alert">
        <?php echo e($flash['pesan']); ?>
        <button type="button" class="btn-close py-2" data-bs-dismiss="alert" aria-label="Tutup"></button>
    </div>
    <?php endif; ?>

    <!-- Pembagian hak akses -->
    <div class="row g-3 mb-3">
        <?php foreach ($tugas_level as $lv => $info): ?>
        <div class="col-md-4">
            <div class="card level-card <?php echo e($lv); ?> shadow-sm">
                <div class="card-body py-3">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div>
                            <span class="lvl-badge lvl-<?php echo e($lv); ?>"><i class="fa-solid <?php echo e($info['ikon']); ?> me-1"></i><?php echo e(label_level($lv)); ?></span>
                        </div>
                        <div class="text-end">
                            <div class="jumlah"><?php echo (int)$jumlah[$lv]; ?></div>
                            <small class="text-muted">akun</small>
                        </div>
                    </div>
                    <ul>
                        <?php foreach ($info['tugas'] as $t): ?><li><?php echo e($t); ?></li><?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Daftar user -->
    <div class="card page-card">
        <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h6 class="m-0 fw-bold"><i class="fa-solid fa-address-book me-2"></i>DAFTAR AKUN (<?php echo count($users); ?>)</h6>
            <div class="d-flex gap-2">
                <input type="search" id="cariUser" class="form-control form-control-sm" placeholder="Cari NIK / nama / jabatan..." style="min-width:220px;">
                <button type="button" class="btn btn-sm btn-light fw-bold" onclick="bukaForm(null)" style="color:var(--maroon); white-space:nowrap;">
                    <i class="fa-solid fa-user-plus me-1"></i>Tambah User
                </button>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-hover table-user mb-0">
                <thead>
                    <tr>
                        <th style="width:40px;">No</th>
                        <th>NIK</th>
                        <th>Nama Lengkap</th>
                        <th>Email</th>
                        <th>Jabatan</th>
                        <th>Level Akses</th>
                        <th>Password</th>
                        <th style="width:160px;" class="text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody id="tbodyUser">
                <?php foreach ($users as $i => $u):
                    $is_self   = ((int)$u['id_user'] === $my_id);
                    $bisa_ubah = boleh_ubah($is_superadmin, $my_id, $u);
                    $bisa_hapus = boleh_hapus($is_superadmin, $my_id, $u);
                    $data_js = [
                        'id_user' => (int)$u['id_user'], 'nik' => $u['NIK'], 'nama_lengkap' => $u['nama_lengkap'],
                        'email' => $u['email'] ?? '', 'role' => $u['role'], 'level_akses' => $u['level_akses'],
                        'self' => $is_self,
                    ];
                ?>
                    <tr class="<?php echo $is_self ? 'row-self' : ''; ?>">
                        <td class="text-muted"><?php echo $i + 1; ?></td>
                        <td class="fw-bold"><?php echo e($u['NIK']); ?></td>
                        <td><?php echo e($u['nama_lengkap']); ?><?php if ($is_self): ?> <span class="badge bg-warning text-dark">Anda</span><?php endif; ?></td>
                        <td><?php echo $u['email'] ? e($u['email']) : '<span class="text-muted">-</span>'; ?></td>
                        <td><?php echo e(label_jabatan($u['role'])); ?></td>
                        <td><span class="lvl-badge lvl-<?php echo e($u['level_akses']); ?>"><?php echo e(label_level($u['level_akses'])); ?></span></td>
                        <td>
                            <?php if ($u['pw_terenkripsi']): ?>
                                <span class="text-success" style="font-size:11px;"><i class="fa-solid fa-lock me-1"></i>Terenkripsi</span>
                            <?php else: ?>
                                <span class="text-warning-emphasis" style="font-size:11px;" title="Password masih tersimpan dalam format lama. Ganti password supaya tersimpan terenkripsi."><i class="fa-solid fa-triangle-exclamation me-1"></i>Format lama, perlu diganti</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center text-nowrap">
                            <?php if ($bisa_ubah): ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick='bukaForm(<?php echo e(json_encode($data_js)); ?>)'>
                                <i class="fa-solid fa-pen-to-square me-1"></i>Ubah
                            </button>
                            <?php endif; ?>
                            <?php if ($bisa_hapus): ?>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick='hapusUser(<?php echo (int)$u['id_user']; ?>, <?php echo e(json_encode($u['nama_lengkap'] . ' (' . $u['NIK'] . ')')); ?>)'>
                                <i class="fa-solid fa-trash"></i>
                            </button>
                            <?php endif; ?>
                            <?php if (!$bisa_ubah && !$bisa_hapus): ?>
                            <span class="text-muted" style="font-size:11px;"><i class="fa-solid fa-lock me-1"></i>Hanya Superadmin</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>
</div>

<!-- MODAL TAMBAH / UBAH -->
<div class="modal fade" id="modalUser" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="kelola_user.php" autocomplete="off">
            <div class="modal-header py-2" style="background:var(--maroon); color:#fff;">
                <h6 class="modal-title fw-bold" id="judulForm">Tambah User</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="aksi" value="simpan">
                <input type="hidden" name="id_user" id="f_id" value="0">

                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">NIK <span class="text-danger">*</span></label>
                    <input type="text" name="nik" id="f_nik" class="form-control form-control-sm" maxlength="50" required>
                    <div class="form-text">Dipakai untuk login.</div>
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Nama Lengkap <span class="text-danger">*</span></label>
                    <input type="text" name="nama_lengkap" id="f_nama" class="form-control form-control-sm" maxlength="100" required>
                </div>
                <div class="mb-2">
                    <label class="form-label fw-semibold mb-1">Email</label>
                    <input type="email" name="email" id="f_email" class="form-control form-control-sm" maxlength="100" placeholder="nama@yanmar.com">
                    <div class="form-text">Dipakai untuk notifikasi email approval (Supervisor ke atas).</div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Jabatan <span class="text-danger">*</span></label>
                        <select name="role" id="f_role" class="form-select form-select-sm" required>
                            <?php foreach (DAFTAR_JABATAN as $key => $label): ?>
                            <option value="<?php echo e($key); ?>" data-admin-ok="<?php echo in_array($key, JABATAN_UNTUK_ADMIN, true) ? '1' : '0'; ?>"><?php echo e($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Menentukan form & level approval.</div>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold mb-1">Level Akses <span class="text-danger">*</span></label>
                        <select name="level_akses" id="f_level" class="form-select form-select-sm">
                            <?php foreach (LEVEL_AKSES as $key => $label): ?>
                            <option value="<?php echo e($key); ?>"><?php echo e($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text" id="f_level_note"></div>
                    </div>
                </div>
                <div class="mb-1">
                    <label class="form-label fw-semibold mb-1" id="f_pw_label">Password <span class="text-danger">*</span></label>
                    <div class="input-group input-group-sm">
                        <input type="password" name="password" id="f_pw" class="form-control" minlength="<?php echo PASSWORD_MIN_LENGTH; ?>" autocomplete="new-password">
                        <button type="button" class="btn btn-outline-secondary" onclick="togglePw()" tabindex="-1"><i class="fa-solid fa-eye" id="f_pw_icon"></i></button>
                    </div>
                    <div class="form-text" id="f_pw_note">Minimal <?php echo PASSWORD_MIN_LENGTH; ?> karakter. Disimpan terenkripsi.</div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-maroon"><i class="fa-solid fa-floppy-disk me-1"></i>Simpan</button>
            </div>
        </form>
    </div>
</div>

<!-- FORM HAPUS (tersembunyi) -->
<form method="POST" action="kelola_user.php" id="formHapus" class="d-none">
    <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['csrf_token']); ?>">
    <input type="hidden" name="aksi" value="hapus">
    <input type="hidden" name="id_user" id="hapus_id" value="0">
</form>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const IS_SUPERADMIN = <?php echo $is_superadmin ? 'true' : 'false'; ?>;
const PW_MIN = <?php echo PASSWORD_MIN_LENGTH; ?>;
let modalUser = null;

function bukaForm(u) {
    const baru = !u;
    const self = !!(u && u.self);
    document.getElementById('judulForm').textContent = baru ? 'Tambah User' : 'Ubah User: ' + u.nama_lengkap;
    document.getElementById('f_id').value    = baru ? 0 : u.id_user;
    document.getElementById('f_nik').value   = baru ? '' : u.nik;
    document.getElementById('f_nama').value  = baru ? '' : u.nama_lengkap;
    document.getElementById('f_email').value = baru ? '' : (u.email || '');

    // Jabatan: Admin hanya boleh memberi jabatan Operator / Foreman; tidak bisa ubah jabatan sendiri
    const selRole = document.getElementById('f_role');
    const roleTerkunci = self && !IS_SUPERADMIN;
    [...selRole.options].forEach(o => { o.disabled = !IS_SUPERADMIN && !roleTerkunci && o.dataset.adminOk !== '1'; });
    selRole.value = baru ? 'operator_test' : u.role;
    selRole.disabled = roleTerkunci;

    // Level akses: hanya Superadmin yang bisa mengatur, dan tidak untuk akun sendiri
    const selLevel = document.getElementById('f_level');
    selLevel.value = baru ? 'user' : u.level_akses;
    selLevel.disabled = !IS_SUPERADMIN || self;
    const note = document.getElementById('f_level_note');
    if (self) note.textContent = 'Level akses akun sendiri tidak bisa diubah.';
    else if (!IS_SUPERADMIN) note.textContent = 'Admin hanya bisa mengelola akun level User.';
    else note.textContent = '';

    // Password: wajib untuk akun baru, opsional saat ubah
    const pw = document.getElementById('f_pw');
    pw.value = '';
    pw.type = 'password';
    pw.required = baru;
    document.getElementById('f_pw_label').innerHTML = baru
        ? 'Password <span class="text-danger">*</span>'
        : 'Password Baru';
    document.getElementById('f_pw_note').textContent = baru
        ? 'Minimal ' + PW_MIN + ' karakter. Disimpan terenkripsi.'
        : 'Kosongkan jika tidak ingin mengganti password. Minimal ' + PW_MIN + ' karakter.';

    if (!modalUser) modalUser = new bootstrap.Modal(document.getElementById('modalUser'));
    modalUser.show();
}

function togglePw() {
    const pw = document.getElementById('f_pw');
    const icon = document.getElementById('f_pw_icon');
    pw.type = pw.type === 'password' ? 'text' : 'password';
    icon.className = pw.type === 'password' ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
}

function hapusUser(id, label) {
    if (!confirm('Hapus akun ' + label + '?\n\nAkun yang dihapus tidak bisa login lagi dan tidak bisa dikembalikan.')) return;
    document.getElementById('hapus_id').value = id;
    document.getElementById('formHapus').submit();
}

document.getElementById('cariUser').addEventListener('input', function () {
    const kata = this.value.toLowerCase().trim();
    document.querySelectorAll('#tbodyUser tr').forEach(tr => {
        tr.style.display = tr.textContent.toLowerCase().includes(kata) ? '' : 'none';
    });
});
</script>
</body>
</html>
