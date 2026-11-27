<?php
/**
 * API Action Controller - Manajemen Jadwal Loop (Alarm Berulang & Interval)
 * Melayani penambahan, pengeditan, penghapusan, dan toggle aktif/nonaktif jadwal loop.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/system.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';

/**
 * Mengirimkan respon JSON terstruktur dan mengakhiri script
 *
 * @param bool $success Status keberhasilan
 * @param string $message Pesan informasi
 * @param array $data Data tambahan opsional
 */
function loop_json_response($success, $message, $data = []) {
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $data));
    exit;
}

try {
    $db = get_db_connection();

    switch ($action) {
        case 'toggle_status':
            // Mengubah status aktif/nonaktif jadwal loop
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $db->prepare("SELECT is_active FROM loop_schedules WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();

            if (!$row) {
                loop_json_response(false, 'Jadwal loop tidak ditemukan');
            }

            $new_status = $row['is_active'] ? 0 : 1;
            $db->prepare("UPDATE loop_schedules SET is_active = ? WHERE id = ?")->execute([$new_status, $id]);

            loop_json_response(true, 'Status alarm loop berhasil diperbarui', ['is_active' => $new_status]);
            break;

        case 'save':
            // Menyimpan jadwal loop baru atau memperbarui yang sudah ada
            $id = (int)($_POST['id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $loop_type = trim($_POST['loop_type'] ?? 'hourly_minute'); // 'hourly_minute' atau 'interval'
            $minute_value = (int)($_POST['minute_value'] ?? 15);
            $start_time = trim($_POST['start_time'] ?? '05:00');
            $end_time = trim($_POST['end_time'] ?? '21:00');
            $days = $_POST['days'] ?? [];
            $audio_intro = trim($_POST['audio_intro'] ?? '');
            $audio_file = trim($_POST['audio_file'] ?? '');
            $audio_outro = trim($_POST['audio_outro'] ?? '');

            // Validasi Input
            if (empty($name)) {
                loop_json_response(false, 'Nama alarm loop harus diisi');
            }

            if (!in_array($loop_type, ['hourly_minute', 'interval'], true)) {
                $loop_type = 'hourly_minute';
            }

            if ($loop_type === 'hourly_minute') {
                if ($minute_value < 0 || $minute_value > 59) {
                    loop_json_response(false, 'Nilai menit per jam harus antara 0 sampai 59');
                }
            } else {
                if ($minute_value < 1 || $minute_value > 120) {
                    loop_json_response(false, 'Interval menit harus antara 1 sampai 120 menit');
                }
            }

            if (!preg_match('/^\d{2}:\d{2}$/', $start_time) || !preg_match('/^\d{2}:\d{2}$/', $end_time)) {
                loop_json_response(false, 'Format rentang jam harus HH:MM (24 Jam)');
            }

            if (empty($audio_file)) {
                loop_json_response(false, 'File audio harus dipilih');
            }

            // Normalisasi data hari
            $days_str = 'all';
            if (is_array($days) && !empty($days)) {
                $valid_days = array_filter(array_map('intval', $days), function($d) {
                    return $d >= 1 && $d <= 7;
                });
                if (count($valid_days) === 7) {
                    $days_str = 'all';
                } elseif (!empty($valid_days)) {
                    sort($valid_days);
                    $days_str = implode(',', $valid_days);
                }
            }

            if ($id > 0) {
                // Update
                $stmt = $db->prepare("UPDATE loop_schedules SET 
                                        name = ?, 
                                        loop_type = ?, 
                                        minute_value = ?, 
                                        start_time = ?, 
                                        end_time = ?, 
                                        days = ?, 
                                        audio_intro = ?,
                                        audio_file = ?, 
                                        audio_outro = ?
                                      WHERE id = ?");
                $stmt->execute([
                    $name,
                    $loop_type,
                    $minute_value,
                    $start_time,
                    $end_time,
                    $days_str,
                    $audio_intro,
                    $audio_file,
                    $audio_outro,
                    $id
                ]);
                $msg = 'Alarm loop berhasil diperbarui';
            } else {
                // Insert Baru
                $stmt = $db->prepare("INSERT INTO loop_schedules 
                                        (name, loop_type, minute_value, start_time, end_time, days, audio_intro, audio_file, audio_outro, is_active) 
                                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
                $stmt->execute([
                    $name,
                    $loop_type,
                    $minute_value,
                    $start_time,
                    $end_time,
                    $days_str,
                    $audio_intro,
                    $audio_file,
                    $audio_outro
                ]);
                $msg = 'Alarm loop baru berhasil ditambahkan';
                $id = (int)$db->lastInsertId();
            }

            loop_json_response(true, $msg, ['id' => $id]);
            break;

        case 'delete':
            // Menghapus jadwal loop
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $db->prepare("DELETE FROM loop_schedules WHERE id = ?");
            $stmt->execute([$id]);

            loop_json_response(true, 'Alarm loop berhasil dihapus');
            break;

        case 'get_detail':
            // Mengambil data detail loop schedule untuk form modal edit
            $id = (int)($_GET['id'] ?? 0);
            $stmt = $db->prepare("SELECT * FROM loop_schedules WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();

            if (!$row) {
                loop_json_response(false, 'Jadwal loop tidak ditemukan');
            }

            loop_json_response(true, 'Data ditemukan', ['schedule' => $row]);
            break;

        default:
            loop_json_response(false, 'Aksi tidak dikenal');
            break;
    }
} catch (Exception $e) {
    loop_json_response(false, 'Terjadi kesalahan server: ' . $e->getMessage());
}
