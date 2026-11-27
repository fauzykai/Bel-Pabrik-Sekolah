<?php
/**
 * Halaman Pengaturan JWS (Jam Waktu Sholat Audio)
 * Menyediakan konfigurasi alarm sholat fardhu, audio adzan, tahrim, iqomah, notifikasi, dan pengingat 30m.
 */

$page_title = 'Pengaturan JWS (Jam Sholat) - Bel STB';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/prayer.php';
require_once __DIR__ . '/includes/jws_helper.php';

$jws_cfg = load_jws_config();
$silence_info = get_jws_silence_admin_info();
$today_prayers = get_today_prayer_times();

$fardhuNames = [
    'subuh'   => 'Subuh',
    'dzuhur'  => 'Dzuhur',
    'ashar'   => 'Ashar',
    'maghrib' => 'Maghrib',
    'isya'    => 'Isya',
];
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h5 class="fw-bold mb-0">Pengaturan JWS (Jam Sholat)</h5>
        <span class="text-secondary small">Alarm audio otomatis: Tahrim, Adzan, Iqomah, Notifikasi, dan Pengingat Sholat</span>
    </div>
    <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 py-2 px-3">
        <i class="bi bi-moon-stars me-1"></i> Audio Only JWS
    </span>
</div>

<!-- Widget Status Jadwal Sholat Hari Ini -->
<div class="card mb-3 bg-white border-primary">
    <div class="card-header bg-primary text-white py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold small text-uppercase">
            <i class="bi bi-clock-history me-1"></i> Jadwal Sholat Hari Ini (Standar Kemenag RI)
        </span>
        <a href="settings.php#tab-prayer" class="btn btn-sm btn-light py-0 px-2 text-primary fw-semibold" style="font-size: 0.75rem;">
            <i class="bi bi-geo-alt me-1"></i> Lokasi & Koreksi
        </a>
    </div>
    <div class="card-body p-3">
        <div class="row g-2 text-center">
            <?php foreach ($fardhuNames as $pk => $pLabel): ?>
                <div class="col">
                    <div class="p-2 border rounded bg-light">
                        <span class="d-block text-secondary small text-uppercase fw-semibold" style="font-size: 0.7rem;"><?= $pLabel ?></span>
                        <span class="fs-5 fw-bold text-dark font-monospace"><?= htmlspecialchars($today_prayers[$pk] ?? '--:--') ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<form id="formJwsSettings" onsubmit="saveJwsSettings(event)" enctype="multipart/form-data">

    <!-- 01. DURASI & KONTROL PER-SHOLAT FARDHU -->
    <div class="card mb-3 bg-white">
        <div class="card-header bg-transparent py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold text-secondary small text-uppercase">
                <i class="bi bi-list-check me-1"></i> 01. Durasi & Kontrol Per-Sholat Fardhu
            </span>
        </div>
        <div class="card-body p-3">
            <p class="small text-muted mb-3">
                Atur aktif/tidaknya fitur audio untuk tiap waktu sholat serta durasi hitung mundur (menit).
            </p>

            <div class="row g-3">
                <?php foreach ($fardhuNames as $pk => $pLabel): 
                    $fCfg = $jws_cfg['fardhu'][$pk] ?? [];
                    // Default aktif jika belum diatur di database
                    $chkTahrim = isset($fCfg['enable_tahrim']) ? !empty($fCfg['enable_tahrim']) : true;
                    $chkAdzan = isset($fCfg['enable_adzan']) ? !empty($fCfg['enable_adzan']) : true;
                    $chkNotif = isset($fCfg['enable_notifikasi']) ? !empty($fCfg['enable_notifikasi']) : true;
                    $chkP30m = isset($fCfg['enable_pengingat_30m']) ? !empty($fCfg['enable_pengingat_30m']) : true;
                    $chkIqomah = isset($fCfg['enable_iqomah']) ? !empty($fCfg['enable_iqomah']) : true;
                ?>
                    <div class="col-12">
                        <div class="p-3 border rounded bg-light">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2 pb-2 border-bottom">
                                <span class="fw-bold text-primary fs-6"><?= $pLabel ?></span>
                                <div class="d-flex flex-wrap gap-2">
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="checkbox" name="enable_tahrim_<?= $pk ?>" id="chk_tahrim_<?= $pk ?>" value="1" <?= $chkTahrim ? 'checked' : '' ?>>
                                        <label class="form-check-label small fw-semibold text-success" for="chk_tahrim_<?= $pk ?>">Tahrim</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="checkbox" name="enable_adzan_<?= $pk ?>" id="chk_adzan_<?= $pk ?>" value="1" <?= $chkAdzan ? 'checked' : '' ?>>
                                        <label class="form-check-label small fw-semibold text-info" for="chk_adzan_<?= $pk ?>">Adzan</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="checkbox" name="enable_notifikasi_<?= $pk ?>" id="chk_notif_<?= $pk ?>" value="1" <?= $chkNotif ? 'checked' : '' ?>>
                                        <label class="form-check-label small fw-semibold text-warning" for="chk_notif_<?= $pk ?>">Notif</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="checkbox" name="enable_pengingat_30m_<?= $pk ?>" id="chk_p30m_<?= $pk ?>" value="1" <?= $chkP30m ? 'checked' : '' ?>>
                                        <label class="form-check-label small fw-semibold text-danger" for="chk_p30m_<?= $pk ?>">30m</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="checkbox" name="enable_iqomah_<?= $pk ?>" id="chk_iqomah_<?= $pk ?>" value="1" <?= $chkIqomah ? 'checked' : '' ?>>
                                        <label class="form-check-label small fw-semibold text-secondary" for="chk_iqomah_<?= $pk ?>">Iqomah</label>
                                    </div>
                                </div>
                            </div>

                            <div class="row g-2">
                                <div class="col-6 col-md-3">
                                    <label class="form-label small text-muted mb-1" style="font-size: 0.72rem;">Menuju Adzan (Tahrim)</label>
                                    <div class="input-group input-group-sm">
                                        <input type="number" name="durasi_tahrim_<?= $pk ?>" class="form-control text-center" min="0" max="60" value="<?= (int)($fCfg['durasi_tahrim'] ?? 10) ?>">
                                        <span class="input-group-text">m</span>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="form-label small text-muted mb-1" style="font-size: 0.72rem;">Durasi Adzan</label>
                                    <div class="input-group input-group-sm">
                                        <input type="number" name="durasi_adzan_<?= $pk ?>" class="form-control text-center" min="1" max="15" value="<?= (int)($fCfg['durasi_adzan'] ?? 3) ?>">
                                        <span class="input-group-text">m</span>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="form-label small text-muted mb-1" style="font-size: 0.72rem;">Jeda Menuju Iqomah</label>
                                    <div class="input-group input-group-sm">
                                        <input type="number" name="durasi_iqamah_<?= $pk ?>" class="form-control text-center" min="1" max="30" value="<?= (int)($fCfg['durasi_iqamah'] ?? ($pk === 'maghrib' ? 7 : 10)) ?>">
                                        <span class="input-group-text">m</span>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="form-label small text-muted mb-1" style="font-size: 0.72rem;">Durasi Sholat (Hening)</label>
                                    <div class="input-group input-group-sm">
                                        <input type="number" name="durasi_sholat_<?= $pk ?>" class="form-control text-center" min="1" max="60" value="<?= (int)($fCfg['durasi_sholat'] ?? 12) ?>">
                                        <span class="input-group-text">m</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Senyap Sementara Override -->
            <div class="mt-3 p-3 border rounded bg-white">
                <span class="fw-semibold text-dark small d-block mb-1">
                    <i class="bi bi-volume-mute me-1 text-danger"></i> Senyap Audio Sementara
                </span>
                <div class="small text-muted mb-2" id="jwsSilenceStatus">
                    <?= htmlspecialchars($silence_info['status_text']) ?>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="toggleJwsSilence('next')">
                        <i class="bi bi-bell-slash me-1"></i> Senyapkan / Bunyikan Jadwal Terdekat
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="toggleJwsSilence('today')">
                        <i class="bi bi-calendar-x me-1"></i> Senyapkan / Bunyikan Semua Jadwal Hari Ini
                    </button>
                </div>
                <span class="form-text small mt-1 d-block">
                    Senyap berlaku untuk notifikasi, tahrim, dan adzan pada jadwal terpilih. Uji suara tetap dapat diputar.
                </span>
            </div>
        </div>
    </div>

    <!-- 02. AUDIO ADZAN -->
    <div class="card mb-3 bg-white">
        <div class="card-header bg-transparent py-2">
            <span class="fw-semibold text-secondary small text-uppercase">
                <i class="bi bi-megaphone me-1"></i> 02. Audio Adzan
            </span>
        </div>
        <div class="card-body p-3">
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" name="audio_putar_adzan" id="sw_putar_adzan" value="1" <?= !empty($jws_cfg['adzan']['putar_otomatis']) ? 'checked' : '' ?>>
                <label class="form-check-label fw-semibold" for="sw_putar_adzan">Putar Audio Otomatis Saat Masuk Waktu Adzan</label>
            </div>

            <div class="row g-2 mb-2">
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-semibold">Tipe Suara Adzan</label>
                    <select name="audio_tipe_suara" class="form-select form-select-sm" id="sel_adzan_tipe" onchange="toggleCustomInput('adzan')">
                        <option value="default" <?= ($jws_cfg['adzan']['tipe_suara'] === 'default') ? 'selected' : '' ?>>Audio Bawaan Sistem (adzan_default.mp3)</option>
                        <option value="custom" <?= ($jws_cfg['adzan']['tipe_suara'] === 'custom') ? 'selected' : '' ?>>File Audio Custom Sendiri</option>
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-semibold">Volume Adzan (0-100%)</label>
                    <div class="input-group input-group-sm">
                        <input type="number" name="audio_volume" class="form-control" min="0" max="100" value="<?= (int)($jws_cfg['adzan']['volume'] ?? 100) ?>">
                        <span class="input-group-text">%</span>
                    </div>
                </div>
            </div>

            <div id="block_custom_adzan" class="<?= ($jws_cfg['adzan']['tipe_suara'] === 'custom') ? '' : 'd-none' ?>">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Nama / Path File Audio Adzan Custom</label>
                    <input type="text" name="audio_file_custom" class="form-control form-control-sm" value="<?= htmlspecialchars($jws_cfg['adzan']['file_custom'] ?? '') ?>" placeholder="contoh: adzan_makkah.mp3">
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Upload File Adzan Baru (.mp3 / .wav)</label>
                    <input type="file" name="audio_file_upload" accept=".mp3,.wav,.ogg,.m4a" class="form-control form-control-sm">
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mt-3 pt-2 border-top">
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="playJwsBrowserPreview('adzan', this)">
                    <i class="bi bi-play-circle me-1"></i> <span>Dengar di HP/Browser</span>
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="testJwsAudio('adzan')">
                    <i class="bi bi-speaker me-1"></i> <span>Tes di Speaker STB</span>
                </button>
                <span class="small text-muted" id="statusTest_adzan">Siap</span>
            </div>
        </div>
    </div>

    <!-- 03. AUDIO TAHRIM (MENJELANG ADZAN) -->
    <div class="card mb-3 bg-white">
        <div class="card-header bg-transparent py-2">
            <span class="fw-semibold text-secondary small text-uppercase">
                <i class="bi bi-music-note-beamed me-1"></i> 03. Audio Tahrim (Menjelang Adzan)
            </span>
        </div>
        <div class="card-body p-3">
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" name="audio_putar_tahrim" id="sw_putar_tahrim" value="1" <?= !empty($jws_cfg['tahrim']['putar_otomatis']) ? 'checked' : '' ?>>
                <label class="form-check-label fw-semibold" for="sw_putar_tahrim">Putar Audio Otomatis Menjelang Adzan (Tahrim / Shalawat Tarhim)</label>
            </div>

            <div class="row g-2 mb-2">
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-semibold">Tipe Suara Tahrim</label>
                    <select name="audio_tipe_tahrim" class="form-select form-select-sm" id="sel_tahrim_tipe" onchange="toggleCustomInput('tahrim')">
                        <option value="default" <?= ($jws_cfg['tahrim']['tipe_suara'] === 'default') ? 'selected' : '' ?>>Audio Bawaan (tahrim_default.mp3)</option>
                        <option value="custom" <?= ($jws_cfg['tahrim']['tipe_suara'] === 'custom') ? 'selected' : '' ?>>File Audio Custom Sendiri</option>
                    </select>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label small fw-semibold">Durasi File Audio (Detik)</label>
                    <div class="input-group input-group-sm">
                        <input type="number" name="audio_durasi_tahrim_detik" class="form-control" min="10" max="3600" value="<?= (int)($jws_cfg['tahrim']['durasi_detik'] ?? 360) ?>">
                        <span class="input-group-text">dtk</span>
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label small fw-semibold">Volume Tahrim (0-100%)</label>
                    <div class="input-group input-group-sm">
                        <input type="number" name="audio_volume_tahrim" class="form-control" min="0" max="100" value="<?= (int)($jws_cfg['tahrim']['volume'] ?? 75) ?>">
                        <span class="input-group-text">%</span>
                    </div>
                </div>
            </div>

            <div id="block_custom_tahrim" class="<?= ($jws_cfg['tahrim']['tipe_suara'] === 'custom') ? '' : 'd-none' ?>">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Nama / Path File Tahrim Custom</label>
                    <input type="text" name="audio_tahrim_custom" class="form-control form-control-sm" value="<?= htmlspecialchars($jws_cfg['tahrim']['file_custom'] ?? '') ?>" placeholder="contoh: tahrim_custom.mp3">
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Upload File Tahrim Baru (.mp3 / .wav / .m4a)</label>
                    <input type="file" name="audio_tahrim_upload" accept=".mp3,.wav,.ogg,.m4a" class="form-control form-control-sm">
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mt-3 pt-2 border-top">
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="playJwsBrowserPreview('tahrim', this)">
                    <i class="bi bi-play-circle me-1"></i> <span>Dengar di HP/Browser</span>
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="testJwsAudio('tahrim')">
                    <i class="bi bi-speaker me-1"></i> <span>Tes di Speaker STB</span>
                </button>
                <span class="small text-muted" id="statusTest_tahrim">Siap</span>
            </div>
        </div>
    </div>

    <!-- 04. AUDIO IQOMAH -->
    <div class="card mb-3 bg-white">
        <div class="card-header bg-transparent py-2">
            <span class="fw-semibold text-secondary small text-uppercase">
                <i class="bi bi-bell me-1"></i> 04. Audio Iqomah
            </span>
        </div>
        <div class="card-body p-3">
            <div class="row g-2 mb-2">
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-semibold">Tipe Suara Iqomah</label>
                    <select name="audio_tipe_iqomah" class="form-select form-select-sm" id="sel_iqomah_tipe" onchange="toggleCustomInput('iqomah')">
                        <option value="default" <?= ($jws_cfg['iqomah']['tipe_suara'] === 'default') ? 'selected' : '' ?>>Audio Bawaan (iqomah_default.mp3)</option>
                        <option value="custom" <?= ($jws_cfg['iqomah']['tipe_suara'] === 'custom') ? 'selected' : '' ?>>File Audio Custom Sendiri</option>
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-semibold">Volume Iqomah (0-100%)</label>
                    <div class="input-group input-group-sm">
                        <input type="number" name="audio_volume_iqomah" class="form-control" min="0" max="100" value="<?= (int)($jws_cfg['iqomah']['volume'] ?? 100) ?>">
                        <span class="input-group-text">%</span>
                    </div>
                </div>
            </div>

            <div id="block_custom_iqomah" class="<?= ($jws_cfg['iqomah']['tipe_suara'] === 'custom') ? '' : 'd-none' ?>">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Nama / Path File Iqomah Custom</label>
                    <input type="text" name="audio_iqomah_custom" class="form-control form-control-sm" value="<?= htmlspecialchars($jws_cfg['iqomah']['file_custom'] ?? '') ?>" placeholder="contoh: iqomah_masjid.mp3">
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Upload File Iqomah Baru (.mp3 / .wav)</label>
                    <input type="file" name="audio_iqomah_upload" accept=".mp3,.wav,.ogg,.m4a" class="form-control form-control-sm">
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mt-3 pt-2 border-top">
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="playJwsBrowserPreview('iqomah', this)">
                    <i class="bi bi-play-circle me-1"></i> <span>Dengar di HP/Browser</span>
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="testJwsAudio('iqomah')">
                    <i class="bi bi-speaker me-1"></i> <span>Tes di Speaker STB</span>
                </button>
                <span class="small text-muted" id="statusTest_iqomah">Siap</span>
            </div>
        </div>
    </div>

    <!-- 05. AUDIO NOTIFIKASI & JEDA TRANSISI -->
    <div class="card mb-3 bg-white">
        <div class="card-header bg-transparent py-2">
            <span class="fw-semibold text-secondary small text-uppercase">
                <i class="bi bi-broadcast me-1"></i> 05. Audio Notifikasi & Jeda Transisi
            </span>
        </div>
        <div class="card-body p-3">
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" name="audio_putar_notifikasi" id="sw_putar_notif" value="1" <?= !empty($jws_cfg['notifikasi']['putar_otomatis']) ? 'checked' : '' ?>>
                <label class="form-check-label fw-semibold" for="sw_putar_notif">Bunyikan Nada Notifikasi Saat Pergantian Fase (Chime Bell)</label>
            </div>

            <div class="row g-2 mb-2">
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-semibold">Tipe Suara Notifikasi</label>
                    <select name="audio_tipe_notifikasi" class="form-select form-select-sm" id="sel_notifikasi_tipe" onchange="toggleCustomInput('notifikasi')">
                        <option value="default" <?= ($jws_cfg['notifikasi']['tipe_suara'] === 'default') ? 'selected' : '' ?>>Audio Bawaan (notif_default.mp3)</option>
                        <option value="custom" <?= ($jws_cfg['notifikasi']['tipe_suara'] === 'custom') ? 'selected' : '' ?>>File Audio Custom Sendiri</option>
                    </select>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label small fw-semibold">Jeda Waktu Transisi (Detik)</label>
                    <div class="input-group input-group-sm">
                        <input type="number" name="audio_jeda_transisi_detik" class="form-control" min="0" max="10" value="<?= (int)($jws_cfg['notifikasi']['jeda_transisi_detik'] ?? 2) ?>">
                        <span class="input-group-text">dtk</span>
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label small fw-semibold">Volume Notifikasi (0-100%)</label>
                    <div class="input-group input-group-sm">
                        <input type="number" name="audio_volume_notifikasi" class="form-control" min="0" max="100" value="<?= (int)($jws_cfg['notifikasi']['volume'] ?? 50) ?>">
                        <span class="input-group-text">%</span>
                    </div>
                </div>
            </div>

            <div id="block_custom_notifikasi" class="<?= ($jws_cfg['notifikasi']['tipe_suara'] === 'custom') ? '' : 'd-none' ?>">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Nama / Path File Notifikasi Custom</label>
                    <input type="text" name="audio_notifikasi_custom" class="form-control form-control-sm" value="<?= htmlspecialchars($jws_cfg['notifikasi']['file_custom'] ?? '') ?>" placeholder="contoh: chime_notif.mp3">
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Upload File Notifikasi Baru (.mp3 / .wav)</label>
                    <input type="file" name="audio_notifikasi_upload" accept=".mp3,.wav,.ogg,.m4a" class="form-control form-control-sm">
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mt-3 pt-2 border-top">
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="playJwsBrowserPreview('notifikasi', this)">
                    <i class="bi bi-play-circle me-1"></i> <span>Dengar di HP/Browser</span>
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="testJwsAudio('notifikasi')">
                    <i class="bi bi-speaker me-1"></i> <span>Tes di Speaker STB</span>
                </button>
                <span class="small text-muted" id="statusTest_notifikasi">Siap</span>
            </div>
        </div>
    </div>

    <!-- 06. AUDIO PENGINGAT 30 MENIT ADZAN -->
    <div class="card mb-3 bg-white">
        <div class="card-header bg-transparent py-2">
            <span class="fw-semibold text-secondary small text-uppercase">
                <i class="bi bi-alarm me-1"></i> 06. Audio Pengingat 30 Menit Adzan
            </span>
        </div>
        <div class="card-body p-3">
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" name="audio_putar_pengingat_30m" id="sw_putar_p30m" value="1" <?= !empty($jws_cfg['pengingat_30m']['putar_otomatis']) ? 'checked' : '' ?>>
                <label class="form-check-label fw-semibold" for="sw_putar_p30m">Aktifkan Suara Pengingat 30 Menit Pasca Adzan</label>
            </div>
            <p class="small text-muted mb-3">
                Mengingatkan jamaah jika adzan telah berlalu 30 menit pada sholat yang dicentang '30m' di atas.
            </p>

            <div class="row g-2 mb-2">
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-semibold">Tipe Suara Pengingat</label>
                    <select name="audio_tipe_pengingat_30m" class="form-select form-select-sm" id="sel_pengingat_30m_tipe" onchange="toggleCustomInput('pengingat_30m')">
                        <option value="default" <?= ($jws_cfg['pengingat_30m']['tipe_suara'] === 'default') ? 'selected' : '' ?>>Audio Bawaan ("Adzan sudah 30 menit...")</option>
                        <option value="custom" <?= ($jws_cfg['pengingat_30m']['tipe_suara'] === 'custom') ? 'selected' : '' ?>>File Audio Custom Sendiri</option>
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-semibold">Volume Pengingat (0-100%)</label>
                    <div class="input-group input-group-sm">
                        <input type="number" name="audio_volume_pengingat_30m" class="form-control" min="0" max="100" value="<?= (int)($jws_cfg['pengingat_30m']['volume'] ?? 80) ?>">
                        <span class="input-group-text">%</span>
                    </div>
                </div>
            </div>

            <div id="block_custom_pengingat_30m" class="<?= ($jws_cfg['pengingat_30m']['tipe_suara'] === 'custom') ? '' : 'd-none' ?>">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Nama / Path File Pengingat Custom</label>
                    <input type="text" name="audio_pengingat_30m_custom" class="form-control form-control-sm" value="<?= htmlspecialchars($jws_cfg['pengingat_30m']['file_custom'] ?? '') ?>" placeholder="contoh: pengingat_30m.mp3">
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Upload File Pengingat Baru (.mp3 / .wav)</label>
                    <input type="file" name="audio_pengingat_30m_upload" accept=".mp3,.wav,.ogg,.m4a" class="form-control form-control-sm">
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mt-3 pt-2 border-top">
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="playJwsBrowserPreview('pengingat_30m', this)">
                    <i class="bi bi-play-circle me-1"></i> <span>Dengar di HP/Browser</span>
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="testJwsAudio('pengingat_30m')">
                    <i class="bi bi-speaker me-1"></i> <span>Tes di Speaker STB</span>
                </button>
                <span class="small text-muted" id="statusTest_pengingat_30m">Siap</span>
            </div>
        </div>
    </div>

    <!-- PENGATURAN VOLUME MASTER & PER-JADWAL SHOLAT -->
    <div class="card mb-3 bg-white">
        <div class="card-header bg-transparent py-2">
            <span class="fw-semibold text-secondary small text-uppercase">
                <i class="bi bi-sliders me-1"></i> Skala Volume Sholat (Master & Per-Jadwal)
            </span>
        </div>
        <div class="card-body p-3">
            <div class="mb-3">
                <label class="form-label small fw-semibold">Master Volume JWS (Pengali Suara Sholat: 0-100%)</label>
                <div class="input-group input-group-sm" style="max-width: 200px;">
                    <input type="number" name="audio_master_volume" class="form-control" min="0" max="100" value="<?= (int)($jws_cfg['master_volume'] ?? 100) ?>">
                    <span class="input-group-text">%</span>
                </div>
                <span class="form-text small">Mengalikan tingkat volume adzan, tahrim, dan notifikasi ke speaker STB.</span>
            </div>

            <label class="form-label small fw-semibold">Pengali Volume Tiap Waktu Sholat:</label>
            <div class="row g-2">
                <?php foreach ($fardhuNames as $pk => $pLabel): 
                    $defSchVol = ($pk === 'subuh' || $pk === 'isya') ? 50 : 100;
                    $schVal = (int)($jws_cfg['volume_per_jadwal'][$pk] ?? $defSchVol);
                ?>
                    <div class="col">
                        <label class="form-label small text-muted text-center d-block mb-1" style="font-size: 0.72rem;"><?= $pLabel ?></label>
                        <div class="input-group input-group-sm">
                            <input type="number" name="audio_volume_jadwal_<?= $pk ?>" class="form-control text-center" min="0" max="100" value="<?= $schVal ?>">
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <span class="form-text small mt-2 d-block">
                Contoh: Subuh disetel 50% agar tidak terlalu keras di waktu dini hari.
            </span>
        </div>
    </div>

    <!-- Tombol Simpan -->
    <button type="submit" class="btn btn-primary w-100 py-2 mb-4 shadow-sm fw-semibold" id="btnSaveJws">
        <i class="bi bi-check-circle me-1"></i> Simpan Semua Pengaturan JWS
    </button>
</form>

<!-- Audio Element Tersembunyi untuk Preview Browser Lokal -->
<audio id="browserAudioPlayer" class="d-none"></audio>

<script>
let currentJwsBtn = null;

/**
 * Memutar / menghentikan preview audio langsung di browser HP/PC
 *
 * @param {string} type 'adzan', 'tahrim', 'iqomah', 'notifikasi', 'pengingat_30m'
 * @param {HTMLElement} btn Tombol yang ditekan
 */
function playJwsBrowserPreview(type, btn) {
    const player = document.getElementById('browserAudioPlayer');

    if (currentJwsBtn === btn && !player.paused) {
        player.pause();
        player.currentTime = 0;
        resetJwsBtn(btn);
        currentJwsBtn = null;
        return;
    }

    if (currentJwsBtn && currentJwsBtn !== btn) {
        resetJwsBtn(currentJwsBtn);
    }

    // Ambil nama file audio berdasarkan pilihan dropdown
    fetch('api/system_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'get_jws_audio_url',
            type: type
        })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success || !data.audio_url) {
            showToast(data.message || 'File audio tidak ditemukan', false);
            return;
        }

        player.src = data.audio_url;
        player.play().then(() => {
            currentJwsBtn = btn;
            btn.classList.remove('btn-outline-secondary');
            btn.classList.add('btn-secondary');
            btn.innerHTML = '<i class="bi bi-stop-circle me-1"></i> <span>Stop</span>';
        }).catch(err => {
            showToast('Browser memblokir autoplay: ' + err, false);
            resetJwsBtn(btn);
            currentJwsBtn = null;
        });

        player.onended = () => {
            resetJwsBtn(btn);
            currentJwsBtn = null;
        };
    })
    .catch(err => {
        showToast('Gagal memuat audio: ' + err, false);
    });
}

function resetJwsBtn(btn) {
    if (!btn) return;
    btn.classList.remove('btn-secondary');
    btn.classList.add('btn-outline-secondary');
    btn.innerHTML = '<i class="bi bi-play-circle me-1"></i> <span>Dengar di HP/Browser</span>';
}

/**
 * Toggle tampilan box custom file saat dropdown custom dipilih
 *
 * @param {string} type 'adzan', 'tahrim', 'iqomah', 'notifikasi', 'pengingat_30m'
 */
function toggleCustomInput(type) {
    const sel = document.getElementById('sel_' + type + '_tipe');
    const block = document.getElementById('block_custom_' + type);
    if (sel && block) {
        if (sel.value === 'custom') {
            block.classList.remove('d-none');
        } else {
            block.classList.add('d-none');
        }
    }
}

/**
 * Uji putar suara JWS langsung di speaker hardware STB
 *
 * @param {string} type 'adzan', 'tahrim', 'iqomah', 'notifikasi', 'pengingat_30m'
 */
function testJwsAudio(type) {
    const statusEl = document.getElementById('statusTest_' + type);
    if (statusEl) statusEl.textContent = 'Mengirim perintah...';

    fetch('api/system_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'test_jws_audio',
            type: type
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (statusEl) {
            statusEl.textContent = data.success ? 'Sedang memutar di speaker...' : 'Gagal memutar';
            setTimeout(() => { statusEl.textContent = 'Siap'; }, 5000);
        }
    })
    .catch(err => {
        showToast('Gagal memutar: ' + err, false);
        if (statusEl) statusEl.textContent = 'Error';
    });
}

/**
 * Toggle status senyap JWS
 *
 * @param {string} mode 'next' atau 'today'
 */
function toggleJwsSilence(mode) {
    const action = (mode === 'today') ? 'toggle_jws_silence_today' : 'toggle_jws_silence_next';
    fetch('api/system_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ action: action })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success && data.status_text) {
            const statusEl = document.getElementById('jwsSilenceStatus');
            if (statusEl) statusEl.textContent = data.status_text;
        }
    })
    .catch(err => {
        showToast('Gagal mengubah mode senyap: ' + err, false);
    });
}

/**
 * Simpan seluruh form pengaturan JWS via AJAX FormData
 */
function saveJwsSettings(e) {
    e.preventDefault();
    const form = document.getElementById('formJwsSettings');
    const formData = new FormData(form);
    formData.append('action', 'save_jws_settings');

    const btn = document.getElementById('btnSaveJws');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Menyimpan...';

    fetch('api/system_action.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            setTimeout(() => location.reload(), 1000);
        }
    })
    .catch(err => {
        showToast('Gagal menyimpan pengaturan JWS: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-circle me-1"></i> Simpan Semua Pengaturan JWS';
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
