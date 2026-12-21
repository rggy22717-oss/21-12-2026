<?php
/**
 * Plugin Name: CMS Backup Manager
 * Description: Scheduled database and full-site backups with rotation, status checks and email alerts.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: учебный проект
 */
if (!defined('ABSPATH')) exit;

final class CMS_Backup_Manager {
    const DB_HOOK = 'cbm_daily_database_backup';
    const FULL_HOOK = 'cbm_weekly_full_backup';
    const OPTION = 'cbm_settings';
    const LAST = 'cbm_last_result';

    public static function boot() {
        add_filter('cron_schedules', [__CLASS__, 'schedules']);
        add_action(self::DB_HOOK, [__CLASS__, 'run_database_backup']);
        add_action(self::FULL_HOOK, [__CLASS__, 'run_full_backup']);
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_cbm_save', [__CLASS__, 'save']);
        add_action('admin_post_cbm_run', [__CLASS__, 'run_now']);
        add_action('admin_notices', [__CLASS__, 'notice']);
    }

    public static function activate() {
        self::schedule();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::DB_HOOK);
        wp_clear_scheduled_hook(self::FULL_HOOK);
    }

    private static function defaults() {
        return ['retention' => 14, 'email' => get_option('admin_email'), 'enabled' => 1];
    }

    private static function settings() {
        return wp_parse_args(get_option(self::OPTION, []), self::defaults());
    }

    public static function schedules($schedules) {
        $schedules['cbm_weekly'] = ['interval' => 7 * DAY_IN_SECONDS, 'display' => 'Once weekly'];
        return $schedules;
    }

    private static function schedule() {
        $s = self::settings();
        if (!$s['enabled']) return;
        if (!wp_next_scheduled(self::DB_HOOK)) wp_schedule_event(strtotime('tomorrow 02:00'), 'daily', self::DB_HOOK);
        if (!wp_next_scheduled(self::FULL_HOOK)) wp_schedule_event(strtotime('next sunday 03:00'), 'cbm_weekly', self::FULL_HOOK);
    }

    private static function directory() {
        $u = wp_upload_dir();
        $dir = trailingslashit($u['basedir']) . 'cms-backups';
        if (!file_exists($dir)) wp_mkdir_p($dir);
        if (!file_exists($dir . '/index.php')) file_put_contents($dir . '/index.php', "<?php http_response_code(404);");
        if (!file_exists($dir . '/.htaccess')) file_put_contents($dir . '/.htaccess', "Deny from all\n");
        return $dir;
    }

    public static function run_database_backup() { self::create_backup('database'); }
    public static function run_full_backup() { self::create_backup('full'); }

    private static function create_backup($type) {
        if (!class_exists('ZipArchive')) return self::fail('Для создания архива требуется расширение PHP ZipArchive.');
        if (!function_exists('set_time_limit')) { /* hosting may restrict execution time */ }
        $dir = self::directory();
        if (!is_writable($dir)) return self::fail('Каталог резервных копий недоступен для записи.');
        $stamp = gmdate('Y-m-d_H-i-s');
        $file = $dir . '/cms-' . $type . '-' . $stamp . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return self::fail('Не удалось создать ZIP-архив.');
        try {
            $sql = self::database_dump();
            $zip->addFromString('database.sql', $sql);
            if ($type === 'full') {
                $root = realpath(ABSPATH);
                $backup_real = realpath($dir);
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
                foreach ($iterator as $item) {
                    if (!$item->isFile()) continue;
                    $path = $item->getRealPath();
                    if ($backup_real && strpos($path, $backup_real) === 0) continue;
                    if (strpos($path, DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR) !== false) continue;
                    $relative = ltrim(str_replace($root, '', $path), DIRECTORY_SEPARATOR);
                    $zip->addFile($path, 'site/' . $relative);
                }
            }
            $zip->close();
            if (!is_file($file) || filesize($file) < 100) return self::fail('Архив создан, но проверка размера не пройдена.');
            $test = new ZipArchive();
            if ($test->open($file) !== true || $test->numFiles < 1) { @unlink($file); return self::fail('Проверка целостности ZIP не пройдена.'); }
            $test->close();
            update_option(self::LAST, ['status'=>'success','type'=>$type,'file'=>basename($file),'size'=>filesize($file),'time'=>current_time('mysql'),'message'=>'Архив создан и проверен.']);
            self::rotate();
            self::notify('Резервная копия CMS создана', 'Тип: '.$type.'; файл: '.basename($file).'; размер: '.size_format(filesize($file)));
            return true;
        } catch (Throwable $e) {
            $zip->close();
            @unlink($file);
            return self::fail($e->getMessage());
        }
    }

    private static function database_dump() {
        global $wpdb;
        $out = "-- CMS database backup\nSET FOREIGN_KEY_CHECKS=0;\n";
        foreach ($wpdb->get_col('SHOW TABLES') as $table) {
            $create = $wpdb->get_row("SHOW CREATE TABLE `$table`", ARRAY_N);
            if (!$create) continue;
            $out .= "\nDROP TABLE IF EXISTS `$table`;\n".$create[1].";\n";
            $rows = $wpdb->get_results("SELECT * FROM `$table`", ARRAY_A);
            foreach ($rows as $row) {
                $values = [];
                foreach ($row as $value) $values[] = is_null($value) ? 'NULL' : "'" . esc_sql($value) . "'";
                $out .= "INSERT INTO `$table` VALUES (".implode(',', $values).");\n";
            }
        }
        return $out . "SET FOREIGN_KEY_CHECKS=1;\n";
    }

    private static function rotate() {
        $keep = max(2, min(60, (int) self::settings()['retention']));
        $files = glob(self::directory() . '/cms-*.zip');
        if (!$files || count($files) <= $keep) return;
        usort($files, function($a,$b){ return filemtime($b) <=> filemtime($a); });
        foreach (array_slice($files, $keep) as $old) @unlink($old);
    }

    private static function fail($message) {
        update_option(self::LAST, ['status'=>'error','time'=>current_time('mysql'),'message'=>$message]);
        self::notify('Ошибка резервного копирования CMS', $message);
        return false;
    }

    private static function notify($subject, $body) {
        $email = sanitize_email(self::settings()['email']);
        if ($email && is_email($email)) wp_mail($email, '[CMS Backup] '.$subject, $body);
    }

    public static function menu() {
        add_menu_page('CMS Backup', 'CMS Backup', 'manage_options', 'cbm', [__CLASS__, 'page'], 'dashicons-backup');
    }

    public static function save() {
        if (!current_user_can('manage_options')) wp_die('Недостаточно прав.');
        check_admin_referer('cbm_save');
        $old = self::settings();
        $enabled = isset($_POST['enabled']) ? 1 : 0;
        update_option(self::OPTION, ['enabled'=>$enabled,'retention'=>max(2,min(60,absint($_POST['retention'] ?? 14))),'email'=>sanitize_email(wp_unslash($_POST['email'] ?? $old['email']))]);
        wp_clear_scheduled_hook(self::DB_HOOK); wp_clear_scheduled_hook(self::FULL_HOOK);
        if ($enabled) self::schedule();
        wp_safe_redirect(admin_url('admin.php?page=cbm&saved=1')); exit;
    }

    public static function run_now() {
        if (!current_user_can('manage_options')) wp_die('Недостаточно прав.');
        check_admin_referer('cbm_run');
        self::create_backup(sanitize_key($_POST['type'] ?? 'database') === 'full' ? 'full' : 'database');
        wp_safe_redirect(admin_url('admin.php?page=cbm&ran=1')); exit;
    }

    public static function notice() {
        if (!isset($_GET['page']) || $_GET['page'] !== 'cbm') return;
        if (isset($_GET['saved'])) echo '<div class="notice notice-success"><p>Настройки сохранены.</p></div>';
        if (isset($_GET['ran'])) echo '<div class="notice notice-info"><p>Задание запущено. Результат указан ниже.</p></div>';
    }

    public static function page() {
        if (!current_user_can('manage_options')) return;
        $s = self::settings(); $last = get_option(self::LAST, []);
        $files = glob(self::directory().'/cms-*.zip') ?: [];
        usort($files, function($a,$b){ return filemtime($b) <=> filemtime($a); });
        echo '<div class="wrap"><h1>CMS Backup Manager</h1><p>Ежедневная база данных — 02:00; еженедельный полный архив — воскресенье, 03:00 (время планировщика WordPress).</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="cbm_save">'; wp_nonce_field('cbm_save');
        echo '<p><label><input type="checkbox" name="enabled" value="1" '.checked(1,$s['enabled'],false).'> Автоматическое расписание включено</label></p>';
        echo '<p>Хранить последние архивы: <input type="number" min="2" max="60" name="retention" value="'.esc_attr($s['retention']).'"></p>';
        echo '<p>Email для уведомлений: <input type="email" name="email" value="'.esc_attr($s['email']).'" class="regular-text"></p><p><button class="button button-primary">Сохранить настройки</button></p></form>';
        echo '<h2>Запустить вручную</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('cbm_run'); echo '<input type="hidden" name="action" value="cbm_run"><button class="button" name="type" value="database">Копия базы данных</button> <button class="button" name="type" value="full">Полная копия сайта</button></form>';
        echo '<h2>Последний результат</h2><p>'.(isset($last['status']) ? esc_html($last['status'].' — '.($last['time'] ?? '').' — '.($last['message'] ?? '')) : 'Задания ещё не запускались.').'</p>';
        echo '<h2>Архивы ('.count($files).')</h2><ul>'; foreach (array_slice($files,0,20) as $f) echo '<li>'.esc_html(basename($f)).' — '.size_format(filesize($f)).'</li>'; echo '</ul>';
        echo '<p><strong>Важно:</strong> каталог uploads/cms-backups защищён от прямого HTTP-доступа правилами сервера. Для отказоустойчивости регулярно переносите копии во внешнее хранилище. Перед эксплуатацией проверьте восстановление на тестовой копии.</p></div>';
    }
}
CMS_Backup_Manager::boot();
register_activation_hook(__FILE__, ['CMS_Backup_Manager','activate']);
register_deactivation_hook(__FILE__, ['CMS_Backup_Manager','deactivate']);
