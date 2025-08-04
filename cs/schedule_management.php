<?php
session_start();
require_once '../config.php';
require_once '../functions.php';

// Check if user is CS
if (!isLoggedIn() || !isCS()) {
    header('Location: ../index.php');
    exit;
}

// Get filter parameters
$semester_filter = $_GET['semester'] ?? 'all';
$tahun_filter = $_GET['tahun'] ?? 'all';
$focus_date = $_GET['focus_date'] ?? '';

// Get available semesters and years
$semesterQuery = "SELECT DISTINCT semester, tahun_akademik FROM tbl_recurring_schedules WHERE status = 'active' ORDER BY tahun_akademik DESC, semester DESC";
$stmt = $conn->prepare($semesterQuery);
$stmt->execute();
$availableFilters = $stmt->fetchAll();

// Build schedule query with filters
$scheduleWhere = "WHERE rs.status = 'active'";
$scheduleParams = [];

if ($semester_filter !== 'all') {
    $scheduleWhere .= " AND rs.semester = ?";
    $scheduleParams[] = $semester_filter;
}

if ($tahun_filter !== 'all') {
    $scheduleWhere .= " AND rs.tahun_akademik = ?";
    $scheduleParams[] = $tahun_filter;
}

// Get dosen bookings that need CS coordination
$dosenBookingsQuery = "SELECT b.*, u.email, u.role, r.nama_ruang, g.nama_gedung, 
                               rs.nama_matakuliah, rs.kelas, rs.dosen_pengampu, rs.hari,
                               b.created_at as request_time, b.approved_at
                        FROM tbl_booking b
                        JOIN tbl_users u ON b.id_user = u.id_user
                        JOIN tbl_ruang r ON b.id_ruang = r.id_ruang
                        LEFT JOIN tbl_gedung g ON r.id_gedung = g.id_gedung
                        LEFT JOIN tbl_recurring_schedules rs ON b.id_schedule = rs.id_schedule
                        WHERE b.status = 'approve' 
                          AND u.role = 'dosen'
                          AND b.auto_approved = 1
                          AND b.tanggal >= CURDATE()
                        ORDER BY b.tanggal ASC, b.jam_mulai ASC";

$stmt = $conn->prepare($dosenBookingsQuery);
$stmt->execute();
$dosenBookings = $stmt->fetchAll();

// Get original schedules with filters
$originalSchedulesQuery = "SELECT rs.*, r.nama_ruang, g.nama_gedung
                          FROM tbl_recurring_schedules rs
                          JOIN tbl_ruang r ON rs.id_ruang = r.id_ruang
                          LEFT JOIN tbl_gedung g ON r.id_gedung = g.id_gedung
                          $scheduleWhere
                          ORDER BY rs.tahun_akademik DESC, rs.semester DESC, rs.hari, rs.jam_mulai";

$stmt = $conn->prepare($originalSchedulesQuery);
$stmt->execute($scheduleParams);
$originalSchedules = $stmt->fetchAll();

$message = '';
$alertType = '';

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    try {
        if ($action === 'mark_handled') {
            $bookingId = $_POST['booking_id'];
            
            $conn->beginTransaction();
            
            // Add note that CS handled this
            $stmt = $conn->prepare("UPDATE tbl_booking SET 
                                   approval_reason = CONCAT(COALESCE(approval_reason, ''), ' | CS coordinated on ', NOW())
                                   WHERE id_booking = ?");
            $stmt->execute([$bookingId]);
            
            // Log CS action
            $stmt = $conn->prepare("INSERT INTO tbl_cs_actions (cs_user_id, action_type, target_id, description) 
                                   VALUES (?, 'handle_dosen_booking', ?, 'CS handled dosen booking coordination')");
            $stmt->execute([$_SESSION['user_id'], $bookingId]);
            
            $conn->commit();
            $message = "✅ Booking ditandai sudah ditangani oleh CS.";
            $alertType = 'success';
            
        } elseif ($action === 'delete_schedule') {
            $scheduleId = $_POST['schedule_id'];
            $deleteDate = $_POST['delete_date'];
            $reason = $_POST['delete_reason'] ?? 'Dihapus oleh CS untuk perubahan jadwal dosen';
            
            $conn->beginTransaction();
            
            // Insert schedule exception
            $stmt = $conn->prepare("INSERT INTO tbl_schedule_exceptions 
                                   (id_schedule, exception_date, exception_type, reason, created_by) 
                                   VALUES (?, ?, 'cancelled', ?, ?)");
            $stmt->execute([$scheduleId, $deleteDate, $reason, $_SESSION['user_id']]);
            
            // Delete auto-generated booking for that date if exists
            $stmt = $conn->prepare("UPDATE tbl_booking SET 
                                   status = 'cancelled', 
                                   cancelled_by = ?, 
                                   cancelled_at = NOW(),
                                   cancellation_reason = ?
                                   WHERE id_schedule = ? AND tanggal = ? AND auto_generated = 1");
            $stmt->execute([$_SESSION['email'], $reason, $scheduleId, $deleteDate]);
            
            // Log CS action
            $stmt = $conn->prepare("INSERT INTO tbl_cs_actions (cs_user_id, action_type, target_id, description) 
                                   VALUES (?, 'cancel_schedule', ?, ?)");
            $stmt->execute([$_SESSION['user_id'], $scheduleId, "Cancelled schedule for $deleteDate: $reason"]);
            
            $conn->commit();
            $message = "✅ Jadwal kuliah untuk tanggal $deleteDate berhasil dihapus.";
            $alertType = 'success';
        }
        
        // Refresh data
        $stmt = $conn->prepare($dosenBookingsQuery);
        $stmt->execute();
        $dosenBookings = $stmt->fetchAll();
        
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollback();
        }
        $message = "❌ Error: " . $e->getMessage();
        $alertType = 'danger';
    }
}

// Get day names mapping
$dayNames = [
    'monday' => 'Senin',
    'tuesday' => 'Selasa', 
    'wednesday' => 'Rabu',
    'thursday' => 'Kamis',
    'friday' => 'Jumat',
    'saturday' => 'Sabtu',
    'sunday' => 'Minggu'
];

// Group schedules by semester/year for better display
$groupedSchedules = [];
foreach ($originalSchedules as $schedule) {
    $key = $schedule['tahun_akademik'] . ' - ' . $schedule['semester'];
    $groupedSchedules[$key][] = $schedule;
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen Jadwal Dosen - CS STIE MCE</title>
    <link rel="stylesheet" href="../style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <style>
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
        .priority-card {
            border-left: 5px solid #28a745;
            background: linear-gradient(135deg, #f0fff4, #ffffff);
        }
        .schedule-card {
            transition: all 0.3s ease;
        }
        .schedule-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 20px rgba(0,0,0,0.1);
        }
        .status-approved {
            background: linear-gradient(135deg, #28a745, #20c997);
            color: white;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
        }
        .focus-highlight {
            animation: focusPulse 3s ease-in-out;
            border: 2px solid #ffc107 !important;
        }
        @keyframes focusPulse {
            0%, 100% { border-color: #ffc107; }
            50% { border-color: #ff6b35; }
        }
        .semester-badge {
            background: linear-gradient(135deg, #6f42c1, #e83e8c);
            color: white;
            padding: 5px 15px;
            border-radius: 25px;
            font-weight: bold;
            margin: 5px;
            display: inline-block;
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
                        <a href="add-booking.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-plus-circle me-2"></i> Tambah Booking Manual
                        </a>
                        <a href="schedule_management.php" class="list-group-item list-group-item-action active">
                            <i class="fas fa-calendar-edit me-2"></i> Kelola Jadwal Dosen
                            <?php if (count($dosenBookings) > 0): ?>
                                <span class="badge bg-success ms-2"><?= count($dosenBookings) ?></span>
                            <?php endif; ?>
                        </a>
                        <a href="today_rooms.php" class="list-group-item list-group-item-action">
                            <i class="fas fa-calendar-day me-2"></i> Ruangan Hari Ini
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
                <?php if ($message): ?>
                    <div class="alert alert-<?= $alertType ?> alert-dismissible fade show" role="alert">
                        <?= $message ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>
                
                <!-- Filter Section -->
                <div class="card shadow mb-4">
                    <div class="card-header bg-info text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-filter me-2"></i>Filter Semester & Tahun Akademik
                        </h5>
                    </div>
                    <div class="card-body">
                        <form method="GET" class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label">Semester:</label>
                                <select class="form-select" name="semester">
                                    <option value="all" <?= $semester_filter === 'all' ? 'selected' : '' ?>>Semua Semester</option>
                                    <option value="Ganjil" <?= $semester_filter === 'Ganjil' ? 'selected' : '' ?>>Ganjil</option>
                                    <option value="Genap" <?= $semester_filter === 'Genap' ? 'selected' : '' ?>>Genap</option>
                                    <option value="Pendek" <?= $semester_filter === 'Pendek' ? 'selected' : '' ?>>Pendek</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Tahun Akademik:</label>
                                <select class="form-select" name="tahun">
                                    <option value="all" <?= $tahun_filter === 'all' ? 'selected' : '' ?>>Semua Tahun</option>
                                    <?php 
                                    $years = array_unique(array_column($availableFilters, 'tahun_akademik'));
                                    rsort($years);
                                    foreach ($years as $year): 
                                    ?>
                                        <option value="<?= $year ?>" <?= $tahun_filter === $year ? 'selected' : '' ?>>
                                            <?= $year ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <button type="submit" class="btn btn-info me-2">
                                    <i class="fas fa-search me-1"></i>Filter
                                </button>
                                <a href="schedule_management.php" class="btn btn-outline-secondary">
                                    <i class="fas fa-undo me-1"></i>Reset
                                </a>
                            </div>
                        </form>
                        
                        <!-- Active Filter Display -->
                        <?php if ($semester_filter !== 'all' || $tahun_filter !== 'all'): ?>
                            <div class="mt-3">
                                <strong>Filter Aktif:</strong>
                                <?php if ($semester_filter !== 'all'): ?>
                                    <span class="semester-badge"><?= $semester_filter ?></span>
                                <?php endif; ?>
                                <?php if ($tahun_filter !== 'all'): ?>
                                    <span class="semester-badge"><?= $tahun_filter ?></span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Dosen Bookings That Need CS Coordination -->
                <div class="card shadow mb-4">
                    <div class="card-header" style="background: linear-gradient(135deg, #28a745, #20c997); color: white;">
                        <h4 class="mb-0">
                            <i class="fas fa-chalkboard-teacher me-2"></i>Booking Dosen Auto-Approved - Perlu Koordinasi CS
                            <?php if (count($dosenBookings) > 0): ?>
                                <span class="badge bg-light text-dark ms-2"><?= count($dosenBookings) ?> booking</span>
                            <?php endif; ?>
                        </h4>
                    </div>
                    <div class="card-body">
                        <?php if (count($dosenBookings) > 0): ?>
                            <div class="alert alert-success">
                                <h6><i class="fas fa-info-circle me-2"></i>Tugas CS:</h6>
                                <ul class="mb-0">
                                    <li>Koordinasi dengan dosen untuk konfirmasi jadwal pengganti</li>
                                    <li>Hapus jadwal kuliah asli yang bentrok jika diperlukan</li>
                                    <li>Tandai "Sudah Ditangani" setelah koordinasi selesai</li>
                                </ul>
                            </div>
                            
                            <?php foreach ($dosenBookings as $booking): ?>
                                <div class="card priority-card schedule-card mb-3 <?= $focus_date && $booking['tanggal'] === $focus_date ? 'focus-highlight' : '' ?>">
                                    <div class="card-body">
                                        <div class="row">
                                            <div class="col-md-8">
                                                <div class="d-flex align-items-center mb-2">
                                                    <h5 class="text-success mb-0 me-3">
                                                        <?= htmlspecialchars($booking['nama_acara']) ?>
                                                    </h5>
                                                    <span class="status-approved">
                                                        <i class="fas fa-check-circle me-1"></i>AUTO-APPROVED
                                                    </span>
                                                </div>
                                                
                                                <?php if ($booking['nama_matakuliah']): ?>
                                                    <div class="alert alert-info mb-2">
                                                        <strong>📚 Mata Kuliah:</strong> <?= htmlspecialchars($booking['nama_matakuliah']) ?> - <?= htmlspecialchars($booking['kelas']) ?><br>
                                                        <strong>👨‍🏫 Dosen:</strong> <?= htmlspecialchars($booking['dosen_pengampu']) ?>
                                                    </div>
                                                <?php endif; ?>
                                                
                                                <table class="table table-borderless table-sm">
                                                    <tr>
                                                        <th width="20%">📧 Email Dosen:</th>
                                                        <td><?= htmlspecialchars($booking['email']) ?></td>
                                                    </tr>
                                                    <tr>
                                                        <th>🏢 Ruangan:</th>
                                                        <td><?= htmlspecialchars($booking['nama_ruang']) ?> - <?= htmlspecialchars($booking['nama_gedung']) ?></td>
                                                    </tr>
                                                    <tr>
                                                        <th>📅 Jadwal Baru:</th>
                                                        <td>
                                                            <strong><?= formatDate($booking['tanggal']) ?></strong>
                                                            <span class="badge bg-success ms-2">
                                                                <?= formatTime($booking['jam_mulai']) ?> - <?= formatTime($booking['jam_selesai']) ?>
                                                            </span>
                                                        </td>
                                                    </tr>
                                                    <tr>
                                                        <th>👤 PIC:</th>
                                                        <td><?= htmlspecialchars($booking['nama_penanggungjawab']) ?> (<?= htmlspecialchars($booking['no_penanggungjawab']) ?>)</td>
                                                    </tr>
                                                    <tr>
                                                        <th>🤖 Auto-Approved:</th>
                                                        <td><?= date('d/m/Y H:i', strtotime($booking['approved_at'])) ?> WIB</td>
                                                    </tr>
                                                </table>
                                                
                                                <div class="mt-2">
                                                    <strong>📝 Keterangan:</strong><br>
                                                    <em><?= nl2br(htmlspecialchars($booking['keterangan'])) ?></em>
                                                </div>
                                            </div>
                                            
                                            <div class="col-md-4">
                                                <div class="d-grid gap-2">
                                                    <button class="btn btn-warning" onclick="showDeleteScheduleModal('<?= $booking['tanggal'] ?>', '<?= htmlspecialchars($booking['nama_acara']) ?>')">
                                                        <i class="fas fa-calendar-times me-2"></i>Hapus Jadwal Kuliah Asli
                                                    </button>
                                                    
                                                    <form method="POST" style="display: inline;">
                                                        <input type="hidden" name="action" value="mark_handled">
                                                        <input type="hidden" name="booking_id" value="<?= $booking['id_booking'] ?>">
                                                        <button type="submit" class="btn btn-success w-100" onclick="return confirm('Tandai booking ini sudah ditangani?')">
                                                            <i class="fas fa-check me-1"></i>Sudah Ditangani
                                                        </button>
                                                    </form>
                                                    
                                                    <a href="mailto:<?= htmlspecialchars($booking['email']) ?>" class="btn btn-outline-primary">
                                                        <i class="fas fa-envelope me-1"></i>Email Dosen
                                                    </a>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="text-center py-5">
                                <i class="fas fa-check-circle fa-4x text-success mb-3"></i>
                                <h4>Tidak Ada Booking Dosen yang Perlu Koordinasi</h4>
                                <p class="text-muted">Semua booking dosen sudah ditangani atau belum ada booking baru</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Current Schedules Reference (Grouped) -->
                <div class="card shadow">
                    <div class="card-header bg-secondary text-white">
                        <h4 class="mb-0">
                            <i class="fas fa-calendar-week me-2"></i>Jadwal Kuliah Aktif (Referensi)
                            <?php if ($semester_filter !== 'all' || $tahun_filter !== 'all'): ?>
                                <span class="badge bg-light text-dark ms-2">Filtered</span>
                            <?php endif; ?>
                        </h4>
                    </div>
                    <div class="card-body">
                        <?php if (count($groupedSchedules) > 0): ?>
                            <?php foreach ($groupedSchedules as $groupKey => $schedules): ?>
                                <div class="mb-4">
                                    <h5 class="border-bottom pb-2">
                                        <span class="semester-badge"><?= htmlspecialchars($groupKey) ?></span>
                                        <small class="text-muted">(<?= count($schedules) ?> mata kuliah)</small>
                                    </h5>
                                    
                                    <div class="table-responsive">
                                        <table class="table table-striped table-hover table-sm">
                                            <thead class="table-dark">
                                                <tr>
                                                    <th>Mata Kuliah</th>
                                                    <th>Hari</th>
                                                    <th>Waktu</th>
                                                    <th>Ruangan</th>
                                                    <th>Dosen</th>
                                                    <th>Aksi</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($schedules as $schedule): ?>
                                                    <tr>
                                                        <td>
                                                            <strong><?= htmlspecialchars($schedule['nama_matakuliah']) ?></strong><br>
                                                            <span class="badge bg-info"><?= htmlspecialchars($schedule['kelas']) ?></span>
                                                        </td>
                                                        <td><?= $dayNames[$schedule['hari']] ?? $schedule['hari'] ?></td>
                                                        <td>
                                                            <span class="badge bg-primary">
                                                                <?= date('H:i', strtotime($schedule['jam_mulai'])) ?> - 
                                                                <?= date('H:i', strtotime($schedule['jam_selesai'])) ?>
                                                            </span>
                                                        </td>
                                                        <td>
                                                            <?= htmlspecialchars($schedule['nama_ruang']) ?><br>
                                                            <small class="text-muted"><?= htmlspecialchars($schedule['nama_gedung']) ?></small>
                                                        </td>
                                                        <td><?= htmlspecialchars($schedule['dosen_pengampu']) ?></td>
                                                        <td>
                                                            <button class="btn btn-outline-danger btn-sm" 
                                                                    onclick="showDeleteScheduleModalWithId(<?= $schedule['id_schedule'] ?>, '<?= htmlspecialchars($schedule['nama_matakuliah']) ?>', '<?= htmlspecialchars($schedule['kelas']) ?>')">
                                                                <i class="fas fa-calendar-times me-1"></i>Hapus Hari Tertentu
                                                            </button>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="text-center py-5">
                                <i class="fas fa-calendar-times fa-4x text-muted mb-3"></i>
                                <h4>Tidak Ada Jadwal Ditemukan</h4>
                                <p class="text-muted">Tidak ada jadwal kuliah aktif dengan filter yang dipilih</p>
                                <a href="schedule_management.php" class="btn btn-primary">
                                    <i class="fas fa-undo me-1"></i>Reset Filter
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Delete Schedule Modal -->
    <div class="modal fade" id="deleteScheduleModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title">
                            <i class="fas fa-calendar-times me-2"></i>Hapus Jadwal Kuliah
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="delete_schedule">
                        <input type="hidden" name="schedule_id" id="delete_schedule_id">
                        
                        <div class="alert alert-warning">
                            <h6>Jadwal: <span id="delete_schedule_name"></span></h6>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Tanggal yang akan dihapus:</label>
                            <input type="date" class="form-control" name="delete_date" id="delete_date" required>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Alasan penghapusan:</label>
                            <textarea class="form-control" name="delete_reason" rows="3" required 
                                     placeholder="Contoh: Dosen berhalangan, diganti dengan jadwal lain, dll...">Jadwal diganti atas permintaan dosen</textarea>
                        </div>
                        
                        <div class="alert alert-info">
                            <small><i class="fas fa-info-circle me-1"></i>
                                Jadwal hanya akan dihapus untuk tanggal yang dipilih, tidak mempengaruhi jadwal di hari lain.
                            </small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-danger">
                            <i class="fas fa-trash me-2"></i>Hapus Jadwal
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function showDeleteScheduleModal(date, eventName) {
            document.getElementById('delete_date').value = date;
            document.getElementById('delete_schedule_name').textContent = eventName + ' - ' + date;
            
            const modal = new bootstrap.Modal(document.getElementById('deleteScheduleModal'));
            modal.show();
        }
        
        function showDeleteScheduleModalWithId(scheduleId, matakuliah, kelas) {
            document.getElementById('delete_schedule_id').value = scheduleId;
            document.getElementById('delete_schedule_name').textContent = matakuliah + ' - ' + kelas;
            
            // Set default date to today
            const today = new Date().toISOString().split('T')[0];
            document.getElementById('delete_date').value = today;
            
            const modal = new bootstrap.Modal(document.getElementById('deleteScheduleModal'));
            modal.show();
        }
        
        // Auto-hide alerts
        document.addEventListener('DOMContentLoaded', function() {
            setTimeout(function() {
                const alerts = document.querySelectorAll('.alert:not(.alert-info):not(.alert-warning):not(.alert-success)');
                alerts.forEach(function(alert) {
                    if (alert.classList.contains('alert-success') || alert.classList.contains('alert-danger')) {
                        const bsAlert = new bootstrap.Alert(alert);
                        bsAlert.close();
                    }
                });
            }, 5000);
            
            // Auto-scroll to focused booking if exists
            const focusedElement = document.querySelector('.focus-highlight');
            if (focusedElement) {
                focusedElement.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        });
    </script>
</body>
</html>