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

        default:
            schedule_json_response(false, 'Aksi jadwal tidak valid');
            break;
    }
} catch (Exception $e) {
    schedule_json_response(false, 'Kesalahan: ' . $e->getMessage());
}
