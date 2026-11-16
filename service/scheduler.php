<?php
/**
 * Background Scheduler Daemon (CLI Worker)
 * Berjalan terus-menerus di latar belakang (background) melalui Systemd Service.
 * Tugas utama:
 * 1. Memeriksa jadwal bel setiap menit dan memutar suara saat waktu cocok.
 * 2. Memeriksa antrian bel manual (play_queue) seketika tanpa jeda.
 * 3. Menjaga heartbeat agar Web UI mengetahui status layanan masih berjalan.
 */

// Pastikan hanya dijalankan melalui antarmuka CLI
if (php_sapi_name() !== 'cli') {
    die("Script ini hanya dapat dijalankan melalui CLI/Terminal.\n");
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/system.php';
require_once __DIR__ . '/../includes/prayer.php';

echo "====================================================\n";
echo "   SISTEM BEL OTOMATIS STB - SCHEDULER DAEMON     \n";
echo "====================================================\n";
echo "Worker dimulai pada: " . date('Y-m-d H:i:s') . "\n";

$heartbeat_file = __DIR__ . '/../database/worker_alive.txt';
$stop_flag_file = __DIR__ . '/../database/stop_audio.flag';
$last_checked_minute = '';
$last_checked_date = '';

/**
 * Mengecek apakah ada instruksi darurat stop audio
 *
 * @return bool True jika ada permintaan stop audio
 */
function is_stop_requested() {
    global $stop_flag_file;
    if (file_exists($stop_flag_file)) {
        @unlink($stop_flag_file);
        return true;
    }
    return false;
}

/**
 * Memutar file audio menggunakan pemutar CLI Linux (mpg123 / aplay / mpv)
 *
 * @param string $filename Nama file di dalam folder uploads/audio/
 * @return bool Berhasil atau gagal
 */
function play_audio_file($filename) {
    if (is_stop_requested()) {
        echo "[STOPPED] Pemutaran dibatalkan karena permintaan stop audio.\n";
        return false;
    }

    $real_filename = resolve_audio_file($filename);
    $audio_path = realpath(__DIR__ . '/../uploads/audio/' . $real_filename);
    if (!$audio_path || !file_exists($audio_path)) {
        echo "[ERROR] File audio tidak ditemukan: {$filename} (resolved: {$real_filename})\n";
        return false;
    }

    echo "[PLAYING] Memutar: {$filename}" . ($filename !== $real_filename ? " -> {$real_filename}" : "") . " ...\n";

    if (is_linux_os()) {
        $safe_path = escapeshellarg($audio_path);
        // Putar langsung ke perangkat output audio hardware
        if (substr($real_filename, -4) === '.wav') {
            $cmd = "aplay -q {$safe_path} || mpg123 -q {$safe_path} || mpv --no-video {$safe_path}";
        } else {
            $cmd = "mpg123 -q {$safe_path} || mpv --no-video {$safe_path}";
        }
        passthru($cmd);
    } else {
        // Fallback untuk uji coba di Windows
        $ps = "powershell -c \"(New-Object Media.SoundPlayer '{$audio_path}').PlaySync()\"";
        exec($ps);
    }

    echo "[DONE] Selesai memutar: {$filename}\n";
    return true;
}

/**
 * Memproses antrian bel manual instan yang dipicu oleh admin dari HP/Browser
 *
 * @param PDO $db Objek koneksi database
 */
function process_manual_queue($db) {
    try {
        $stmt = $db->query("SELECT * FROM play_queue WHERE status = 'pending' ORDER BY id ASC");
        $pending = $stmt->fetchAll();

        foreach ($pending as $item) {
            $id = $item['id'];
            $file_raw = $item['audio_file'];
            $label = $item['label'] ?? 'Bel Manual';
            $trigger = $item['triggered_by'] ?? 'manual';

            // Update status menjadi 'playing'
            $db->prepare("UPDATE play_queue SET status = 'playing', played_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$id]);

            // Dukung pemutaran berantai jika dipisah karakter '|'
            $files = explode('|', $file_raw);
            $aborted = false;
            foreach ($files as $file) {
                if (is_stop_requested()) {
                    $aborted = true;
                    break;
                }
                $file = trim($file);
                if (!empty($file)) {
                    if (!play_audio_file($file)) {
                        $aborted = true;
                        break;
                    }
                    usleep(300000); // Jeda 300ms antar nada
                }
            }

            // Update status menjadi 'done' atau 'cancelled'
            $final_status = $aborted ? 'cancelled' : 'done';
            $db->prepare("UPDATE play_queue SET status = ? WHERE id = ?")->execute([$final_status, $id]);

            // Simpan ke riwayat log jika tidak dibatalkan total
            if (!$aborted) {
                log_bell_play(null, $label, $file_raw, $trigger);
            }
        }
    } catch (Exception $e) {
        echo "[EXC] Queue error: " . $e->getMessage() . "\n";
    }
}

/**
 * Memperbarui waktu efektif pada jadwal bertipe waktu sholat (time_type = 'prayer')
 * Dijalankan saat hari berganti atau saat service start, agar nilai 'time' selalu akurat sesuai tanggal hari ini.
 *
 * @param PDO $db Objek koneksi database
 */
function update_dynamic_prayer_schedules($db) {
    try {
        $stmt = $db->query("SELECT id, name, prayer_name, prayer_offset FROM schedules WHERE time_type = 'prayer'");
        $prayer_schedules = $stmt->fetchAll();
        if (empty($prayer_schedules)) {
            return;
        }

        $stmt_upd = $db->prepare("UPDATE schedules SET time = ? WHERE id = ?");
        foreach ($prayer_schedules as $ps) {
            $calcTime = calculate_prayer_schedule_time($ps['prayer_name'], (int)($ps['prayer_offset'] ?? 0));
            $stmt_upd->execute([$calcTime, $ps['id']]);
            echo "[SHOLAT] Update jadwal '{$ps['name']}' ({$ps['prayer_name']} offset {$ps['prayer_offset']}m) -> {$calcTime}\n";
        }
    } catch (Exception $e) {
        echo "[EXC] Prayer schedule update error: " . $e->getMessage() . "\n";
    }
}

/**
 * Memeriksa jadwal otomatis di database untuk hari dan menit saat ini
 *
 * @param PDO $db Objek koneksi database
 * @param string $current_time Waktu saat ini dalam format 'HH:MM'
 * @param int $current_day Hari saat ini (1=Senin .. 7=Minggu)
 */
function process_scheduled_bells($db, $current_time, $current_day) {
    try {
        // Cek apakah sistem sedang dalam mode Hening / Silent Mode
        $silent_status = get_silent_mode_status();
        if ($silent_status['is_silent']) {
            echo "[SILENT] Mode Hening aktif hingga {$silent_status['silent_until']} ({$silent_status['remaining_text']}). Jadwal {$current_time} diheningkan.\n";
            return;
        }

        $active_category = get_setting('active_category', 'reguler');

        // Ambil jadwal yang aktif pada waktu dan kategori saat ini
        $stmt = $db->prepare("SELECT * FROM schedules 
                              WHERE is_active = 1 
                                AND time = ? 
                                AND (category = ? OR category = 'all')");
        $stmt->execute([$current_time, $active_category]);
        $schedules = $stmt->fetchAll();

        foreach ($schedules as $sch) {
            $days = explode(',', $sch['days']);
            // Cek apakah hari ini termasuk dalam konfigurasi jadwal
            if (in_array((string)$current_day, $days) || in_array('all', $days)) {
                echo "[JADWAL] Menjalankan bel: {$sch['name']} ({$sch['time']})\n";

                // 1. Putar Audio Intro (jika ada)
                $aborted = false;
                if (!empty($sch['audio_intro'])) {
                    if (is_stop_requested()) { $aborted = true; }
                    else {
                        echo "[INTRO] ";
                        if (!play_audio_file($sch['audio_intro'])) { $aborted = true; }
                        else { usleep(300000); }
                    }
                }

                // 2. Putar Audio Utama
                if (!$aborted && !empty($sch['audio_file'])) {
                    if (is_stop_requested()) { $aborted = true; }
                    else {
                        echo "[UTAMA] ";
                        if (!play_audio_file($sch['audio_file'])) { $aborted = true; }
                        else { usleep(300000); }
                    }
                }

                // 3. Putar Audio Outro (jika ada)
                if (!$aborted && !empty($sch['audio_outro'])) {
                    if (is_stop_requested()) { $aborted = true; }
                    else {
                        echo "[OUTRO] ";
                        if (!play_audio_file($sch['audio_outro'])) { $aborted = true; }
                    }
                }

                if (!$aborted) {
                    log_bell_play($sch['id'], $sch['name'], $sch['audio_file'], 'schedule');
                } else {
                    echo "[STOPPED] Rangkaian bel {$sch['name']} dihentikan paksa.\n";
                }
            }
        }
    } catch (Exception $e) {
        echo "[EXC] Schedule error: " . $e->getMessage() . "\n";
    }
}

// Loop Utama Daemon
while (true) {
    // 1. Tulis detak jantung (heartbeat)
    @file_put_contents($heartbeat_file, time());

    // 2. Set zona waktu dinamis sesuai database
    $tz = get_setting('timezone', 'Asia/Jakarta');
    date_default_timezone_set($tz);

    $db = get_db_connection();

    // 3. Periksa pergantian hari untuk sinkronisasi waktu sholat
    $current_date = date('Y-m-d');
    if ($current_date !== $last_checked_date) {
        $last_checked_date = $current_date;
        update_dynamic_prayer_schedules($db);
    }

    // 4. Proses antrian perintah instan dari HP
    process_manual_queue($db);

    // 5. Proses jadwal otomatis
    $current_minute = date('H:i');
    $current_day = (int)date('N');

    // Hanya picu sekali per menit untuk menghindari pengulangan bel
    if ($current_minute !== $last_checked_minute) {
        $last_checked_minute = $current_minute;
        process_scheduled_bells($db, $current_minute, $current_day);
    }

    // Istirahat 1 detik sebelum loop berikutnya (sangat hemat CPU)
    sleep(1);
}
