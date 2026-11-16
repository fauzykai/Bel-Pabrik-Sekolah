<?php
/**
 * Direct Endpoint: /alarm/stop
 * Menghentikan seketika pemutaran audio bel di hardware STB (emergency stop).
 * Dapat diakses via GET atau POST dari browser, curl, webhook, atau tombol shortcut URL.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/system.php';

// Eksekusi fungsi stop audio darurat
$result = stop_all_audio_playback();

// Jika diakses langsung via browser (HTML view / bukan fetch ajax), sediakan tampilan yang ramah
$accept = $_SERVER['HTTP_ACCEPT'] ?? '';
$is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || stripos($accept, 'application/json') !== false;

if (!$is_ajax && stripos($accept, 'text/html') !== false) {
    // Tampilkan pesan web sederhana & link kembali ke dashboard
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Stop Audio Now</title>
        <link rel="stylesheet" href="../assets/css/bootstrap.min.css">
        <link rel="stylesheet" href="../assets/icons/bootstrap-icons.min.css">
        <meta http-equiv="refresh" content="3;url=../index.php">
    </head>
    <body class="bg-light d-flex align-items-center justify-content-center min-vh-100">
        <div class="card p-4 shadow-sm text-center" style="max-width: 420px; width: 90%;">
            <div class="mb-3">
                <i class="bi bi-stop-circle-fill text-danger" style="font-size: 3.5rem;"></i>
            </div>
            <h5 class="fw-bold text-danger mb-1">Audio Berhasil Dihentikan!</h5>
            <p class="text-muted small mb-3">
                Semua pemutaran audio bel seketika disudahi.
            </p>
            <a href="../index.php" class="btn btn-primary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Kembali ke Dashboard
            </a>
            <span class="text-muted mt-2" style="font-size: 0.75rem;">Otomatis kembali dalam 3 detik...</span>
        </div>
    </body>
    </html>
    <?php
    exit;
}

echo json_encode($result);
exit;
