<?php
// FIXED VERSION - NAMA PENANGGUNGJAWAB ISSUE
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

function debugLog($message, $data = null) {
    $logEntry = "[BOOKING-DEBUG] " . date('Y-m-d H:i:s') . " - " . $message;
    if ($data !== null) {
        $logEntry .= " | Data: " . json_encode($data);
    }
    error_log($logEntry);
}

function safeJsonOutput($data) {
    if (ob_get_level()) {
        ob_clean();
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

debugLog("=== BOOKING PROCESS STARTED ===");

try {
    // Test endpoint
    if (isset($_GET['test'])) {
        debugLog("Test request received");
        safeJsonOutput([
            'success' => true,
            'message' => 'File process-dosen-iris.php is working!',
            'timestamp' => date('Y-m-d H:i:s'),
            'session_exists' => session_status() === PHP_SESSION_ACTIVE,
            'user_logged_in' => isset($_SESSION['user_id'])
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        safeJsonOutput(['success' => false, 'message' => 'Only POST method allowed']);
    }

    // Include required files
    require_once 'config.php';
    require_once 'functions.php';

    // Validate session
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'dosen') {
        safeJsonOutput(['success' => false, 'message' => 'Access denied']);
    }

    // Get POST data
    $roomId = intval($_POST['id_ruang'] ?? 0);
    $tanggal = trim($_POST['tanggal'] ?? '');
    $jamMulai = trim($_POST['jam_mulai'] ?? '');
    $jamSelesai = trim($_POST['jam_selesai'] ?? '');
    $mataKuliah = trim($_POST['mata_kuliah'] ?? '');
    $kelas = trim($_POST['kelas'] ?? '');
    $semester = trim($_POST['semester'] ?? '');
    $tahunAkademik = trim($_POST['tahun_akademik'] ?? '');
    $periode = trim($_POST['periode'] ?? '');
    $catatanTambahan = trim($_POST['catatan_tambahan'] ?? '');

    // Validation
    $errors = [];
    if (!$roomId) $errors[] = 'Room ID required';
    if (!$tanggal) $errors[] = 'Date required';
    if (!$jamMulai) $errors[] = 'Start time required';
    if (!$jamSelesai) $errors[] = 'End time required';
    if (!$mataKuliah) $errors[] = 'Subject required';

    if (!empty($errors)) {
        safeJsonOutput(['success' => false, 'message' => 'Validation failed: ' . implode(', ', $errors)]);
    }

    // Check room exists
    $stmt = $conn->prepare("SELECT r.*, g.nama_gedung FROM tbl_ruang r LEFT JOIN tbl_gedung g ON r.id_gedung = g.id_gedung WHERE r.id_ruang = ?");
    $stmt->execute([$roomId]);
    $roomInfo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$roomInfo) {
        safeJsonOutput(['success' => false, 'message' => 'Room not found']);
    }

    // Check conflicts
    $conflictStmt = $conn->prepare("
        SELECT COUNT(*) FROM tbl_booking 
        WHERE id_ruang = ? AND tanggal = ? 
        AND status NOT IN ('cancelled', 'rejected')
        AND (
            (jam_mulai <= ? AND jam_selesai > ?) OR
            (jam_mulai < ? AND jam_selesai >= ?)
        )
    ");
    $conflictStmt->execute([$roomId, $tanggal, $jamMulai, $jamMulai, $jamSelesai, $jamSelesai]);
    
    if ($conflictStmt->fetchColumn() > 0) {
        safeJsonOutput(['success' => false, 'message' => 'Time conflict with existing booking']);
    }

    // Get user data from session
    $userData = [
        'user_id' => $_SESSION['user_id'],
        'nama' => $_SESSION['nama'] ?? 'Unknown Dosen',
        'nik' => $_SESSION['nik'] ?? null,
        'email' => $_SESSION['email'] ?? null,
        'karyawan_id' => $_SESSION['karyawan_id'] ?? null
    ];

    debugLog("User data for booking", $userData);

    // Prepare booking data
    $namaAcara = $mataKuliah . ($kelas ? ' - Kelas ' . $kelas : '');
    $keterangan = "Perkuliahan: " . $mataKuliah;
    if ($kelas) $keterangan .= " - Kelas " . $kelas;
    if ($semester) $keterangan .= " - Semester " . $semester;
    if ($tahunAkademik) $keterangan .= " - " . $tahunAkademik;
    if ($periode) $keterangan .= " (" . $periode . ")";
    if ($catatanTambahan) $keterangan .= "\n\nCatatan: " . $catatanTambahan;

    // PERBAIKAN: Pastikan nama dosen masuk ke field yang benar
    $namaPenanggungjawab = $userData['nama']; // Nama dosen dari session
    $noPenanggungjawab = $userData['nik'] ?? '0'; // NIK sebagai nomor kontak, atau '0' jika tidak ada

    // Insert booking - FIXED FIELD MAPPING
    $insertStmt = $conn->prepare("
        INSERT INTO tbl_booking (
            id_user, id_ruang, nama_acara, tanggal, jam_mulai, jam_selesai,
            keterangan, nama, no_penanggungjawab, status, 
            user_type, karyawan_id, nik_dosen, nama_dosen, email_dosen,
            tahun_akademik_info, periode_info, catatan_dosen,
            approved_at, approved_by, auto_approved, auto_approval_reason, created_at
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approve',
            'dosen_iris', ?, ?, ?, ?,
            ?, ?, ?, NOW(), 'SYSTEM_AUTO', 1, 'Auto-approved dosen booking', NOW()
        )
    ");

    $insertResult = $insertStmt->execute([
        $userData['user_id'],       // id_user
        $roomId,                    // id_ruang
        $namaAcara,                // nama_acara
        $tanggal,                  // tanggal
        $jamMulai,                 // jam_mulai
        $jamSelesai,               // jam_selesai
        $keterangan,               // keterangan
        $namaPenanggungjawab,      // nama (FIXED: ini yang akan tampil sebagai PIC)
        $noPenanggungjawab,        // no_penanggungjawab (FIXED: pakai NIK atau '0')
        $userData['karyawan_id'],  // karyawan_id
        $userData['nik'],          // nik_dosen
        $userData['nama'],         // nama_dosen
        $userData['email']         // email_dosen
    ]);

    if (!$insertResult) {
        $errorInfo = $insertStmt->errorInfo();
        debugLog("Database insert failed", $errorInfo);
        safeJsonOutput(['success' => false, 'message' => 'Failed to save booking: ' . ($errorInfo[2] ?? 'Unknown error')]);
    }

    $bookingId = $conn->lastInsertId();
    
    debugLog("Booking created successfully", [
        'booking_id' => $bookingId,
        'nama_penanggungjawab' => $namaPenanggungjawab,
        'no_penanggungjawab' => $noPenanggungjawab,
        'room' => $roomInfo['nama_ruang'],
        'date' => $tanggal,
        'time' => "$jamMulai-$jamSelesai"
    ]);

    // Success response
    safeJsonOutput([
        'success' => true,
        'message' => 'Booking berhasil! Ruangan ' . $roomInfo['nama_ruang'] . ' telah disetujui untuk ' . $mataKuliah,
        'booking_id' => $bookingId,
        'details' => [
            'ruangan' => $roomInfo['nama_ruang'],
            'gedung' => $roomInfo['nama_gedung'] ?? 'Unknown',
            'tanggal' => date('d/m/Y', strtotime($tanggal)),
            'waktu' => "$jamMulai - $jamSelesai",
            'mata_kuliah' => $mataKuliah,
            'kelas' => $kelas,
            'dosen' => $namaPenanggungjawab, // FIXED: Nama dosen yang benar
            'pic' => $namaPenanggungjawab,   // FIXED: PIC yang benar
            'kontak' => $noPenanggungjawab,  // FIXED: Kontak yang benar
            'karyawan_id' => $userData['karyawan_id']
        ]
    ]);

} catch (PDOException $e) {
    debugLog("PDO Exception", [
        'message' => $e->getMessage(),
        'code' => $e->getCode()
    ]);
    
    safeJsonOutput(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);

} catch (Exception $e) {
    debugLog("General Exception", [
        'message' => $e->getMessage(),
        'code' => $e->getCode()
    ]);
    
    safeJsonOutput(['success' => false, 'message' => 'System error: ' . $e->getMessage()]);
}

debugLog("=== BOOKING PROCESS ENDED ===");
?>