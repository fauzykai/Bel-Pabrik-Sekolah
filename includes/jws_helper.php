<?php
/**
 * JWS Helper - Pengaturan dan Logika Audio Jam Waktu Sholat
 * Menyimpan konfigurasi JWS (Menu 5-10) di tabel settings dan mengelola pemutaran audio sholat.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/system.php';
require_once __DIR__ . '/prayer.php';

/**
 * Mendapatkan konfigurasi default JWS
 *
 * @return array
 */
function get_default_jws_config() {
    return [
        // 5. Durasi & Kontrol Per-Sholat Fardhu
        'fardhu' => [
            'subuh' => [
                'enable_tahrim' => 1,
                'enable_adzan' => 1,
                'enable_notifikasi' => 1,
                'enable_pengingat_30m' => 1,
                'enable_iqomah' => 1,
                'durasi_tahrim' => 10,  // menit sebelum adzan
                'durasi_adzan' => 3,    // menit fase adzan
                'durasi_iqamah' => 10,  // menit hitung mundur iqamah
                'durasi_sholat' => 12,  // menit mode hening sholat
            ],
            'dzuhur' => [
                'enable_tahrim' => 1,
                'enable_adzan' => 1,
                'enable_notifikasi' => 1,
                'enable_pengingat_30m' => 1,
                'enable_iqomah' => 1,
                'durasi_tahrim' => 10,
                'durasi_adzan' => 3,
                'durasi_iqamah' => 10,
                'durasi_sholat' => 12,
            ],
            'ashar' => [
                'enable_tahrim' => 1,
                'enable_adzan' => 1,
                'enable_notifikasi' => 1,
                'enable_pengingat_30m' => 1,
                'enable_iqomah' => 1,
                'durasi_tahrim' => 10,
                'durasi_adzan' => 3,
                'durasi_iqamah' => 10,
                'durasi_sholat' => 12,
            ],
            'maghrib' => [
                'enable_tahrim' => 1,
                'enable_adzan' => 1,
                'enable_notifikasi' => 1,
                'enable_pengingat_30m' => 1,
                'enable_iqomah' => 1,
                'durasi_tahrim' => 10,
                'durasi_adzan' => 3,
                'durasi_iqamah' => 7,
                'durasi_sholat' => 12,
            ],
            'isya' => [
                'enable_tahrim' => 1,
                'enable_adzan' => 1,
                'enable_notifikasi' => 1,
                'enable_pengingat_30m' => 1,
                'enable_iqomah' => 1,
                'durasi_tahrim' => 10,
                'durasi_adzan' => 3,
                'durasi_iqamah' => 10,
                'durasi_sholat' => 12,
            ],
        ],

        // 6. Audio Adzan
        'adzan' => [
            'putar_otomatis' => 1,
            'tipe_suara' => 'default', // 'default' atau 'custom'
            'file_custom' => '',
            'volume' => 100,
        ],

        // 7. Audio Tahrim (Menjelang Adzan)
        'tahrim' => [
            'putar_otomatis' => 1,
            'tipe_suara' => 'default',
            'file_custom' => '',
            'durasi_detik' => 360,
            'volume' => 75,
        ],

        // 8. Audio Iqomah
        'iqomah' => [
            'tipe_suara' => 'default',
            'file_custom' => '',
            'volume' => 100,
        ],

        // 9. Audio Notifikasi & Jeda Transisi
        'notifikasi' => [
            'putar_otomatis' => 1,
            'tipe_suara' => 'default',
            'file_custom' => '',
            'jeda_transisi_detik' => 2,
            'volume' => 50,
        ],

        // 10. Audio Pengingat 30 Menit Adzan
        'pengingat_30m' => [
            'putar_otomatis' => 1,
            'tipe_suara' => 'default',
            'file_custom' => '',
            'volume' => 80,
        ],

        // Master JWS Volume & Per-Jadwal Volume
        'master_volume' => 100,
        'volume_per_jadwal' => [
            'subuh' => 50,
            'dzuhur' => 100,
            'ashar' => 100,
            'maghrib' => 100,
            'isya' => 50,
        ],
    ];
}

/**
 * Memuat konfigurasi JWS dari database tabel settings
 *
 * @return array
 */
function load_jws_config() {
    $raw = get_setting('jws_config', '');
    $default = get_default_jws_config();
    if (empty($raw)) {
        return $default;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $default;
    }

    // Merge rekursif agar field baru selalu terisi nilai default
    return array_replace_recursive($default, $decoded);
}

/**
 * Menyimpan konfigurasi JWS ke database
 *
 * @param array $config
 * @return bool
 */
function save_jws_config(array $config) {
    return set_setting('jws_config', json_encode($config, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
}

/**
 * Mendapatkan status senyap sementara JWS (Silence Override)
 *
 * @return array
 */
function get_jws_silence_status() {
    $raw = get_setting('jws_silence', '');
    $today = date('Y-m-d');
    $default = [
        'mode' => 'none', // 'none', 'next', 'today'
        'date' => '',
        'prayer' => '',
        'all_today' => false,
        'muted_prayers' => [],
    ];

    if (empty($raw)) {
        return $default;
    }
    $state = json_decode($raw, true);
    if (!is_array($state)) {
        return $default;
    }

    $isToday = ($state['date'] ?? '') === $today;
    $isFuture = ($state['date'] ?? '') > $today;
    $mode = ($isToday || (($state['mode'] ?? '') === 'next' && $isFuture)) ? ($state['mode'] ?? 'none') : 'none';

    $fardhu = ['subuh', 'dzuhur', 'ashar', 'maghrib', 'isya'];
    $muted = [];
    if ($mode === 'today' && $isToday) {
        $muted = $fardhu;
    } elseif ($mode === 'next' && in_array($state['prayer'] ?? '', $fardhu, true)) {
        $muted = [$state['prayer']];
    }

    return [
        'mode' => $mode,
        'date' => (string)($state['date'] ?? ''),
        'prayer' => (string)($state['prayer'] ?? ''),
        'all_today' => ($mode === 'today' && $isToday),
        'muted_prayers' => $muted,
    ];
}

/**
 * Set status senyap sementara JWS
 *
 * @param array $state
 * @return bool
 */
function set_jws_silence_status(array $state) {
    return set_setting('jws_silence', json_encode($state));
}

/**
 * Menghitung waktu sholat 5 fardhu hari ini beserta menit desimalnya
 *
 * @return array ['times' => ['subuh'=>'04:15',...], 'minutes' => ['subuh'=>255,...]]
 */
function get_jws_fardhu_schedule() {
    $todayPrayers = get_today_prayer_times();
    $minutes = [];
    foreach ($todayPrayers as $p => $t) {
        $parts = explode(':', $t);
        if (count($parts) === 2) {
            $minutes[$p] = ((int)$parts[0]) * 60 + (int)$parts[1];
        }
    }
    return [
        'times' => $todayPrayers,
        'minutes' => $minutes,
    ];
}

/**
 * Menemukan waktu sholat fardhu berikutnya untuk tombol senyap jadwal terdekat
 *
 * @return array ['prayer' => 'dzuhur', 'name' => 'Dzuhur', 'date' => '2026-11-27', 'time' => '11:45']
 */
function get_next_fardhu_prayer() {
    $now = new DateTime('now');
    $currentMinute = ((int)$now->format('G')) * 60 + (int)$now->format('i');
    $fardhuList = ['subuh', 'dzuhur', 'ashar', 'maghrib', 'isya'];
    $fardhuNames = [
        'subuh' => 'Subuh',
        'dzuhur' => 'Dzuhur',
        'ashar' => 'Ashar',
        'maghrib' => 'Maghrib',
        'isya' => 'Isya'
    ];

    $schedule = get_jws_fardhu_schedule();

    foreach ($fardhuList as $pk) {
        $pMin = $schedule['minutes'][$pk] ?? 0;
        if ($pMin > $currentMinute) {
            return [
                'prayer' => $pk,
                'name' => $fardhuNames[$pk],
                'date' => $now->format('Y-m-d'),
                'time' => $schedule['times'][$pk] ?? '',
            ];
        }
    }

    // Jika semua sudah lewat hari ini, kembalikan Subuh besok
    $tomorrow = (clone $now)->modify('+1 day');
    $lat = (float)get_setting('prayer_latitude', '-6.2088');
    $lon = (float)get_setting('prayer_longitude', '106.8456');
    $elev = (float)get_setting('prayer_elevation', '10');
    $tzName = get_setting('timezone', 'Asia/Jakarta');
    $tzOffset = KemenagPrayer::getTimezoneOffsetHours($tzName);

    $tune = [
        'subuh' => (int)get_setting('prayer_tune_subuh', 0),
        'dzuhur' => (int)get_setting('prayer_tune_dzuhur', 0),
        'ashar' => (int)get_setting('prayer_tune_ashar', 0),
        'maghrib' => (int)get_setting('prayer_tune_maghrib', 0),
        'isya' => (int)get_setting('prayer_tune_isya', 0),
    ];

    $tomorrowTimes = KemenagPrayer::getTimes($tomorrow->getTimestamp(), $lat, $lon, $elev, $tzOffset, $tune);

    return [
        'prayer' => 'subuh',
        'name' => 'Subuh',
        'date' => $tomorrow->format('Y-m-d'),
        'time' => $tomorrowTimes['subuh'] ?? '',
    ];
}

/**
 * Toggle senyap jadwal terdekat
 *
 * @return array
 */
function toggle_jws_silence_next() {
    $current = get_jws_silence_status();
    $next = get_next_fardhu_prayer();

    if ($current['mode'] === 'next' && $current['date'] === $next['date'] && $current['prayer'] === $next['prayer']) {
        // Matikan senyap
        set_jws_silence_status(['mode' => 'none', 'date' => '', 'prayer' => '']);
    } else {
        // Aktifkan senyap untuk jadwal terdekat
        set_jws_silence_status([
            'mode' => 'next',
            'date' => $next['date'],
            'prayer' => $next['prayer'],
        ]);
    }
    return get_jws_silence_admin_info();
}

/**
 * Toggle senyap semua jadwal hari ini
 *
 * @return array
 */
function toggle_jws_silence_today() {
    $today = date('Y-m-d');
    $current = get_jws_silence_status();

    if ($current['mode'] === 'today' && $current['date'] === $today) {
        set_jws_silence_status(['mode' => 'none', 'date' => '', 'prayer' => '']);
    } else {
        set_jws_silence_status([
            'mode' => 'today',
            'date' => $today,
            'prayer' => '',
        ]);
    }
    return get_jws_silence_admin_info();
}

/**
 * Mendapatkan ringkasan status senyap untuk panel admin
 *
 * @return array
 */
function get_jws_silence_admin_info() {
    $status = get_jws_silence_status();
    $next = get_next_fardhu_prayer();

    $status['next_prayer'] = $next['prayer'];
    $status['next_prayer_name'] = $next['name'];
    $status['next_date'] = $next['date'];
    $status['next_time'] = $next['time'];
    $status['next_silenced'] = ($status['mode'] === 'next' && $status['date'] === $next['date'] && $status['prayer'] === $next['prayer']);

    $statusText = 'Normal (Semua jadwal berbunyi)';
    if ($status['all_today']) {
        $statusText = '🔇 Semua jadwal sholat hari ini SENYAP';
    } elseif ($status['next_silenced']) {
        $statusText = "🔇 Jadwal {$next['name']} ({$next['time']}) SENYAP";
    }

    $status['status_text'] = $statusText;
    return $status;
}

/**
 * Menemukan file fisik audio untuk tipe suara JWS tertentu
 *
 * @param string $type 'adzan', 'tahrim', 'iqomah', 'notifikasi', 'pengingat_30m'
 * @param array $config JWS config
 * @return string Nama file relatif di folder uploads/audio/
 */
function resolve_jws_audio_file($type, array $config) {
    $sec = $config[$type] ?? [];
    $isCustom = ($sec['tipe_suara'] ?? 'default') === 'custom';
    $customFile = trim($sec['file_custom'] ?? '');

    if ($isCustom && !empty($customFile)) {
        // Bersihkan path jika user mengetik 'uploads/audio/...' atau 'assets/audio/...'
        $clean = basename($customFile);
        $fullPath = __DIR__ . '/../uploads/audio/' . $clean;
        if (file_exists($fullPath)) {
            return $clean;
        }
    }

    // Default built-in files
    $defaults = [
        'adzan' => 'adzan_default.mp3',
        'tahrim' => 'tahrim_default.mp3',
        'iqomah' => 'iqomah_default.mp3',
        'notifikasi' => 'notif_default.mp3',
        'pengingat_30m' => 'pengingat_30m_default.mp3',
    ];

    return $defaults[$type] ?? 'chime-pendek.wav';
}

/**
 * Menghitung volume efektif untuk suara sholat tertentu
 *
 * @param string $type 'adzan', 'tahrim', 'iqomah', 'notifikasi', 'pengingat_30m'
 * @param string $prayer 'subuh', 'dzuhur', 'ashar', 'maghrib', 'isya'
 * @param array $config
 * @return int 0 - 100
 */
function calculate_jws_effective_volume($type, $prayer, array $config) {
    $masterVol = (int)($config['master_volume'] ?? 100) / 100.0;
    $typeVol = (int)($config[$type]['volume'] ?? 100) / 100.0;
    $scheduleVol = (int)($config['volume_per_jadwal'][$prayer] ?? 100) / 100.0;

    $final = (int)round($masterVol * $typeVol * $scheduleVol * 100);
    return max(0, min(100, $final));
}
