<?php
/**
 * Halaman Manajemen Jadwal Bel
 * Mengelola jadwal otomatis harian, rangkaian 3 file audio (Intro -> Utama -> Outro),
 * dan pengaturan kategori jadwal.
 */

$page_title = 'Jadwal Bel - Sistem STB';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/prayer.php';

$db = get_db_connection();
$today_prayers = get_today_prayer_times();
$categories = get_all_categories();
$audio_variables = get_all_audio_variables();

$filter_category = $_GET['cat'] ?? 'all';
if ($filter_category !== 'all') {
    $stmt = $db->prepare("SELECT * FROM schedules WHERE category = ? ORDER BY time ASC");
    $stmt->execute([$filter_category]);
} else {
    $stmt = $db->query("SELECT * FROM schedules ORDER BY category ASC, time ASC");
}
$schedules = $stmt->fetchAll();

// Ambil daftar file audio yang tersedia
$audio_files = [];
$audio_dir = __DIR__ . '/uploads/audio';
if (is_dir($audio_dir)) {
    $scanned = scandir($audio_dir);
    foreach ($scanned as $f) {
        if ($f !== '.' && $f !== '..' && preg_match('/\.(wav|mp3|ogg)$/i', $f)) {
            $audio_files[] = $f;
        }
    }
}

$days_map = [
    1 => 'Sen',
    2 => 'Sel',
    3 => 'Rab',
    4 => 'Kam',
    5 => 'Jum',
    6 => 'Sab',
    7 => 'Min'
];
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h5 class="fw-bold mb-0">Manajemen Jadwal Bel</h5>
        <span class="text-secondary small">Setiap jadwal dapat memiliki audio Intro, Utama, dan Outro</span>
    </div>
    <div class="d-flex flex-wrap gap-1">
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#exportScheduleModal" title="Export Jadwal Bel (JSON / ZIP)">
            <i class="bi bi-download me-1"></i> Export
        </button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#importScheduleModal" title="Import Jadwal Bel dari File">
            <i class="bi bi-upload me-1"></i> Import
        </button>
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openCategoryModal()">
            <i class="bi bi-tag me-1"></i> Kelola Kategori
        </button>
        <button type="button" class="btn btn-primary btn-sm" id="btnOpenAddModal" onclick="openScheduleModal()">
            <i class="bi bi-plus-lg me-1"></i> Tambah Jadwal
        </button>
    </div>
</div>

<!-- Filter Kategori Dinamis -->
<div class="d-flex gap-1 overflow-auto pb-2 mb-3">
    <a href="schedules.php?cat=all" class="btn btn-sm <?= $filter_category === 'all' ? 'btn-dark' : 'btn-light border' ?>">Semua</a>
    <?php foreach ($categories as $cat): ?>
        <a href="schedules.php?cat=<?= urlencode($cat['slug']) ?>" class="btn btn-sm <?= $filter_category === $cat['slug'] ? 'btn-dark' : 'btn-light border' ?>">
            <?= htmlspecialchars($cat['name']) ?>
        </a>
    <?php endforeach; ?>
</div>

<!-- Daftar Jadwal -->
<?php if (empty($schedules)): ?>
    <div class="card p-4 text-center text-muted bg-white">
        <i class="bi bi-calendar-x fs-1 mb-2"></i>
        Belum ada jadwal pada kategori ini.
        <div class="mt-2">
            <button class="btn btn-sm btn-outline-primary" onclick="openScheduleModal()">
                <i class="bi bi-plus-lg me-1"></i> Buat Jadwal Baru
            </button>
        </div>
    </div>
<?php else: ?>
    <div class="card bg-white">
        <div class="list-group list-group-flush">
            <?php foreach ($schedules as $s): 
                $active_days = explode(',', $s['days']);
                $json_data = htmlspecialchars(json_encode($s, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
            ?>
                <div class="list-group-item p-3" id="schedule-row-<?= $s['id'] ?>">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div class="d-flex align-items-center gap-2">
                            <span class="fs-4 fw-bold font-monospace text-primary"><?= htmlspecialchars($s['time']) ?></span>
                            <div>
                                <div class="d-flex align-items-center gap-1 flex-wrap">
                                    <span class="fw-semibold text-dark"><?= htmlspecialchars($s['name']) ?></span>
                                    <?php if (($s['time_type'] ?? 'static') === 'prayer'): ?>
                                        <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size: 0.65rem;">
                                            <i class="bi bi-moon-stars me-1"></i><?= ucfirst(htmlspecialchars($s['prayer_name'])) ?>
                                            <?= (int)$s['prayer_offset'] > 0 ? '+' . (int)$s['prayer_offset'] . 'm' : ((int)$s['prayer_offset'] < 0 ? (int)$s['prayer_offset'] . 'm' : '') ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <span class="badge bg-light text-secondary border text-uppercase" style="font-size: 0.65rem;">
                                    <?= htmlspecialchars(get_category_name($s['category'])) ?>
                                </span>
                            </div>
                        </div>

                        <!-- Switch Toggle Aktif/Nonaktif -->
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" role="switch" <?= $s['is_active'] ? 'checked' : '' ?> onchange="toggleSchedule(<?= $s['id'] ?>)">
                        </div>
                    </div>

                    <!-- Rangkaian Audio (Teks Biasa) -->
                    <div class="bg-light p-2 rounded mb-2 small text-secondary">
                        <div class="d-flex flex-wrap align-items-center gap-1 font-monospace" style="font-size: 0.75rem;">
                            <i class="bi bi-music-note-beamed text-muted me-1"></i>
                            <?php if (!empty($s['audio_intro'])): 
                                $real_intro = resolve_audio_file($s['audio_intro']);
                                $is_var_intro = ($real_intro !== $s['audio_intro']);
                            ?>
                                <span class="text-dark" title="<?= $is_var_intro ? 'Variabel memutar file: ' . htmlspecialchars($real_intro) : 'Audio Pembuka' ?>">
                                    <?= htmlspecialchars($s['audio_intro']) ?>
                                    <?= $is_var_intro ? '<span class="text-muted fw-normal">(' . htmlspecialchars($real_intro) . ')</span>' : '' ?>
                                </span>
                                <i class="bi bi-arrow-right text-muted mx-1"></i>
                            <?php endif; ?>

                            <?php 
                                $real_main = resolve_audio_file($s['audio_file']);
                                $is_var_main = ($real_main !== $s['audio_file']);
                            ?>
                            <span class="text-primary fw-semibold" title="<?= $is_var_main ? 'Variabel memutar file: ' . htmlspecialchars($real_main) : 'Audio Utama' ?>">
                                <?= htmlspecialchars($s['audio_file']) ?>
                                <?= $is_var_main ? '<span class="text-secondary fw-normal">(' . htmlspecialchars($real_main) . ')</span>' : '' ?>
                            </span>

                            <?php if (!empty($s['audio_outro'])): 
                                $real_outro = resolve_audio_file($s['audio_outro']);
                                $is_var_outro = ($real_outro !== $s['audio_outro']);
                            ?>
                                <i class="bi bi-arrow-right text-muted mx-1"></i>
                                <span class="text-dark" title="<?= $is_var_outro ? 'Variabel memutar file: ' . htmlspecialchars($real_outro) : 'Audio Penutup' ?>">
                                    <?= htmlspecialchars($s['audio_outro']) ?>
                                    <?= $is_var_outro ? '<span class="text-muted fw-normal">(' . htmlspecialchars($real_outro) . ')</span>' : '' ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Hari & Aksi -->
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 text-secondary small pt-1 border-top">
                        <!-- Hari Aktif Badges -->
                        <div class="d-flex gap-1">
                            <?php foreach ($days_map as $num => $label): 
                                $is_day_on = in_array((string)$num, $active_days) || in_array('all', $active_days);
                            ?>
                                <span class="badge <?= $is_day_on ? 'bg-primary' : 'bg-light text-muted border' ?>" style="font-size: 0.65rem; padding: 3px 5px;">
                                    <?= $label ?>
                                </span>
                            <?php endforeach; ?>
                        </div>

                        <!-- Aksi Tombol -->
                        <div class="d-flex gap-1 ms-auto">
                            <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="testSchedule(<?= $s['id'] ?>)" title="Tes Bunyikan Rangkaian Bel Ini">
                                <i class="bi bi-play-fill me-1"></i> Tes Bunyi
                            </button>
                            <button type="button" class="btn btn-sm btn-light border py-0 px-2 btn-edit-sch" data-schedule="<?= $json_data ?>" onclick="openEditScheduleModal(this)" title="Edit Jadwal">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="deleteSchedule(<?= $s['id'] ?>)" title="Hapus">
                                <i class="bi bi-trash"></i>
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<!-- Audio Player Tersembunyi untuk Preview di Browser HP -->
<audio id="browserAudioPreview" preload="none"></audio>

<!-- Modal Form Jadwal (Tambah / Edit) -->
<div class="modal fade" id="scheduleModal" tabindex="-1" aria-labelledby="modalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold" id="modalTitle">Tambah Jadwal Bel</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="formSchedule" onsubmit="saveSchedule(event)">
                <input type="hidden" name="id" id="schId" value="0">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Nama Jadwal / Keterangan</label>
                        <input type="text" class="form-control" name="name" id="schName" placeholder="Contoh: Masuk Pagi, Istirahat Siang, Jam Pulang" required>
                    </div>

                    <!-- PILIHAN TIPE WAKTU: STATIS ATAU WAKTU SHOLAT -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold d-block mb-1">Metode Penentuan Jam</label>
                        <div class="btn-group w-100" role="group">
                            <input type="radio" class="btn-check" name="time_type" id="type_static" value="static" checked onchange="toggleTimeType('static')">
                            <label class="btn btn-outline-primary btn-sm" for="type_static">
                                <i class="bi bi-clock me-1"></i> Jam Statis (Tetap)
                            </label>

                            <input type="radio" class="btn-check" name="time_type" id="type_prayer" value="prayer" onchange="toggleTimeType('prayer')">
                            <label class="btn btn-outline-primary btn-sm" for="type_prayer">
                                <i class="bi bi-moon-stars me-1"></i> Mengikuti Waktu Sholat
                            </label>
                        </div>
                    </div>

                    <!-- BLOK INPUT JAM STATIS -->
                    <div class="row g-2 mb-3" id="blockStaticTime">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Jam Berbunyi (Format 24 Jam)</label>
                            <input type="hidden" name="time" id="schTime">
                            <div class="input-group">
                                <select class="form-select font-monospace text-center fw-bold px-1" id="schHour" onchange="syncStaticTime()">
                                    <?php for ($h = 0; $h < 24; $h++): $hh = sprintf('%02d', $h); ?>
                                        <option value="<?= $hh ?>"><?= $hh ?></option>
                                    <?php endfor; ?>
                                </select>
                                <span class="input-group-text fw-bold px-2">:</span>
                                <select class="form-select font-monospace text-center fw-bold px-1" id="schMinute" onchange="syncStaticTime()">
                                    <?php for ($m = 0; $m < 60; $m++): $mm = sprintf('%02d', $m); ?>
                                        <option value="<?= $mm ?>"><?= $mm ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                            <span class="text-muted" style="font-size: 0.7rem;">Pilih jam (00-23) & menit (00-59)</span>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Kategori</label>
                            <select class="form-select" name="category" id="schCategory">
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat['slug']) ?>"><?= htmlspecialchars($cat['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <!-- BLOK INPUT WAKTU SHOLAT DENGAN OFFSET -->
                    <div class="card bg-light border p-3 mb-3 d-none" id="blockPrayerTime">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="text-uppercase text-primary fw-bold small">
                                <i class="bi bi-moon-stars-fill me-1"></i> Waktu Sholat & Offset Bunyi
                            </span>
                            <a href="settings.php#prayer" target="_blank" class="small text-decoration-none">
                                <i class="bi bi-gear me-1"></i>Atur Koordinat Sholat
                            </a>
                        </div>
                        <div class="row g-2 align-items-end mb-2">
                            <div class="col-12 col-sm-4">
                                <label class="form-label small fw-semibold mb-1">Pilih Sholat</label>
                                <select class="form-select form-select-sm" name="prayer_name" id="schPrayerName" onchange="recalculatePrayerPreview()">
                                    <option value="subuh">Subuh</option>
                                    <option value="dzuhur" selected>Dzuhur</option>
                                    <option value="ashar">Ashar</option>
                                    <option value="maghrib">Maghrib</option>
                                    <option value="isya">Isya</option>
                                </select>
                            </div>
                            <div class="col-12 col-sm-4">
                                <label class="form-label small fw-semibold mb-1">Offset Menit (+ / -)</label>
                                <div class="input-group input-group-sm">
                                    <input type="number" class="form-control font-monospace" name="prayer_offset" id="schPrayerOffset" value="0" step="1" oninput="recalculatePrayerPreview()">
                                    <span class="input-group-text">menit</span>
                                </div>
                            </div>
                            <div class="col-12 col-sm-4">
                                <label class="form-label small fw-semibold mb-1">Kategori</label>
                                <select class="form-select form-select-sm" name="category_prayer" id="schCategoryPrayer">
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= htmlspecialchars($cat['slug']) ?>"><?= htmlspecialchars($cat['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <!-- Tombol Cepat Preset Offset -->
                        <div class="d-flex align-items-center gap-1 flex-wrap pt-1 mb-2">
                            <span class="text-muted" style="font-size: 0.7rem;">Preset Offset:</span>
                            <button type="button" class="btn btn-sm btn-white border py-0 px-2" style="font-size: 0.7rem;" onclick="setOffsetPreset(-10)">-10 Menit</button>
                            <button type="button" class="btn btn-sm btn-white border py-0 px-2" style="font-size: 0.7rem;" onclick="setOffsetPreset(-5)">-5 Menit (Persiapan)</button>
                            <button type="button" class="btn btn-sm btn-white border py-0 px-2" style="font-size: 0.7rem;" onclick="setOffsetPreset(0)">Tepat Waktu (+0)</button>
                            <button type="button" class="btn btn-sm btn-white border py-0 px-2" style="font-size: 0.7rem;" onclick="setOffsetPreset(5)">+5 Menit (Iqomah/Doa)</button>
                            <button type="button" class="btn btn-sm btn-white border py-0 px-2" style="font-size: 0.7rem;" onclick="setOffsetPreset(10)">+10 Menit</button>
                        </div>

                        <!-- Live Hasil Jam Efektif Hari Ini -->
                        <div class="alert alert-primary py-2 px-3 mb-0 small d-flex justify-content-between align-items-center">
                            <div>
                                <span class="d-block fw-semibold" id="prayerPreviewText">Dzuhur tepat waktu</span>
                                <span class="text-secondary" style="font-size: 0.75rem;">Mengikuti perhitungan astronomi Kemenag RI</span>
                            </div>
                            <div class="text-end">
                                <span class="text-secondary" style="font-size: 0.7rem;">Jam Hari Ini:</span>
                                <span class="fs-5 fw-bold font-monospace text-primary d-block" id="prayerPreviewCalculatedTime">--:--</span>
                            </div>
                        </div>
                    </div>

                    <!-- PENGATURAN 3 RANGKAIAN AUDIO: INTRO -> UTAMA -> OUTRO -->
                    <div class="card bg-light border p-3 mb-3">
                        <span class="text-uppercase text-secondary fw-bold small d-block mb-2">
                            <i class="bi bi-music-note-list me-1"></i> Rangkaian Audio Bel (Intro - Utama - Outro)
                        </span>

                        <!-- 1. Audio Intro -->
                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1 text-dark">
                                1. Audio Intro / Pembuka <span class="text-muted fw-normal">(Opsional, nada ding-dong awal)</span>
                            </label>
                            <div class="input-group input-group-sm">
                                <select class="form-select" name="audio_intro" id="schAudioIntro">
                                    <option value="">-- (Tidak Ada Intro / Langsung Utama) --</option>
                                    <?php if (!empty($audio_variables)): ?>
                                        <optgroup label="⭐ Variabel Audio Dinamis">
                                            <?php foreach ($audio_variables as $v): ?>
                                                <option value="VAR:<?= htmlspecialchars($v['var_name']) ?>">VAR:<?= htmlspecialchars($v['var_name']) ?> (<?= htmlspecialchars($v['audio_file']) ?>)</option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endif; ?>
                                    <optgroup label="📁 File Audio Fisik">
                                        <?php foreach ($audio_files as $audio): ?>
                                            <option value="<?= htmlspecialchars($audio) ?>"><?= htmlspecialchars($audio) ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                </select>
                                <button type="button" class="btn btn-outline-secondary" onclick="previewSelectedAudio('schAudioIntro')">
                                    <i class="bi bi-play-circle"></i> Tes Dengar
                                </button>
                            </div>
                        </div>

                        <!-- 2. Audio Utama -->
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label small fw-semibold mb-0 text-primary">
                                    2. Audio Utama <span class="badge bg-primary text-uppercase">Wajib</span>
                                </label>
                                <!-- Switcher Mode Audio Utama: Pilih File vs Ketik Teks (TTS) vs Upload -->
                                <div class="btn-group btn-group-sm" role="group">
                                    <input type="radio" class="btn-check" name="audio_source_type" id="src_file" value="file" checked onchange="toggleAudioSource('file')">
                                    <label class="btn btn-outline-secondary py-0 px-2" style="font-size: 0.75rem;" for="src_file">
                                        <i class="bi bi-file-earmark-music me-1"></i>Pilih File / Variabel
                                    </label>

                                    <input type="radio" class="btn-check" name="audio_source_type" id="src_tts" value="tts" onchange="toggleAudioSource('tts')">
                                    <label class="btn btn-outline-primary py-0 px-2" style="font-size: 0.75rem;" for="src_tts">
                                        <i class="bi bi-megaphone me-1"></i>Ketik Teks (TTS)
                                    </label>

                                    <input type="radio" class="btn-check" name="audio_source_type" id="src_upload" value="upload" onchange="toggleAudioSource('upload')">
                                    <label class="btn btn-outline-success py-0 px-2" style="font-size: 0.75rem;" for="src_upload">
                                        <i class="bi bi-upload me-1"></i>Upload
                                    </label>
                                </div>
                            </div>

                            <!-- Pilihan 1: Dropdown File Audio Biasa & Variabel -->
                            <div id="blockAudioFileSelect">
                                <div class="input-group input-group-sm">
                                    <select class="form-select border-primary" name="audio_file" id="schAudio" required>
                                        <?php if (!empty($audio_variables)): ?>
                                            <optgroup label="⭐ Variabel Audio Dinamis">
                                                <?php 
                                                    // Prioritaskan VAR:NOTIF di posisi paling atas
                                                    usort($audio_variables, function($a, $b) {
                                                        if (strtoupper($a['var_name']) === 'NOTIF') return -1;
                                                        if (strtoupper($b['var_name']) === 'NOTIF') return 1;
                                                        return strcmp($a['var_name'], $b['var_name']);
                                                    });
                                                ?>
                                                <?php foreach ($audio_variables as $v): ?>
                                                    <option value="VAR:<?= htmlspecialchars($v['var_name']) ?>" <?= strtoupper($v['var_name']) === 'NOTIF' ? 'selected' : '' ?>>
                                                        VAR:<?= htmlspecialchars($v['var_name']) ?> (<?= htmlspecialchars($v['audio_file']) ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endif; ?>
                                        <optgroup label="📁 File Audio Fisik">
                                            <?php foreach ($audio_files as $audio): ?>
                                                <option value="<?= htmlspecialchars($audio) ?>"><?= htmlspecialchars($audio) ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    </select>
                                    <button type="button" class="btn btn-primary" onclick="previewSelectedAudio('schAudio')">
                                        <i class="bi bi-play-circle"></i> Tes Dengar
                                    </button>
                                </div>
                                <div class="form-text small" style="font-size: 0.72rem;">
                                    *Pilih <strong>VAR:...</strong> agar jika besok Anda ingin ganti mp3, cukup ganti isi variabelnya saja tanpa mengubah jadwal alarm satu per satu.
                                </div>
                            </div>

                            <!-- Pilihan 2: Generator Text to Speech (TTS) -->
                            <div id="blockAudioTTS" class="d-none border rounded p-2 bg-white mt-2">
                                <div class="mb-2">
                                    <label class="form-label small fw-semibold mb-1">Pilihan Mesin TTS (Text to Speech):</label>
                                    <select class="form-select form-select-sm" id="ttsEngine" onchange="onTTSEngineChange()">
                                        <option value="google_online" selected>1. Google TTS (Online - Sangat Alami & Fasih Indonesia)</option>
                                        <option value="offline_stb">2. Offline STB (eSpeak-NG / Piper - 100% Tanpa Internet)</option>
                                        <option value="browser_speech">3. Browser Suara HP / Web Speech (Rekam Suara HP)</option>
                                    </select>
                                    <span class="text-muted d-block mt-1" id="ttsEngineHelp" style="font-size: 0.7rem;">
                                        *Membutuhkan internet saat generate file. Saat jadwal bel berbunyi nanti tetap 100% offline.
                                    </span>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold mb-1">Teks Ucapan / Kalimat Bel:</label>
                                    <textarea class="form-control form-control-sm" id="ttsText" rows="2" placeholder="Contoh: Perhatian, waktu istirahat pertama telah selesai. Silakan kembali ke kelas."></textarea>
                                </div>

                                <div class="d-flex align-items-center gap-2">
                                    <button type="button" class="btn btn-sm btn-primary w-100" id="btnGenerateTTS" onclick="generateTTSAudio()">
                                        <i class="bi bi-magic me-1"></i> <span id="btnTTSText">Buat File Suara & Tes Dengar</span>
                                    </button>
                                </div>

                                <div class="mt-2 small d-none" id="ttsSuccessAlert">
                                    <div class="alert alert-success py-1 px-2 mb-0 d-flex justify-content-between align-items-center">
                                        <div>
                                            <i class="bi bi-check-circle-fill me-1"></i>
                                            <span id="ttsGeneratedFilename">file.mp3</span>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-link text-decoration-none py-0" onclick="previewCurrentTTS()">
                                            <i class="bi bi-play-fill"></i> Dengar Ulang
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Pilihan 3: Upload File Audio Langsung -->
                            <div id="blockAudioUpload" class="d-none border rounded p-2 bg-white mt-2">
                                <div class="mb-2">
                                    <label class="form-label small fw-semibold mb-1">Pilih File Audio dari Komputer / HP:</label>
                                    <input type="file" class="form-control form-control-sm" id="inpUploadAudioMain" accept=".mp3,.wav,.ogg">
                                    <span class="text-muted d-block mt-1" style="font-size: 0.7rem;">
                                        *Format yang didukung: <strong>.mp3, .wav, .ogg</strong>. File otomatis tersimpan ke daftar audio dan terpilih sebagai audio utama.
                                    </span>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <button type="button" class="btn btn-sm btn-success w-100" id="btnDoUploadAudio" onclick="uploadMainAudioFile()">
                                        <i class="bi bi-cloud-arrow-up me-1"></i> <span id="btnDoUploadText">Upload & Gunakan Sebagai Audio Utama</span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- 3. Audio Outro -->
                        <div class="mb-0">
                            <label class="form-label small fw-semibold mb-1 text-dark">
                                3. Audio Outro / Penutup <span class="text-muted fw-normal">(Opsional, nada penutup setelah audio utama)</span>
                            </label>
                            <div class="input-group input-group-sm">
                                <select class="form-select" name="audio_outro" id="schAudioOutro">
                                    <option value="">-- (Tidak Ada Outro) --</option>
                                    <?php if (!empty($audio_variables)): ?>
                                        <optgroup label="⭐ Variabel Audio Dinamis">
                                            <?php foreach ($audio_variables as $v): ?>
                                                <option value="VAR:<?= htmlspecialchars($v['var_name']) ?>">VAR:<?= htmlspecialchars($v['var_name']) ?> (<?= htmlspecialchars($v['audio_file']) ?>)</option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endif; ?>
                                    <optgroup label="📁 File Audio Fisik">
                                        <?php foreach ($audio_files as $audio): ?>
                                            <option value="<?= htmlspecialchars($audio) ?>"><?= htmlspecialchars($audio) ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                </select>
                                <button type="button" class="btn btn-outline-secondary" onclick="previewSelectedAudio('schAudioOutro')">
                                    <i class="bi bi-play-circle"></i> Tes Dengar
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Hari Aktif -->
                    <div class="mb-2">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label small fw-semibold mb-0">Hari Aktif</label>
                            <div class="btn-group btn-group-sm">
                                <button type="button" class="btn btn-link text-decoration-none p-0 pe-2 small" onclick="setDaysPreset('workdays')">Sen-Jum</button>
                                <button type="button" class="btn btn-link text-decoration-none p-0 small" onclick="setDaysPreset('all')">Semua Hari</button>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap gap-2 pt-1">
                            <?php foreach ($days_map as $num => $label): ?>
                                <div class="form-check form-check-inline m-0">
                                    <input class="form-check-input day-check" type="checkbox" name="days[]" value="<?= $num ?>" id="day_<?= $num ?>" checked>
                                    <label class="form-check-label small" for="day_<?= $num ?>"><?= $label ?></label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary" id="btnSaveSchedule">Simpan Jadwal</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Kelola Kategori Alarm / Jadwal -->
<div class="modal fade" id="categoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold">
                    <i class="bi bi-tags-fill text-primary me-1"></i> Kelola Kategori Alarm / Jadwal
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <!-- Form Tambah/Edit Kategori Cepat -->
                <form id="formCategory" onsubmit="saveCategory(event)" class="card p-3 bg-light border mb-3">
                    <input type="hidden" id="inpCatId" value="0">
                    <span class="small fw-bold text-secondary text-uppercase mb-2" id="catFormTitle">
                        <i class="bi bi-plus-circle me-1"></i> Tambah Kategori Baru
                    </span>
                    <div class="row g-2 align-items-end">
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Nama Kategori</label>
                            <input type="text" class="form-control form-control-sm" id="inpCatName" placeholder="Contoh: Ramadhan / Istirahat Khusus" required>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label small fw-semibold mb-1">Kode Slug (Opsional)</label>
                            <input type="text" class="form-control form-control-sm font-monospace" id="inpCatSlug" placeholder="otomatis jika kosong">
                        </div>
                        <div class="col-12 d-flex justify-content-end gap-1 mt-2">
                            <button type="button" class="btn btn-light btn-sm border d-none" id="btnCancelEditCat" onclick="resetCategoryForm()">Batal</button>
                            <button type="submit" class="btn btn-primary btn-sm" id="btnSubmitCat">
                                <i class="bi bi-check-lg me-1"></i> Simpan Kategori
                            </button>
                        </div>
                    </div>
                </form>

                <!-- Daftar Kategori -->
                <span class="small fw-bold text-secondary text-uppercase d-block mb-2">
                    <i class="bi bi-list-ul me-1"></i> Daftar Kategori Terdaftar
                </span>
                <div class="list-group list-group-flush border rounded small" id="categoryListContainer">
                    <!-- Dimuat via JavaScript / get_categories -->
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Export Jadwal -->
<div class="modal fade" id="exportScheduleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold">
                    <i class="bi bi-download text-primary me-1"></i> Export Jadwal Bel
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">
                    Unduh cadangan data seluruh jadwal bel, master kategori, dan variabel audio. Anda dapat memilih untuk mengikutsertakan file fisik audio (.mp3 / .wav) atau hanya data jadwal saja.
                </p>

                <div class="card p-3 bg-light border mb-3">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="export_type" id="exp_json" value="0" checked>
                        <label class="form-check-label fw-semibold small" for="exp_json">
                            Hanya Data Jadwal (File .JSON)
                        </label>
                        <span class="text-muted d-block small" style="font-size: 0.72rem;">
                            Ukuran sangat kecil (beberapa KB). Cocok jika file audio di STB penerima sudah lengkap.
                        </span>
                    </div>
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="radio" name="export_type" id="exp_zip" value="1">
                        <label class="form-check-label fw-semibold small text-primary" for="exp_zip">
                            Lengkap dengan File Audio (File .ZIP)
                        </label>
                        <span class="text-muted d-block small" style="font-size: 0.72rem;">
                            Paket arsip ZIP berisi file <code>schedules.json</code> beserta seluruh file MP3/WAV/OGG yang digunakan jadwal bel ini.
                        </span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-primary" onclick="executeExportSchedules()">
                    <i class="bi bi-download me-1"></i> Mulai Download Export
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Import Jadwal -->
<div class="modal fade" id="importScheduleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold">
                    <i class="bi bi-upload text-primary me-1"></i> Import Jadwal Bel
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="formImportSchedule" onsubmit="executeImportSchedules(event)">
                <div class="modal-body">
                    <p class="small text-muted mb-3">
                        Pilih file backup jadwal berformat <strong>.json</strong> (hanya data) atau <strong>.zip</strong> (lengkap dengan file audio).
                    </p>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Pilih File Backup (.json / .zip)</label>
                        <input type="file" class="form-control" id="inpImportFile" accept=".json,.zip" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold d-block mb-1">Metode Import:</label>
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="radio" name="import_mode" id="mode_merge" value="merge" checked>
                            <label class="form-check-label small fw-semibold" for="mode_merge">
                                Gabungkan dengan Jadwal yang Ada (Rekomendasi)
                            </label>
                            <span class="text-muted d-block small" style="font-size: 0.72rem;">
                                Menambahkan jadwal dari file backup tanpa menghapus jadwal yang sudah ada sekarang.
                            </span>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="import_mode" id="mode_replace" value="replace">
                            <label class="form-check-label small fw-semibold text-danger" for="mode_replace">
                                Timpa Semua (Hapus Seluruh Jadwal Lama)
                            </label>
                            <span class="text-muted d-block small" style="font-size: 0.72rem;">
                                Seluruh jadwal lama akan dihapus dan digantikan murni oleh jadwal dari file backup ini.
                            </span>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary" id="btnSubmitImport">
                        <i class="bi bi-upload me-1"></i> <span id="btnSubmitImportText">Mulai Import</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Data Jadwal Sholat Hari Ini untuk kalkulasi realtime preview di formulir
const TODAY_PRAYERS = <?= json_encode($today_prayers) ?>;

/**
 * Sinkronisasi jam dan menit dropdown ke hidden input schTime (format HH:MM)
 */
function syncStaticTime() {
    const h = document.getElementById('schHour').value || '07';
    const m = document.getElementById('schMinute').value || '00';
    document.getElementById('schTime').value = `${h}:${m}`;
}

/**
 * Mengatur nilai jam dan menit pada dropdown 24 jam berdasarkan string "HH:MM"
 *
 * @param {string} timeStr String format "HH:MM"
 */
function setStaticTimeValue(timeStr) {
    let h = '07';
    let m = '00';
    if (timeStr && timeStr.includes(':')) {
        const parts = timeStr.split(':');
        h = parts[0].padStart(2, '0');
        m = (parts[1] || '00').padStart(2, '0');
    }
    const selH = document.getElementById('schHour');
    const selM = document.getElementById('schMinute');
    if (selH) selH.value = h;
    if (selM) selM.value = m;
    syncStaticTime();
}

/**
 * Mengganti tampilan antara pilihan file audio vs pembuat TTS vs upload file
 *
 * @param {string} mode 'file', 'tts', atau 'upload'
 */
function toggleAudioSource(mode) {
    document.getElementById('src_file').checked = (mode === 'file');
    document.getElementById('src_tts').checked = (mode === 'tts');
    document.getElementById('src_upload').checked = (mode === 'upload');

    const blockFile = document.getElementById('blockAudioFileSelect');
    const blockTTS = document.getElementById('blockAudioTTS');
    const blockUpload = document.getElementById('blockAudioUpload');

    if (mode === 'tts') {
        blockFile.classList.add('d-none');
        blockTTS.classList.remove('d-none');
        blockUpload.classList.add('d-none');
    } else if (mode === 'upload') {
        blockFile.classList.add('d-none');
        blockTTS.classList.add('d-none');
        blockUpload.classList.remove('d-none');
    } else {
        blockFile.classList.remove('d-none');
        blockTTS.classList.add('d-none');
        blockUpload.classList.add('d-none');
    }
}

/**
 * Mengunggah file audio langsung dari modal jadwal
 */
function uploadMainAudioFile() {
    const fileInp = document.getElementById('inpUploadAudioMain');
    if (!fileInp || !fileInp.files || fileInp.files.length === 0) {
        showToast('Pilih file audio (.mp3, .wav, .ogg) terlebih dahulu', false);
        return;
    }

    const file = fileInp.files[0];
    const formData = new FormData();
    formData.append('action', 'upload_audio_file');
    formData.append('audio_file', file);

    const btn = document.getElementById('btnDoUploadAudio');
    const btnText = document.getElementById('btnDoUploadText');
    btn.disabled = true;
    btnText.textContent = 'Sedang mengunggah...';

    fetch('api/schedule_action.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (data.success && data.filename) {
            // Masukkan file baru ke select Audio Utama
            const schAudio = document.getElementById('schAudio');
            let optionExists = false;
            for (let i = 0; i < schAudio.options.length; i++) {
                if (schAudio.options[i].value === data.filename) {
                    schAudio.selectedIndex = i;
                    optionExists = true;
                    break;
                }
            }
            if (!optionExists) {
                const opt = new Option(data.filename, data.filename, true, true);
                schAudio.add(opt, 0);
                schAudio.selectedIndex = 0;
            }

            // Kembalikan mode ke 'file' dan reset file input
            toggleAudioSource('file');
            fileInp.value = '';

            previewSelectedAudio('schAudio');
            showToast('File audio berhasil diunggah & dipilih: ' + data.filename, true);
        } else {
            showToast(data.message || 'Gagal mengunggah file audio', false);
        }
    })
    .catch(err => {
        showToast('Terjadi kesalahan saat upload: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
        btnText.textContent = 'Upload & Gunakan Sebagai Audio Utama';
    });
}

/**
 * Memperbarui keterangan petunjuk saat mesin TTS diganti
 */
function onTTSEngineChange() {
    const engine = document.getElementById('ttsEngine').value;
    const help = document.getElementById('ttsEngineHelp');
    if (engine === 'google_online') {
        help.textContent = '*Membutuhkan internet saat generate file. Suara sangat natural & fasih Bahasa Indonesia.';
    } else if (engine === 'offline_stb') {
        help.textContent = '*100% offline langsung di sistem STB Linux (eSpeak-NG/Piper). Sedikit robotik namun tidak butuh internet sama sekali.';
    } else if (engine === 'browser_speech') {
        help.textContent = '*Menggunakan engine Text-to-Speech bawaan browser/HP Anda lalu mengunggahnya ke STB.';
    }
}

/**
 * Membuat file audio TTS melalui backend atau browser Web Speech
 */
function generateTTSAudio() {
    const engine = document.getElementById('ttsEngine').value;
    const text = document.getElementById('ttsText').value.trim();

    if (!text) {
        showToast('Ketikkan teks ucapan terlebih dahulu', false);
        document.getElementById('ttsText').focus();
        return;
    }

    const btn = document.getElementById('btnGenerateTTS');
    const btnText = document.getElementById('btnTTSText');
    btn.disabled = true;
    btnText.textContent = 'Sedang membuat suara...';

    if (engine === 'browser_speech') {
        // Opsi 3: Menggunakan Web Speech API Browser untuk preview langsung & kirim TTS Google sebagai fallback file
        if ('speechSynthesis' in window) {
            const utter = new SpeechSynthesisUtterance(text);
            utter.lang = 'id-ID';
            window.speechSynthesis.cancel();
            window.speechSynthesis.speak(utter);
            showToast('Memutar suara dari Web Speech HP Anda', true);
        }
        // Tetap generate file audio server agar tersimpan di STB
        fetch('api/schedule_action.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                action: 'generate_tts',
                engine: 'google_online',
                text: text,
                lang: 'id'
            })
        })
        .then(res => res.json())
        .then(data => {
            handleTTSResponse(data);
        })
        .catch(err => {
            showToast('Gagal memproses audio di STB: ' + err, false);
        })
        .finally(() => {
            btn.disabled = false;
            btnText.textContent = 'Buat File Suara & Tes Dengar';
        });
        return;
    }

    // Opsi 1 (Google Online) & Opsi 2 (Offline STB)
    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'generate_tts',
            engine: engine,
            text: text,
            lang: 'id'
        })
    })
    .then(res => res.json())
    .then(data => {
        handleTTSResponse(data);
    })
    .catch(err => {
        showToast('Gagal memproses TTS: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
        btnText.textContent = 'Buat File Suara & Tes Dengar';
    });
}

/**
 * Menangani respon hasil generate file TTS
 *
 * @param {Object} data Respon JSON dari backend
 */
function handleTTSResponse(data) {
    if (data.success && data.filename) {
        // Masukkan file baru ke dalam select audio utama jika belum ada
        const schAudio = document.getElementById('schAudio');
        let optionExists = false;
        for (let i = 0; i < schAudio.options.length; i++) {
            if (schAudio.options[i].value === data.filename) {
                schAudio.selectedIndex = i;
                optionExists = true;
                break;
            }
        }
        if (!optionExists) {
            const opt = new Option(data.filename, data.filename, true, true);
            schAudio.add(opt, 0);
            schAudio.selectedIndex = 0;
        }

        // Tampilkan notifikasi & putar audio preview di HP
        const alertEl = document.getElementById('ttsSuccessAlert');
        const fileLabel = document.getElementById('ttsGeneratedFilename');
        if (alertEl) alertEl.classList.remove('d-none');
        if (fileLabel) fileLabel.textContent = data.filename;

        previewSelectedAudio('schAudio');
        showToast('File suara berhasil dibuat: ' + data.filename, true);
    } else {
        showToast(data.message || 'Gagal membuat file suara', false);
    }
}

/**
 * Memutar ulang preview file audio TTS yang baru di-generate
 */
function previewCurrentTTS() {
    previewSelectedAudio('schAudio');
}

/**
 * Berpindah tampilan antara input Jam Statis vs Waktu Sholat
 *
 * @param {string} type 'static' atau 'prayer'
 */
function toggleTimeType(type) {
    const isPrayer = type === 'prayer';
    document.getElementById('type_static').checked = !isPrayer;
    document.getElementById('type_prayer').checked = isPrayer;

    const blockStatic = document.getElementById('blockStaticTime');
    const blockPrayer = document.getElementById('blockPrayerTime');
    const schTime = document.getElementById('schTime');

    if (isPrayer) {
        blockStatic.classList.add('d-none');
        blockPrayer.classList.remove('d-none');
        schTime.removeAttribute('required');
        // Samakan kategori dari dropdown statis ke sholat
        document.getElementById('schCategoryPrayer').value = document.getElementById('schCategory').value;
        recalculatePrayerPreview();
    } else {
        blockStatic.classList.remove('d-none');
        blockPrayer.classList.add('d-none');
        schTime.setAttribute('required', 'required');
        // Samakan kategori dari dropdown sholat ke statis
        document.getElementById('schCategory').value = document.getElementById('schCategoryPrayer').value;
    }
}

/**
 * Menghitung dan memperbarui preview teks & jam sholat secara interaktif
 */
function recalculatePrayerPreview() {
    const prayerSelect = document.getElementById('schPrayerName');
    const prayerName = prayerSelect ? prayerSelect.value : 'dzuhur';
    const prayerLabel = prayerSelect ? prayerSelect.options[prayerSelect.selectedIndex].text : 'Dzuhur';
    const offsetInp = document.getElementById('schPrayerOffset');
    const offset = parseInt(offsetInp ? offsetInp.value : 0) || 0;

    const baseTime = TODAY_PRAYERS[prayerName] || '12:00';
    const [h, m] = baseTime.split(':').map(Number);
    let totalMinutes = (h * 60) + m + offset;
    totalMinutes = ((totalMinutes % 1440) + 1440) % 1440;

    const resH = String(Math.floor(totalMinutes / 60)).padStart(2, '0');
    const resM = String(totalMinutes % 60).padStart(2, '0');
    const calcTime = `${resH}:${resM}`;

    // Update elemen UI
    const calcElem = document.getElementById('prayerPreviewCalculatedTime');
    const textElem = document.getElementById('prayerPreviewText');
    if (calcElem) calcElem.textContent = calcTime;

    if (textElem) {
        if (offset === 0) {
            textElem.textContent = `Tepat saat waktu ${prayerLabel} (${baseTime})`;
        } else if (offset < 0) {
            textElem.textContent = `${Math.abs(offset)} menit SEBELUM waktu ${prayerLabel} (${baseTime})`;
        } else {
            textElem.textContent = `${offset} menit SETELAH waktu ${prayerLabel} (${baseTime})`;
        }
    }

    // Isi nilai jam cadangan
    document.getElementById('schTime').value = calcTime;
}

/**
 * Menyetel cepat preset offset menit
 *
 * @param {number} offset Nilai offset menit (misal: -5, 0, +5)
 */
function setOffsetPreset(offset) {
    const offsetInp = document.getElementById('schPrayerOffset');
    if (offsetInp) {
        offsetInp.value = offset;
        recalculatePrayerPreview();
    }
}

/**
 * Mendapatkan instance bootstrap modal secara aman
 *
 * @returns {bootstrap.Modal}
 */
function getScheduleModal() {
    const modalEl = document.getElementById('scheduleModal');
    return bootstrap.Modal.getOrCreateInstance(modalEl);
}

/**
 * Membuka modal tambah jadwal baru
 */
function openScheduleModal() {
    document.getElementById('modalTitle').textContent = 'Tambah Jadwal Bel';
    document.getElementById('schId').value = '0';
    document.getElementById('schName').value = '';
    document.getElementById('schTime').value = '';
    document.getElementById('schCategory').value = 'reguler';
    document.getElementById('schCategoryPrayer').value = 'reguler';
    document.getElementById('schAudioIntro').value = 'chime-pendek.wav';
    document.getElementById('schAudioOutro').value = '';

    // Default tipe waktu statis & mode audio file
    setStaticTimeValue('07:00');
    toggleTimeType('static');
    toggleAudioSource('file');
    document.getElementById('ttsText').value = '';
    const alertEl = document.getElementById('ttsSuccessAlert');
    if (alertEl) alertEl.classList.add('d-none');
    document.getElementById('schPrayerName').value = 'dzuhur';
    document.getElementById('schPrayerOffset').value = '0';

    const schAudio = document.getElementById('schAudio');
    if (schAudio) {
        // Cari option VAR:NOTIF
        let foundNotif = false;
        for (let i = 0; i < schAudio.options.length; i++) {
            if (schAudio.options[i].value === 'VAR:NOTIF') {
                schAudio.selectedIndex = i;
                foundNotif = true;
                break;
            }
        }
        if (!foundNotif && schAudio.options.length > 0) {
            schAudio.selectedIndex = 0;
        }
    }

    setDaysPreset('workdays');
    getScheduleModal().show();
}

/**
 * Membuka modal edit jadwal menggunakan data yang tersimpan di tombol
 *
 * @param {HTMLElement} btn Tombol edit yang diklik
 */
function openEditScheduleModal(btn) {
    try {
        const raw = btn.getAttribute('data-schedule');
        const s = JSON.parse(raw);

        document.getElementById('modalTitle').textContent = 'Edit Jadwal Bel';
        document.getElementById('schId').value = s.id;
        document.getElementById('schName').value = s.name;
        document.getElementById('schTime').value = s.time;
        setStaticTimeValue(s.time);
        document.getElementById('schCategory').value = s.category;
        document.getElementById('schCategoryPrayer').value = s.category;
        document.getElementById('schAudioIntro').value = s.audio_intro || '';
        document.getElementById('schAudio').value = s.audio_file || '';
        document.getElementById('schAudioOutro').value = s.audio_outro || '';

        toggleAudioSource('file');
        const alertEl = document.getElementById('ttsSuccessAlert');
        if (alertEl) alertEl.classList.add('d-none');

        // Deteksi tipe waktu (prayer vs static)
        const timeType = s.time_type || 'static';
        if (timeType === 'prayer') {
            document.getElementById('schPrayerName').value = s.prayer_name || 'dzuhur';
            document.getElementById('schPrayerOffset').value = s.prayer_offset || 0;
            toggleTimeType('prayer');
            recalculatePrayerPreview();
        } else {
            toggleTimeType('static');
        }

        const days = (s.days || '').split(',');
        document.querySelectorAll('.day-check').forEach(chk => {
            chk.checked = days.includes(chk.value) || days.includes('all');
        });

        getScheduleModal().show();
    } catch (e) {
        console.error('Gagal membuka modal edit:', e);
        showToast('Gagal memuat data jadwal: ' + e.message, false);
    }
}

/**
 * Memutar file audio pilihan untuk didengarkan pengguna di browser/HP
 *
 * @param {string} selectId ID elemen select
 */
function previewSelectedAudio(selectId) {
    const select = document.getElementById(selectId);
    let filename = select ? select.value : '';
    if (!filename) {
        showToast('Pilih file audio terlebih dahulu', false);
        return;
    }

    // Jika yang dipilih adalah variabel VAR:NOTIF, ambil file fisik yang ada di teks option
    if (filename.startsWith('VAR:')) {
        const selectedOpt = select.options[select.selectedIndex];
        const match = selectedOpt ? selectedOpt.textContent.match(/\((.*?)\)/) : null;
        if (match && match[1]) {
            filename = match[1];
        }
    }

    const player = document.getElementById('browserAudioPreview');
    player.src = 'uploads/audio/' + encodeURIComponent(filename);
    player.play().catch(err => {
        showToast('Tidak dapat memutar preview di browser: ' + err, false);
    });
}

/**
 * Menyetel preset pilihan hari (hari kerja atau semua hari)
 *
 * @param {string} preset 'workdays' atau 'all'
 */
function setDaysPreset(preset) {
    document.querySelectorAll('.day-check').forEach(chk => {
        if (preset === 'workdays') {
            chk.checked = [1, 2, 3, 4, 5].includes(parseInt(chk.value));
        } else if (preset === 'all') {
            chk.checked = true;
        }
    });
}

/**
 * Menyimpan data jadwal ke backend via AJAX
 *
 * @param {Event} e Form submit event
 */
function saveSchedule(e) {
    e.preventDefault();
    const form = document.getElementById('formSchedule');
    const formData = new FormData(form);
    formData.append('action', 'save');

    // Sinkronisasi kategori tergantung blok yang aktif
    const isPrayer = document.getElementById('type_prayer').checked;
    if (isPrayer) {
        formData.set('category', document.getElementById('schCategoryPrayer').value);
    }

    const btn = document.getElementById('btnSaveSchedule');
    btn.disabled = true;

    fetch('api/schedule_action.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            getScheduleModal().hide();
            setTimeout(() => location.reload(), 800);
        }
    })
    .catch(err => {
        showToast('Gagal menyimpan jadwal: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
    });
}

/**
 * Menguji dan memutar seluruh rangkaian bel (Intro -> Utama -> Outro) pada speaker STB
 *
 * @param {number} id ID jadwal
 */
function testSchedule(id) {
    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'test_schedule',
            id: id
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
    })
    .catch(err => {
        showToast('Gagal memicu tes bel', false);
    });
}

/**
 * Mengubah status aktif/nonaktif jadwal secara instan
 *
 * @param {number} id ID jadwal
 */
function toggleSchedule(id) {
    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'toggle_status',
            id: id
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
    })
    .catch(err => {
        showToast('Gagal mengubah status', false);
    });
}

/**
 * Menghapus jadwal bel
 *
 * @param {number} id ID jadwal
 */
function deleteSchedule(id) {
    if (!confirm('Yakin ingin menghapus jadwal ini?')) return;

    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'delete',
            id: id
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            const row = document.getElementById('schedule-row-' + id);
            if (row) row.remove();
        }
    });
}

let currentScheduleCategories = [];

/**
 * Membuka modal kelola kategori dan memuat datanya
 */
function openCategoryModal() {
    resetCategoryForm();
    loadCategories();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('categoryModal')).show();
}

/**
 * Memuat daftar kategori dari backend
 */
function loadCategories() {
    const container = document.getElementById('categoryListContainer');
    container.innerHTML = '<div class="p-3 text-center text-muted"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Memuat kategori...</div>';

    fetch('api/schedule_action.php?action=get_categories')
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            container.innerHTML = `<div class="p-3 text-center text-danger">${data.message}</div>`;
            return;
        }

        const cats = data.categories || [];
        currentScheduleCategories = cats;

        if (cats.length === 0) {
            container.innerHTML = '<div class="p-3 text-center text-muted">Belum ada kategori.</div>';
            return;
        }

        let html = '';
        cats.forEach(c => {
            const isSystem = parseInt(c.is_system) === 1;
            const systemBadge = isSystem ? '<span class="badge bg-light text-muted border ms-1" style="font-size:0.65rem;">Sistem</span>' : '';
            const actionBtns = isSystem ? 
                `<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" onclick="editCategory(${c.id})" title="Ubah Nama">
                    <i class="bi bi-pencil"></i>
                </button>` :
                `<div class="btn-group btn-group-sm">
                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" onclick="editCategory(${c.id})" title="Edit">
                        <i class="bi bi-pencil"></i>
                    </button>
                    <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" onclick="deleteCategory(${c.id})" title="Hapus">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>`;

            html += `<div class="list-group-item d-flex justify-content-between align-items-center py-2 px-3">
                <div>
                    <span class="fw-semibold text-dark">${escapeHtml(c.name)}</span>
                    ${systemBadge}
                    <span class="d-block text-muted font-monospace" style="font-size: 0.7rem;">Kode: ${escapeHtml(c.slug)}</span>
                </div>
                ${actionBtns}
            </div>`;
        });
        container.innerHTML = html;
    })
    .catch(err => {
        container.innerHTML = `<div class="p-3 text-center text-danger">Koneksi terputus: ${err}</div>`;
    });
}

/**
 * Mereset form input kategori ke mode tambah
 */
function resetCategoryForm() {
    document.getElementById('inpCatId').value = '0';
    document.getElementById('inpCatName').value = '';
    const slugInp = document.getElementById('inpCatSlug');
    slugInp.value = '';
    slugInp.disabled = false;
    document.getElementById('catFormTitle').innerHTML = '<i class="bi bi-plus-circle me-1"></i> Tambah Kategori Baru';
    document.getElementById('btnSubmitCat').innerHTML = '<i class="bi bi-check-lg me-1"></i> Simpan Kategori';
    document.getElementById('btnCancelEditCat').classList.add('d-none');
}

/**
 * Mengisi form dengan data kategori yang ingin diedit
 */
function editCategory(id) {
    const c = currentScheduleCategories.find(item => item.id == id);
    if (!c) return;

    document.getElementById('inpCatId').value = c.id;
    document.getElementById('inpCatName').value = c.name;
    const slugInp = document.getElementById('inpCatSlug');
    slugInp.value = c.slug;
    // Jika kategori sistem, jangan ubah slug-nya agar tidak merusak relasi
    slugInp.disabled = (parseInt(c.is_system) === 1);
    document.getElementById('catFormTitle').innerHTML = '<i class="bi bi-pencil me-1"></i> Edit Kategori';
    document.getElementById('btnSubmitCat').innerHTML = '<i class="bi bi-check-lg me-1"></i> Perbarui';
    document.getElementById('btnCancelEditCat').classList.remove('d-none');
    document.getElementById('inpCatName').focus();
}

/**
 * Menyimpan kategori baru atau update nama
 */
function saveCategory(e) {
    e.preventDefault();
    const id = document.getElementById('inpCatId').value;
    const name = document.getElementById('inpCatName').value.trim();
    const slug = document.getElementById('inpCatSlug').value.trim();
    const btn = document.getElementById('btnSubmitCat');
    btn.disabled = true;

    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'save_category',
            category_id: id,
            name: name,
            slug: slug
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            resetCategoryForm();
            loadCategories();
            // Reload halaman setelah modal ditutup agar filter dan dropdown ikut terupdate
            setTimeout(() => location.reload(), 1000);
        }
    })
    .catch(err => {
        showToast('Gagal menyimpan kategori: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
    });
}

/**
 * Menghapus kategori
 */
function deleteCategory(id) {
    const c = currentScheduleCategories.find(item => item.id == id);
    const name = c ? c.name : 'ini';

    if (!confirm(`Hapus kategori "${name}"? Jadwal yang menggunakan kategori ini akan otomatis dialihkan ke kategori "Reguler".`)) {
        return;
    }

    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'delete_category',
            category_id: id
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            loadCategories();
            setTimeout(() => location.reload(), 1000);
        }
    })
    .catch(err => {
        showToast('Gagal menghapus kategori: ' + err, false);
    });
}

/**
 * Membuka modal export jadwal
 */
function openExportModal() {
    const modalEl = document.getElementById('exportScheduleModal');
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}

/**
 * Menjalankan proses download file export
 */
function executeExportSchedules() {
    const isZip = document.getElementById('exp_zip').checked;
    const url = 'api/schedule_action.php?action=export_schedules&with_audio=' + (isZip ? '1' : '0');
    window.location.href = url;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('exportScheduleModal')).hide();
    showToast(isZip ? 'Mempersiapkan download file ZIP (dengan audio)...' : 'Mendownload file JSON jadwal...', true);
}

/**
 * Membuka modal import jadwal
 */
function openImportModal() {
    document.getElementById('inpImportFile').value = '';
    document.getElementById('mode_merge').checked = true;
    const modalEl = document.getElementById('importScheduleModal');
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}

/**
 * Menjalankan upload dan impor jadwal dari file JSON atau ZIP
 *
 * @param {Event} e Form submit event
 */
function executeImportSchedules(e) {
    e.preventDefault();
    const fileInp = document.getElementById('inpImportFile');
    if (!fileInp || !fileInp.files || fileInp.files.length === 0) {
        showToast('Pilih file backup .json atau .zip terlebih dahulu', false);
        return;
    }

    const importMode = document.getElementById('mode_replace').checked ? 'replace' : 'merge';
    if (importMode === 'replace') {
        if (!confirm('PERINGATAN: Mode "Timpa Semua" akan MENGHAPUS SEMUA jadwal lama Anda saat ini dan menggantikannya dengan jadwal dari file ini. Lanjutkan?')) {
            return;
        }
    }

    const formData = new FormData();
    formData.append('action', 'import_schedules');
    formData.append('import_file', fileInp.files[0]);
    formData.append('import_mode', importMode);

    const btn = document.getElementById('btnSubmitImport');
    const btnText = document.getElementById('btnSubmitImportText');
    btn.disabled = true;
    btnText.textContent = 'Sedang memproses import...';

    fetch('api/schedule_action.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('importScheduleModal')).hide();
            setTimeout(() => location.reload(), 1200);
        }
    })
    .catch(err => {
        showToast('Terjadi kesalahan saat import: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
        btnText.textContent = 'Mulai Import';
    });
}

/**
 * Escape karakter HTML
 */
function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
// Event listener otomatis saat modal kategori dibuka
document.addEventListener('DOMContentLoaded', function() {
    const catModalEl = document.getElementById('categoryModal');
    if (catModalEl) {
        catModalEl.addEventListener('show.bs.modal', function() {
            resetCategoryForm();
            loadCategories();
        });
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
