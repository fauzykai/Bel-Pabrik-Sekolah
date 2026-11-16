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
        // Hapus metadata kategori jika ada
        try {
            $db = get_db_connection();
            $db->prepare("DELETE FROM audio_file_meta WHERE filename = ?")->execute([$delete_target]);
        } catch (Exception $e) {}

        header('Location: audio.php?msg=deleted');
        exit;
    }
}

// Proses Edit File Audio (Rename & Ganti Kategori)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_audio') {
    $old_name = basename(trim($_POST['old_name'] ?? ''));
    $new_name_raw = trim($_POST['new_name'] ?? '');
    $audio_cat = trim($_POST['audio_category'] ?? 'utama');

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
            // Update referensi di database (schedules, iot_buttons, audio_variables, dan audio_file_meta)
            try {
                $db = get_db_connection();
                // 1. Update tabel schedules jika ada rename
                if ($new_name !== $old_name) {
                    $db->prepare("UPDATE schedules SET audio_file = ? WHERE audio_file = ?")->execute([$new_name, $old_name]);
                    $db->prepare("UPDATE schedules SET audio_intro = ? WHERE audio_intro = ?")->execute([$new_name, $old_name]);
                    $db->prepare("UPDATE schedules SET audio_outro = ? WHERE audio_outro = ?")->execute([$new_name, $old_name]);

                    // 2. Update tabel iot_buttons
                    $db->prepare("UPDATE iot_buttons SET audio_file = ? WHERE audio_file = ?")->execute([$new_name, $old_name]);
                    $db->prepare("UPDATE iot_buttons SET audio_intro = ? WHERE audio_intro = ?")->execute([$new_name, $old_name]);
                    $db->prepare("UPDATE iot_buttons SET audio_outro = ? WHERE audio_outro = ?")->execute([$new_name, $old_name]);

                    // 3. Update tabel audio_variables jika file ini ditargetkan variabel
                    $db->prepare("UPDATE audio_variables SET audio_file = ? WHERE audio_file = ?")->execute([$new_name, $old_name]);

                    // Hapus entry lama di meta
                    $db->prepare("DELETE FROM audio_file_meta WHERE filename = ?")->execute([$old_name]);
                }

                // Simpan kategori audio
                set_audio_category($new_name, $audio_cat);

                $upload_msg = "Perubahan file '{$new_name}' berhasil disimpan (Kategori: {$audio_cat}).";
                $upload_success = true;
            } catch (Exception $e) {
                $upload_msg = "File disimpan menjadi '{$new_name}', namun gagal memperbarui database: " . $e->getMessage();
                $upload_success = true;
            }
        } else {
            $upload_msg = "Gagal mengubah nama file di server.";
            $upload_success = false;
        }
    }
}

// Pindai file yang ada & muat kategori audio
$audio_categories = get_all_audio_categories();
$audio_list = [];
$scanned = scandir($audio_dir);
foreach ($scanned as $f) {
    if ($f !== '.' && $f !== '..' && preg_match('/\.(wav|mp3|ogg)$/i', $f)) {
        $path = $audio_dir . '/' . $f;
        // Tentukan kategori default cerdas jika belum diset
        $assigned_cat = $audio_categories[$f] ?? '';
        if (empty($assigned_cat)) {
            if (stripos($f, 'intro') !== false || stripos($f, 'outro') !== false || stripos($f, 'chime') !== false) {
                $assigned_cat = 'intro outro';
            } elseif (stripos($f, 'kurir') !== false || stripos($f, 'paket') !== false) {
                $assigned_cat = 'kurir';
            } else {
                $assigned_cat = 'utama';
            }
        }

        $audio_list[] = [
            'name' => $f,
            'category' => $assigned_cat,
            'size' => round(filesize($path) / 1024, 1) . ' KB',
            'mtime' => date('d M Y H:i', filemtime($path)),
            'url' => 'uploads/audio/' . rawurlencode($f)
        ];
    }
}
$audio_variables = get_all_audio_variables();
$audio_cat_options = get_audio_category_options();
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h5 class="fw-bold mb-0">Koleksi Suara & Variabel Bel</h5>
        <span class="text-secondary small">Kelola file fisik audio, variabel alias dinamis, dan TTS</span>
    </div>
    <div class="d-flex gap-1 flex-wrap justify-content-end">
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openAudioCategoryModal()">
            <i class="bi bi-tag me-1"></i> Kelola Kategori
        </button>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#variableModal">
            <i class="bi bi-braces-asterisk me-1"></i> Variabel Audio
        </button>
        <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#ttsModal">
            <i class="bi bi-megaphone me-1"></i> Buat TTS
        </button>
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#uploadModal">
            <i class="bi bi-cloud-arrow-up me-1"></i> Upload Audio
        </button>
    </div>
</div>

<!-- Widget Ringkasan Variabel Audio -->
<div class="card mb-3 bg-white border-primary">
    <div class="card-header bg-transparent py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold text-primary small text-uppercase">
            <i class="bi bi-braces-asterisk me-1"></i> Variabel Audio Aktif
        </span>
        <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" data-bs-toggle="modal" data-bs-target="#variableModal">
            <i class="bi bi-gear me-1"></i> Kelola Variabel
        </button>
    </div>
    <div class="card-body p-2">
        <?php if (empty($audio_variables)): ?>
            <div class="text-muted small p-2">Belum ada variabel audio. Klik "Kelola Variabel" untuk menambahkan.</div>
        <?php else: ?>
            <div class="row g-2">
                <?php foreach ($audio_variables as $v): ?>
                    <div class="col-12 col-md-6 col-lg-3">
                        <div class="p-2 border rounded bg-light d-flex justify-content-between align-items-center">
                            <div>
                                <span class="badge bg-primary font-monospace fw-bold me-1">VAR:<?= htmlspecialchars($v['var_name']) ?></span>
                                <span class="small d-block text-truncate text-secondary mt-1 font-monospace" style="max-width: 170px;" title="<?= htmlspecialchars($v['audio_file']) ?>">
                                    <i class="bi bi-arrow-right-short"></i> <?= htmlspecialchars($v['audio_file']) ?>
                                </span>
                            </div>
                            <div class="d-flex gap-1">
                                <button type="button" class="btn btn-sm btn-link text-secondary p-0" onclick="playBrowserAudio('uploads/audio/<?= rawurlencode($v['audio_file']) ?>', this)" title="Dengar">
                                    <i class="bi bi-play-circle fs-5"></i>
                                </button>
                                <button type="button" class="btn btn-sm btn-link text-primary p-0" onclick="editVariableFromCard(<?= $v['id'] ?>, '<?= htmlspecialchars($v['var_name']) ?>', '<?= htmlspecialchars($v['audio_file']) ?>', '<?= htmlspecialchars($v['description']) ?>')" title="Ubah File Target">
                                    <i class="bi bi-pencil-square fs-5"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="text-muted" style="font-size: 0.72rem; margin-top: 6px;">
                <i class="bi bi-info-circle me-1"></i> Gunakan variabel di atas pada formulir jadwal bel. Jika Anda mengganti file di dalam variabel, seluruh jadwal bel terkait akan otomatis memakai file baru tanpa perlu diedit satu per satu.
            </div>
        <?php endif; ?>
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
            <?php foreach ($audio_list as $a): 
                $cat_badge_class = 'bg-primary';
                if ($a['category'] === 'intro outro') {
                    $cat_badge_class = 'bg-info text-dark';
                } elseif ($a['category'] === 'kurir') {
                    $cat_badge_class = 'bg-warning text-dark';
                }
            ?>
                <div class="list-group-item p-3">
                    <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-file-earmark-music-fill text-primary fs-4"></i>
                            <div>
                                <div class="d-flex align-items-center gap-1 flex-wrap">
                                    <span class="fw-semibold text-dark text-break"><?= htmlspecialchars($a['name']) ?></span>
                                    <span class="badge <?= $cat_badge_class ?> text-uppercase" style="font-size: 0.65rem;">
                                        <?= htmlspecialchars($a['category']) ?>
                                    </span>
                                </div>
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
                            <button type="button" class="btn btn-sm btn-outline-dark" onclick="openEditAudioModal('<?= htmlspecialchars($a['name']) ?>', '<?= htmlspecialchars($a['category']) ?>')" title="Edit Nama & Kategori">
                                <i class="bi bi-pencil me-1"></i> <span class="d-none d-sm-inline">Edit</span>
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

<!-- Modal Kelola Variabel Audio -->
<div class="modal fade" id="variableModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold">
                    <i class="bi bi-braces-asterisk text-primary me-1"></i> Kelola Variabel Audio (Alias Dinamis)
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <!-- Form Tambah / Edit Variabel -->
                <form id="formVariable" onsubmit="saveAudioVariable(event)" class="card p-3 bg-light border mb-3">
                    <input type="hidden" id="inpVarId" value="0">
                    <span class="small fw-bold text-secondary text-uppercase mb-2" id="varFormTitle">
                        <i class="bi bi-plus-circle me-1"></i> Tambah Variabel Audio Baru
                    </span>
                    <div class="row g-2 align-items-end">
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Nama Variabel:</label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text font-monospace">VAR:</span>
                                <input type="text" class="form-control font-monospace text-uppercase" id="inpVarName" placeholder="CONTOH: NOTIF" required>
                            </div>
                        </div>
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">File Audio Fisik Target:</label>
                            <select class="form-select form-select-sm" id="inpVarAudio" required>
                                <option value="">-- Pilih File Audio --</option>
                                <?php foreach ($audio_list as $a): ?>
                                    <option value="<?= htmlspecialchars($a['name']) ?>"><?= htmlspecialchars($a['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-sm-4">
                            <label class="form-label small fw-semibold mb-1">Keterangan:</label>
                            <input type="text" class="form-control form-control-sm" id="inpVarDesc" placeholder="Keterangan singkat">
                        </div>
                        <div class="col-12 d-flex justify-content-end gap-1 mt-2">
                            <button type="button" class="btn btn-light btn-sm border d-none" id="btnCancelEditVar" onclick="resetVariableForm()">Batal</button>
                            <button type="submit" class="btn btn-primary btn-sm" id="btnSubmitVar">
                                <i class="bi bi-check-lg me-1"></i> Simpan Variabel
                            </button>
                        </div>
                    </div>
                </form>

                <!-- Daftar Variabel yang Ada -->
                <span class="small fw-bold text-secondary text-uppercase d-block mb-2">
                    <i class="bi bi-list-check me-1"></i> Daftar Variabel Terdaftar
                </span>
                <div class="list-group list-group-flush border rounded small" id="variableListContainer">
                    <!-- Dimuat via JavaScript loadAudioVariables() -->
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Ubah Nama & Kategori File Audio -->
<div class="modal fade" id="editAudioModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-pencil-square me-1"></i> Edit File Audio (Nama & Kategori)</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="edit_audio">
                <input type="hidden" name="old_name" id="inpEditOldName" value="">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-secondary">Nama File Asal:</label>
                        <div class="font-monospace small bg-light p-2 border rounded text-dark" id="txtEditOldName">-</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Nama Baru:</label>
                        <div class="input-group">
                            <input type="text" name="new_name" id="inpEditNewName" class="form-control" required placeholder="Contoh: bel_masuk_kantor">
                            <span class="input-group-text font-monospace text-muted" id="txtEditExt">.mp3</span>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Kategori Audio:</label>
                        <select class="form-select" name="audio_category" id="inpEditCategory">
                            <?php foreach ($audio_cat_options as $ac): ?>
                                <option value="<?= htmlspecialchars($ac['name']) ?>"><?= ucfirst(htmlspecialchars($ac['name'])) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text small">
                            *Jika nama file diubah, seluruh jadwal bel & tombol IoT yang memakainya akan otomatis disinkronkan.
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Kelola Kategori File Audio -->
<div class="modal fade" id="audioCategoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold">
                    <i class="bi bi-tags-fill text-primary me-1"></i> Kelola Kategori File Audio
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <!-- Form Tambah/Edit Kategori Cepat -->
                <form id="formAudioCategory" onsubmit="saveAudioCategory(event)" class="card p-3 bg-light border mb-3">
                    <input type="hidden" id="inpAudioCatId" value="0">
                    <span class="small fw-bold text-secondary text-uppercase mb-2" id="audioCatFormTitle">
                        <i class="bi bi-plus-circle me-1"></i> Tambah Kategori Audio Baru
                    </span>
                    <div class="row g-2 align-items-end">
                        <div class="col-12 col-sm-8">
                            <label class="form-label small fw-semibold mb-1">Nama Kategori Audio</label>
                            <input type="text" class="form-control form-control-sm" id="inpAudioCatName" placeholder="Contoh: kurir, istirahat, pengumuman" required>
                        </div>
                        <div class="col-12 col-sm-4 d-flex gap-1">
                            <button type="button" class="btn btn-light btn-sm border d-none w-50" id="btnCancelEditAudioCat" onclick="resetAudioCategoryForm()">Batal</button>
                            <button type="submit" class="btn btn-primary btn-sm w-100" id="btnSubmitAudioCat">
                                <i class="bi bi-check-lg me-1"></i> Simpan
                            </button>
                        </div>
                    </div>
                </form>

                <!-- Daftar Kategori Audio -->
                <span class="small fw-bold text-secondary text-uppercase d-block mb-2">
                    <i class="bi bi-list-ul me-1"></i> Daftar Pilihan Kategori Audio
                </span>
                <div class="list-group list-group-flush border rounded small" id="audioCategoryListContainer">
                    <!-- Dimuat via JavaScript loadAudioCategoryOptions() -->
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Tutup</button>
            </div>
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
 * Buka modal edit nama & kategori audio
 */
function openEditAudioModal(filename, currentCategory) {
    document.getElementById('inpEditOldName').value = filename;
    document.getElementById('txtEditOldName').textContent = filename;

    // Pisahkan nama dasar dan ekstensi
    const lastDot = filename.lastIndexOf('.');
    const baseName = lastDot !== -1 ? filename.substring(0, lastDot) : filename;
    const ext = lastDot !== -1 ? filename.substring(lastDot) : '';

    document.getElementById('inpEditNewName').value = baseName;
    document.getElementById('txtEditExt').textContent = ext;
    document.getElementById('inpEditCategory').value = currentCategory || 'utama';

    bootstrap.Modal.getOrCreateInstance(document.getElementById('editAudioModal')).show();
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
 * Muat daftar variabel audio ke dalam modal
 */
function loadAudioVariables() {
    const container = document.getElementById('variableListContainer');
    if (!container) return;
    container.innerHTML = '<div class="p-3 text-center text-muted"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Memuat variabel...</div>';

    fetch('api/schedule_action.php?action=get_variables')
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            container.innerHTML = `<div class="p-3 text-center text-danger">${data.message}</div>`;
            return;
        }

        const vars = data.variables || [];
        if (vars.length === 0) {
            container.innerHTML = '<div class="p-3 text-center text-muted">Belum ada variabel audio.</div>';
            return;
        }

        let html = '';
        vars.forEach(v => {
            html += `<div class="list-group-item d-flex justify-content-between align-items-center py-2 px-3">
                <div>
                    <span class="badge bg-primary font-monospace fs-6">VAR:${escapeHtml(v.var_name)}</span>
                    <span class="fw-semibold text-dark ms-2 font-monospace"><i class="bi bi-arrow-right-short"></i> ${escapeHtml(v.audio_file)}</span>
                    ${v.description ? `<span class="d-block text-muted small mt-1">${escapeHtml(v.description)}</span>` : ''}
                </div>
                <div class="btn-group btn-group-sm">
                    <button type="button" class="btn btn-outline-secondary py-0 px-2" onclick="editVariable(${v.id}, '${escapeHtml(v.var_name)}', '${escapeHtml(v.audio_file)}', '${escapeHtml(v.description || '')}')" title="Edit">
                        <i class="bi bi-pencil"></i>
                    </button>
                    <button type="button" class="btn btn-outline-danger py-0 px-2" onclick="deleteVariable(${v.id}, '${escapeHtml(v.var_name)}')" title="Hapus">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>
            </div>`;
        });
        container.innerHTML = html;
    })
    .catch(err => {
        container.innerHTML = `<div class="p-3 text-center text-danger">Koneksi terputus: ${err}</div>`;
    });
}

function resetVariableForm() {
    document.getElementById('inpVarId').value = '0';
    document.getElementById('inpVarName').value = '';
    document.getElementById('inpVarName').disabled = false;
    document.getElementById('inpVarAudio').value = '';
    document.getElementById('inpVarDesc').value = '';
    document.getElementById('varFormTitle').innerHTML = '<i class="bi bi-plus-circle me-1"></i> Tambah Variabel Audio Baru';
    document.getElementById('btnSubmitVar').innerHTML = '<i class="bi bi-check-lg me-1"></i> Simpan Variabel';
    document.getElementById('btnCancelEditVar').classList.add('d-none');
}

function editVariable(id, name, file, desc) {
    document.getElementById('inpVarId').value = id;
    document.getElementById('inpVarName').value = name;
    document.getElementById('inpVarAudio').value = file;
    document.getElementById('inpVarDesc').value = desc;
    document.getElementById('varFormTitle').innerHTML = '<i class="bi bi-pencil me-1"></i> Edit Variabel Audio';
    document.getElementById('btnSubmitVar').innerHTML = '<i class="bi bi-check-lg me-1"></i> Perbarui Variabel';
    document.getElementById('btnCancelEditVar').classList.remove('d-none');
    document.getElementById('inpVarAudio').focus();
}

function editVariableFromCard(id, name, file, desc) {
    const modalEl = document.getElementById('variableModal');
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    modal.show();
    editVariable(id, name, file, desc);
}

function saveAudioVariable(e) {
    e.preventDefault();
    const id = document.getElementById('inpVarId').value;
    const name = document.getElementById('inpVarName').value.trim();
    const audio = document.getElementById('inpVarAudio').value;
    const desc = document.getElementById('inpVarDesc').value.trim();

    const btn = document.getElementById('btnSubmitVar');
    btn.disabled = true;

    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'save_variable',
            variable_id: id,
            var_name: name,
            audio_file: audio,
            description: desc
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            resetVariableForm();
            loadAudioVariables();
            setTimeout(() => location.reload(), 1000);
        }
    })
    .catch(err => {
        showToast('Gagal menyimpan variabel: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
    });
}

function deleteVariable(id, name) {
    if (!confirm(`Hapus variabel "VAR:${name}"? Jadwal yang memakai variabel ini akan otomatis dikembalikan ke file audio fisiknya.`)) {
        return;
    }

    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'delete_variable',
            variable_id: id
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            loadAudioVariables();
            setTimeout(() => location.reload(), 1000);
        }
    })
    .catch(err => {
        showToast('Gagal menghapus variabel: ' + err, false);
    });
}

// Buka dan load data saat modal variabel dibuka
document.addEventListener('DOMContentLoaded', () => {
    const varModal = document.getElementById('variableModal');
    if (varModal) {
        varModal.addEventListener('show.bs.modal', loadAudioVariables);
    }
    const catModal = document.getElementById('audioCategoryModal');
    if (catModal) {
        catModal.addEventListener('show.bs.modal', loadAudioCategoryOptions);
    }
});

/**
 * Buka modal kelola kategori audio
 */
function openAudioCategoryModal() {
    resetAudioCategoryForm();
    loadAudioCategoryOptions();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('audioCategoryModal')).show();
}

/**
 * Memuat opsi kategori audio dari backend
 */
function loadAudioCategoryOptions() {
    const container = document.getElementById('audioCategoryListContainer');
    if (!container) return;
    container.innerHTML = '<div class="p-3 text-center text-muted"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Memuat kategori...</div>';

    fetch('api/schedule_action.php?action=get_audio_categories')
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            container.innerHTML = `<div class="p-3 text-center text-danger">${data.message}</div>`;
            return;
        }

        const cats = data.categories || [];
        if (cats.length === 0) {
            container.innerHTML = '<div class="p-3 text-center text-muted">Belum ada kategori audio.</div>';
            return;
        }

        let html = '';
        cats.forEach(c => {
            const isSystem = parseInt(c.is_system) === 1;
            const systemBadge = isSystem ? '<span class="badge bg-light text-muted border ms-1" style="font-size:0.65rem;">Bawaan</span>' : '';
            const actionBtns = isSystem ? 
                `<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" disabled title="Kategori bawaan sistem"><i class="bi bi-lock"></i></button>` :
                `<div class="btn-group btn-group-sm">
                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" onclick="editAudioCategory(${c.id}, '${escapeHtml(c.name)}')" title="Edit"><i class="bi bi-pencil"></i></button>
                    <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" onclick="deleteAudioCategory(${c.id}, '${escapeHtml(c.name)}')" title="Hapus"><i class="bi bi-trash"></i></button>
                </div>`;

            html += `<div class="list-group-item d-flex justify-content-between align-items-center py-2 px-3">
                <div>
                    <span class="fw-semibold text-dark text-capitalize">${escapeHtml(c.name)}</span>
                    ${systemBadge}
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

function resetAudioCategoryForm() {
    document.getElementById('inpAudioCatId').value = '0';
    document.getElementById('inpAudioCatName').value = '';
    document.getElementById('audioCatFormTitle').innerHTML = '<i class="bi bi-plus-circle me-1"></i> Tambah Kategori Audio Baru';
    document.getElementById('btnSubmitAudioCat').innerHTML = '<i class="bi bi-check-lg me-1"></i> Simpan';
    document.getElementById('btnCancelEditAudioCat').classList.add('d-none');
}

function editAudioCategory(id, name) {
    document.getElementById('inpAudioCatId').value = id;
    document.getElementById('inpAudioCatName').value = name;
    document.getElementById('audioCatFormTitle').innerHTML = '<i class="bi bi-pencil me-1"></i> Edit Kategori Audio';
    document.getElementById('btnSubmitAudioCat').innerHTML = '<i class="bi bi-check-lg me-1"></i> Perbarui';
    document.getElementById('btnCancelEditAudioCat').classList.remove('d-none');
    document.getElementById('inpAudioCatName').focus();
}

function saveAudioCategory(e) {
    e.preventDefault();
    const id = document.getElementById('inpAudioCatId').value;
    const name = document.getElementById('inpAudioCatName').value.trim();
    const btn = document.getElementById('btnSubmitAudioCat');
    btn.disabled = true;

    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'save_audio_category',
            category_id: id,
            name: name
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            resetAudioCategoryForm();
            loadAudioCategoryOptions();
            setTimeout(() => location.reload(), 1000);
        }
    })
    .catch(err => {
        showToast('Gagal menyimpan kategori audio: ' + err, false);
    })
    .finally(() => {
        btn.disabled = false;
    });
}

function deleteAudioCategory(id, name) {
    if (!confirm(`Hapus kategori audio "${name}"? File audio dengan kategori ini akan dialihkan ke "utama".`)) {
        return;
    }

    fetch('api/schedule_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'delete_audio_category',
            category_id: id
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success);
        if (data.success) {
            loadAudioCategoryOptions();
            setTimeout(() => location.reload(), 1000);
        }
    })
    .catch(err => {
        showToast('Gagal menghapus kategori audio: ' + err, false);
    });
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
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
