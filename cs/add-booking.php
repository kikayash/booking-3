<?php
session_start();
require_once '../config.php';
require_once '../functions.php';

// Check if user is logged in and is CS
if (!isLoggedIn() || !isCS()) {
    header('Location: ../index.php');
    exit;
}

// Get available rooms
$stmt = $conn->prepare("SELECT r.*, g.nama_gedung FROM tbl_ruang r LEFT JOIN tbl_gedung g ON r.id_gedung = g.id_gedung ORDER BY g.nama_gedung, r.nama_ruang");
$stmt->execute();
$rooms = $stmt->fetchAll();

// Get available users
$stmt = $conn->prepare("SELECT * FROM tbl_users ORDER BY role, email");
$stmt->execute();
$users = $stmt->fetchAll();

// Define add-on facilities with prices
$addonFacilities = [
    'sound_system' => ['name' => 'Sound System', 'price' => 150000, 'icon' => 'fas fa-volume-up'],
    'projector_screen' => ['name' => 'Projector + Screen', 'price' => 100000, 'icon' => 'fas fa-desktop'],
    'catering_snack' => ['name' => 'Catering Snack', 'price' => 25000, 'icon' => 'fas fa-cookie-bite', 'unit' => 'per orang'],
    'catering_lunch' => ['name' => 'Catering Lunch', 'price' => 50000, 'icon' => 'fas fa-utensils', 'unit' => 'per orang'],
    'decoration' => ['name' => 'Dekorasi Ruangan', 'price' => 300000, 'icon' => 'fas fa-gifts'],
    'photography' => ['name' => 'Dokumentasi Foto', 'price' => 500000, 'icon' => 'fas fa-camera'],
    'security' => ['name' => 'Keamanan Tambahan', 'price' => 75000, 'icon' => 'fas fa-shield-alt', 'unit' => 'per jam'],
    'cleaning_service' => ['name' => 'Cleaning Service', 'price' => 100000, 'icon' => 'fas fa-broom'],
    'wifi_upgrade' => ['name' => 'WiFi Premium', 'price' => 200000, 'icon' => 'fas fa-wifi'],
    'parking_valet' => ['name' => 'Valet Parking', 'price' => 300000, 'icon' => 'fas fa-car']
];

// Handle form submission
$message = '';
$alertType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // Enhanced validation
        $required_fields = ['id_user', 'id_ruang', 'nama_acara', 'tanggal', 'jam_mulai', 'jam_selesai', 'keterangan', 'nama_penanggungjawab', 'no_penanggungjawab'];
        
        foreach ($required_fields as $field) {
            if (empty($_POST[$field])) {
                throw new Exception("Field " . ucfirst(str_replace('_', ' ', $field)) . " harus diisi.");
            }
        }
        
        $id_user = $_POST['id_user'];
        $id_ruang = $_POST['id_ruang'];
        $nama_acara = trim($_POST['nama_acara']);
        $tanggal = $_POST['tanggal'];
        $jam_mulai = $_POST['jam_mulai'];
        $jam_selesai = $_POST['jam_selesai'];
        $keterangan = trim($_POST['keterangan']);
        $nama_penanggungjawab = trim($_POST['nama_penanggungjawab']);
        $no_penanggungjawab = preg_replace('/[^0-9]/', '', $_POST['no_penanggungjawab']); // Remove non-numeric
        $is_external = isset($_POST['is_external']) ? 1 : 0;
        
        // Enhanced date validation
        $today = date('Y-m-d');
        $maxDate = date('Y-m-d', strtotime('+6 months')); // 6 bulan ke depan
        $selectedDate = new DateTime($tanggal);
        $dayOfWeek = $selectedDate->format('w'); // 0 = Sunday
        
        if ($tanggal < $today) {
            throw new Exception("Tanggal booking tidak boleh di masa lalu.");
        }
        
        if ($tanggal > $maxDate) {
            throw new Exception("Booking maksimal 6 bulan ke depan.");
        }
        
        if ($dayOfWeek == 0) {
            throw new Exception("Booking tidak diperbolehkan pada hari Minggu.");
        }
        
        // Enhanced time validation
        $start_time = new DateTime($jam_mulai);
        $end_time = new DateTime($jam_selesai);
        $diff = $start_time->diff($end_time);
        $minutes = $diff->h * 60 + $diff->i;
        
        if ($jam_mulai >= $jam_selesai) {
            throw new Exception("Jam selesai harus setelah jam mulai.");
        }
        
        if ($minutes < 30) {
            throw new Exception("Minimum durasi booking adalah 30 menit.");
        }
        
        if ($minutes > 480) { // 8 jam
            throw new Exception("Maksimum durasi booking adalah 8 jam.");
        }
        
        // Working hours validation
        $start_hour = (int)date('H', strtotime($jam_mulai));
        $end_hour = (int)date('H', strtotime($jam_selesai));
        
        if ($start_hour < 7 || $end_hour > 21 || ($end_hour == 21 && date('i', strtotime($jam_selesai)) > 0)) {
            throw new Exception("Jam operasional: 07:00 - 21:00 WIB.");
        }
        
        // Check holiday
        $stmt = $conn->prepare("SELECT COUNT(*) as holiday_count FROM tbl_harilibur WHERE tanggal = ?");
        $stmt->execute([$tanggal]);
        $holiday = $stmt->fetch();
        
        if ($holiday['holiday_count'] > 0) {
            throw new Exception("Tidak dapat booking pada hari libur.");
        }
        
        // Enhanced conflict check
        if (hasBookingConflict($conn, $id_ruang, $tanggal, $jam_mulai, $jam_selesai)) {
            throw new Exception("Terdapat konflik jadwal dengan booking lain. Silakan pilih waktu yang berbeda.");
        }
        
        // Validate phone number
        if (strlen($no_penanggungjawab) < 10 || strlen($no_penanggungjawab) > 15) {
            throw new Exception("Nomor telepon harus antara 10-15 digit.");
        }
        
        // Validate event name
        if (strlen($nama_acara) < 5) {
            throw new Exception("Nama acara minimal 5 karakter.");
        }
        
        // Calculate add-on costs (existing code...)
        // ... [keep the existing add-on calculation code] ...
        
        $conn->beginTransaction();
        
        // Insert booking with additional fields
        $stmt = $conn->prepare("INSERT INTO tbl_booking 
                               (id_user, id_ruang, nama_acara, tanggal, jam_mulai, jam_selesai, keterangan, 
                                nama_penanggungjawab, no_penanggungjawab, status, is_external, 
                                created_by_cs, cs_user_id, addon_total_cost, booking_type, created_at) 
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, 1, ?, ?, ?, NOW())");
        
        $bookingType = $is_external ? 'external' : 'manual';
        
        $stmt->execute([
            $id_user, $id_ruang, $nama_acara, $tanggal, $jam_mulai, $jam_selesai, $keterangan, 
            $nama_penanggungjawab, $no_penanggungjawab, $is_external, $_SESSION['user_id'], $totalAddonCost, $bookingType
        ]);
        
        $bookingId = $conn->lastInsertId();
        
        // Auto-approve untuk dosen
        $user_stmt = $conn->prepare("SELECT role FROM tbl_users WHERE id_user = ?");
        $user_stmt->execute([$id_user]);
        $user_data = $user_stmt->fetch();
        $userRole = $user_data['role'];
        
        $autoApproved = false;
        if ($userRole === 'dosen') {
            $stmt = $conn->prepare("UPDATE tbl_booking 
                                   SET status = 'approve', 
                                       auto_approved = 1, 
                                       approved_at = NOW(), 
                                       approved_by = 'SYSTEM_AUTO',
                                       auto_approval_reason = 'Auto-approved: Dosen booking - Hubungi CS untuk konfirmasi jadwal'
                                   WHERE id_booking = ?");
            $stmt->execute([$bookingId]);
            $autoApproved = true;
        }
        
        // Insert add-on details (existing code...)
        // ... [keep the existing add-on code] ...
        
        // Log CS action
        $action_desc = $autoApproved ? "Dosen booking auto-approved: $nama_acara" : "Manual booking created: $nama_acara";
        $stmt = $conn->prepare("INSERT INTO tbl_cs_actions (cs_user_id, action_type, target_id, description) 
                               VALUES (?, 'create_booking', ?, ?)");
        $stmt->execute([$_SESSION['user_id'], $bookingId, $action_desc]);
        
        $conn->commit();
        
        if ($autoApproved) {
            $message = "✅ Booking DOSEN berhasil dan langsung DISETUJUI! ID: #$bookingId\n\n" .
                      "📞 PENTING: Dosen diminta menghubungi CS untuk konfirmasi penghapusan jadwal kuliah asli jika diperlukan.\n\n" .
                      "📧 Status: APPROVED - Siap digunakan";
        } else {
            $message = "✅ Booking berhasil ditambahkan! ID: #$bookingId\n📧 Notifikasi telah dikirim ke admin untuk persetujuan.";
        }
        
        if ($totalAddonCost > 0) {
            $message .= "\n💰 Total add-on: Rp " . number_format($totalAddonCost, 0, ',', '.');
        }
        $alertType = 'success';
        
        // Log CS action
        $stmt = $conn->prepare("INSERT INTO tbl_cs_actions (cs_user_id, action_type, target_id, description) 
                               VALUES (?, 'create_booking', ?, ?)");
        $stmt->execute([$_SESSION['user_id'], $bookingId, "Manual booking created: $nama_acara"]);
        
        $conn->commit();
        
        $message = "✅ Booking berhasil ditambahkan! ID: #$bookingId\n📧 Notifikasi telah dikirim ke admin untuk persetujuan.";
        if ($totalAddonCost > 0) {
            $message .= "\n💰 Total add-on: Rp " . number_format($totalAddonCost, 0, ',', '.');
        }
        $alertType = 'success';
        
        // Clear form data
        $_POST = [];
        
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollback();
        }
        $message = "❌ " . $e->getMessage();
        $alertType = 'danger';
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tambah Booking Manual - CS STIE MCE</title>
    <link rel="stylesheet" href="../style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <style>
        .addon-card { 
            border: 2px dashed #ddd; 
            border-radius: 10px; 
            padding: 15px; 
            margin: 10px 0; 
            cursor: pointer; 
            transition: all 0.3s;
        }
        .addon-card:hover { 
            border-color: #007bff; 
            background: #f8f9fa; 
        }
        .addon-card.selected { 
            border-color: #28a745; 
            background: #d4edda; 
            border-style: solid; 
        }
        .addon-price { 
            font-size: 1.2rem; 
            color: #dc3545; 
            font-weight: bold; 
        }
        .total-display {
            background: linear-gradient(45deg, #28a745, #20c997);
            color: white;
            padding: 15px;
            border-radius: 10px;
            text-align: center;
            margin: 15px 0;
        }
        /* Fix untuk icon di sidebar */
        .list-group-item i {
            display: inline-block !important;
            width: 20px;
            text-align: center;
            margin-right: 8px;
            font-size: 14px;
        }
        
        .sidebar-cs .list-group-item {
            padding: 12px 20px;
            border: none;
            color: #333;
            text-decoration: none;
            transition: all 0.3s ease;
        }
        
        .sidebar-cs .list-group-item:hover {
            background-color: #f8f9fa;
            color: #e91e63;
            padding-left: 25px;
        }
        
        .sidebar-cs .list-group-item.active {
            background-color: #e91e63;
            color: white;
            border-left: 4px solid #ad1457;
        }
        
        .notification-badge {
            background: #dc3545;
            color: white;
            font-size: 0.7rem;
            padding: 2px 6px;
            border-radius: 10px;
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
        }
        
        /* Stat cards icons */
        .stat-icon {
            width: 60px;
            height: 60px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
            margin-bottom: 15px;
        }
        
        .cs-stat-icon-primary {
            background: linear-gradient(135deg, #e91e63, #ad1457);
            color: white;
        }
    </style>
</head>
<body class="cs-theme">
    <header>
        <?php $backPath = '../'; include '../header.php'; ?>
    </header>

    <div class="container-fluid mt-4">
        <div class="row">
            <!-- CS Sidebar -->
            <div class="col-md-3 col-lg-2">
                <div class="card shadow dashboard-sidebar sidebar-cs">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0"><i class="fas fa-headset me-2"></i>Menu CS</h5>
                    </div>
                    <div class="list-group list-group-flush">
                        <a href="dashboard.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-tachometer-alt me-2"></i> Dashboard CS
                        </a>
                        <a href="add-booking.php" class="list-group-item list-group-item-action active">
                            <i class="fas fa-plus-circle me-2"></i> Tambah Booking Manual
                        </a>
                        <a href="today_rooms.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-calendar-day me-2"></i> Ruangan Hari Ini
                        </a>
                        <a href="schedule_management.php" class="list-group-item list-group-item-action position-relative">
                        <i class="fas fa-calendar-edit me-2"></i>Kelola Jadwal Dosen
                        </a>
                        <a href="../index.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-calendar me-2"></i> Kalender Booking
                        </a>
                        <a href="../logout.php" class="list-group-item list-group-item-action text-danger">
                            <i class="fas fa-sign-out-alt me-2"></i> Logout
                        </a>
                    </div>
                </div>
            </div>
            
            <!-- Main Content -->
            <div class="col-md-9 col-lg-10">
                <div class="card shadow">
                    <div class="card-header bg-primary text-white">
                        <h4 class="mb-0">
                            <i class="fas fa-plus-circle me-2"></i>Tambah Booking Manual - Customer Service
                        </h4>
                    </div>
                    <div class="card-body">
                        <?php if ($message): ?>
                            <div class="alert alert-<?= $alertType ?> alert-dismissible fade show" role="alert">
                                <?= $message ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                            </div>
                        <?php endif; ?>
                        
                        <div class="alert alert-info">
                            <h6><i class="fas fa-info-circle me-2"></i>Informasi CS</h6>
                            <ul class="mb-0">
                                <li>Semua booking CS memerlukan persetujuan admin</li>
                                <li>Add-on tersedia untuk acara eksternal (centang checkbox)</li>
                                <li>Dokumentasikan permintaan dari klien eksternal</li>
                            </ul>
                        </div>
                        
                        <form method="POST" id="bookingForm">
                            <div class="row">
                                <!-- Basic Information -->
                                <div class="col-md-6">
                                    <div class="card mb-3">
                                        <div class="card-header bg-light">
                                            <h5 class="mb-0">Informasi Dasar</h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="mb-3">
                                                <label class="form-label">Peminjam *</label>
                                                <select class="form-select" name="id_user" required>
                                                    <option value="">-- Pilih Peminjam --</option>
                                                    <?php foreach ($users as $user): ?>
                                                        <option value="<?= $user['id_user'] ?>" <?= (isset($_POST['id_user']) && $_POST['id_user'] == $user['id_user']) ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($user['email']) ?> (<?= ucfirst($user['role']) ?>)
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            
                                            <div class="mb-3">
                                                <label class="form-label">Ruangan *</label>
                                                <select class="form-select" name="id_ruang" required>
                                                    <option value="">-- Pilih Ruangan --</option>
                                                    <?php foreach ($rooms as $room): ?>
                                                        <option value="<?= $room['id_ruang'] ?>" <?= (isset($_POST['id_ruang']) && $_POST['id_ruang'] == $room['id_ruang']) ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($room['nama_ruang']) ?> - <?= htmlspecialchars($room['nama_gedung']) ?> (<?= $room['kapasitas'] ?> orang)
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            
                                            <div class="mb-3">
                                                <label class="form-label">Nama Acara *</label>
                                                <input type="text" class="form-control" name="nama_acara" 
                                                       value="<?= htmlspecialchars($_POST['nama_acara'] ?? '') ?>" 
                                                       placeholder="Contoh: Seminar Bisnis Digital" required>
                                            </div>
                                            
                                            <div class="mb-3">
                                                <label class="form-label">Tanggal *</label>
                                                <input type="date" class="form-control" name="tanggal" 
                                                       value="<?= htmlspecialchars($_POST['tanggal'] ?? '') ?>"
                                                       min="<?= date('Y-m-d') ?>" 
                                                       max="<?= date('Y-m-d', strtotime('+1 year')) ?>" required>
                                            </div>
                                            
                                            <div class="row">
                                                <div class="col-md-6">
                                                    <label class="form-label">Jam Mulai *</label>
                                                    <input type="time" class="form-control" name="jam_mulai" 
                                                           value="<?= htmlspecialchars($_POST['jam_mulai'] ?? '') ?>" required>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Jam Selesai *</label>
                                                    <input type="time" class="form-control" name="jam_selesai" 
                                                           value="<?= htmlspecialchars($_POST['jam_selesai'] ?? '') ?>" required>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Contact Information -->
                                <div class="col-md-6">
                                    <div class="card mb-3">
                                        <div class="card-header bg-light">
                                            <h5 class="mb-0">Informasi Kontak</h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="mb-3">
                                                <label class="form-label">Nama Peminjam *</label>
                                                <input type="text" class="form-control" name="nama_penanggungjawab" 
                                                       value="<?= htmlspecialchars($_POST['nama_penanggungjawab'] ?? '') ?>" required>
                                            </div>
                                            
                                            <div class="mb-3">
                                                <label class="form-label">No. HP Peminjam *</label>
                                                <input type="tel" class="form-control" name="no_penanggungjawab" 
                                                       value="<?= htmlspecialchars($_POST['no_penanggungjawab'] ?? '') ?>"
                                                       placeholder="08xxxxxxxxxx" required>
                                            </div>
                                            
                                            <div class="mb-3">
                                                <label class="form-label">Keterangan Acara *</label>
                                                <textarea class="form-control" name="keterangan" rows="4" 
                                                          placeholder="Detail acara, jumlah peserta, kebutuhan khusus" required><?= htmlspecialchars($_POST['keterangan'] ?? '') ?></textarea>
                                            </div>
                                            
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="is_external" value="1" 
                                                       id="is_external" onchange="toggleAddons()"
                                                       <?= (isset($_POST['is_external']) && $_POST['is_external']) ? 'checked' : '' ?>>
                                                <label class="form-check-label" for="is_external">
                                                    <strong>Acara Eksternal/Non-Akademik</strong>
                                                    <br><small class="text-muted">Centang untuk menambah fasilitas add-on</small>
                                                </label>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Add-on Section -->
                            <div class="card mb-4" id="addonSection" style="display: none;">
                                <div class="card-header bg-warning text-dark">
                                    <h5 class="mb-0">
                                        <i class="fas fa-plus-square me-2"></i>Add-on Fasilitas Premium
                                    </h5>
                                </div>
                                <div class="card-body">
                                    <div class="row">
                                        <?php foreach ($addonFacilities as $key => $addon): ?>
                                            <div class="col-md-6 col-lg-4 mb-3">
                                                <div class="addon-card" onclick="toggleAddon('<?= $key ?>')">
                                                    <input type="checkbox" name="selected_addons[]" value="<?= $key ?>" 
                                                           id="addon_<?= $key ?>" style="display: none;">
                                                    
                                                    <div class="text-center">
                                                        <i class="<?= $addon['icon'] ?> fa-2x text-primary mb-2"></i>
                                                        <h6 class="fw-bold"><?= $addon['name'] ?></h6>
                                                        <div class="addon-price">
                                                            Rp <?= number_format($addon['price'], 0, ',', '.') ?>
                                                            <?php if (isset($addon['unit'])): ?>
                                                                <br><small>/ <?= $addon['unit'] ?></small>
                                                            <?php endif; ?>
                                                        </div>
                                                        
                                                        <div class="mt-2" id="quantity_<?= $key ?>" style="display: none;">
                                                            <label class="form-label small">Jumlah:</label>
                                                            <input type="number" class="form-control form-control-sm" 
                                                                   name="addon_quantities[<?= $key ?>]" 
                                                                   value="1" min="1" max="100" onchange="calculateTotal()">
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                    
                                    <div class="total-display">
                                        <h5 class="mb-1">Total Biaya Add-on</h5>
                                        <h3 class="mb-0">Rp <span id="totalAmount">0</span></h3>
                                        <small>Belum termasuk biaya sewa ruangan dasar</small>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Submit Button -->
                            <div class="d-flex justify-content-between align-items-center">
                                <a href="dashboard.php" class="btn btn-secondary">
                                    <i class="fas fa-arrow-left me-2"></i>Kembali
                                </a>
                                
                                <button type="submit" class="btn btn-primary btn-lg">
                                    <i class="fas fa-paper-plane me-2"></i>
                                    Kirim ke Admin untuk Persetujuan
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function validateBookingForm() {
    const form = document.getElementById('bookingForm');
    const tanggal = document.querySelector('input[name="tanggal"]').value;
    const jamMulai = document.querySelector('input[name="jam_mulai"]').value;
    const jamSelesai = document.querySelector('input[name="jam_selesai"]').value;
    const ruangan = document.querySelector('select[name="id_ruang"]').value;
    
    // Validasi tanggal tidak boleh hari libur
    const selectedDate = new Date(tanggal);
    const dayOfWeek = selectedDate.getDay();
    
    if (dayOfWeek === 0) { // Sunday
        alert('⚠️ Booking tidak diperbolehkan pada hari Minggu');
        return false;
    }
    
    // Validasi jam kerja (07:00 - 21:00)
    const startTime = jamMulai.split(':');
    const endTime = jamSelesai.split(':');
    const startHour = parseInt(startTime[0]);
    const endHour = parseInt(endTime[0]);
    
    if (startHour < 7 || endHour > 21) {
        alert('⚠️ Jam booking harus antara 07:00 - 21:00');
        return false;
    }
    
    // Minimum durasi 30 menit
    const start = new Date(`2000-01-01 ${jamMulai}`);
    const end = new Date(`2000-01-01 ${jamSelesai}`);
    const diffMinutes = (end - start) / (1000 * 60);
    
    if (diffMinutes < 30) {
        alert('⚠️ Minimum durasi booking adalah 30 menit');
        return false;
    }
    
    if (diffMinutes > 480) { // 8 jam
        alert('⚠️ Maksimum durasi booking adalah 8 jam');
        return false;
    }
    
    return true;
}
async function checkRoomConflict() {
    const tanggal = document.querySelector('input[name="tanggal"]').value;
    const jamMulai = document.querySelector('input[name="jam_mulai"]').value;
    const jamSelesai = document.querySelector('input[name="jam_selesai"]').value;
    const ruangan = document.querySelector('select[name="id_ruang"]').value;
    
    if (!tanggal || !jamMulai || !jamSelesai || !ruangan) return;
    
    try {
        const response = await fetch('check_conflict.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
            },
            body: `tanggal=${tanggal}&jam_mulai=${jamMulai}&jam_selesai=${jamSelesai}&id_ruang=${ruangan}`
        });
        
        const result = await response.json();
        const conflictDiv = document.getElementById('conflictWarning');
        
        if (result.hasConflict) {
            conflictDiv.innerHTML = `
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    <strong>Konflik Jadwal!</strong><br>
                    ${result.conflictDetails.map(conflict => 
                        `• ${conflict.nama_acara} (${conflict.jam_mulai} - ${conflict.jam_selesai})`
                    ).join('<br>')}
                </div>
            `;
            conflictDiv.style.display = 'block';
        } else {
            conflictDiv.innerHTML = `
                <div class="alert alert-success">
                    <i class="fas fa-check-circle me-2"></i>
                    Ruangan tersedia untuk waktu yang dipilih
                </div>
            `;
            conflictDiv.style.display = 'block';
        }
    } catch (error) {
        console.error('Error checking conflict:', error);
    }
}

// Attach event listeners
document.addEventListener('DOMContentLoaded', function() {
    // Add conflict warning div after room selection
    const ruangSelect = document.querySelector('select[name="id_ruang"]');
    const conflictDiv = document.createElement('div');
    conflictDiv.id = 'conflictWarning';
    conflictDiv.style.display = 'none';
    ruangSelect.parentNode.appendChild(conflictDiv);
    
    // Attach real-time validation
    ['input[name="tanggal"]', 'input[name="jam_mulai"]', 'input[name="jam_selesai"]', 'select[name="id_ruang"]'].forEach(selector => {
        const element = document.querySelector(selector);
        if (element) {
            element.addEventListener('change', checkRoomConflict);
        }
    });
    
    // Enhanced form submission
    document.getElementById('bookingForm').addEventListener('submit', function(e) {
        if (!validateBookingForm()) {
            e.preventDefault();
            return false;
        }
    });
});

        const addonPrices = <?= json_encode(array_map(function($addon) { return $addon['price']; }, $addonFacilities)) ?>;
        
        function toggleAddons() {
            const isExternal = document.getElementById('is_external').checked;
            const addonSection = document.getElementById('addonSection');
            
            if (isExternal) {
                addonSection.style.display = 'block';
            } else {
                addonSection.style.display = 'none';
                // Reset all addons
                document.querySelectorAll('input[name="selected_addons[]"]').forEach(checkbox => {
                    checkbox.checked = false;
                    const addonKey = checkbox.value;
                    document.querySelector('[onclick="toggleAddon(\'' + addonKey + '\')"]').classList.remove('selected');
                    document.getElementById('quantity_' + addonKey).style.display = 'none';
                });
                calculateTotal();
            }
        }
        
        function toggleAddon(addonKey) {
            const checkbox = document.getElementById('addon_' + addonKey);
            const card = checkbox.closest('.addon-card');
            const quantityDiv = document.getElementById('quantity_' + addonKey);
            
            checkbox.checked = !checkbox.checked;
            
            if (checkbox.checked) {
                card.classList.add('selected');
                quantityDiv.style.display = 'block';
            } else {
                card.classList.remove('selected');
                quantityDiv.style.display = 'none';
                quantityDiv.querySelector('input').value = 1;
            }
            
            calculateTotal();
        }
        
        function calculateTotal() {
            let total = 0;
            
            document.querySelectorAll('input[name="selected_addons[]"]:checked').forEach(checkbox => {
                const addonKey = checkbox.value;
                const price = addonPrices[addonKey] || 0;
                const quantityInput = document.querySelector('input[name="addon_quantities[' + addonKey + ']"]');
                const quantity = quantityInput ? parseInt(quantityInput.value) || 1 : 1;
                
                total += price * quantity;
            });
            
            document.getElementById('totalAmount').textContent = total.toLocaleString('id-ID');
        }
        
        // Form validation
        document.getElementById('bookingForm').addEventListener('submit', function(e) {
            const jamMulai = document.querySelector('input[name="jam_mulai"]').value;
            const jamSelesai = document.querySelector('input[name="jam_selesai"]').value;
            
            if (jamMulai >= jamSelesai) {
                e.preventDefault();
                alert('Jam selesai harus setelah jam mulai.');
                return false;
            }
            
            const isExternal = document.getElementById('is_external').checked;
            const hasAddons = document.querySelectorAll('input[name="selected_addons[]"]:checked').length > 0;
            
            if (isExternal && hasAddons) {
                const totalAmount = document.getElementById('totalAmount').textContent;
                const confirmed = confirm(`Konfirmasi booking eksternal dengan add-on.\nTotal: Rp ${totalAmount}\n\nLanjutkan?`);
                if (!confirmed) {
                    e.preventDefault();
                    return false;
                }
            }
        });
        
        // Initialize
        document.addEventListener('DOMContentLoaded', function() {
            if (document.getElementById('is_external').checked) {
                toggleAddons();
            }
        });
    </script>
</body>
</html>