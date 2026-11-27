<?php
/**
 * API Action Controller - Sistem & Audio
 * Menangani permintaan AJAX dari Web/HP untuk kontrol volume, waktu, pemicu bel manual, dan status.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/system.php';
require_once __DIR__ . '/../includes/prayer.php';
require_once __DIR__ . '/../includes/jws_helper.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';

/**
 * Mengirimkan respon JSON terstruktur dan mengakhiri script
 *
 * @param bool $success Status keberhasilan
 * @param string $message Pesan informasi
 * @param array $data Data tambahan opsional
 */
function json_response($success, $message, $data = []) {
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $data));
    exit;
}

try {
    switch ($action) {
        case 'get_status':
            // Mengambil status realtime untuk polling di UI HP
            $timeInfo = get_system_time_info();
            $volume = get_system_volume();
            $netInfo = get_network_info();
            $workerActive = is_worker_running();

            // Ambil jadwal bel berikutnya untuk hari ini
            $db = get_db_connection();
            $todayNum = $timeInfo['day_number'];
            $activeCat = get_setting('active_category', 'reguler');
            $currentTime = substr($timeInfo['current_time'], 0, 5);

            $stmt = $db->prepare("SELECT * FROM schedules 
                                  WHERE is_active = 1 
                                    AND (category = ? OR category = 'all')
                                    AND time >= ?
                                  ORDER BY time ASC LIMIT 1");
            $stmt->execute([$activeCat, $currentTime]);
            $nextSchedule = $stmt->fetch();

            $silentStatus = get_silent_mode_status();

            json_response(true, 'Status berhasil diambil', [
                'time_info' => $timeInfo,
                'volume' => $volume,
                'network' => $netInfo,
                'worker_active' => $workerActive,
                'next_schedule' => $nextSchedule ?: null,
                'silent_mode' => $silentStatus
            ]);
            break;

        case 'set_volume':
            // Mengatur persentase volume hardware
            $volume = isset($_POST['volume']) ? (int)$_POST['volume'] : 80;
            set_system_volume($volume);
            json_response(true, "Volume disetel ke {$volume}%", ['volume' => $volume]);
            break;

        case 'trigger_bell':
            // Memicu bel manual instan dari HP
            $audio_file = trim($_POST['audio_file'] ?? '');
            $label = trim($_POST['label'] ?? 'Bel Manual');

            if (empty($audio_file)) {
                json_response(false, 'File audio harus dipilih');
            }

            // Masukkan ke antrian untuk dieksekusi worker
            $queue_id = queue_audio_play($audio_file, $label, 'manual');

            // Jika worker tidak sedang berjalan, putar langsung sebagai fallback
            if (!is_worker_running()) {
                play_audio_direct($audio_file);
            }

            json_response(true, "Bel berhasil dipicu ({$label})", ['queue_id' => $queue_id]);
            break;

        case 'test_sound':
            // Tes nada pendek di speaker STB
            $audio_file = trim($_POST['audio_file'] ?? 'chime-pendek.wav');
            queue_audio_play($audio_file, 'Tes Suara Speaker', 'test');

            if (!is_worker_running()) {
                play_audio_direct($audio_file);
            }

            json_response(true, 'Memutar suara tes pada speaker STB');
            break;

        case 'sync_time':
            // Sinkronisasi jam STB langsung dari browser/HP admin
            $client_datetime = trim($_POST['client_datetime'] ?? '');
            if (empty($client_datetime)) {
                json_response(false, 'Data waktu HP tidak dikirimkan');
            }

            $res = set_system_datetime($client_datetime);
            json_response($res['success'], $res['message']);
            break;

        case 'set_timezone':
            // Mengubah zona waktu sistem
            $timezone = trim($_POST['timezone'] ?? 'Asia/Jakarta');
            set_setting('timezone', $timezone);
            if (is_linux_os()) {
                $safe_tz = escapeshellarg($timezone);
                @shell_exec("sudo timedatectl set-timezone {$safe_tz} 2>/dev/null");
            }
            json_response(true, "Zona waktu diubah menjadi {$timezone}");
            break;

        case 'set_active_category':
            // Mengubah mode kategori aktif (Reguler, Ujian, Shift)
            $cat = trim($_POST['category'] ?? 'reguler');
            set_setting('active_category', $cat);
            json_response(true, "Kategori jadwal aktif diubah menjadi: {$cat}");
            break;

        case 'save_prayer_settings':
            // Menyimpan koordinat, elevasi, dan tuning menit jadwal sholat Kemenag
            $lat = trim($_POST['latitude'] ?? '-6.2088');
            $lon = trim($_POST['longitude'] ?? '106.8456');
            $elevation = trim($_POST['elevation'] ?? '10');
            $tune_subuh = (int)($_POST['tune_subuh'] ?? 0);
            $tune_dzuhur = (int)($_POST['tune_dzuhur'] ?? 0);
            $tune_ashar = (int)($_POST['tune_ashar'] ?? 0);
            $tune_maghrib = (int)($_POST['tune_maghrib'] ?? 0);
            $tune_isya = (int)($_POST['tune_isya'] ?? 0);

            set_setting('prayer_latitude', $lat);
            set_setting('prayer_longitude', $lon);
            set_setting('prayer_elevation', $elevation);
            set_setting('prayer_tune_subuh', (string)$tune_subuh);
            set_setting('prayer_tune_dzuhur', (string)$tune_dzuhur);
            set_setting('prayer_tune_ashar', (string)$tune_ashar);
            set_setting('prayer_tune_maghrib', (string)$tune_maghrib);
            set_setting('prayer_tune_isya', (string)$tune_isya);

            // Perbarui seluruh jadwal sholat dinamis di tabel schedules
            $db = get_db_connection();
            $stmt = $db->query("SELECT id, prayer_name, prayer_offset FROM schedules WHERE time_type = 'prayer'");
            $prayer_schedules = $stmt->fetchAll();
            $stmt_upd = $db->prepare("UPDATE schedules SET time = ? WHERE id = ?");
            foreach ($prayer_schedules as $ps) {
                $calcTime = calculate_prayer_schedule_time($ps['prayer_name'], (int)($ps['prayer_offset'] ?? 0));
                $stmt_upd->execute([$calcTime, $ps['id']]);
            }

            $times = get_today_prayer_times();
            json_response(true, 'Pengaturan waktu sholat Kemenag berhasil disimpan', ['prayer_times' => $times]);
            break;

        case 'get_prayer_times':
            // Mengambil jadwal sholat hari ini untuk keperluan preview UI
            $times = get_today_prayer_times();
            json_response(true, 'Jadwal sholat berhasil dimuat', ['prayer_times' => $times]);
            break;

        case 'set_silent_mode':
            // Mengatur mode hening (Silent Mode) dengan opsi jam atau tanggal/jam spesifik
            $mode_type = trim($_POST['mode_type'] ?? 'hours'); // 'hours' atau 'datetime'
            if ($mode_type === 'hours') {
                $hours = (float)($_POST['hours'] ?? 1);
                $res = set_silent_mode($hours);
            } else {
                $datetime = trim($_POST['datetime'] ?? '');
                $res = set_silent_mode($datetime);
            }

            if ($res) {
                $status = get_silent_mode_status();
                json_response(true, "Mode Hening diaktifkan hingga {$status['formatted_until']} ({$status['remaining_text']})", $status);
            } else {
                json_response(false, 'Gagal mengaktifkan mode hening. Pastikan tanggal/jam berada di masa depan.');
            }
            break;

        case 'clear_silent_mode':
            // Mematikan mode hening seketika
            clear_silent_mode();
            json_response(true, 'Mode Hening dimatikan. Bel otomatis aktif normal kembali.');
            break;

        case 'stop_audio':
            // Menghentikan seketika semua audio bel yang sedang berbunyi
            $res = stop_all_audio_playback();
            json_response($res['success'], $res['message']);
            break;

        case 'get_jws_silence':
            json_response(true, 'Status senyap JWS', get_jws_silence_admin_info());
            break;

        case 'toggle_jws_silence_next':
            $info = toggle_jws_silence_next();
            json_response(true, $info['status_text'], $info);
            break;

        case 'toggle_jws_silence_today':
            $info = toggle_jws_silence_today();
            json_response(true, $info['status_text'], $info);
            break;

        case 'get_jws_audio_url':
            // Mengambil URL file audio JWS untuk preview langsung di browser
            $type = trim($_POST['type'] ?? 'adzan');
            $jwsCfg = load_jws_config();
            $audioFile = resolve_jws_audio_file($type, $jwsCfg);
            $realFile = resolve_audio_file($audioFile);
            $audioUrl = 'uploads/audio/' . rawurlencode($realFile);
            json_response(true, 'URL audio ditemukan', [
                'audio_file' => $realFile,
                'audio_url' => $audioUrl
            ]);
            break;

        case 'test_jws_audio':
            // Uji putar suara JWS langsung ke speaker STB
            $type = trim($_POST['type'] ?? 'adzan');
            $jwsCfg = load_jws_config();
            $audioFile = resolve_jws_audio_file($type, $jwsCfg);
            $qid = queue_audio_play($audioFile, 'Tes Suara JWS (' . ucfirst($type) . ')', 'test');
            json_response(true, "Memutar tes audio {$type} ({$audioFile})", ['audio_file' => $audioFile, 'queue_id' => $qid]);
            break;

        case 'save_jws_settings':
            $curConfig = load_jws_config();

            // 5. Durasi & Kontrol Per-Sholat Fardhu
            $fardhuList = ['subuh', 'dzuhur', 'ashar', 'maghrib', 'isya'];
            foreach ($fardhuList as $pk) {
                $curConfig['fardhu'][$pk]['enable_tahrim'] = !empty($_POST["enable_tahrim_{$pk}"]) ? 1 : 0;
                $curConfig['fardhu'][$pk]['enable_adzan'] = !empty($_POST["enable_adzan_{$pk}"]) ? 1 : 0;
                $curConfig['fardhu'][$pk]['enable_notifikasi'] = !empty($_POST["enable_notifikasi_{$pk}"]) ? 1 : 0;
                $curConfig['fardhu'][$pk]['enable_pengingat_30m'] = !empty($_POST["enable_pengingat_30m_{$pk}"]) ? 1 : 0;
                $curConfig['fardhu'][$pk]['enable_iqomah'] = !empty($_POST["enable_iqomah_{$pk}"]) ? 1 : 0;

                $curConfig['fardhu'][$pk]['durasi_tahrim'] = max(0, min(60, (int)($_POST["durasi_tahrim_{$pk}"] ?? 10)));
                $curConfig['fardhu'][$pk]['durasi_adzan'] = max(1, min(15, (int)($_POST["durasi_adzan_{$pk}"] ?? 3)));
                $curConfig['fardhu'][$pk]['durasi_iqamah'] = max(1, min(30, (int)($_POST["durasi_iqamah_{$pk}"] ?? 10)));
                $curConfig['fardhu'][$pk]['durasi_sholat'] = max(1, min(60, (int)($_POST["durasi_sholat_{$pk}"] ?? 12)));
            }

            // Upload handler helper
            $uploadDir = __DIR__ . '/../uploads/audio';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0777, true);
            }

            // 6. Audio Adzan
            $curConfig['adzan']['putar_otomatis'] = !empty($_POST['audio_putar_adzan']) ? 1 : 0;
            $curConfig['adzan']['tipe_suara'] = in_array($_POST['audio_tipe_suara'] ?? '', ['default', 'custom']) ? $_POST['audio_tipe_suara'] : 'default';
            $curConfig['adzan']['file_custom'] = trim($_POST['audio_file_custom'] ?? '');
            $curConfig['adzan']['volume'] = max(0, min(100, (int)($_POST['audio_volume'] ?? 100)));

            if (!empty($_FILES['audio_file_upload']['name']) && $_FILES['audio_file_upload']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['audio_file_upload']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'])) {
                    $newName = 'adzan_custom_' . time() . '.' . $ext;
                    if (move_uploaded_file($_FILES['audio_file_upload']['tmp_name'], $uploadDir . '/' . $newName)) {
                        $curConfig['adzan']['file_custom'] = $newName;
                        $curConfig['adzan']['tipe_suara'] = 'custom';
                    }
                }
            }

            // 7. Audio Tahrim
            $curConfig['tahrim']['putar_otomatis'] = !empty($_POST['audio_putar_tahrim']) ? 1 : 0;
            $curConfig['tahrim']['tipe_suara'] = in_array($_POST['audio_tipe_tahrim'] ?? '', ['default', 'custom']) ? $_POST['audio_tipe_tahrim'] : 'default';
            $curConfig['tahrim']['file_custom'] = trim($_POST['audio_tahrim_custom'] ?? '');
            $curConfig['tahrim']['durasi_detik'] = max(10, min(3600, (int)($_POST['audio_durasi_tahrim_detik'] ?? 360)));
            $curConfig['tahrim']['volume'] = max(0, min(100, (int)($_POST['audio_volume_tahrim'] ?? 75)));

            if (!empty($_FILES['audio_tahrim_upload']['name']) && $_FILES['audio_tahrim_upload']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['audio_tahrim_upload']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'])) {
                    $newName = 'tahrim_custom_' . time() . '.' . $ext;
                    if (move_uploaded_file($_FILES['audio_tahrim_upload']['tmp_name'], $uploadDir . '/' . $newName)) {
                        $curConfig['tahrim']['file_custom'] = $newName;
                        $curConfig['tahrim']['tipe_suara'] = 'custom';
                    }
                }
            }

            // 8. Audio Iqomah
            $curConfig['iqomah']['tipe_suara'] = in_array($_POST['audio_tipe_iqomah'] ?? '', ['default', 'custom']) ? $_POST['audio_tipe_iqomah'] : 'default';
            $curConfig['iqomah']['file_custom'] = trim($_POST['audio_iqomah_custom'] ?? '');
            $curConfig['iqomah']['volume'] = max(0, min(100, (int)($_POST['audio_volume_iqomah'] ?? 100)));

            if (!empty($_FILES['audio_iqomah_upload']['name']) && $_FILES['audio_iqomah_upload']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['audio_iqomah_upload']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'])) {
                    $newName = 'iqomah_custom_' . time() . '.' . $ext;
                    if (move_uploaded_file($_FILES['audio_iqomah_upload']['tmp_name'], $uploadDir . '/' . $newName)) {
                        $curConfig['iqomah']['file_custom'] = $newName;
                        $curConfig['iqomah']['tipe_suara'] = 'custom';
                    }
                }
            }

            // 9. Audio Notifikasi & Jeda Transisi
            $curConfig['notifikasi']['putar_otomatis'] = !empty($_POST['audio_putar_notifikasi']) ? 1 : 0;
            $curConfig['notifikasi']['tipe_suara'] = in_array($_POST['audio_tipe_notifikasi'] ?? '', ['default', 'custom']) ? $_POST['audio_tipe_notifikasi'] : 'default';
            $curConfig['notifikasi']['file_custom'] = trim($_POST['audio_notifikasi_custom'] ?? '');
            $curConfig['notifikasi']['jeda_transisi_detik'] = max(0, min(10, (int)($_POST['audio_jeda_transisi_detik'] ?? 2)));
            $curConfig['notifikasi']['volume'] = max(0, min(100, (int)($_POST['audio_volume_notifikasi'] ?? 50)));

            if (!empty($_FILES['audio_notifikasi_upload']['name']) && $_FILES['audio_notifikasi_upload']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['audio_notifikasi_upload']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'])) {
                    $newName = 'notif_custom_' . time() . '.' . $ext;
                    if (move_uploaded_file($_FILES['audio_notifikasi_upload']['tmp_name'], $uploadDir . '/' . $newName)) {
                        $curConfig['notifikasi']['file_custom'] = $newName;
                        $curConfig['notifikasi']['tipe_suara'] = 'custom';
                    }
                }
            }

            // 10. Audio Pengingat 30 Menit Adzan
            $curConfig['pengingat_30m']['putar_otomatis'] = !empty($_POST['audio_putar_pengingat_30m']) ? 1 : 0;
            $curConfig['pengingat_30m']['tipe_suara'] = in_array($_POST['audio_tipe_pengingat_30m'] ?? '', ['default', 'custom']) ? $_POST['audio_tipe_pengingat_30m'] : 'default';
            $curConfig['pengingat_30m']['file_custom'] = trim($_POST['audio_pengingat_30m_custom'] ?? '');
            $curConfig['pengingat_30m']['volume'] = max(0, min(100, (int)($_POST['audio_volume_pengingat_30m'] ?? 80)));

            if (!empty($_FILES['audio_pengingat_30m_upload']['name']) && $_FILES['audio_pengingat_30m_upload']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['audio_pengingat_30m_upload']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'])) {
                    $newName = 'pengingat_custom_' . time() . '.' . $ext;
                    if (move_uploaded_file($_FILES['audio_pengingat_30m_upload']['tmp_name'], $uploadDir . '/' . $newName)) {
                        $curConfig['pengingat_30m']['file_custom'] = $newName;
                        $curConfig['pengingat_30m']['tipe_suara'] = 'custom';
                    }
                }
            }

            // Master & Volume per jadwal
            $curConfig['master_volume'] = max(0, min(100, (int)($_POST['audio_master_volume'] ?? 100)));
            foreach ($fardhuList as $pk) {
                $curConfig['volume_per_jadwal'][$pk] = max(0, min(100, (int)($_POST["audio_volume_jadwal_{$pk}"] ?? ($pk === 'subuh' || $pk === 'isya' ? 50 : 100))));
            }

            save_jws_config($curConfig);
            json_response(true, 'Pengaturan JWS berhasil disimpan!', ['config' => $curConfig]);
            break;

        case 'reboot_stb':
            // Restart STB Linux dari remote HP
            if (is_linux_os()) {
                @shell_exec('sudo reboot 2>/dev/null &');
                json_response(true, 'STB sedang direstart. Mohon tunggu 1-2 menit.');
            } else {
                json_response(true, 'Simulasi reboot STB (Mode Windows)');
            }
            break;

        default:
            json_response(false, 'Aksi tidak dikenal');
            break;
    }
} catch (Exception $e) {
    json_response(false, 'Terjadi kesalahan server: ' . $e->getMessage());
}
