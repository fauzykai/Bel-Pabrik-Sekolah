<?php
/**
 * API Action Controller - Manajemen Jadwal
 * Melayani penambahan, pengeditan, penghapusan, dan toggle aktif/nonaktif jadwal bel.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/system.php';
require_once __DIR__ . '/../includes/prayer.php';
require_once __DIR__ . '/../includes/tts.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';

/**
 * Mengirimkan respon JSON terstruktur dan mengakhiri script
 *
 * @param bool $success Status keberhasilan
 * @param string $message Pesan informasi
 * @param array $data Data tambahan opsional
 */
function schedule_json_response($success, $message, $data = []) {
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $data));
    exit;
}

try {
    $db = get_db_connection();

    switch ($action) {
        case 'toggle_status':
            // Mengubah status aktif/nonaktif jadwal
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $db->prepare("SELECT is_active FROM schedules WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();

            if (!$row) {
                schedule_json_response(false, 'Jadwal tidak ditemukan');
            }

            $new_status = $row['is_active'] ? 0 : 1;
            $db->prepare("UPDATE schedules SET is_active = ? WHERE id = ?")->execute([$new_status, $id]);

            schedule_json_response(true, 'Status jadwal diperbarui', ['is_active' => $new_status]);
            break;

        case 'save':
            // Menyimpan jadwal baru atau memperbarui jadwal yang sudah ada (termasuk Intro, Utama, Outro, serta Waktu Sholat)
            $id = (int)($_POST['id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $time_type = trim($_POST['time_type'] ?? 'static');
            $prayer_name = strtolower(trim($_POST['prayer_name'] ?? ''));
            $prayer_offset = (int)($_POST['prayer_offset'] ?? 0);
            $time = trim($_POST['time'] ?? '');
            $days = $_POST['days'] ?? [];
            $audio_intro = trim($_POST['audio_intro'] ?? '');
            $audio_file = trim($_POST['audio_file'] ?? ''); // Audio Utama
            $audio_outro = trim($_POST['audio_outro'] ?? '');
            $category = trim($_POST['category'] ?? 'reguler');

            if ($time_type === 'prayer') {
                $valid_prayers = ['subuh', 'dzuhur', 'ashar', 'maghrib', 'isya'];
                if (!in_array($prayer_name, $valid_prayers)) {
                    $prayer_name = 'dzuhur';
                }
                // Hitung jam hari ini berdasarkan waktu sholat + offset menit
                $time = calculate_prayer_schedule_time($prayer_name, $prayer_offset);
            } else {
                $time_type = 'static';
                $prayer_name = '';
                $prayer_offset = 0;
            }

            if (empty($name) || empty($time) || empty($audio_file)) {
                schedule_json_response(false, 'Nama, Waktu, dan File Audio Utama wajib diisi');
            }

            // Normalisasi hari (jika array, gabungkan jadi string koma)
            if (is_array($days)) {
                $days_str = implode(',', $days);
            } else {
                $days_str = trim($days);
            }
            if (empty($days_str)) {
                $days_str = '1,2,3,4,5'; // Default Senin-Jumat
            }

            if ($id > 0) {
                $stmt = $db->prepare("UPDATE schedules SET name = ?, time = ?, days = ?, audio_intro = ?, audio_file = ?, audio_outro = ?, category = ?, time_type = ?, prayer_name = ?, prayer_offset = ? WHERE id = ?");
                $stmt->execute([$name, $time, $days_str, $audio_intro, $audio_file, $audio_outro, $category, $time_type, $prayer_name, $prayer_offset, $id]);
                $msg = 'Jadwal berhasil diperbarui';
            } else {
                $stmt = $db->prepare("INSERT INTO schedules (name, time, days, audio_intro, audio_file, audio_outro, category, is_active, time_type, prayer_name, prayer_offset) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)");
                $stmt->execute([$name, $time, $days_str, $audio_intro, $audio_file, $audio_outro, $category, $time_type, $prayer_name, $prayer_offset]);
                $id = (int)$db->lastInsertId();
                $msg = 'Jadwal baru berhasil ditambahkan';
            }

            schedule_json_response(true, $msg, ['id' => $id, 'computed_time' => $time]);
            break;

        case 'test_schedule':
            // Memicu tes pemutaran berurutan: Intro -> Utama -> Outro
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $db->prepare("SELECT * FROM schedules WHERE id = ?");
            $stmt->execute([$id]);
            $sch = $stmt->fetch();
            if (!$sch) {
                schedule_json_response(false, 'Jadwal tidak ditemukan');
            }

            $sequence = array_values(array_filter([$sch['audio_intro'], $sch['audio_file'], $sch['audio_outro']]));
            $seq_str = implode('|', $sequence);
            queue_audio_play($seq_str, 'Tes Jadwal: ' . $sch['name'], 'test');

            if (!is_worker_running()) {
                foreach ($sequence as $f) {
                    play_audio_direct($f);
                    usleep(300000);
                }
            }
            schedule_json_response(true, 'Memutar rangkaian bel: ' . $sch['name']);
            break;

        case 'generate_tts':
            // Menghasilkan file audio dari teks menggunakan salah satu dari 3 opsi engine TTS
            $engine = trim($_POST['engine'] ?? 'google_online');
            $text = trim($_POST['text'] ?? '');
            $lang = trim($_POST['lang'] ?? 'id');

            if (empty($text)) {
                schedule_json_response(false, 'Teks ucapan tidak boleh kosong');
            }

            if ($engine === 'google_online') {
                $res = TTSHelper::generateGoogleTTS($text, $lang);
            } elseif ($engine === 'offline_stb') {
                $res = TTSHelper::generateOfflineTTS($text, $lang);
            } else {
                schedule_json_response(false, 'Engine TTS tidak dikenal');
            }

            if ($res['success']) {
                schedule_json_response(true, $res['message'], ['filename' => $res['filename']]);
            } else {
                schedule_json_response(false, $res['message']);
            }
            break;

        case 'upload_browser_tts':
            // Menerima file audio rekaman Web Speech API dari browser client
            if (!isset($_FILES['audio_blob'])) {
                schedule_json_response(false, 'Tidak ada file rekaman suara yang diterima');
            }
            $label = trim($_POST['label'] ?? 'suara_hp');
            $res = TTSHelper::saveBrowserTTSAudio($_FILES['audio_blob'], $label);
            if ($res['success']) {
                schedule_json_response(true, $res['message'], ['filename' => $res['filename']]);
            } else {
                schedule_json_response(false, $res['message']);
            }
            break;

        case 'upload_audio_file':
            // Upload file audio langsung dari modal jadwal (AJAX)
            if (!isset($_FILES['audio_file'])) {
                schedule_json_response(false, 'Tidak ada file audio yang diunggah');
            }

            $file = $_FILES['audio_file'];
            if ($file['error'] !== UPLOAD_ERR_OK) {
                schedule_json_response(false, 'Gagal mengunggah file (Kode error: ' . $file['error'] . ')');
            }

            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['mp3', 'wav', 'ogg'])) {
                schedule_json_response(false, 'Format tidak didukung. Harap gunakan file .mp3, .wav, atau .ogg');
            }

            $audio_dir = __DIR__ . '/../uploads/audio';
            if (!is_dir($audio_dir)) {
                mkdir($audio_dir, 0777, true);
            }

            $clean_name = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $file['name']);
            $target = $audio_dir . '/' . $clean_name;

            if (move_uploaded_file($file['tmp_name'], $target)) {
                // Simpan kategori audio default 'utama' jika belum ada
                set_audio_category($clean_name, 'utama');
                schedule_json_response(true, "File audio '{$clean_name}' berhasil diunggah!", [
                    'filename' => $clean_name
                ]);
            } else {
                schedule_json_response(false, 'Gagal menyimpan file audio ke server');
            }
            break;

        case 'delete':
            // Menghapus jadwal
            $id = (int)($_POST['id'] ?? 0);
            $db->prepare("DELETE FROM schedules WHERE id = ?")->execute([$id]);
            schedule_json_response(true, 'Jadwal berhasil dihapus');
            break;

        case 'get_categories':
            // Mengambil seluruh kategori
            $categories = get_all_categories();
            schedule_json_response(true, 'Kategori berhasil dimuat', ['categories' => $categories]);
            break;

        case 'save_category':
            // Menambah atau memperbarui nama kategori
            $cat_id = (int)($_POST['category_id'] ?? 0);
            $cat_name = trim($_POST['name'] ?? '');
            $cat_slug = trim($_POST['slug'] ?? '');

            if (empty($cat_name)) {
                schedule_json_response(false, 'Nama kategori wajib diisi');
            }

            // Jika slug kosong, generate otomatis dari nama (hanya huruf, angka, underscore)
            if (empty($cat_slug)) {
                $cat_slug = preg_replace('/[^a-z0-9_]+/i', '_', strtolower($cat_name));
                $cat_slug = trim($cat_slug, '_');
            } else {
                $cat_slug = preg_replace('/[^a-z0-9_]+/i', '_', strtolower($cat_slug));
                $cat_slug = trim($cat_slug, '_');
            }

            if (empty($cat_slug)) {
                schedule_json_response(false, 'Slug kategori tidak valid');
            }

            if ($cat_id > 0) {
                // Edit kategori yang ada
                $stmt_chk = $db->prepare("SELECT * FROM categories WHERE id = ?");
                $stmt_chk->execute([$cat_id]);
                $existing = $stmt_chk->fetch(PDO::FETCH_ASSOC);
                if (!$existing) {
                    schedule_json_response(false, 'Kategori tidak ditemukan');
                }

                // Cek keunikan slug jika diubah
                $stmt_slug = $db->prepare("SELECT id FROM categories WHERE slug = ? AND id != ?");
                $stmt_slug->execute([$cat_slug, $cat_id]);
                if ($stmt_slug->fetch()) {
                    schedule_json_response(false, "Kode slug '{$cat_slug}' sudah digunakan oleh kategori lain");
                }

                $old_slug = $existing['slug'];
                $stmt_upd = $db->prepare("UPDATE categories SET name = ?, slug = ? WHERE id = ?");
                $stmt_upd->execute([$cat_name, $cat_slug, $cat_id]);

                // Jika slug berubah, update juga jadwal bel yang memakai slug lama
                if ($old_slug !== $cat_slug) {
                    $db->prepare("UPDATE schedules SET category = ? WHERE category = ?")->execute([$cat_slug, $old_slug]);
                    // Update active_category jika sedang aktif
                    if (get_setting('active_category') === $old_slug) {
                        set_setting('active_category', $cat_slug);
                    }
                }

                schedule_json_response(true, "Kategori '{$cat_name}' berhasil diperbarui", [
                    'category' => ['id' => $cat_id, 'name' => $cat_name, 'slug' => $cat_slug]
                ]);
            } else {
                // Tambah kategori baru
                $stmt_slug = $db->prepare("SELECT id FROM categories WHERE slug = ?");
                $stmt_slug->execute([$cat_slug]);
                if ($stmt_slug->fetch()) {
                    schedule_json_response(false, "Kode slug '{$cat_slug}' sudah ada. Silakan gunakan nama/kode lain.");
                }

                $stmt_ins = $db->prepare("INSERT INTO categories (slug, name, is_system) VALUES (?, ?, 0)");
                $stmt_ins->execute([$cat_slug, $cat_name]);
                $new_id = (int)$db->lastInsertId();

                schedule_json_response(true, "Kategori baru '{$cat_name}' berhasil ditambahkan", [
                    'category' => ['id' => $new_id, 'name' => $cat_name, 'slug' => $cat_slug, 'is_system' => 0]
                ]);
            }
            break;

        case 'delete_category':
            // Menghapus kategori kustom
            $cat_id = (int)($_POST['category_id'] ?? 0);
            $stmt_cat = $db->prepare("SELECT * FROM categories WHERE id = ?");
            $stmt_cat->execute([$cat_id]);
            $cat = $stmt_cat->fetch(PDO::FETCH_ASSOC);

            if (!$cat) {
                schedule_json_response(false, 'Kategori tidak ditemukan');
            }

            if (!empty($cat['is_system'])) {
                schedule_json_response(false, 'Kategori sistem tidak dapat dihapus');
            }

            // Pindahkan jadwal yang memakai kategori ini ke 'reguler' agar tidak hilang
            $db->prepare("UPDATE schedules SET category = 'reguler' WHERE category = ?")->execute([$cat['slug']]);

            // Jika kategori aktif adalah kategori yang dihapus, kembalikan ke 'reguler'
            if (get_setting('active_category') === $cat['slug']) {
                set_setting('active_category', 'reguler');
            }

            $db->prepare("DELETE FROM categories WHERE id = ?")->execute([$cat_id]);
            schedule_json_response(true, "Kategori '{$cat['name']}' berhasil dihapus (Jadwal terkait dipindahkan ke Reguler)");
            break;

        case 'get_variables':
            // Mengambil seluruh variabel audio
            $variables = get_all_audio_variables();
            schedule_json_response(true, 'Variabel audio berhasil dimuat', ['variables' => $variables]);
            break;

        case 'save_variable':
            // Menambah atau mengupdate variabel audio
            $var_id = (int)($_POST['variable_id'] ?? 0);
            $var_name = strtoupper(trim($_POST['var_name'] ?? ''));
            // Bersihkan format variabel (hanya huruf besar, angka, underscore)
            $var_name = preg_replace('/[^A-Z0-9_]/', '', $var_name);
            $audio_file = trim($_POST['audio_file'] ?? '');
            $desc = trim($_POST['description'] ?? '');

            if (empty($var_name) || empty($audio_file)) {
                schedule_json_response(false, 'Nama Variabel dan File Audio Target wajib diisi');
            }

            // Pastikan file audio ada
            $audio_path = __DIR__ . '/../uploads/audio/' . basename($audio_file);
            if (!file_exists($audio_path)) {
                schedule_json_response(false, "File audio '{$audio_file}' tidak ditemukan di folder uploads/audio/");
            }

            if ($var_id > 0) {
                // Edit variabel
                $stmt_chk = $db->prepare("SELECT * FROM audio_variables WHERE id = ?");
                $stmt_chk->execute([$var_id]);
                $existing = $stmt_chk->fetch(PDO::FETCH_ASSOC);
                if (!$existing) {
                    schedule_json_response(false, 'Variabel tidak ditemukan');
                }

                $stmt_chk_name = $db->prepare("SELECT id FROM audio_variables WHERE UPPER(var_name) = UPPER(?) AND id != ?");
                $stmt_chk_name->execute([$var_name, $var_id]);
                if ($stmt_chk_name->fetch()) {
                    schedule_json_response(false, "Variabel '{$var_name}' sudah ada.");
                }

                $stmt_upd = $db->prepare("UPDATE audio_variables SET var_name = ?, audio_file = ?, description = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                $stmt_upd->execute([$var_name, $audio_file, $desc, $var_id]);

                // Jika nama variabel diubah, update juga referensi di schedules dan iot_buttons
                $old_ref = 'VAR:' . $existing['var_name'];
                $new_ref = 'VAR:' . $var_name;
                if ($old_ref !== $new_ref) {
                    $db->prepare("UPDATE schedules SET audio_file = ? WHERE audio_file = ?")->execute([$new_ref, $old_ref]);
                    $db->prepare("UPDATE schedules SET audio_intro = ? WHERE audio_intro = ?")->execute([$new_ref, $old_ref]);
                    $db->prepare("UPDATE schedules SET audio_outro = ? WHERE audio_outro = ?")->execute([$new_ref, $old_ref]);
                    $db->prepare("UPDATE iot_buttons SET audio_file = ? WHERE audio_file = ?")->execute([$new_ref, $old_ref]);
                    $db->prepare("UPDATE iot_buttons SET audio_intro = ? WHERE audio_intro = ?")->execute([$new_ref, $old_ref]);
                    $db->prepare("UPDATE iot_buttons SET audio_outro = ? WHERE audio_outro = ?")->execute([$new_ref, $old_ref]);
                }

                schedule_json_response(true, "Variabel '{$var_name}' berhasil diperbarui -> {$audio_file}");
            } else {
                // Tambah baru
                $stmt_chk_name = $db->prepare("SELECT id FROM audio_variables WHERE UPPER(var_name) = UPPER(?)");
                $stmt_chk_name->execute([$var_name]);
                if ($stmt_chk_name->fetch()) {
                    schedule_json_response(false, "Variabel '{$var_name}' sudah terdaftar. Gunakan nama lain.");
                }

                $stmt_ins = $db->prepare("INSERT INTO audio_variables (var_name, audio_file, description) VALUES (?, ?, ?)");
                $stmt_ins->execute([$var_name, $audio_file, $desc]);

                schedule_json_response(true, "Variabel '{$var_name}' berhasil ditambahkan -> {$audio_file}");
            }
            break;

        case 'delete_variable':
            // Menghapus variabel audio
            $var_id = (int)($_POST['variable_id'] ?? 0);
            $stmt_chk = $db->prepare("SELECT * FROM audio_variables WHERE id = ?");
            $stmt_chk->execute([$var_id]);
            $existing = $stmt_chk->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                schedule_json_response(false, 'Variabel tidak ditemukan');
            }

            // Ubah jadwal & tombol yang menggunakan VAR ini menjadi file fisik aslinya agar tetap bunyi normal
            $ref = 'VAR:' . $existing['var_name'];
            $target_file = $existing['audio_file'];
            $db->prepare("UPDATE schedules SET audio_file = ? WHERE audio_file = ?")->execute([$target_file, $ref]);
            $db->prepare("UPDATE schedules SET audio_intro = ? WHERE audio_intro = ?")->execute([$target_file, $ref]);
            $db->prepare("UPDATE schedules SET audio_outro = ? WHERE audio_outro = ?")->execute([$target_file, $ref]);
            $db->prepare("UPDATE iot_buttons SET audio_file = ? WHERE audio_file = ?")->execute([$target_file, $ref]);
            $db->prepare("UPDATE iot_buttons SET audio_intro = ? WHERE audio_intro = ?")->execute([$target_file, $ref]);
            $db->prepare("UPDATE iot_buttons SET audio_outro = ? WHERE audio_outro = ?")->execute([$target_file, $ref]);

            $db->prepare("DELETE FROM audio_variables WHERE id = ?")->execute([$var_id]);
            schedule_json_response(true, "Variabel '{$existing['var_name']}' dihapus. Jadwal yang memakainya dikembalikan ke file fisik '{$target_file}'");
            break;

        case 'get_audio_categories':
            // Mengambil daftar master kategori file audio
            $categories = get_audio_category_options();
            schedule_json_response(true, 'Kategori audio berhasil dimuat', ['categories' => $categories]);
            break;

        case 'save_audio_category':
            // Menambah atau mengupdate nama kategori file audio
            $cat_id = (int)($_POST['category_id'] ?? 0);
            $cat_name = strtolower(trim($_POST['name'] ?? ''));

            if (empty($cat_name)) {
                schedule_json_response(false, 'Nama kategori audio tidak boleh kosong');
            }

            if ($cat_id > 0) {
                $stmt_chk = $db->prepare("SELECT * FROM audio_categories WHERE id = ?");
                $stmt_chk->execute([$cat_id]);
                $existing = $stmt_chk->fetch(PDO::FETCH_ASSOC);
                if (!$existing) {
                    schedule_json_response(false, 'Kategori tidak ditemukan');
                }

                $stmt_name = $db->prepare("SELECT id FROM audio_categories WHERE LOWER(name) = ? AND id != ?");
                $stmt_name->execute([$cat_name, $cat_id]);
                if ($stmt_name->fetch()) {
                    schedule_json_response(false, "Kategori '{$cat_name}' sudah ada.");
                }

                $old_name = $existing['name'];
                $db->prepare("UPDATE audio_categories SET name = ? WHERE id = ?")->execute([$cat_name, $cat_id]);
                // Update file-file audio yang memiliki kategori ini
                $db->prepare("UPDATE audio_file_meta SET category = ? WHERE category = ?")->execute([$cat_name, $old_name]);

                schedule_json_response(true, "Kategori audio '{$cat_name}' berhasil diperbarui");
            } else {
                $stmt_name = $db->prepare("SELECT id FROM audio_categories WHERE LOWER(name) = ?");
                $stmt_name->execute([$cat_name]);
                if ($stmt_name->fetch()) {
                    schedule_json_response(false, "Kategori '{$cat_name}' sudah terdaftar.");
                }

                $db->prepare("INSERT INTO audio_categories (name, is_system) VALUES (?, 0)")->execute([$cat_name]);
                schedule_json_response(true, "Kategori audio baru '{$cat_name}' berhasil ditambahkan");
            }
            break;

        case 'delete_audio_category':
            // Menghapus kategori audio kustom
            $cat_id = (int)($_POST['category_id'] ?? 0);
            $stmt_chk = $db->prepare("SELECT * FROM audio_categories WHERE id = ?");
            $stmt_chk->execute([$cat_id]);
            $existing = $stmt_chk->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                schedule_json_response(false, 'Kategori tidak ditemukan');
            }
            if (!empty($existing['is_system'])) {
                schedule_json_response(false, 'Kategori bawaan sistem tidak dapat dihapus');
            }

            // Kembalikan audio yang memakai kategori ini ke 'utama'
            $db->prepare("UPDATE audio_file_meta SET category = 'utama' WHERE category = ?")->execute([$existing['name']]);
            $db->prepare("DELETE FROM audio_categories WHERE id = ?")->execute([$cat_id]);

            schedule_json_response(true, "Kategori '{$existing['name']}' dihapus. File yang memakainya dialihkan ke 'utama'");
            break;

        case 'export_schedules':
            // Export jadwal bel (JSON saja atau ZIP dengan file audio)
            $with_audio = !empty($_GET['with_audio']) || !empty($_POST['with_audio']);

            // Ambil semua jadwal
            $schedules = $db->query("SELECT * FROM schedules ORDER BY time ASC")->fetchAll(PDO::FETCH_ASSOC);
            $categories_list = $db->query("SELECT slug, name, is_system FROM categories ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $audio_vars = $db->query("SELECT var_name, audio_file, description FROM audio_variables ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

            $export_data = [
                'app' => 'School Factory Bell',
                'version' => '2.0',
                'exported_at' => date('Y-m-d H:i:s'),
                'with_audio' => $with_audio,
                'categories' => $categories_list,
                'audio_variables' => $audio_vars,
                'schedules' => $schedules
            ];

            $json_content = json_encode($export_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            $date_str = date('Ymd_His');

            if (!$with_audio) {
                // Export hanya file JSON jadwal
                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="jadwal_bel_' . $date_str . '.json"');
                echo $json_content;
                exit;
            }

            // Export ZIP lengkap dengan file audio
            if (!class_exists('ZipArchive')) {
                schedule_json_response(false, 'PHP ZipArchive extension tidak tersedia di server');
            }

            $zip_filename = 'jadwal_bel_dengan_audio_' . $date_str . '.zip';
            $temp_zip = tempnam(sys_get_temp_dir(), 'bell_zip_');
            $zip = new ZipArchive();
            if ($zip->open($temp_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                schedule_json_response(false, 'Gagal membuat file ZIP export');
            }

            // Masukkan data JSON jadwal ke dalam ZIP
            $zip->addFromString('schedules.json', $json_content);

            // Kumpulkan file-file audio yang dirujuk oleh jadwal atau variabel
            $needed_audios = [];
            foreach ($schedules as $s) {
                foreach (['audio_intro', 'audio_file', 'audio_outro'] as $k) {
                    $raw = trim($s[$k] ?? '');
                    if (!empty($raw)) {
                        $resolved = resolve_audio_file($raw);
                        $needed_audios[$resolved] = true;
                    }
                }
            }
            foreach ($audio_vars as $v) {
                if (!empty($v['audio_file'])) {
                    $needed_audios[$v['audio_file']] = true;
                }
            }

            $audio_dir = __DIR__ . '/../uploads/audio/';
            foreach (array_keys($needed_audios) as $audio_name) {
                $file_path = $audio_dir . basename($audio_name);
                if (file_exists($file_path) && is_file($file_path)) {
                    $zip->addFile($file_path, 'audio/' . basename($audio_name));
                }
            }

            $zip->close();

            // Kirim file ZIP ke browser
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $zip_filename . '"');
            header('Content-Length: ' . filesize($temp_zip));
            header('Pragma: no-cache');
            header('Expires: 0');
            readfile($temp_zip);
            @unlink($temp_zip);
            exit;

        case 'import_schedules':
            // Import jadwal bel dari file JSON atau ZIP
            if (!isset($_FILES['import_file'])) {
                schedule_json_response(false, 'Tidak ada file backup yang diunggah');
            }

            $file = $_FILES['import_file'];
            if ($file['error'] !== UPLOAD_ERR_OK) {
                schedule_json_response(false, 'Gagal mengunggah file (Kode error: ' . $file['error'] . ')');
            }

            $import_mode = $_POST['import_mode'] ?? 'merge'; // 'merge' (gabung) atau 'replace' (timpa semua jadwal lama)
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

            $json_str = '';
            $extracted_audios = 0;

            if ($ext === 'json') {
                $json_str = file_get_contents($file['tmp_name']);
            } elseif ($ext === 'zip') {
                if (!class_exists('ZipArchive')) {
                    schedule_json_response(false, 'PHP ZipArchive extension tidak tersedia di server');
                }

                $zip = new ZipArchive();
                if ($zip->open($file['tmp_name']) !== true) {
                    schedule_json_response(false, 'File ZIP korup atau tidak valid');
                }

                $json_str = $zip->getFromName('schedules.json');
                if ($json_str === false) {
                    $zip->close();
                    schedule_json_response(false, 'Format ZIP tidak valid (file schedules.json tidak ditemukan di dalam arsip)');
                }

                // Ekstrak file audio ke uploads/audio/
                $audio_dir = __DIR__ . '/../uploads/audio/';
                if (!is_dir($audio_dir)) {
                    mkdir($audio_dir, 0777, true);
                }

                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry_name = $zip->getNameIndex($i);
                    if (strpos($entry_name, 'audio/') === 0 && strlen($entry_name) > 6) {
                        $audio_basename = basename($entry_name);
                        $target_path = $audio_dir . $audio_basename;
                        $content = $zip->getFromIndex($i);
                        if ($content !== false && !empty($audio_basename)) {
                            file_put_contents($target_path, $content);
                            $extracted_audios++;
                        }
                    }
                }
                $zip->close();
            } else {
                schedule_json_response(false, 'Format file harus berupa .json atau .zip');
            }

            $data = json_decode($json_str, true);
            if (!is_array($data) || !isset($data['schedules']) || !is_array($data['schedules'])) {
                schedule_json_response(false, 'Struktur file backup tidak valid atau tidak memiliki data jadwal');
            }

            $db->beginTransaction();
            try {
                // 1. Jika mode replace: hapus seluruh jadwal lama
                if ($import_mode === 'replace') {
                    $db->exec("DELETE FROM schedules");
                }

                // 2. Import Kategori jika ada
                if (!empty($data['categories']) && is_array($data['categories'])) {
                    $stmt_cat = $db->prepare("INSERT OR IGNORE INTO categories (slug, name, is_system) VALUES (?, ?, ?)");
                    foreach ($data['categories'] as $cat) {
                        if (!empty($cat['slug']) && !empty($cat['name'])) {
                            $stmt_cat->execute([$cat['slug'], $cat['name'], $cat['is_system'] ?? 0]);
                        }
                    }
                }

                // 3. Import Variabel Audio jika ada
                if (!empty($data['audio_variables']) && is_array($data['audio_variables'])) {
                    $stmt_var = $db->prepare("INSERT INTO audio_variables (var_name, audio_file, description) VALUES (?, ?, ?)
                                              ON CONFLICT(var_name) DO UPDATE SET audio_file = excluded.audio_file, description = excluded.description, updated_at = CURRENT_TIMESTAMP");
                    foreach ($data['audio_variables'] as $v) {
                        if (!empty($v['var_name']) && !empty($v['audio_file'])) {
                            $stmt_var->execute([$v['var_name'], $v['audio_file'], $v['description'] ?? '']);
                        }
                    }
                }

                // 4. Import Jadwal
                $stmt_insert = $db->prepare("INSERT INTO schedules (name, time, days, audio_intro, audio_file, audio_outro, category, is_active, play_duration, time_type, prayer_name, prayer_offset) 
                                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

                $imported_count = 0;
                foreach ($data['schedules'] as $s) {
                    $name = trim($s['name'] ?? 'Jadwal Import');
                    $time = trim($s['time'] ?? '07:00');
                    $days = trim($s['days'] ?? '1,2,3,4,5');
                    $intro = trim($s['audio_intro'] ?? '');
                    $main = trim($s['audio_file'] ?? '');
                    $outro = trim($s['audio_outro'] ?? '');
                    $category = trim($s['category'] ?? 'reguler');
                    $active = isset($s['is_active']) ? (int)$s['is_active'] : 1;
                    $duration = (int)($s['play_duration'] ?? 0);
                    $time_type = trim($s['time_type'] ?? 'static');
                    $prayer_name = trim($s['prayer_name'] ?? '');
                    $prayer_offset = (int)($s['prayer_offset'] ?? 0);

                    if (empty($main)) {
                        continue; // Lewati jadwal tanpa audio utama
                    }

                    $stmt_insert->execute([$name, $time, $days, $intro, $main, $outro, $category, $active, $duration, $time_type, $prayer_name, $prayer_offset]);
                    $imported_count++;
                }

                $db->commit();

                $msg = "Berhasil mengimpor {$imported_count} jadwal";
                if ($extracted_audios > 0) {
                    $msg .= " beserta {$extracted_audios} file audio";
                }
                $msg .= $import_mode === 'replace' ? " (mode Timpa Semua)." : " (mode Gabung).";

                schedule_json_response(true, $msg, [
                    'imported_count' => $imported_count,
                    'extracted_audios' => $extracted_audios
                ]);
            } catch (Exception $e) {
                $db->rollBack();
                schedule_json_response(false, 'Gagal mengimpor jadwal: ' . $e->getMessage());
            }
            break;

        default:
            schedule_json_response(false, 'Aksi jadwal tidak valid');
            break;
    }
} catch (Exception $e) {
    schedule_json_response(false, 'Kesalahan: ' . $e->getMessage());
}
