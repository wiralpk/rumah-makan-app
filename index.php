<?php
session_start();

// --- KONFIGURASI DATABASE ---
$host = '127.0.0.1';
$dbname = 'db_restoran';
$user = 'root';
$pass = '';
$port = 3306;

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    die("<div style='text-align:center; margin-top:50px;'>
        <h1>Gagal Koneksi Database</h1>
        <p>Pastikan database <b>$dbname</b> sudah dibuat dan konfigurasi benar.</p>
        <p>Error: " . $e->getMessage() . "</p>
        </div>");
}

// --- HELPER FUNCTIONS ---
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function checkRole($allowed_roles) {
    if (!in_array($_SESSION['role'], $allowed_roles)) {
        echo "<script>alert('Akses Ditolak!'); window.location='?page=dashboard';</script>";
        exit;
    }
}

function formatRupiah($angka){
    return "Rp " . number_format($angka ?: 0, 0, ',', '.');
}

// --- EXPORT CSV LOGIC ---
if (isset($_GET['action']) && $_GET['action'] == 'export_csv' && isLoggedIn()) {
    checkRole(['admin', 'kasir']);
    $start = $_GET['start'] ?: date('Y-m-d');
    $end = $_GET['end'] ?: date('Y-m-d');
    
    $sql = "SELECT p.tanggal, p.nama_pelanggan, p.nomor_meja, p.total_harga, 
            GROUP_CONCAT(CONCAT(m.nama_menu, ' (', dp.jumlah, ')') SEPARATOR '; ') as rincian
            FROM pesanan p 
            JOIN detail_pesanan dp ON p.id = dp.pesanan_id 
            JOIN menu m ON dp.menu_id = m.id 
            WHERE DATE(p.tanggal) BETWEEN ? AND ? AND p.status = 'dibayar'
            GROUP BY p.id ORDER BY p.tanggal DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$start, $end]);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Laporan_Resto_'. $start .'_to_'. $end .'.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Tanggal', 'Pelanggan', 'Meja', 'Menu (Qty)', 'Total Harga']);
    foreach ($data as $row) {
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
}

// --- LOGOUT LOGIC ---
if (isset($_GET['action']) && $_GET['action'] == 'logout') {
    session_destroy();
    header("Location: index.php");
    exit;
}

// --- LOGIN LOGIC ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['login'])) {
    $username = $_POST['username'];
    $password = $_POST['password'];

    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    $loginSuccess = false;
    if ($user) {
        if (password_verify($password, $user['password'])) {
            $loginSuccess = true;
        } elseif ($password == $username) { // Fallback untuk password legacy/plain text
             $loginSuccess = true;
        }
    }

    if ($loginSuccess) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        header("Location: ?page=dashboard");
        exit;
    } else {
        $error = "Username atau Password salah!";
    }
}

// --- CRUD LOGIC (POST) ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isLoggedIn()) {
    
    // --- CRUD MENU ---
    if (isset($_POST['add_menu']) && $_SESSION['role'] == 'admin') {
        $stmt = $pdo->prepare("INSERT INTO menu (nama_menu, harga, kategori, stok) VALUES (?, ?, ?, ?)");
        $stmt->execute([$_POST['nama'], $_POST['harga'], $_POST['kategori'], $_POST['stok']]);
        header("Location: ?page=menu&msg=sukses");
    }

    if (isset($_POST['update_menu']) && $_SESSION['role'] == 'admin') {
        $stmt = $pdo->prepare("UPDATE menu SET nama_menu=?, harga=?, kategori=?, stok=? WHERE id=?");
        $stmt->execute([$_POST['nama'], $_POST['harga'], $_POST['kategori'], $_POST['stok'], $_POST['id']]);
        header("Location: ?page=menu&msg=update_sukses");
    }

    if (isset($_POST['delete_menu']) && $_SESSION['role'] == 'admin') {
        $stmt = $pdo->prepare("DELETE FROM menu WHERE id = ?");
        $stmt->execute([$_POST['id']]);
        header("Location: ?page=menu&msg=hapus");
    }

    // --- CRUD USERS (BARU DITAMBAHKAN) ---
    if (isset($_POST['add_user']) && $_SESSION['role'] == 'admin') {
        // Hash password
        $hashed_password = password_hash($_POST['password'], PASSWORD_DEFAULT);
        
        // Cek username duplikat
        $cek = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $cek->execute([$_POST['username']]);
        if($cek->rowCount() > 0){
            echo "<script>alert('Username sudah ada!'); window.location='?page=users';</script>";
        } else {
            $stmt = $pdo->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, ?)");
            $stmt->execute([$_POST['username'], $hashed_password, $_POST['role']]);
            header("Location: ?page=users&msg=user_added");
        }
    }

    if (isset($_POST['edit_user']) && $_SESSION['role'] == 'admin') {
        $id = $_POST['id'];
        $username = $_POST['username'];
        $role = $_POST['role'];
        $password = $_POST['password'];

        if (!empty($password)) {
            // Jika password diisi, update password juga
            $hashed_password = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET username=?, password=?, role=? WHERE id=?");
            $stmt->execute([$username, $hashed_password, $role, $id]);
        } else {
            // Jika password kosong, jangan ubah password
            $stmt = $pdo->prepare("UPDATE users SET username=?, role=? WHERE id=?");
            $stmt->execute([$username, $role, $id]);
        }
        header("Location: ?page=users&msg=user_updated");
    }

    if (isset($_POST['delete_user']) && $_SESSION['role'] == 'admin') {
        // Mencegah hapus akun sendiri
        if($_POST['id'] == $_SESSION['user_id']){
            echo "<script>alert('Tidak dapat menghapus akun sendiri!'); window.location='?page=users';</script>";
        } else {
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$_POST['id']]);
            header("Location: ?page=users&msg=user_deleted");
        }
    }

    // --- LOGIC PESANAN ---
    if (isset($_POST['create_order']) && $_SESSION['role'] == 'kasir') {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO pesanan (nama_pelanggan, nomor_meja, total_harga, kasir_id, status) VALUES (?, ?, ?, ?, 'pending')");
            $total = 0;
            $stmt->execute([$_POST['pelanggan'], $_POST['meja'], 0, $_SESSION['user_id']]);
            $pesanan_id = $pdo->lastInsertId();

            $items = $_POST['items'];
            $qtys = $_POST['qtys'];
            foreach ($items as $key => $menu_id) {
                if ($qtys[$key] > 0) {
                    $qMenu = $pdo->prepare("SELECT harga FROM menu WHERE id = ?");
                    $qMenu->execute([$menu_id]);
                    $dMenu = $qMenu->fetch();
                    $subtotal = $dMenu['harga'] * $qtys[$key];
                    $total += $subtotal;

                    $stmtDet = $pdo->prepare("INSERT INTO detail_pesanan (pesanan_id, menu_id, jumlah, subtotal) VALUES (?, ?, ?, ?)");
                    $stmtDet->execute([$pesanan_id, $menu_id, $qtys[$key], $subtotal]);

                    $stmtStok = $pdo->prepare("UPDATE menu SET stok = stok - ? WHERE id = ?");
                    $stmtStok->execute([$qtys[$key], $menu_id]);
                }
            }
            $stmtUpd = $pdo->prepare("UPDATE pesanan SET total_harga = ? WHERE id = ?");
            $stmtUpd->execute([$total, $pesanan_id]);
            $pdo->commit();
            header("Location: ?page=dashboard&msg=order_sukses");
        } catch (Exception $e) {
            $pdo->rollBack();
            die("Gagal membuat pesanan: " . $e->getMessage());
        }
    }

    // Update Status Pesanan
    if (isset($_POST['update_status'])) {
        $stmt = $pdo->prepare("UPDATE pesanan SET status = ? WHERE id = ?");
        $stmt->execute([$_POST['status'], $_POST['pesanan_id']]);
        $redir = ($_SESSION['role'] == 'dapur') ? '?page=dapur' : '?page=transaksi';
        header("Location: $redir");
    }
}

$page = isset($_GET['page']) ? $_GET['page'] : 'dashboard';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sistem Informasi Rumah Makan</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body { background-color: #f4f6f9; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .sidebar { min-height: 100vh; background: #2c3e50; color: white; width: 250px; position: fixed; transition: all 0.3s; z-index: 100; }
        .main-content { margin-left: 250px; padding: 25px; width: calc(100% - 250px); min-height: 100vh; }
        .sidebar a { color: #bdc3c7; text-decoration: none; display: block; padding: 12px 20px; border-radius: 5px; margin-bottom: 5px; }
        .sidebar a:hover, .sidebar a.active { background: #34495e; color: white; }
        
        .status-pending { background-color: #f1c40f; color: #000; padding: 4px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: bold;}
        .status-dimasak { background-color: #e67e22; color: white; padding: 4px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: bold;}
        .status-selesai { background-color: #2ecc71; color: white; padding: 4px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: bold;}
        .status-dibayar { background-color: #3498db; color: white; padding: 4px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: bold;}

        @media print {
            .sidebar, .btn, .no-print, form, .breadcrumb, .modal { display: none !important; }
            .main-content { margin-left: 0; width: 100%; padding: 0; }
            body { background-color: white; }
            .card { border: none !important; box-shadow: none !important; }
            .table { width: 100% !important; border-collapse: collapse; margin-top: 20px; }
            .table th, .table td { border: 1px solid #000 !important; padding: 10px; font-size: 10pt; }
            .print-header { display: block !important; text-align: center; border-bottom: 2px solid #000; padding-bottom: 10px; margin-bottom: 20px; }
        }
        .print-header { display: none; }
    </style>
</head>
<body>

<?php if (!isLoggedIn()): ?>
    <div class="container d-flex justify-content-center align-items-center" style="height: 100vh;">
        <div class="card shadow-lg overflow-hidden" style="width: 900px; max-width: 95%;">
            <div class="row g-0">
                <div class="col-md-6 d-none d-md-block bg-dark">
                    <img src="https://images.unsplash.com/photo-1555396273-367ea4eb4db5?auto=format&fit=crop&w=800&q=80" alt="Resto" class="w-100 h-100" style="object-fit: cover;">
                </div>
                <div class="col-md-6 p-5 align-self-center">
                    <div class="text-center mb-4">
                        <i class="fas fa-utensils fa-3x text-primary mb-3"></i>
                        <h3 class="fw-bold">Rumah Makan Sukses Lancar Rezeki</h3>
                        <p class="text-muted small">Silakan login untuk melanjutkan</p>
                    </div>
                    <?php if(isset($error)): ?><div class="alert alert-danger py-2 small text-center"><?= $error ?></div><?php endif; ?>
                    <form method="post">
                        <div class="mb-3"><label class="form-label small text-muted">Username</label><input type="text" name="username" class="form-control" required></div>
                        <div class="mb-4"><label class="form-label small text-muted">Password</label><input type="password" name="password" class="form-control" required></div>
                        <button type="submit" name="login" class="btn btn-primary w-100 py-2 fw-bold">Masuk</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
<?php else: ?>
    <div class="sidebar p-3 d-none d-md-block">
        <h4 class="mb-4 text-center fw-bold">RM Sukses Lancar Rezeki</h4>
        <div class="mb-4 text-center text-white-50 small border-bottom pb-3">
            <i class="fas fa-user-circle me-1"></i> <?= ucfirst($_SESSION['username']) ?> (<?= ucfirst($_SESSION['role']) ?>)
        </div>
        <a href="?page=dashboard" class="<?= $page == 'dashboard' ? 'active' : '' ?>"><i class="fas fa-chart-line me-2"></i> Dashboard</a>
        <?php if($_SESSION['role'] == 'admin'): ?>
            <a href="?page=menu" class="<?= $page == 'menu' ? 'active' : '' ?>"><i class="fas fa-hamburger me-2"></i> Menu Makanan</a>
            <a href="?page=users" class="<?= $page == 'users' ? 'active' : '' ?>"><i class="fas fa-user-shield me-2"></i> Pengguna</a>
        <?php endif; ?>
        <?php if($_SESSION['role'] == 'kasir' || $_SESSION['role'] == 'admin'): ?>
            <a href="?page=order" class="<?= $page == 'order' ? 'active' : '' ?>"><i class="fas fa-shopping-cart me-2"></i> Order Baru</a>
            <a href="?page=transaksi" class="<?= $page == 'transaksi' ? 'active' : '' ?>"><i class="fas fa-history me-2"></i> Riwayat</a>
            <a href="?page=laporan" class="<?= $page == 'laporan' ? 'active' : '' ?>"><i class="fas fa-print me-2"></i> Laporan</a>
        <?php endif; ?>
        <?php if($_SESSION['role'] == 'dapur' || $_SESSION['role'] == 'admin'): ?>
            <a href="?page=dapur" class="<?= $page == 'dapur' ? 'active' : '' ?>"><i class="fas fa-fire-alt me-2"></i> Monitor Dapur</a>
        <?php endif; ?>
        <a href="?action=logout" class="text-danger mt-5"><i class="fas fa-sign-out-alt me-2"></i> Keluar</a>
    </div>

    <div class="main-content">
        <?php
        switch($page) {
            case 'dashboard':
                ?>
                <h2 class="fw-bold">Dashboard Overview</h2>
                <div class="row mt-4">
                    <div class="col-md-4">
                        <div class="card border-0 shadow-sm bg-primary text-white mb-3">
                            <div class="card-body">
                                <h6 class="text-uppercase small">Pesanan Aktif</h6>
                                <h3 class="fw-bold"><?= $pdo->query("SELECT COUNT(*) FROM pesanan WHERE status != 'dibayar'")->fetchColumn() ?></h3>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="card border-0 shadow-sm bg-success text-white mb-3">
                            <div class="card-body">
                                <h6 class="text-uppercase small">Total Omzet (Bulan Ini)</h6>
                                <h3 class="fw-bold"><?= formatRupiah((float)$pdo->query("SELECT SUM(total_harga) FROM pesanan WHERE status = 'dibayar' AND MONTH(tanggal) = MONTH(CURRENT_DATE())")->fetchColumn()) ?></h3>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="card border-0 shadow-sm bg-dark text-white mb-3">
                            <div class="card-body">
                                <h6 class="text-uppercase small">Varian Menu</h6>
                                <h3 class="fw-bold"><?= $pdo->query("SELECT COUNT(*) FROM menu")->fetchColumn() ?></h3>
                            </div>
                        </div>
                    </div>
                </div>
                <?php
                break;

            case 'laporan':
                checkRole(['admin', 'kasir']);
                $start = isset($_GET['start']) ? $_GET['start'] : date('Y-m-d');
                $end = isset($_GET['end']) ? $_GET['end'] : date('Y-m-d');
                
                $sql = "SELECT p.*, GROUP_CONCAT(CONCAT(m.nama_menu, ' (', dp.jumlah, ')') SEPARATOR ', ') as rincian_menu 
                        FROM pesanan p 
                        JOIN detail_pesanan dp ON p.id = dp.pesanan_id 
                        JOIN menu m ON dp.menu_id = m.id 
                        WHERE DATE(p.tanggal) BETWEEN ? AND ? AND p.status = 'dibayar'
                        GROUP BY p.id ORDER BY p.tanggal DESC";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$start, $end]);
                $laporan = $stmt->fetchAll();
                ?>
                
                <div class="print-header">
                    <h1>Rumah Makan Sukses Lancar Rezeki</h1>
                    <p>Jl. Kuliner No. 50, Depok Pancoran Mas</p>
                    <hr>
                    <h4>LAPORAN PENDAPATAN</h4>
                    <p>Periode: <?= date('d/m/Y', strtotime($start)) ?> - <?= date('d/m/Y', strtotime($end)) ?></p>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-4 no-print">
                    <h2 class="fw-bold"><i class="fas fa-file-invoice-dollar text-primary"></i> Laporan</h2>
                    <div class="btn-group">
                        <button onclick="window.print()" class="btn btn-primary shadow-sm"><i class="fas fa-file-pdf me-2"></i> Simpan PDF</button>
                        <a href="?action=export_csv&start=<?= $start ?>&end=<?= $end ?>" class="btn btn-success shadow-sm"><i class="fas fa-file-excel me-2"></i> Unduh Excel (CSV)</a>
                    </div>
                </div>

                <div class="card border-0 shadow-sm p-3 mb-4 no-print">
                    <form method="get" class="row g-3">
                        <input type="hidden" name="page" value="laporan">
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Mulai Dari</label>
                            <input type="date" name="start" class="form-control" value="<?= $start ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Sampai Dengan</label>
                            <input type="date" name="end" class="form-control" value="<?= $end ?>">
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button type="submit" class="btn btn-dark w-100 fw-bold">Filter Laporan</button>
                        </div>
                    </form>
                </div>

                <div class="card border-0 shadow-sm overflow-hidden">
                    <div class="card-body p-0">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-dark">
                                <tr>
                                    <th class="ps-3">Waktu</th>
                                    <th>Pelanggan</th>
                                    <th>Meja</th>
                                    <th>Rincian Pesanan</th>
                                    <th class="text-end pe-3">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $grandTotal = 0;
                                if(count($laporan) > 0):
                                    foreach($laporan as $l): 
                                        $grandTotal += $l['total_harga'];
                                    ?>
                                    <tr>
                                        <td class="ps-3 small"><?= date('d/m H:i', strtotime($l['tanggal'])) ?></td>
                                        <td class="fw-bold"><?= htmlspecialchars($l['nama_pelanggan']) ?></td>
                                        <td><span class="badge bg-secondary">Meja <?= $l['nomor_meja'] ?></span></td>
                                        <td><small class="text-muted"><?= $l['rincian_menu'] ?></small></td>
                                        <td class="text-end pe-3 fw-bold"><?= formatRupiah($l['total_harga']) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="5" class="text-center py-4 text-muted">Tidak ada data transaksi pada periode ini.</td></tr>
                                <?php endif; ?>
                            </tbody>
                            <tfoot class="table-light">
                                <tr class="fs-5">
                                    <td colspan="4" class="text-end fw-bold">TOTAL PENDAPATAN :</td>
                                    <td class="text-end pe-3 fw-bold text-success"><?= formatRupiah($grandTotal) ?></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
                <?php
                break;

            case 'menu':
                checkRole(['admin']);
                $menus = $pdo->query("SELECT * FROM menu ORDER BY kategori, nama_menu");
                ?>
                <div class="d-flex justify-content-between mb-4">
                    <h2 class="fw-bold">Manajemen Menu</h2>
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addMenuModal"><i class="fas fa-plus me-2"></i> Menu Baru</button>
                </div>
                <div class="card border-0 shadow-sm overflow-hidden">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light"><tr><th class="ps-3">Menu</th><th>Kategori</th><th>Harga</th><th>Stok</th><th class="text-center">Aksi</th></tr></thead>
                            <tbody>
                            <?php while($row = $menus->fetch()): ?>
                                <tr>
                                    <td class="ps-3 fw-bold"><?= htmlspecialchars($row['nama_menu']) ?></td>
                                    <td><span class="badge bg-info text-dark"><?= ucfirst($row['kategori']) ?></span></td>
                                    <td><?= formatRupiah($row['harga']) ?></td>
                                    <td><?= $row['stok'] ?> porsi</td>
                                    <td class="text-center">
                                        <button class="btn btn-outline-warning btn-sm border-0" data-bs-toggle="modal" data-bs-target="#editMenuModal" data-id="<?= $row['id'] ?>" data-nama="<?= htmlspecialchars($row['nama_menu']) ?>" data-kategori="<?= $row['kategori'] ?>" data-harga="<?= $row['harga'] ?>" data-stok="<?= $row['stok'] ?>"><i class="fas fa-edit"></i></button>
                                        <form method="post" onsubmit="return confirm('Hapus menu ini?');" style="display:inline;">
                                            <input type="hidden" name="id" value="<?= $row['id'] ?>">
                                            <button type="submit" name="delete_menu" class="btn btn-outline-danger btn-sm border-0"><i class="fas fa-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Modal Tambah Menu -->
                <div class="modal fade" id="addMenuModal" tabindex="-1">
                    <div class="modal-dialog">
                        <form method="post" class="modal-content">
                            <div class="modal-header"><h5 class="modal-title">Tambah Menu Baru</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                            <div class="modal-body">
                                <div class="mb-3"><label>Nama Menu</label><input type="text" name="nama" class="form-control" required></div>
                                <div class="mb-3"><label>Harga</label><input type="number" name="harga" class="form-control" required></div>
                                <div class="mb-3"><label>Kategori</label>
                                    <select name="kategori" class="form-select">
                                        <option value="makanan">Makanan</option>
                                        <option value="minuman">Minuman</option>
                                        <option value="snack">Snack</option>
                                    </select>
                                </div>
                                <div class="mb-3"><label>Stok Awal</label><input type="number" name="stok" class="form-control" value="100" required></div>
                            </div>
                            <div class="modal-footer"><button type="submit" name="add_menu" class="btn btn-primary">Simpan</button></div>
                        </form>
                    </div>
                </div>

                <!-- Modal Edit Menu -->
                <div class="modal fade" id="editMenuModal" tabindex="-1">
                    <div class="modal-dialog">
                        <form method="post" class="modal-content">
                            <div class="modal-header"><h5 class="modal-title">Edit Menu</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                            <div class="modal-body">
                                <input type="hidden" name="id" id="edit_id">
                                <div class="mb-3"><label>Nama Menu</label><input type="text" name="nama" id="edit_nama" class="form-control" required></div>
                                <div class="mb-3"><label>Harga</label><input type="number" name="harga" id="edit_harga" class="form-control" required></div>
                                <div class="mb-3"><label>Kategori</label>
                                    <select name="kategori" id="edit_kategori" class="form-select">
                                        <option value="makanan">Makanan</option>
                                        <option value="minuman">Minuman</option>
                                        <option value="snack">Snack</option>
                                    </select>
                                </div>
                                <div class="mb-3"><label>Stok</label><input type="number" name="stok" id="edit_stok" class="form-control" required></div>
                            </div>
                            <div class="modal-footer"><button type="submit" name="update_menu" class="btn btn-primary">Update</button></div>
                        </form>
                    </div>
                </div>
                <?php
                break;
            
            // --- BAGIAN USER CRUD ---
            case 'users':
                checkRole(['admin']);
                $users = $pdo->query("SELECT * FROM users ORDER BY role, username");
                ?>
                <div class="d-flex justify-content-between mb-4">
                    <h2 class="fw-bold">Manajemen Pengguna</h2>
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addUserModal"><i class="fas fa-plus me-2"></i> User Baru</button>
                </div>

                <div class="card border-0 shadow-sm overflow-hidden">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">ID</th>
                                    <th>Username</th>
                                    <th>Role</th>
                                    <th class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php while($u = $users->fetch()): ?>
                                <tr>
                                    <td class="ps-3 text-muted">#<?= $u['id'] ?></td>
                                    <td class="fw-bold"><?= htmlspecialchars($u['username']) ?></td>
                                    <td>
                                        <?php 
                                        $badgeColor = ($u['role'] == 'admin') ? 'bg-danger' : (($u['role'] == 'kasir') ? 'bg-success' : 'bg-warning text-dark'); 
                                        ?>
                                        <span class="badge <?= $badgeColor ?>"><?= ucfirst($u['role']) ?></span>
                                    </td>
                                    <td class="text-center">
                                        <button class="btn btn-outline-info btn-sm border-0" 
                                            data-bs-toggle="modal" 
                                            data-bs-target="#editUserModal" 
                                            data-id="<?= $u['id'] ?>" 
                                            data-username="<?= htmlspecialchars($u['username']) ?>" 
                                            data-role="<?= $u['role'] ?>">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        
                                        <?php if($u['id'] != $_SESSION['user_id']): ?>
                                        <form method="post" onsubmit="return confirm('Hapus user <?= $u['username'] ?>?');" style="display:inline;">
                                            <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                            <button type="submit" name="delete_user" class="btn btn-outline-danger btn-sm border-0"><i class="fas fa-trash"></i></button>
                                        </form>
                                        <?php else: ?>
                                            <span class="text-muted small ms-2">(Anda)</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Modal Tambah User -->
                <div class="modal fade" id="addUserModal" tabindex="-1">
                    <div class="modal-dialog">
                        <form method="post" class="modal-content">
                            <div class="modal-header"><h5 class="modal-title">Tambah User Baru</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                            <div class="modal-body">
                                <div class="mb-3"><label>Username</label><input type="text" name="username" class="form-control" required autocomplete="off"></div>
                                <div class="mb-3"><label>Password</label><input type="password" name="password" class="form-control" required autocomplete="new-password"></div>
                                <div class="mb-3"><label>Role / Akses</label>
                                    <select name="role" class="form-select">
                                        <option value="kasir">Kasir</option>
                                        <option value="dapur">Dapur</option>
                                        <option value="admin">Admin</option>
                                    </select>
                                </div>
                            </div>
                            <div class="modal-footer"><button type="submit" name="add_user" class="btn btn-primary">Simpan User</button></div>
                        </form>
                    </div>
                </div>

                <!-- Modal Edit User -->
                <div class="modal fade" id="editUserModal" tabindex="-1">
                    <div class="modal-dialog">
                        <form method="post" class="modal-content">
                            <div class="modal-header"><h5 class="modal-title">Edit User</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                            <div class="modal-body">
                                <input type="hidden" name="id" id="edit_user_id">
                                <div class="mb-3"><label>Username</label><input type="text" name="username" id="edit_user_name" class="form-control" required></div>
                                <div class="mb-3">
                                    <label>Password Baru</label>
                                    <input type="password" name="password" class="form-control" placeholder="Kosongkan jika tidak ingin mengubah password">
                                    <small class="text-muted">* Isi hanya jika ingin mengganti password</small>
                                </div>
                                <div class="mb-3"><label>Role / Akses</label>
                                    <select name="role" id="edit_user_role" class="form-select">
                                        <option value="kasir">Kasir</option>
                                        <option value="dapur">Dapur</option>
                                        <option value="admin">Admin</option>
                                    </select>
                                </div>
                            </div>
                            <div class="modal-footer"><button type="submit" name="edit_user" class="btn btn-primary">Update User</button></div>
                        </form>
                    </div>
                </div>
                <?php
                break;

            case 'order':
                checkRole(['admin', 'kasir']);
                $menus = $pdo->query("SELECT * FROM menu WHERE stok > 0 ORDER BY kategori, nama_menu");
                ?>
                <h2 class="fw-bold mb-4">Input Pesanan Baru</h2>
                <form method="post">
                    <div class="row">
                        <div class="col-md-4 mb-4">
                            <div class="card border-0 shadow-sm p-4 sticky-top" style="top: 20px;">
                                <h5 class="fw-bold mb-3">Informasi Meja</h5>
                                <div class="mb-3"><label class="form-label small">Nama Pelanggan</label><input type="text" name="pelanggan" class="form-control" placeholder="Contoh: Budi" required></div>
                                <div class="mb-4"><label class="form-label small">Nomor Meja</label><input type="number" name="meja" class="form-control" placeholder="0" required></div>
                                <button type="submit" name="create_order" class="btn btn-success w-100 py-2 fw-bold"><i class="fas fa-check-circle me-2"></i> Proses Pesanan</button>
                            </div>
                        </div>
                        <div class="col-md-8">
                            <div class="card border-0 shadow-sm overflow-hidden">
                                <div class="card-header bg-white py-3"><h5 class="mb-0 fw-bold text-primary">Pilih Menu</h5></div>
                                <div class="table-responsive" style="max-height: 70vh;">
                                    <table class="table align-middle">
                                        <thead class="table-light"><tr><th class="ps-3">Nama Menu</th><th>Harga</th><th width="150" class="text-center">Jumlah</th></tr></thead>
                                        <tbody>
                                        <?php while($m = $menus->fetch()): ?>
                                            <tr>
                                                <td class="ps-3">
                                                    <div class="fw-bold"><?= htmlspecialchars($m['nama_menu']) ?></div>
                                                    <small class="text-muted"><?= ucfirst($m['kategori']) ?> • Tersedia: <?= $m['stok'] ?></small>
                                                </td>
                                                <td><?= formatRupiah($m['harga']) ?></td>
                                                <td class="pe-3">
                                                    <input type="hidden" name="items[]" value="<?= $m['id'] ?>">
                                                    <div class="input-group input-group-sm">
                                                        <input type="number" name="qtys[]" value="0" min="0" max="<?= $m['stok'] ?>" class="form-control text-center shadow-none">
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </form>
                <?php
                break;

            case 'dapur':
                checkRole(['admin', 'dapur']);
                $orders = $pdo->query("SELECT * FROM pesanan WHERE status IN ('pending', 'dimasak') ORDER BY tanggal ASC");
                ?>
                <h2 class="fw-bold mb-4">Kitchen Monitor</h2>
                <div class="row">
                    <?php if($orders->rowCount() == 0): ?>
                        <div class="col-12 text-center py-5">
                            <i class="fas fa-check-circle fa-4x text-success mb-3"></i>
                            <h4>Semua Pesanan Selesai!</h4>
                        </div>
                    <?php endif; ?>
                    <?php while($o = $orders->fetch()): ?>
                        <div class="col-md-4 mb-4">
                            <div class="card border-0 shadow-sm border-start border-5 border-<?= $o['status'] == 'pending' ? 'warning' : 'info' ?>">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <h5 class="fw-bold mb-0">MEJA <?= $o['nomor_meja'] ?></h5>
                                        <span class="status-<?= $o['status'] ?>"><?= strtoupper($o['status']) ?></span>
                                    </div>
                                    <p class="text-muted small mb-2"><i class="fas fa-user me-1"></i> <?= htmlspecialchars($o['nama_pelanggan']) ?></p>
                                    <hr>
                                    <div class="mb-4">
                                        <?php 
                                        $details = $pdo->prepare("SELECT d.*, m.nama_menu FROM detail_pesanan d JOIN menu m ON d.menu_id = m.id WHERE d.pesanan_id = ?");
                                        $details->execute([$o['id']]);
                                        while($d = $details->fetch()){ 
                                            echo "<div class='d-flex justify-content-between mb-1 fw-bold'><span>{$d['nama_menu']}</span><span>x{$d['jumlah']}</span></div>"; 
                                        }
                                        ?>
                                    </div>
                                    <form method="post">
                                        <input type="hidden" name="pesanan_id" value="<?= $o['id'] ?>">
                                        <input type="hidden" name="status" value="<?= $o['status'] == 'pending' ? 'dimasak' : 'selesai' ?>">
                                        <button type="submit" name="update_status" class="btn btn-<?= $o['status'] == 'pending' ? 'warning' : 'success' ?> w-100 fw-bold">
                                            <?= $o['status'] == 'pending' ? 'Mulai Masak' : 'Pesanan Matang' ?>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endwhile; ?>
                </div>
                <?php
                break;

            case 'transaksi':
                checkRole(['admin', 'kasir']);
                $history = $pdo->query("SELECT * FROM pesanan ORDER BY id DESC LIMIT 50");
                ?>
                <h2 class="fw-bold mb-4">Kasir & Pembayaran</h2>
                <div class="card border-0 shadow-sm overflow-hidden">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light"><tr><th>ID</th><th>Pelanggan</th><th>Meja</th><th>Total</th><th>Status</th><th class="text-center">Aksi</th></tr></thead>
                        <tbody>
                        <?php while($h = $history->fetch()): ?>
                            <tr>
                                <td class="small text-muted">#<?= $h['id'] ?></td>
                                <td class="fw-bold"><?= htmlspecialchars($h['nama_pelanggan']) ?></td>
                                <td>Meja <?= $h['nomor_meja'] ?></td>
                                <td class="fw-bold"><?= formatRupiah($h['total_harga']) ?></td>
                                <td><span class="status-<?= $h['status'] ?>"><?= strtoupper($h['status']) ?></span></td>
                                <td class="text-center">
                                    <?php if($h['status'] == 'selesai'): ?>
                                    <form method="post">
                                        <input type="hidden" name="pesanan_id" value="<?= $h['id'] ?>"><input type="hidden" name="status" value="dibayar">
                                        <button type="submit" name="update_status" class="btn btn-primary btn-sm px-3 fw-bold">PROSES BAYAR</button>
                                    </form>
                                    <?php elseif($h['status'] == 'dibayar'): ?>
                                        <i class="fas fa-check-double text-success"></i>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
                <?php
                break;
        }
        ?>
    </div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Script untuk Modal Edit Menu (yang lama)
    const editModal = document.getElementById('editMenuModal')
    if (editModal) {
        editModal.addEventListener('show.bs.modal', event => {
            const button = event.relatedTarget
            editModal.querySelector('#edit_id').value = button.getAttribute('data-id')
            editModal.querySelector('#edit_nama').value = button.getAttribute('data-nama')
            editModal.querySelector('#edit_kategori').value = button.getAttribute('data-kategori')
            editModal.querySelector('#edit_harga').value = button.getAttribute('data-harga')
            editModal.querySelector('#edit_stok').value = button.getAttribute('data-stok')
        })
    }

    // Script untuk Modal Edit User (BARU)
    const editUserModal = document.getElementById('editUserModal')
    if (editUserModal) {
        editUserModal.addEventListener('show.bs.modal', event => {
            const button = event.relatedTarget
            editUserModal.querySelector('#edit_user_id').value = button.getAttribute('data-id')
            editUserModal.querySelector('#edit_user_name').value = button.getAttribute('data-username')
            editUserModal.querySelector('#edit_user_role').value = button.getAttribute('data-role')
        })
    }
</script>
</body>
</html>