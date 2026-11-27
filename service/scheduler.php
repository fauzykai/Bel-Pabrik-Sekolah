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
require_once __DIR__ . '/../includes/jws_helper.php';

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
        // Fallback untuk uji coba di Windows (.wav pakai SoundPlayer, .mp3 pakai WMP COM object)
        $ext = strtolower(pathinfo($real_filename, PATHINFO_EXTENSION));
        if ($ext === 'wav') {
            $ps = "powershell -c \"(New-Object Media.SoundPlayer '{$audio_path}').PlaySync()\"";
            exec($ps);
        } else {
            $ps = "powershell -c \"\$wmp = New-Object -ComObject WMPlayer.OCX; \$wmp.URL = '{$audio_path}'; \$wmp.controls.play(); while(\$wmp.playState -ne 1 -and \$wmp.playState -ne 8) { Start-Sleep -Milliseconds 200 }\"";
            exec($ps);
        }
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

/**
 * State tracking untuk audio JWS agar tiap event hanya berbunyi sekali per hari
 */
$jws_played_events = [];
$jws_active_date = '';

/**
 * Memeriksa dan memutar audio siklus JWS (Tahrim, Adzan, Iqomah, Notifikasi, Pengingat 30m)
 *
 * @param PDO $db Objek koneksi database
 * @param string $current_time Waktu format 'HH:MM'
 * @param string $current_date Tanggal format 'Y-m-d'
 */
function process_jws_audio($db, $current_time, $current_date) {
    global $jws_played_events, $jws_active_date;

    // Reset rekaman pemicu setiap hari baru
    if ($current_date !== $jws_active_date) {
        $jws_active_date = $current_date;
        $jws_played_events = [];
    }

    // Cek Silent Mode global
    $silent_status = get_silent_mode_status();
    if ($silent_status['is_silent']) {
        return;
    }

    $jws_config = load_jws_config();
    $silence_jws = get_jws_silence_status();

    // Hitung waktu sholat hari ini
    $schedule = get_jws_fardhu_schedule();
    $nowParts = explode(':', $current_time);
    $currentMinute = ((int)$nowParts[0]) * 60 + (int)$nowParts[1];

    $fardhuList = ['subuh', 'dzuhur', 'ashar', 'maghrib', 'isya'];

    foreach ($fardhuList as $pk) {
        // Cek apakah sholat ini sedang dibisukan (senyap)
        if (in_array($pk, $silence_jws['muted_prayers'], true)) {
            continue;
        }

        $fardhuCfg = $jws_config['fardhu'][$pk] ?? [];
        $prayerMin = $schedule['minutes'][$pk] ?? null;
        if ($prayerMin === null) {
            continue;
        }

        $durasiTahrim = max(1, (int)($fardhuCfg['durasi_tahrim'] ?? 10));
        $durasiAdzan = max(1, (int)($fardhuCfg['durasi_adzan'] ?? 3));
        $durasiIqamah = max(1, (int)($fardhuCfg['durasi_iqamah'] ?? 10));

        $tahrimMin = $prayerMin - $durasiTahrim;
        $adzanMin = $prayerMin;
        $iqomahMin = $prayerMin + $durasiAdzan + $durasiIqamah;
        $pengingatMin = $prayerMin + 30;

        // 1. Audio Tahrim (Menjelang Adzan)
        if (!empty($fardhuCfg['enable_tahrim']) && !empty($jws_config['tahrim']['putar_otomatis'])) {
            $evtKey = "{$current_date}_{$pk}_tahrim";
            if ($currentMinute === $tahrimMin && empty($jws_played_events[$evtKey])) {
                $jws_played_events[$evtKey] = true;
                echo "[JWS] Pemicu Audio Tahrim Menjelang {$pk}...\n";

                // Mainkan notifikasi transisi terlebih dahulu jika aktif
                if (!empty($fardhuCfg['enable_notifikasi']) && !empty($jws_config['notifikasi']['putar_otomatis'])) {
                    $notifFile = resolve_jws_audio_file('notifikasi', $jws_config);
                    play_audio_file($notifFile);
                    $jeda = max(0, min(10, (int)($jws_config['notifikasi']['jeda_transisi_detik'] ?? 2)));
                    if ($jeda > 0) sleep($jeda);
                }

                $tahrimFile = resolve_jws_audio_file('tahrim', $jws_config);
                play_audio_file($tahrimFile);
                log_bell_play(null, "JWS Tahrim " . ucfirst($pk), $tahrimFile, 'schedule');
            }
        }

        // 2. Audio Adzan
        if (!empty($fardhuCfg['enable_adzan']) && !empty($jws_config['adzan']['putar_otomatis'])) {
            $evtKey = "{$current_date}_{$pk}_adzan";
            if ($currentMinute === $adzanMin && empty($jws_played_events[$evtKey])) {
                $jws_played_events[$evtKey] = true;
                echo "[JWS] Pemicu Audio Adzan {$pk}...\n";

                // Notifikasi transisi adzan
                if (!empty($fardhuCfg['enable_notifikasi']) && !empty($jws_config['notifikasi']['putar_otomatis'])) {
                    $notifFile = resolve_jws_audio_file('notifikasi', $jws_config);
                    play_audio_file($notifFile);
                    $jeda = max(0, min(10, (int)($jws_config['notifikasi']['jeda_transisi_detik'] ?? 2)));
                    if ($jeda > 0) sleep($jeda);
                }

                $adzanFile = resolve_jws_audio_file('adzan', $jws_config);
                play_audio_file($adzanFile);
                log_bell_play(null, "JWS Adzan " . ucfirst($pk), $adzanFile, 'schedule');
            }
        }

        // 3. Audio Iqomah
        if (!empty($fardhuCfg['enable_iqomah'])) {
            $evtKey = "{$current_date}_{$pk}_iqomah";
            if ($currentMinute === $iqomahMin && empty($jws_played_events[$evtKey])) {
                $jws_played_events[$evtKey] = true;
                echo "[JWS] Pemicu Audio Iqomah {$pk}...\n";

                $iqomahFile = resolve_jws_audio_file('iqomah', $jws_config);
                play_audio_file($iqomahFile);
                log_bell_play(null, "JWS Iqomah " . ucfirst($pk), $iqomahFile, 'schedule');
            }
        }

        // 4. Audio Pengingat 30 Menit Adzan
        if (!empty($fardhuCfg['enable_pengingat_30m']) && !empty($jws_config['pengingat_30m']['putar_otomatis'])) {
            $evtKey = "{$current_date}_{$pk}_pengingat30m";
            if ($currentMinute === $pengingatMin && empty($jws_played_events[$evtKey])) {
                $jws_played_events[$evtKey] = true;
                echo "[JWS] Pemicu Audio Pengingat 30m Pasca Adzan {$pk}...\n";

                $pengingatFile = resolve_jws_audio_file('pengingat_30m', $jws_config);
                play_audio_file($pengingatFile);
                log_bell_play(null, "JWS Pengingat 30m " . ucfirst($pk), $pengingatFile, 'schedule');
            }
        }
    }
}

/**
 * State tracking untuk jadwal loop agar tidak terpanggil ganda pada menit yang sama
 */
$loop_last_executed = [];

/**
 * Memeriksa dan mengeksekusi jadwal alarm loop berulang / interval
 *
 * @param PDO $db Objek koneksi database
 * @param string $current_time Waktu format 'HH:MM'
 * @param int $current_day Hari (1=Senin..7=Minggu)
 */
function process_loop_schedules($db, $current_time, $current_day) {
    global $loop_last_executed;

    // Cek Silent Mode global
    $silent_status = get_silent_mode_status();
    if ($silent_status['is_silent']) {
        return;
    }

    try {
        $stmt = $db->query("SELECT * FROM loop_schedules WHERE is_active = 1");
        $loops = $stmt->fetchAll();
        if (empty($loops)) {
            return;
        }

        $nowParts = explode(':', $current_time);
        $currH = (int)$nowParts[0];
        $currM = (int)$nowParts[1];
        $currTotalMinutes = $currH * 60 + $currM;

        $matched_loops = [];

        foreach ($loops as $lp) {
            $days = explode(',', $lp['days']);
            if (!in_array((string)$current_day, $days, true) && !in_array('all', $days, true)) {
                continue;
            }

            // Rentang jam mulai dan selesai
            $sParts = explode(':', $lp['start_time']);
            $eParts = explode(':', $lp['end_time']);
            $startMin = ((int)$sParts[0]) * 60 + (int)$sParts[1];
            $endMin = ((int)$eParts[0]) * 60 + (int)$eParts[1];

            // Cek apakah waktu saat ini masuk dalam rentang aktif
            $inRange = false;
            if ($startMin <= $endMin) {
                // Rentang normal (contoh: 05:00 s/d 21:00)
                $inRange = ($currTotalMinutes >= $startMin && $currTotalMinutes <= $endMin);
            } else {
                // Rentang lintas tengah malam (contoh: 22:00 s/d 04:00)
                $inRange = ($currTotalMinutes >= $startMin || $currTotalMinutes <= $endMin);
            }

            if (!$inRange) {
                continue;
            }

            // Cek kecocokan tipe loop
            $matched = false;
            $type = $lp['loop_type'];
            $val = (int)$lp['minute_value'];

            if ($type === 'hourly_minute') {
                // Bunyi saat menit saat ini sama dengan nilai menit yang disetel (misal: :15 setiap jam)
                if ($currM === $val) {
                    $matched = true;
                }
            } elseif ($type === 'interval') {
                // Interval berkala sejak jam mulai
                if ($val > 0) {
                    $diff = $currTotalMinutes - $startMin;
                    if ($diff < 0) {
                        $diff += 1440; // normalisasi jika lintas hari
                    }
                    if ($diff % $val === 0) {
                        $matched = true;
                    }
                }
            }

            if ($matched) {
                $matched_loops[] = $lp;
            }
        }

        if (empty($matched_loops)) {
            return;
        }

        // Eksekusi setiap alarm loop yang cocok.
        // Jika ada lebih dari satu atau beruntun, berikan jeda antrean 5 detik
        $count = count($matched_loops);
        foreach ($matched_loops as $idx => $lp) {
            if (is_stop_requested()) {
                echo "[STOPPED] Eksekusi alarm loop dibatalkan.\n";
                break;
            }

            echo "[LOOP] Menjalankan alarm loop: '{$lp['name']}' ({$current_time})\n";

            $aborted = false;

            // 1. Audio Intro (jika disetel)
            if (!empty($lp['audio_intro'])) {
                if (is_stop_requested()) {
                    $aborted = true;
                } else {
                    echo "[LOOP INTRO] ";
                    if (!play_audio_file($lp['audio_intro'])) {
                        $aborted = true;
                    } else {
                        usleep(300000); // jeda 300ms
                    }
                }
            }

            // 2. Audio Utama
            if (!$aborted && !empty($lp['audio_file'])) {
                if (is_stop_requested()) {
                    $aborted = true;
                } else {
                    echo "[LOOP UTAMA] ";
                    if (!play_audio_file($lp['audio_file'])) {
                        $aborted = true;
                    } else {
                        usleep(300000); // jeda 300ms
                    }
                }
            }

            // 3. Audio Outro (jika disetel)
            if (!$aborted && !empty($lp['audio_outro'])) {
                if (is_stop_requested()) {
                    $aborted = true;
                } else {
                    echo "[LOOP OUTRO] ";
                    if (!play_audio_file($lp['audio_outro'])) {
                        $aborted = true;
                    }
                }
            }

            if (!$aborted) {
                log_bell_play(null, "Loop: " . $lp['name'], $lp['audio_file'], 'loop');
            } else {
                echo "[STOPPED] Eksekusi loop '{$lp['name']}' dihentikan.\n";
            }

            // Berikan jeda 5 detik antar nada jika masih ada alarm loop lain yang cocok pada menit ini
            if ($idx < $count - 1 && !$aborted) {
                echo "[LOOP] Menunggu jeda antrean 5 detik sebelum alarm berikutnya...\n";
                for ($s = 0; $s < 5; $s++) {
                    if (is_stop_requested()) break;
                    sleep(1);
                }
            }
        }
    } catch (Exception $e) {
        echo "[EXC] Loop schedule error: " . $e->getMessage() . "\n";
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
        process_jws_audio($db, $current_minute, $current_date);
        process_loop_schedules($db, $current_minute, $current_day);
    }

    // Istirahat 1 detik sebelum loop berikutnya (sangat hemat CPU)
    sleep(1);
}
