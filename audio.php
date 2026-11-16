<?php
/**
 * Halaman Manajemen File Audio
 * Upload rekaman bel MP3/WAV, preview di HP, tes di speaker STB, dan hapus file.
 */

$page_title = 'Kelola Audio Bel - Sistem STB';
require_once __DIR__ . '/includes/header.php';

$audio_dir = __DIR__ . '/uploads/audio';
if (!is_dir($audio_dir)) {
    mkdir($audio_dir, 0777, true);
}

// Proses Upload File Audio
$upload_msg = '';
$upload_success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['audio_file'])) {
    $file = $_FILES['audio_file'];
    if ($file['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['mp3', 'wav', 'ogg'])) {
            // Bersihkan nama file agar aman dari spasi/karakter aneh
            $clean_name = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $file['name']);
            $target = $audio_dir . '/' . $clean_name;
            if (move_uploaded_file($file['tmp_name'], $target)) {
                $upload_msg = "File audio {$clean_name} berhasil diunggah.";
                $upload_success = true;
            } else {
                $upload_msg = "Gagal memindahkan file ke folder audio.";
            }
        } else {
            $upload_msg = "Format file tidak didukung. Gunakan .mp3, .wav, atau .ogg.";
        }
    } else {
        $upload_msg = "Terjadi kesalahan upload (Error Code: " . $file['error'] . ").";
    }
}

// Proses Hapus File Audio
if (isset($_GET['delete'])) {
    $delete_target = basename($_GET['delete']);
    $file_path = $audio_dir . '/' . $delete_target;
    if (file_exists($file_path)) {
        unlink($file_path);
        header('Location: audio.php?msg=deleted');
        exit;
    }
}

// Proses Rename File Audio
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'rename_audio') {
    $old_name = basename(trim($_POST['old_name'] ?? ''));
    $new_name_raw = trim($_POST['new_name'] ?? '');

    $old_path = $audio_dir . '/' . $old_name;
    $ext = strtolower(pathinfo($old_name, PATHINFO_EXTENSION));

    // Bersihkan nama baru dan pertahankan ekstensi asli
    $base_new_name = pathinfo($new_name_raw, PATHINFO_FILENAME);
    $clean_new_base = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $base_new_name);
    $clean_new_base = trim($clean_new_base, '_');
    $new_name = $clean_new_base . '.' . $ext;
    $new_path = $audio_dir . '/' . $new_name;

    if (empty($clean_new_base)) {
        $upload_msg = "Nama file baru tidak boleh kosong.";
        $upload_success = false;
    } elseif (!file_exists($old_path)) {
        $upload_msg = "File asal tidak ditemukan.";
        $upload_success = false;
    } elseif ($new_name !== $old_name && file_exists($new_path)) {
        $upload_msg = "File dengan nama '{$new_name}' sudah ada.";
        $upload_success = false;
    } else {
        if ($new_name === $old_name || rename($old_path, $new_path)) {
            // Update referensi di database (schedules dan iot_buttons)
            try {
                $db = get_db_connection();
                // 1. Update tabel schedules
                $db->prepare("UPDATE schedules SET audio_file = ? WHERE audio_file = ?")->execute([$new_name, $old_name]);
                $db->prepare("UPDATE schedules SET audio_intro = ? WHERE audio_intro = ?")->execute([$new_name, $old_name]);
                $db->prepare("UPDATE schedules SET audio_outro = ? WHERE audio_outro = ?")->execute([$new_name, $old_name]);

                // 2. Update tabel iot_buttons
                $db->prepare("UPDATE iot_buttons SET audio_file = ? WHERE audio_file = ?")->execute([$new_name, $old_name]);
                $db->prepare("UPDATE iot_buttons SET audio_intro = ? WHERE audio_intro = ?")->execute([$new_name, $old_name]);
                $db->prepare("UPDATE iot_buttons SET audio_outro = ? WHERE audio_outro = ?")->execute([$new_name, $old_name]);

                $upload_msg = "File audio berhasil di-rename menjadi '{$new_name}'.";
                $upload_success = true;
            } catch (Exception $e) {
                $upload_msg = "File di-rename menjadi '{$new_name}', namun gagal memperbarui database: " . $e->getMessage();
                $upload_success = true;
            }
        } else {
            $upload_msg = "Gagal mengubah nama file di server.";
            $upload_success = false;
        }
    }
}

// Pindai file yang ada
$audio_list = [];
$scanned = scandir($audio_dir);
foreach ($scanned as $f) {
    if ($f !== '.' && $f !== '..' && preg_match('/\.(wav|mp3|ogg)$/i', $f)) {
        $path = $audio_dir . '/' . $f;
        $audio_list[] = [
            'name' => $f,
            'size' => round(filesize($path) / 1024, 1) . ' KB',
            'mtime' => date('d M Y H:i', filemtime($path)),
            'url' => 'uploads/audio/' . rawurlencode($f)
        ];
    }
}
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h5 class="fw-bold mb-0">Koleksi Suara Bel</h5>
        <span class="text-secondary small">Upload, buat suara teks TTS, dan kelola audio bel</span>
    </div>
    <div class="d-flex gap-1">
        <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#ttsModal">
            <i class="bi bi-megaphone me-1"></i> Buat TTS
        </button>
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#uploadModal">
            <i class="bi bi-cloud-arrow-up me-1"></i> Upload Audio
        </button>
    </div>
</div>

<?php if (!empty($upload_msg)): ?>
    <div class="alert alert-<?= $upload_success ? 'success' : 'danger' ?> alert-dismissible fade show small mb-3">
        <?= htmlspecialchars($upload_msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<?php if (isset($_GET['msg']) && $_GET['msg'] === 'deleted'): ?>
    <div class="alert alert-success alert-dismissible fade show small mb-3">
        File audio berhasil dihapus.
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- Daftar File Audio -->
<div class="card bg-white">
    <div class="list-group list-group-flush">
        <?php if (empty($audio_list)): ?>
            <div class="p-4 text-center text-muted">
                <i class="bi bi-music-note-beamed fs-1 d-block mb-2"></i>
                Belum ada file audio yang tersimpan.
            </div>
        <?php else: ?>
            <?php foreach ($audio_list as $a): ?>
                <div class="list-group-item p-3">
                    <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-file-earmark-music-fill text-primary fs-4"></i>
                            <div>
                                <span class="fw-semibold d-block text-dark text-break"><?= htmlspecialchars($a['name']) ?></span>
                                <span class="text-secondary small"><?= $a['size'] ?> • <?= $a['mtime'] ?></span>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-1">
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="playBrowserAudio('<?= htmlspecialchars($a['url']) ?>', this)" title="Dengar di HP/Browser">
                                <i class="bi bi-play-circle me-1"></i> <span>Play</span>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="triggerManualBell('<?= htmlspecialchars($a['name']) ?>', 'Tes Audio: <?= htmlspecialchars($a['name']) ?>')" title="Tes di Speaker STB">
                                <i class="bi bi-speaker me-1"></i> <span class="d-none d-sm-inline">Tes STB</span>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-dark" onclick="openRenameModal('<?= htmlspecialchars($a['name']) ?>')" title="Rename File">
                                <i class="bi bi-pencil me-1"></i> <span class="d-none d-sm-inline">Rename</span>
                            </button>
                            <a href="audio.php?delete=<?= urlencode($a['name']) ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Hapus file <?= htmlspecialchars($a['name']) ?>?')" title="Hapus">
                                <i class="bi bi-trash"></i>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<!-- Modal Rename File Audio -->
<div class="modal fade" id="renameModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-pencil me-1"></i> Ubah Nama File Audio</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="rename_audio">
                <input type="hidden" name="old_name" id="inpRenameOldName" value="">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-secondary">Nama File Asal:</label>
                        <div class="font-monospace small bg-light p-2 border rounded text-dark" id="txtRenameOldName">-</div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Nama Baru:</label>
                        <div class="input-group">
                            <input type="text" name="new_name" id="inpRenameNewName" class="form-control" required placeholder="Contoh: bel_masuk_kantor">
                            <span class="input-group-text font-monospace text-muted" id="txtRenameExt">.mp3</span>
                        </div>
                        <div class="form-text small">
                            *Jadwal bel & tombol IoT yang menggunakan file ini akan otomatis diperbarui.
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan Nama Baru</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Audio Player Tersembunyi untuk Browser Preview -->
<audio id="browserAudioPlayer" class="d-none"></audio>

<!-- Modal Upload File Audio -->
<div class="modal fade" id="uploadModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-cloud-arrow-up me-1"></i> Upload File Audio Baru</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Pilih File dari HP/Komputer</label>
                        <input type="file" name="audio_file" class="form-control" accept=".mp3,.wav,.ogg" required>
                        <div class="form-text small">Mendukung format <code>.mp3</code>, <code>.wav</code>, atau <code>.ogg</code>.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Mulai Upload</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Buat TTS Baru -->
<div class="modal fade" id="ttsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-megaphone me-1"></i> Buat Suara Text-to-Speech (TTS)</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Pilih Mesin TTS:</label>
                    <select class="form-select form-select-sm" id="pageTtsEngine">
                        <option value="google_online" selected>1. Google TTS (Online - Natural & Fasih Indonesia)</option>
                        <option value="offline_stb">2. Offline STB (eSpeak-NG / Piper - 100% Tanpa Internet)</option>
                        <option value="browser_speech">3. Web Speech API (Suara Browser HP)</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Teks Ucapan / Kalimat:</label>
                    <textarea class="form-control" id="pageTtsText" rows="3" placeholder="Contoh: Saatnya jam masuk pertama dimulai. Semua siswa diharapkan bersiap di dalam kelas."></textarea>
                </div>
                <div id="pageTtsResult" class="d-none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Tutup</button>
                <button type="button" class="btn btn-primary" id="btnPageGenerateTTS" onclick="generateTTSFromAudioPage()">
                    <i class="bi bi-magic me-1"></i> Buat File Audio
                </button>
            </div>
        </div>
    </div>
</div>

<script>
/**
 * Buka modal rename audio
 */
function openRenameModal(filename) {
    document.getElementById('inpRenameOldName').value = filename;
    document.getElementById('txtRenameOldName').textContent = filename;

    // Pisahkan nama dasar dan ekstensi
    const lastDot = filename.lastIndexOf('.');
    const baseName = lastDot !== -1 ? filename.substring(0, lastDot) : filename;
    const ext = lastDot !== -1 ? filename.substring(lastDot) : '';

    document.getElementById('inpRenameNewName').value = baseName;
    document.getElementById('txtRenameExt').textContent = ext;

    bootstrap.Modal.getOrCreateInstance(document.getElementById('renameModal')).show();
}

let currentPlayingBtn = null;

/**
 * Memutar / menghentikan preview audio langsung di browser
 */
function playBrowserAudio(url, btn) {
    const player = document.getElementById('browserAudioPlayer');

    if (currentPlayingBtn === btn && !player.paused) {
        player.pause();
        player.currentTime = 0;
        resetPlayBtn(btn);
        currentPlayingBtn = null;
        return;
    }

    if (currentPlayingBtn && currentPlayingBtn !== btn) {
        resetPlayBtn(currentPlayingBtn);
    }

    player.src = url;
    player.play().then(() => {
        currentPlayingBtn = btn;
        btn.classList.remove('btn-outline-secondary');
        btn.classList.add('btn-secondary');
        btn.innerHTML = '<i class="bi bi-stop-circle me-1"></i> <span>Stop</span>';
    }).catch(err => {
        showToast('Tidak dapat memutar audio: ' + err, false);
        resetPlayBtn(btn);
        currentPlayingBtn = null;
    });

    player.onended = () => {
        resetPlayBtn(btn);
        currentPlayingBtn = null;
    };
}

function resetPlayBtn(btn) {
    if (!btn) return;
    btn.classList.remove('btn-secondary');
    btn.classList.add('btn-outline-secondary');
    btn.innerHTML = '<i class="bi bi-play-circle me-1"></i> <span>Play</span>';
}

/**
 * Membuat audio TTS dari halaman kelola audio
 */
function generateTTSFromAudioPage() {
    const engine = document.getElementById('pageTtsEngine').value;
    const text = document.getElementById('pageTtsText').value.trim();

    if (!text) {
        showToast('Ketikkan teks terlebih dahulu', false);
        return;
    }

    const btn = document.getElementById('btnPageGenerateTTS');
    btn.disabled = true;
    btn.textContent = 'Membuat audio...';

    if (engine === 'browser_speech' && 'speechSynthesis' in window) {
        const utter = new SpeechSynthesisUtterance(text);
        utter.lang = 'id-ID';
        window.speechSynthesis.cancel();
        window.speechSynthesis.speak(utter);
    }

    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'generate_tts',
            engine: engine === 'browser_speech' ? 'google_online' : engine,
            text: text,
            lang: 'id'
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            setTimeout(() => location.reload(), 1000);
        }
    })
    .catch(err => {
        showToast('Gagal memproses TTS: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-magic me-1"></i> Buat File Audio';
    });
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
