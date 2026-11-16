<?php
/**
 * System Hardware & OS Integration Helper
 * Mengendalikan kontrol hardware Linux STB (Volume ALSA, Jam Sistem, WiFi NetworkManager, Pemutar Audio).
 * Dilengkapi fallback aman jika dijalankan pada lingkungan pengujian/Windows.
 */

require_once __DIR__ . '/db.php';

/**
 * Mengecek apakah aplikasi sedang berjalan di lingkungan Linux
 *
 * @return bool True jika Linux, False jika Windows/lainnya
 */
function is_linux_os() {
    return (stripos(PHP_OS, 'WIN') === false);
}

/**
 * Membaca volume master hardware audio Linux saat ini via amixer
 *
 * @return int Nilai persentase volume 0 - 100
 */
function get_system_volume() {
    if (!is_linux_os()) {
        // Fallback untuk pengujian lokal di Windows: ambil dari database
        return (int)get_setting('volume', 80);
    }

    $output = @shell_exec("amixer sget 'ACODEC' 2>/dev/null || amixer sget Master 2>/dev/null");
    if ($output && preg_match('/\[(\d+)%\]/', $output, $matches)) {
        return (int)$matches[1];
    }
    return (int)get_setting('volume', 80);
}

/**
 * Mengatur volume master hardware audio Linux menggunakan perintah amixer ALSA
 *
 * @param int $percentage Persentase volume yang diinginkan (0 - 100)
 * @return bool Berhasil atau gagal dieksekusi
 */
function set_system_volume($percentage) {
    $percentage = max(0, min(100, (int)$percentage));
    set_setting('volume', (string)$percentage);

    if (!is_linux_os()) {
        return true; // Sukses secara logis di Windows
    }

    // Hitung level volume 0 - 255 untuk ACODEC (SoC Amlogic S905X DAC)
    $val255 = (int)round(($percentage / 100) * 255);
    $cmd = "sudo amixer -q sset 'ACODEC' {$val255} 2>/dev/null; sudo amixer -q sset 'AIU ACODEC OUT EN' on 2>/dev/null; sudo amixer -q sset Master {$percentage}% 2>/dev/null";
    @shell_exec($cmd);
    return true;
}

/**
 * Mengambil informasi waktu, tanggal, dan status NTP dari sistem
 *
 * @return array Informasi waktu lengkap (jam, tanggal, timezone, status NTP)
 */
function get_system_time_info() {
    $tz = get_setting('timezone', 'Asia/Jakarta');
    date_default_timezone_set($tz);

    $info = [
        'current_time' => date('H:i:s'),
        'current_date' => date('Y-m-d'),
        'date_formatted' => date('d F Y'),
        'day_name' => get_indonesian_day(date('N')),
        'day_number' => (int)date('N'), // 1 = Senin .. 7 = Minggu
        'timezone' => $tz,
        'ntp_active' => false,
        'is_linux' => is_linux_os()
    ];

    if (is_linux_os()) {
        $timedate_output = @shell_exec('timedatectl status 2>/dev/null');
        if ($timedate_output) {
            $info['ntp_active'] = (stripos($timedate_output, 'NTP service: active') !== false ||
                                   stripos($timedate_output, 'System clock synchronized: yes') !== false);
        }
    } else {
        $info['ntp_active'] = (bool)get_setting('auto_ntp', 1);
    }

    return $info;
}

/**
 * Mengubah jam dan tanggal sistem Linux secara manual atau sinkronisasi dari HP
 *
 * @param string $datetime_str String tanggal dan waktu dalam format 'YYYY-MM-DD HH:MM:SS'
 * @return array Hasil status eksekusi ['success' => bool, 'message' => string]
 */
function set_system_datetime($datetime_str) {
    $timestamp = strtotime($datetime_str);
    if ($timestamp === false) {
        return ['success' => false, 'message' => 'Format waktu tidak valid'];
    }

    $formatted = date('Y-m-d H:i:s', $timestamp);

    if (!is_linux_os()) {
        return ['success' => true, 'message' => "Simulasi berhasil disetel ke: {$formatted} (Mode Windows)"];
    }

    // Set waktu di Linux dengan date dan tulis ke RTC hardware clock (jika ada)
    $safe_date = escapeshellarg($formatted);
    $cmd = "sudo date -s {$safe_date} && sudo hwclock -w 2>/dev/null";
    $output = @shell_exec($cmd);

    return [
        'success' => true,
        'message' => "Jam STB berhasil disinkronkan ke: {$formatted}",
        'output' => $output
    ];
}

/**
 * Memindai (scan) daftar jaringan WiFi yang tertangkap oleh STB Linux
 *
 * @return array Daftar SSID, kekuatan sinyal (%), keamanan, dan status terkoneksi
 */
function scan_available_wifi() {
    if (!is_linux_os()) {
        // Mock data untuk pengujian lokal
        return [
            ['ssid' => 'WIFI_SEKOLAH_UTAMA', 'signal' => 92, 'security' => 'WPA2', 'in_use' => true],
            ['ssid' => 'KANTOR_GURU_5G', 'signal' => 78, 'security' => 'WPA2', 'in_use' => false],
            ['ssid' => 'LAB_KOMPUTER', 'signal' => 54, 'security' => 'WPA2', 'in_use' => false],
            ['ssid' => 'BEL_HOTSPOT_DEFAULT', 'signal' => 100, 'security' => 'OPEN', 'in_use' => false]
        ];
    }

    // Menggunakan nmcli pada Linux untuk memindai WiFi
    $output = @shell_exec("sudo nmcli -t -f IN-USE,SSID,SIGNAL,SECURITY dev wifi list --rescan yes 2>/dev/null");
    $networks = [];
    $seen = [];

    if ($output) {
        $lines = explode("\n", trim($output));
        foreach ($lines as $line) {
            $parts = explode(':', $line);
            if (count($parts) >= 4) {
                $in_use = trim($parts[0]) === '*';
                $ssid = trim($parts[1]);
                $signal = (int)trim($parts[2]);
                $security = trim($parts[3]);

                // Lewati SSID kosong (hidden networks) atau yang sudah terdaftar
                if ($ssid === '' || isset($seen[$ssid])) {
                    continue;
                }
                $seen[$ssid] = true;

                $networks[] = [
                    'ssid' => $ssid,
                    'signal' => $signal,
                    'security' => !empty($security) ? $security : 'OPEN',
                    'in_use' => $in_use
                ];
            }
        }
    }

    // Urutkan berdasarkan sinyal terkuat
    usort($networks, function($a, $b) {
        return $b['signal'] <=> $a['signal'];
    });

    return $networks;
}

/**
 * Menyambungkan STB Linux ke jaringan WiFi tertentu via nmcli
 *
 * @param string $ssid Nama SSID WiFi
 * @param string $password Kata sandi WiFi (kosong jika jaringan terbuka)
 * @return array Hasil eksekusi koneksi
 */
function connect_to_wifi($ssid, $password = '') {
    $ssid = trim($ssid);
    if (empty($ssid)) {
        return ['success' => false, 'message' => 'SSID tidak boleh kosong'];
    }

    if (!is_linux_os()) {
        return ['success' => true, 'message' => "Simulasi berhasil terhubung ke {$ssid} (Mode Windows)"];
    }

    $safe_ssid = escapeshellarg($ssid);
    if (!empty($password)) {
        $safe_pass = escapeshellarg($password);
        $cmd = "sudo nmcli dev wifi connect {$safe_ssid} password {$safe_pass} 2>&1";
    } else {
        $cmd = "sudo nmcli dev wifi connect {$safe_ssid} 2>&1";
    }

    $output = @shell_exec($cmd);
    $is_success = (stripos($output, 'successfully activated') !== false || stripos($output, 'connection profile') !== false);

    return [
        'success' => $is_success,
        'message' => $is_success ? "Berhasil terhubung ke WiFi {$ssid}" : "Gagal menyambung: " . trim($output)
    ];
}

/**
 * Mendapatkan informasi IP Address dan interface jaringan STB yang aktif
 *
 * @return array Daftar interface (WLAN/ETH), IP lokal, dan status internet
 */
function get_network_info() {
    $info = [
        'ip_address' => '127.0.0.1',
        'interface' => 'Localhost',
        'connected_ssid' => '-',
        'has_internet' => false
    ];

    if (is_linux_os()) {
        // Ambil IP utama
        $ip_cmd = @shell_exec("hostname -I | awk '{print $1}'");
        if ($ip_cmd) {
            $info['ip_address'] = trim($ip_cmd);
        }

        // Ambil SSID WiFi yang sedang aktif
        $ssid_cmd = @shell_exec("nmcli -t -f active,ssid dev wifi | grep '^yes' | cut -d: -f2");
        if ($ssid_cmd) {
            $info['connected_ssid'] = trim($ssid_cmd);
        }

        // Uji koneksi internet singkat
        $ping = @shell_exec("ping -c 1 -W 1 1.1.1.1 2>/dev/null");
        $info['has_internet'] = ($ping && stripos($ping, '1 received') !== false);
    } else {
        $info['ip_address'] = $_SERVER['SERVER_ADDR'] ?? '127.0.0.1';
        $info['connected_ssid'] = 'Mode Pengujian (Windows)';
        $info['has_internet'] = true;
    }

    return $info;
}

/**
 * Mengecek apakah background worker (scheduler daemon) sedang berjalan aktif
 *
 * @return bool True jika service/proses scheduler aktif
 */
function is_worker_running() {
    if (!is_linux_os()) {
        // Di Windows, cek apakah ada file lock atau status aktif
        return file_exists(__DIR__ . '/../database/worker_alive.txt');
    }

    // Cek systemd status atau pgrep process
    $status = @shell_exec("pgrep -f 'service/scheduler.php' 2>/dev/null");
    return !empty(trim($status));
}

/**
 * Memutar file audio langsung ke hardware audio Linux di background
 *
 * @param string $audio_file_name Nama file di direktori uploads/audio/
 * @return bool Status apakah perintah pemutaran berhasil diluncurkan
 */
function play_audio_direct($audio_file_name) {
    $real_name = resolve_audio_file($audio_file_name);
    $filepath = __DIR__ . '/../uploads/audio/' . basename($real_name);
    if (!file_exists($filepath)) {
        return false;
    }

    $safe_path = escapeshellarg($filepath);

    if (is_linux_os()) {
        // Gunakan mpg123, mpv, atau aplay sesuai ketersediaan tools audio
        $cmd = "mpg123 -q {$safe_path} >/dev/null 2>&1 &";
        if (substr($filepath, -4) === '.wav') {
            $cmd = "(aplay -q {$safe_path} || mpg123 -q {$safe_path}) >/dev/null 2>&1 &";
        }
        @shell_exec($cmd);
        return true;
    } else {
        // Windows fallback: putar via powershell System.Media.SoundPlayer secara async
        $psCmd = "powershell -c \"(New-Object Media.SoundPlayer '{$filepath}').PlaySync()\"";
        pclose(popen("start /B " . $psCmd, "r"));
        return true;
    }
}

/**
 * Mengecek apakah STB sedang dalam Mode Silent (Hening)
 *
 * @return array ['is_silent' => bool, 'silent_until' => string, 'remaining_text' => string]
 */
function get_silent_mode_status() {
    $silent_until = get_setting('silent_until', '');
    if (empty($silent_until)) {
        return ['is_silent' => false, 'silent_until' => '', 'remaining_text' => ''];
    }

    $until_ts = strtotime($silent_until);
    $now_ts = time();

    if ($until_ts > $now_ts) {
        $diff_sec = $until_ts - $now_ts;
        $hours = floor($diff_sec / 3600);
        $minutes = floor(($diff_sec % 3600) / 60);

        $text = '';
        if ($hours > 24) {
            $days = floor($hours / 24);
            $rem_h = $hours % 24;
            $text = "{$days} hari {$rem_h} jam";
        } elseif ($hours > 0) {
            $text = "{$hours} jam {$minutes} menit";
        } else {
            $text = "{$minutes} menit";
        }

        return [
            'is_silent' => true,
            'silent_until' => $silent_until,
            'remaining_text' => $text,
            'formatted_until' => date('d M Y H:i', $until_ts)
        ];
    } else {
        // Durasi silent sudah habis otomatis
        return ['is_silent' => false, 'silent_until' => '', 'remaining_text' => ''];
    }
}

/**
 * Mengatur Mode Silent STB
 *
 * @param string|int $hours_or_datetime Jumlah jam (misal 1, 2, 4) atau format datetime 'Y-m-d H:i'
 * @return bool
 */
function set_silent_mode($hours_or_datetime) {
    if (empty($hours_or_datetime)) {
        return set_setting('silent_until', '');
    }

    if (is_numeric($hours_or_datetime)) {
        $hours = (float)$hours_or_datetime;
        $until_ts = time() + (int)round($hours * 3600);
        $until_str = date('Y-m-d H:i:s', $until_ts);
    } else {
        $parsed = strtotime($hours_or_datetime);
        if ($parsed === false || $parsed <= time()) {
            return false;
        }
        $until_str = date('Y-m-d H:i:s', $parsed);
    }

    return set_setting('silent_until', $until_str);
}

/**
 * Menonaktifkan Mode Silent seketika
 *
 * @return bool
 */
function clear_silent_mode() {
    return set_setting('silent_until', '');
}

/**
 * Mengubah index hari (1-7) menjadi nama hari dalam bahasa Indonesia
 *
 * @param int $dayNum Nomor hari (1=Senin, 7=Minggu)
 * @return string Nama hari dalam bahasa Indonesia
 */
function get_indonesian_day($dayNum) {
    $days = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu'
    ];
    return $days[(int)$dayNum] ?? 'Hari Tidak Diketahui';
}

/**
 * Mengambil daftar seluruh kategori jadwal yang terdaftar di database
 *
 * @return array Daftar kategori berurut id ASC
 */
function get_all_categories() {
    try {
        $db = get_db_connection();
        // Pastikan tabel categories ada jika belum menjalankan migrasi
        $db->exec("CREATE TABLE IF NOT EXISTS categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            slug TEXT UNIQUE NOT NULL,
            name TEXT NOT NULL,
            is_system INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $count = $db->query("SELECT COUNT(*) FROM categories")->fetchColumn();
        if ($count == 0) {
            $db->exec("INSERT OR IGNORE INTO categories (slug, name, is_system) VALUES 
                ('reguler', 'Reguler', 1),
                ('ujian', 'Ujian', 1),
                ('shift_1', 'Shift 1', 1),
                ('shift_2', 'Shift 2', 1)");
        }
        return $db->query("SELECT * FROM categories ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [
            ['slug' => 'reguler', 'name' => 'Reguler', 'is_system' => 1],
            ['slug' => 'ujian', 'name' => 'Ujian', 'is_system' => 1],
            ['slug' => 'shift_1', 'name' => 'Shift 1', 'is_system' => 1],
            ['slug' => 'shift_2', 'name' => 'Shift 2', 'is_system' => 1]
        ];
    }
}

/**
 * Mengambil nama label suatu kategori berdasarkan slug-nya
 *
 * @param string $slug Slug kategori (misal: 'reguler')
 * @return string Nama tampilan kategori (misal: 'Reguler')
 */
function get_category_name($slug) {
    $categories = get_all_categories();
    foreach ($categories as $cat) {
        if ($cat['slug'] === $slug) {
            return $cat['name'];
        }
    }
    return ucfirst(str_replace('_', ' ', $slug));
}

/**
 * Mengambil seluruh daftar variabel audio terdaftar di database
 *
 * @return array
 */
function get_all_audio_variables() {
    try {
        $db = get_db_connection();
        $db->exec("CREATE TABLE IF NOT EXISTS audio_variables (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            var_name TEXT UNIQUE NOT NULL,
            audio_file TEXT NOT NULL,
            description TEXT DEFAULT '',
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        return $db->query("SELECT * FROM audio_variables ORDER BY var_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Menerjemahkan nama file audio atau variabel audio ke file fisik nyata di folder uploads/audio/
 * Contoh: resolve_audio_file('VAR:NOTIF') atau resolve_audio_file('NOTIF') -> 'notif_default.mp3'
 * Jika bukan variabel, mengembalikan nama aslinya.
 *
 * @param string $input Nama file atau nama variabel (misal 'VAR:NOTIF' atau 'notif_default.mp3')
 * @return string Nama file fisik audio
 */
function resolve_audio_file($input) {
    $clean = trim((string)$input);
    if (empty($clean)) {
        return '';
    }

    // Jika berformat 'VAR:NOTIF' atau 'NOTIF' (huruf kapital tanpa ekstensi audio)
    $var_key = $clean;
    if (stripos($clean, 'VAR:') === 0) {
        $var_key = substr($clean, 4);
    }

    try {
        $db = get_db_connection();
        $stmt = $db->prepare("SELECT audio_file FROM audio_variables WHERE UPPER(var_name) = UPPER(?) LIMIT 1");
        $stmt->execute([$var_key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['audio_file'])) {
            return $row['audio_file'];
        }
    } catch (Exception $e) {}

    return $clean;
}

/**
 * Menerjemahkan urutan audio (bisa mengandung variabel) yang dipisah tanda '|'
 *
 * @param string $seq_str Contoh: "chime-pendek.wav|VAR:NOTIF"
 * @return array Array nama file fisik audio
 */
function resolve_audio_sequence($seq_str) {
    $items = explode('|', (string)$seq_str);
    $resolved = [];
    foreach ($items as $item) {
        $item = trim($item);
        if ($item !== '') {
            $real = resolve_audio_file($item);
            if (!empty($real)) {
                $resolved[] = $real;
            }
        }
    }
    return $resolved;
}

/**
 * Mengambil metadata kategori semua file audio
 *
 * @return array Key-value [filename => category]
 */
function get_all_audio_categories() {
    try {
        $db = get_db_connection();
        $db->exec("CREATE TABLE IF NOT EXISTS audio_file_meta (
            filename TEXT PRIMARY KEY,
            category TEXT DEFAULT 'utama',
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $rows = $db->query("SELECT filename, category FROM audio_file_meta")->fetchAll(PDO::FETCH_KEY_PAIR);
        return $rows ?: [];
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Menyimpan atau memperbarui kategori file audio
 *
 * @param string $filename Nama file audio
 * @param string $category Kategori (contoh: 'intro outro', 'utama', 'kurir')
 * @return bool
 */
function set_audio_category($filename, $category) {
    try {
        $db = get_db_connection();
        $stmt = $db->prepare("INSERT INTO audio_file_meta (filename, category, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)
                              ON CONFLICT(filename) DO UPDATE SET category = excluded.category, updated_at = CURRENT_TIMESTAMP");
        return $stmt->execute([$filename, $category]);
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Mengambil daftar master pilihan kategori audio
 *
 * @return array
 */
function get_audio_category_options() {
    try {
        $db = get_db_connection();
        $db->exec("CREATE TABLE IF NOT EXISTS audio_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT UNIQUE NOT NULL,
            is_system INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $count = $db->query("SELECT COUNT(*) FROM audio_categories")->fetchColumn();
        if ($count == 0) {
            $db->exec("INSERT OR IGNORE INTO audio_categories (name, is_system) VALUES 
                ('utama', 1),
                ('intro outro', 1),
                ('kurir', 1),
                ('pengumuman', 0),
                ('lainnya', 0)");
        }
        return $db->query("SELECT * FROM audio_categories ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [
            ['id' => 1, 'name' => 'utama', 'is_system' => 1],
            ['id' => 2, 'name' => 'intro outro', 'is_system' => 1],
            ['id' => 3, 'name' => 'kurir', 'is_system' => 1],
            ['id' => 4, 'name' => 'pengumuman', 'is_system' => 0],
            ['id' => 5, 'name' => 'lainnya', 'is_system' => 0]
        ];
    }
}

/**
 * Menghentikan seketika semua audio yang sedang diputar di sistem hardware STB / Windows
 * dan membatalkan antrian bel yang berstatus pending/playing.
 *
 * @return array ['success' => bool, 'message' => string]
 */
function stop_all_audio_playback() {
    try {
        // 1. Bersihkan / batalkan antrian yang sedang berjalan atau menunggu di database
        $db = get_db_connection();
        $db->exec("UPDATE play_queue SET status = 'cancelled' WHERE status IN ('pending', 'playing')");

        // 2. Buat flag sinyal stop sementara untuk scheduler
        $stop_flag = __DIR__ . '/../database/stop_audio.flag';
        @file_put_contents($stop_flag, (string)time());

        if (is_linux_os()) {
            // Hentikan proses pemutar audio Linux CLI
            $cmd = "sudo killall -9 mpg123 mpv aplay paplay ffplay 2>/dev/null; killall -9 mpg123 mpv aplay paplay ffplay 2>/dev/null";
            @shell_exec($cmd);
        } else {
            // Windows: hentikan powershell player / mpv / wmplayer jika ada
            @shell_exec("powershell -NoProfile -Command \"Get-Process -Name powershell | Where-Object { \$_.CommandLine -like '*Media.SoundPlayer*' } | Stop-Process -Force\" 2>NUL");
            @shell_exec("taskkill /F /IM mpv.exe 2>NUL");
        }

        return [
            'success' => true,
            'message' => 'Audio berhasil dihentikan seketika (Stop Audio Now).'
        ];
    } catch (Exception $e) {
        return [
            'success' => false,
            'message' => 'Gagal menghentikan audio: ' . $e->getMessage()
        ];
    }
}
