<?php
/**
 * Halaman Manajemen Alarm Loop (Alarm Berulang & Interval)
 * Memungkinkan pembuatan alarm berulang (contoh: alarm minum tiap menit :15, balas chat tiap 30m)
 * dengan rentang jam mulai/selesai aktif dan antrean jeda 5 detik otomatis.
 */

$page_title = 'Alarm Loop (Berulang) - Bel STB';
require_once __DIR__ . '/includes/header.php';

$db = get_db_connection();

// Ambil daftar file audio dan variabel
$audio_dir = __DIR__ . '/uploads/audio';
$audio_files = [];
if (is_dir($audio_dir)) {
    $scanned = scandir($audio_dir);
    foreach ($scanned as $f) {
        if ($f !== '.' && $f !== '..' && preg_match('/\.(mp3|wav|ogg|m4a)$/i', $f)) {
            $audio_files[] = $f;
        }
    }
}

// Ambil variabel audio dari database
$variables = [];
try {
    $variables = $db->query("SELECT * FROM audio_variables ORDER BY var_name ASC")->fetchAll();
} catch (Exception $e) {}

// Filter Jenis Loop (Semua, Setiap Jam, Interval Berkala)
$filter_type = $_GET['type'] ?? 'all';
if ($filter_type !== 'all' && in_array($filter_type, ['hourly_minute', 'interval'])) {
    $stmt = $db->prepare("SELECT * FROM loop_schedules WHERE loop_type = ? ORDER BY id DESC");
    $stmt->execute([$filter_type]);
    $loop_list = $stmt->fetchAll();
} else {
    $loop_list = $db->query("SELECT * FROM loop_schedules ORDER BY id DESC")->fetchAll();
    $filter_type = 'all';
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
        <h5 class="fw-bold mb-0">Manajemen Alarm Loop</h5>
        <span class="text-secondary small">Alarm berulang (tiap jam pada menit tertentu atau interval berkala)</span>
    </div>
    <div class="d-flex flex-wrap gap-1">
        <button type="button" class="btn btn-primary btn-sm" onclick="openCreateLoopModal()">
            <i class="bi bi-plus-lg me-1"></i> Tambah Alarm Loop
        </button>
    </div>
</div>

<!-- Filter Jenis Loop Dinamis -->
<div class="d-flex gap-1 overflow-auto pb-2 mb-3">
    <a href="loop.php?type=all" class="btn btn-sm <?= $filter_type === 'all' ? 'btn-dark' : 'btn-light border' ?>">Semua</a>
    <a href="loop.php?type=hourly_minute" class="btn btn-sm <?= $filter_type === 'hourly_minute' ? 'btn-dark' : 'btn-light border' ?>">Setiap Jam</a>
    <a href="loop.php?type=interval" class="btn btn-sm <?= $filter_type === 'interval' ? 'btn-dark' : 'btn-light border' ?>">Interval Berkala</a>
</div>

<!-- Daftar Alarm Loop -->
<?php if (empty($loop_list)): ?>
    <div class="card p-4 text-center text-muted bg-white">
        <i class="bi bi-arrow-repeat fs-1 mb-2"></i>
        Belum ada jadwal alarm loop pada pilihan ini.
        <div class="mt-2">
            <button class="btn btn-sm btn-outline-primary" onclick="openCreateLoopModal()">
                <i class="bi bi-plus-lg me-1"></i> Buat Alarm Loop Baru
            </button>
        </div>
    </div>
<?php else: ?>
    <div class="card bg-white">
        <div class="list-group list-group-flush">
            <?php foreach ($loop_list as $lp): 
                $isActive = (int)$lp['is_active'];
                $active_days = ($lp['days'] === 'all') ? ['1','2','3','4','5','6','7','all'] : explode(',', $lp['days']);

                $playSeq = [];
                if (!empty($lp['audio_intro'])) $playSeq[] = $lp['audio_intro'];
                $playSeq[] = $lp['audio_file'];
                if (!empty($lp['audio_outro'])) $playSeq[] = $lp['audio_outro'];
                $seqStr = implode('|', $playSeq);

                $isHourly = ($lp['loop_type'] === 'hourly_minute');
                $indicatorText = $isHourly ? (':' . sprintf('%02d', $lp['minute_value'])) : ($lp['minute_value'] . 'm');
                $typeBadge = $isHourly ? ('Menit :' . sprintf('%02d', $lp['minute_value'])) : ('Tiap ' . (int)$lp['minute_value'] . ' Menit');
            ?>
                <div class="list-group-item p-3" id="loop-row-<?= $lp['id'] ?>">
                    <!-- Baris Atas: Indikator, Nama, Badges, & Switch -->
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div class="d-flex align-items-center gap-2">
                            <span class="fs-4 fw-bold font-monospace text-primary" style="min-width: 50px;"><?= htmlspecialchars($indicatorText) ?></span>
                            <div>
                                <div class="d-flex align-items-center gap-1 flex-wrap">
                                    <span class="fw-semibold text-dark"><?= htmlspecialchars($lp['name']) ?></span>
                                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size: 0.65rem;">
                                        <i class="bi bi-arrow-repeat me-1"></i><?= $typeBadge ?>
                                    </span>
                                </div>
                                <span class="badge bg-light text-secondary border font-monospace" style="font-size: 0.65rem;">
                                    <i class="bi bi-clock me-1"></i><?= htmlspecialchars($lp['start_time']) ?> - <?= htmlspecialchars($lp['end_time']) ?>
                                </span>
                            </div>
                        </div>

                        <!-- Switch Toggle Aktif/Nonaktif -->
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" role="switch" <?= $isActive ? 'checked' : '' ?> onchange="toggleLoopStatus(<?= $lp['id'] ?>)">
                        </div>
                    </div>

                    <!-- Baris Tengah: Rangkaian Audio -->
                    <div class="bg-light p-2 rounded mb-2 small text-secondary">
                        <div class="d-flex flex-wrap align-items-center gap-1 font-monospace" style="font-size: 0.75rem;">
                            <i class="bi bi-music-note-beamed text-muted me-1"></i>
                            <?php if (!empty($lp['audio_intro'])): ?>
                                <span class="text-dark" title="Audio Pembuka">
                                    <?= htmlspecialchars($lp['audio_intro']) ?>
                                </span>
                                <i class="bi bi-arrow-right text-muted mx-1"></i>
                            <?php endif; ?>

                            <span class="text-primary fw-semibold" title="Audio Utama">
                                <?= htmlspecialchars($lp['audio_file']) ?>
                            </span>

                            <?php if (!empty($lp['audio_outro'])): ?>
                                <i class="bi bi-arrow-right text-muted mx-1"></i>
                                <span class="text-dark" title="Audio Penutup">
                                    <?= htmlspecialchars($lp['audio_outro']) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Baris Bawah: Hari Aktif Badges (Kiri) & Tombol Aksi (Kanan) -->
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
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" onclick="playBrowserAudioSequence('<?= htmlspecialchars($seqStr) ?>', this)" title="Dengar di HP">
                                <i class="bi bi-play-circle me-1"></i> Dengar
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="testStbAudio('<?= htmlspecialchars($seqStr) ?>', 'Tes Loop: <?= htmlspecialchars(addslashes($lp['name'])) ?>')" title="Tes di Speaker STB">
                                <i class="bi bi-speaker me-1"></i> Tes Speaker
                            </button>
                            <button type="button" class="btn btn-sm btn-light border py-0 px-2" onclick="openEditLoopModal(<?= $lp['id'] ?>)" title="Edit">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="deleteLoop(<?= $lp['id'] ?>, '<?= htmlspecialchars(addslashes($lp['name'])) ?>')" title="Hapus">
                                <i class="bi bi-trash"></i>
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<!-- Modal Tambah / Edit Alarm Loop -->
<div class="modal fade" id="modalLoopForm" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold" id="modalLoopTitle">
                    <i class="bi bi-arrow-repeat me-1 text-primary"></i> Tambah Alarm Loop
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="formLoop" onsubmit="saveLoopSchedule(event)">
                <input type="hidden" name="id" id="inpLoopId" value="0">
                <div class="modal-body">
                    <!-- Nama Alarm -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Nama Alarm</label>
                        <input type="text" name="name" id="inpLoopName" class="form-control" placeholder="Contoh: Alarm Minum Air, Balas Chatting..." required>
                    </div>

                    <!-- Tipe Loop -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Jenis Pengulangan (Loop Mode)</label>
                        <select name="loop_type" id="selLoopType" class="form-select" onchange="toggleLoopTypeFields()">
                            <option value="hourly_minute">Setiap Jam pada Menit Tertentu (contoh: menit :15)</option>
                            <option value="interval">Interval Berkala (contoh: tiap 30 menit sekali)</option>
                        </select>
                    </div>

                    <!-- Input Nilai Menit (Hourly vs Interval) -->
                    <div class="mb-3" id="blockHourlyMinute">
                        <label class="form-label small fw-semibold">Menit Setiap Jam (0 - 59)</label>
                        <div class="input-group">
                            <span class="input-group-text">Menit ke :</span>
                            <input type="number" name="minute_hourly" id="inpMinuteHourly" class="form-control text-center font-monospace" min="0" max="59" value="15">
                        </div>
                        <span class="form-text small">Contoh disetel 15: akan berbunyi jam 05:15, 06:15, 07:15, dst.</span>
                    </div>

                    <div class="mb-3 d-none" id="blockIntervalMinute">
                        <label class="form-label small fw-semibold">Interval Pengulangan</label>
                        <select name="minute_interval" id="selMinuteInterval" class="form-select">
                            <option value="5">Setiap 5 Menit</option>
                            <option value="10">Setiap 10 Menit</option>
                            <option value="15">Setiap 15 Menit</option>
                            <option value="20">Setiap 20 Menit</option>
                            <option value="30" selected>Setiap 30 Menit (Setengah Jam)</option>
                            <option value="45">Setiap 45 Menit</option>
                            <option value="60">Setiap 60 Menit (1 Jam)</option>
                        </select>
                        <span class="form-text small">Dihitung berkala mulai dari Jam Mulai.</span>
                    </div>

                    <!-- Rentang Jam Aktif (24 Jam) -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Rentang Jam Aktif (Format 24 Jam)</label>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small text-muted" style="font-size: 0.7rem;">Mulai Jam:</label>
                                <input type="time" name="start_time" id="inpLoopStart" class="form-control text-center font-monospace" value="05:00" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label small text-muted" style="font-size: 0.7rem;">Sampai Jam:</label>
                                <input type="time" name="end_time" id="inpLoopEnd" class="form-control text-center font-monospace" value="21:00" required>
                            </div>
                        </div>
                    </div>

                    <!-- Pilihan Hari -->
                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label small fw-semibold mb-0">Hari Aktif</label>
                            <div class="d-flex gap-2">
                                <a href="javascript:void(0)" class="text-decoration-none small text-primary" style="font-size: 0.75rem;" onclick="checkAllLoopDays(true)">Semua</a>
                                <span class="text-muted small">•</span>
                                <a href="javascript:void(0)" class="text-decoration-none small text-secondary" style="font-size: 0.75rem;" onclick="checkAllLoopDays(false)">Kosongkan</a>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap gap-1">
                            <?php 
                            $dList = [1=>'Sen', 2=>'Sel', 3=>'Rab', 4=>'Kam', 5=>'Jum', 6=>'Sab', 7=>'Min'];
                            foreach ($dList as $dNum => $dLabel):
                            ?>
                                <input type="checkbox" class="btn-check chk-loop-day" name="days[]" id="loopDay_<?= $dNum ?>" value="<?= $dNum ?>" checked autocomplete="off">
                                <label class="btn btn-outline-secondary btn-sm py-1 px-2" for="loopDay_<?= $dNum ?>" style="font-size: 0.75rem;">
                                    <?= $dLabel ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- 1. Audio Intro (Opsional) -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold mb-1">1. Audio Intro / Pembuka <span class="text-muted fw-normal">(Opsional)</span></label>
                        <div class="input-group input-group-sm">
                            <select name="audio_intro" id="selLoopIntro" class="form-select">
                                <option value="">-- Tanpa Audio Intro --</option>
                                <?php if (!empty($variables)): ?>
                                    <optgroup label="Variabel Audio Dinamis">
                                        <?php foreach ($variables as $v): ?>
                                            <option value="VAR:<?= htmlspecialchars($v['var_name']) ?>">
                                                [VAR: <?= htmlspecialchars($v['var_name']) ?>] &rarr; <?= htmlspecialchars($v['audio_file']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endif; ?>

                                <optgroup label="File Audio Fisik">
                                    <?php foreach ($audio_files as $af): ?>
                                        <option value="<?= htmlspecialchars($af) ?>">
                                            <?= htmlspecialchars($af) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            </select>
                            <button type="button" class="btn btn-outline-secondary" onclick="previewSingleAudioSelect('selLoopIntro')" title="Tes Dengar Intro">
                                <i class="bi bi-play-circle"></i>
                            </button>
                        </div>
                    </div>

                    <!-- 2. Audio Utama (Wajib) -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold mb-1 text-primary">2. Audio Utama <span class="badge bg-primary">Wajib</span></label>
                        <div class="input-group input-group-sm">
                            <select name="audio_file" id="selLoopAudio" class="form-select" required>
                                <?php if (!empty($variables)): ?>
                                    <optgroup label="Variabel Audio Dinamis">
                                        <?php foreach ($variables as $v): ?>
                                            <option value="VAR:<?= htmlspecialchars($v['var_name']) ?>">
                                                [VAR: <?= htmlspecialchars($v['var_name']) ?>] &rarr; <?= htmlspecialchars($v['audio_file']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endif; ?>

                                <optgroup label="File Audio Fisik">
                                    <?php foreach ($audio_files as $af): ?>
                                        <option value="<?= htmlspecialchars($af) ?>" <?= ($af === 'notif_default.mp3') ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($af) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            </select>
                            <button type="button" class="btn btn-outline-secondary" onclick="previewSingleAudioSelect('selLoopAudio')" title="Tes Dengar Audio Utama">
                                <i class="bi bi-play-circle"></i>
                            </button>
                        </div>
                    </div>

                    <!-- 3. Audio Outro (Opsional) -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold mb-1">3. Audio Outro / Penutup <span class="text-muted fw-normal">(Opsional)</span></label>
                        <div class="input-group input-group-sm">
                            <select name="audio_outro" id="selLoopOutro" class="form-select">
                                <option value="">-- Tanpa Audio Outro --</option>
                                <?php if (!empty($variables)): ?>
                                    <optgroup label="Variabel Audio Dinamis">
                                        <?php foreach ($variables as $v): ?>
                                            <option value="VAR:<?= htmlspecialchars($v['var_name']) ?>">
                                                [VAR: <?= htmlspecialchars($v['var_name']) ?>] &rarr; <?= htmlspecialchars($v['audio_file']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endif; ?>

                                <optgroup label="File Audio Fisik">
                                    <?php foreach ($audio_files as $af): ?>
                                        <option value="<?= htmlspecialchars($af) ?>">
                                            <?= htmlspecialchars($af) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            </select>
                            <button type="button" class="btn btn-outline-secondary" onclick="previewSingleAudioSelect('selLoopOutro')" title="Tes Dengar Outro">
                                <i class="bi bi-play-circle"></i>
                            </button>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary btn-sm" id="btnSaveLoop">
                        <i class="bi bi-check-lg me-1"></i> Simpan Alarm Loop
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Audio Player Tersembunyi untuk Preview di Browser HP -->
<audio id="browserAudioPlayer" class="d-none"></audio>

<script>
let activePreviewBtn = null;

/**
 * Toggle field tampilan berdasarkan tipe loop yang dipilih
 */
function toggleLoopTypeFields() {
    const type = document.getElementById('selLoopType').value;
    const blockHourly = document.getElementById('blockHourlyMinute');
    const blockInterval = document.getElementById('blockIntervalMinute');

    if (type === 'hourly_minute') {
        blockHourly.classList.remove('d-none');
        blockInterval.classList.add('d-none');
    } else {
        blockHourly.classList.add('d-none');
        blockInterval.classList.remove('d-none');
    }
}

/**
 * Check / Uncheck semua hari
 */
function checkAllLoopDays(check) {
    document.querySelectorAll('.chk-loop-day').forEach(cb => cb.checked = check);
}

/**
 * Buka modal untuk tambah loop baru
 */
function openCreateLoopModal() {
    document.getElementById('modalLoopTitle').innerHTML = '<i class="bi bi-plus-circle me-1 text-primary"></i> Tambah Alarm Loop';
    document.getElementById('inpLoopId').value = 0;
    document.getElementById('inpLoopName').value = '';
    document.getElementById('selLoopType').value = 'hourly_minute';
    document.getElementById('inpMinuteHourly').value = 15;
    document.getElementById('selMinuteInterval').value = 30;
    document.getElementById('inpLoopStart').value = '05:00';
    document.getElementById('inpLoopEnd').value = '21:00';
    document.getElementById('selLoopIntro').value = '';
    const selAudio = document.getElementById('selLoopAudio');
    if (selAudio && selAudio.options.length > 0) {
        selAudio.selectedIndex = 0;
    }
    document.getElementById('selLoopOutro').value = '';
    checkAllLoopDays(true);
    toggleLoopTypeFields();

    const modal = new bootstrap.Modal(document.getElementById('modalLoopForm'));
    modal.show();
}

/**
 * Buka modal untuk edit loop
 */
function openEditLoopModal(id) {
    fetch('api/loop_action.php?action=get_detail&id=' + id)
        .then(res => res.json())
        .then(data => {
            if (!data.success || !data.schedule) {
                showToast(data.message || 'Gagal memuat jadwal loop', false);
                return;
            }
            const lp = data.schedule;
            document.getElementById('modalLoopTitle').innerHTML = '<i class="bi bi-pencil-square me-1 text-primary"></i> Edit Alarm Loop';
            document.getElementById('inpLoopId').value = lp.id;
            document.getElementById('inpLoopName').value = lp.name;
            document.getElementById('selLoopType').value = lp.loop_type;

            if (lp.loop_type === 'hourly_minute') {
                document.getElementById('inpMinuteHourly').value = lp.minute_value;
            } else {
                document.getElementById('selMinuteInterval').value = lp.minute_value;
            }

            document.getElementById('inpLoopStart').value = lp.start_time;
            document.getElementById('inpLoopEnd').value = lp.end_time;

            // Hari
            if (lp.days === 'all') {
                checkAllLoopDays(true);
            } else {
                checkAllLoopDays(false);
                const dayArr = lp.days.split(',');
                dayArr.forEach(d => {
                    const cb = document.getElementById('loopDay_' + d.trim());
                    if (cb) cb.checked = true;
                });
            }

            // Audio (Intro, Utama, Outro)
            document.getElementById('selLoopIntro').value = lp.audio_intro || '';
            document.getElementById('selLoopAudio').value = lp.audio_file || '';
            document.getElementById('selLoopOutro').value = lp.audio_outro || '';

            toggleLoopTypeFields();
            const modal = new bootstrap.Modal(document.getElementById('modalLoopForm'));
            modal.show();
        })
        .catch(err => {
            showToast('Koneksi terputus: ' + err, false);
        });
}

/**
 * Simpan data alarm loop (Insert / Update)
 */
function saveLoopSchedule(e) {
    e.preventDefault();
    const form = document.getElementById('formLoop');
    const formData = new FormData(form);
    formData.append('action', 'save');

    // Masukkan minute_value sesuai tipe loop
    const type = document.getElementById('selLoopType').value;
    const minVal = (type === 'hourly_minute') 
        ? document.getElementById('inpMinuteHourly').value 
        : document.getElementById('selMinuteInterval').value;
    formData.append('minute_value', minVal);

    const btn = document.getElementById('btnSaveLoop');
    btn.disabled = true;

    fetch('api/loop_action.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            setTimeout(() => location.reload(), 800);
        }
    })
    .catch(err => {
        showToast('Gagal menyimpan alarm loop: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
    });
}

/**
 * Toggle status aktif/nonaktif alarm loop
 */
function toggleLoopStatus(id) {
    fetch('api/loop_action.php', {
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
        if (data.success) {
            setTimeout(() => location.reload(), 500);
        }
    })
    .catch(err => {
        showToast('Gagal mengubah status: ' + err, false);
    });
}

/**
 * Hapus jadwal loop
 */
function deleteLoop(id, name) {
    if (!confirm(`Hapus alarm loop "${name}"?`)) return;

    fetch('api/loop_action.php', {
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
            const card = document.getElementById('loop-row-' + id) || document.getElementById('loop-card-' + id);
            if (card) card.remove();
        }
    })
    .catch(err => {
        showToast('Gagal menghapus alarm: ' + err, false);
    });
}

// Peta variabel audio dinamis ke file fisik
const audioVariableMap = <?= json_encode(!empty($variables) ? array_column($variables, 'audio_file', 'var_name') : new stdClass()) ?>;

/**
 * Resolusi URL audio untuk preview di browser
 */
function resolveAudioUrl(filename) {
    if (!filename) return '';
    let actualFile = filename;
    if (filename.startsWith('VAR:')) {
        const varName = filename.substring(4);
        if (audioVariableMap && audioVariableMap[varName]) {
            actualFile = audioVariableMap[varName];
        }
    }
    return 'uploads/audio/' + encodeURIComponent(actualFile);
}

/**
 * Tes dengar pilihan single audio dari select box (Intro / Utama / Outro)
 */
function previewSingleAudioSelect(selectId) {
    const sel = document.getElementById(selectId);
    if (!sel || !sel.value) {
        showToast('Pilih file audio terlebih dahulu', false);
        return;
    }

    const player = document.getElementById('browserAudioPlayer');
    const url = resolveAudioUrl(sel.value);
    if (!url) return;

    if (activePreviewBtn) {
        activePreviewBtn.innerHTML = '<i class="bi bi-play-circle"></i>';
        activePreviewBtn = null;
    }

    player.src = url;
    player.play().catch(err => {
        showToast('Browser memblokir audio: ' + err, false);
    });
}

let currentSequence = [];
let currentSeqIndex = 0;

/**
 * Dengar rangkaian audio (Intro -> Utama -> Outro) secara sekuensial di browser
 */
function playBrowserAudioSequence(seqStr, btn) {
    const player = document.getElementById('browserAudioPlayer');

    if (activePreviewBtn === btn && !player.paused) {
        player.pause();
        player.currentTime = 0;
        btn.innerHTML = '<i class="bi bi-play-circle"></i>';
        activePreviewBtn = null;
        currentSequence = [];
        return;
    }

    if (activePreviewBtn && activePreviewBtn !== btn) {
        activePreviewBtn.innerHTML = '<i class="bi bi-play-circle"></i>';
    }

    const items = (seqStr || '').split('|').map(s => s.trim()).filter(s => s !== '');
    if (items.length === 0) {
        showToast('Tidak ada audio untuk diputar', false);
        return;
    }

    currentSequence = items;
    currentSeqIndex = 0;
    activePreviewBtn = btn;
    btn.innerHTML = '<i class="bi bi-stop-circle text-danger"></i>';

    function playNextTrack() {
        if (currentSeqIndex >= currentSequence.length) {
            btn.innerHTML = '<i class="bi bi-play-circle"></i>';
            activePreviewBtn = null;
            currentSequence = [];
            return;
        }

        const track = currentSequence[currentSeqIndex];
        currentSeqIndex++;

        const url = resolveAudioUrl(track);
        player.src = url;
        player.play().catch(err => {
            showToast('Browser memblokir audio: ' + err, false);
            btn.innerHTML = '<i class="bi bi-play-circle"></i>';
            activePreviewBtn = null;
            currentSequence = [];
        });
    }

    player.onended = () => {
        // Beri jeda kecil antar file audio (250ms)
        setTimeout(playNextTrack, 250);
    };

    playNextTrack();
}

/**
 * Dengar audio di browser (Single fallback)
 */
function playBrowserAudioFile(filename, btn) {
    playBrowserAudioSequence(filename, btn);
}

/**
 * Uji putar di speaker STB
 */
function testStbAudio(filename, label) {
    triggerManualBell(filename, label);
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
