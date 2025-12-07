<?php
/**
 * Plugin Name: 重定向规则
 * Plugin URI: https://github.com/etcis/rewrite-rules-manager
 * Description: 管理 WordPress 重写规则和301重定向，提供刷新重写规则、检查功能和重定向管理
 * Version: 1.0.0
 * Author: 阿猎
 * Author URI: https://www.etcis.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: qingfeng-rewrite-rules-manager
 * Domain Path: /languages
 */

// 防止直接访问
if (!defined('ABSPATH')) {
    exit;
}

/**
 * 主插件类
 */
class Qingfeng_Rewrite_Rules_Manager {
    
    /**
     * 单例实例
     */
    private static $instance = null;
    
    /**
     * 获取单例实例
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * 数据库表名
     */
    private $redirects_table;
    
    /**
     * 404日志表名
     */
    private $errors_404_table;
    
    /**
     * 重定向访问日志表名
     */
    private $redirect_logs_table;
    
    /**
     * 404详细日志表名
     */
    private $logs_404_table;
    
    /**
     * Redirections 插件表名
     */
    private $redirections_table;
    
    /**
     * 是否检测到 Redirections 插件
     */
    private $has_redirections_plugin = false;
    
    /**
     * 构造函数
     */
    private function __construct() {
        global $wpdb;
        $this->redirects_table = $wpdb->prefix . 'qingfeng_redirects';
        $this->errors_404_table = $wpdb->prefix . 'qingfeng_404_errors';
        $this->redirect_logs_table = $wpdb->prefix . 'qingfeng_redirect_logs';
        $this->logs_404_table = $wpdb->prefix . 'qingfeng_404_logs';
        $this->redirections_table = $wpdb->prefix . 'redirection_items';
        $this->action_logs_table = $wpdb->prefix . 'qingfeng_action_logs';
        
        // 检查 Redirections 插件是否存在
        $this->has_redirections_plugin = $this->check_redirections_plugin();
        
        // 激活时创建表
        register_activation_hook(__FILE__, array($this, 'install'));
        
        // 检查是否需要更新表结构
        add_action('admin_init', array($this, 'maybe_update_tables'));
        
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'handle_flush_rewrite_rules'));
        add_action('admin_init', array($this, 'handle_redirects_actions'));
        add_action('admin_init', array($this, 'handle_404_actions'));
        add_action('admin_init', array($this, 'handle_logs_actions'));
        
        // 处理重定向（优先级设为1，确保在其他处理之前执行）
        add_action('template_redirect', array($this, 'handle_redirects'), 1);
        
        // 记录404错误
        add_action('template_redirect', array($this, 'log_404_error'), 999);
        
        // 定期清理旧日志
        add_action('wp_scheduled_delete', array($this, 'cleanup_old_logs'));
        if (!wp_next_scheduled('qingfeng_cleanup_logs')) {
            wp_schedule_event(time(), 'daily', 'qingfeng_cleanup_logs');
        }
        add_action('qingfeng_cleanup_logs', array($this, 'cleanup_old_logs'));
    }
    
    /**
     * 检查 Redirections 插件是否存在
     */
    private function check_redirections_plugin() {
        global $wpdb;
        
        // 检查表是否存在
        $table_exists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.tables 
             WHERE table_schema = %s AND table_name = %s",
            DB_NAME,
            $this->redirections_table
        ));
        
        return $table_exists > 0;
    }
    
    /**
     * 创建重定向表
     */
    public function create_redirects_table() {
        global $wpdb;
        $table_name = $this->redirects_table;
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE IF NOT EXISTS $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            source_url varchar(255) NOT NULL,
            target_url varchar(255) NOT NULL,
            status_code int(3) NOT NULL DEFAULT 301,
            hit_count bigint(20) NOT NULL DEFAULT 0,
            last_hit datetime DEFAULT NULL,
            group_name varchar(100) DEFAULT NULL,
            tags varchar(500) DEFAULT NULL,
            priority int(11) NOT NULL DEFAULT 0,
            enabled tinyint(1) NOT NULL DEFAULT 1,
            response_time decimal(10,3) DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY source_url (source_url),
            KEY target_url (target_url),
            KEY group_name (group_name),
            KEY enabled (enabled),
            KEY priority (priority)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * 创建404错误日志表
     */
    public function create_404_errors_table() {
        global $wpdb;
        $table_name = $this->errors_404_table;
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE IF NOT EXISTS $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            url varchar(500) NOT NULL,
            referer varchar(500) DEFAULT NULL,
            user_agent varchar(500) DEFAULT NULL,
            ip_address varchar(45) DEFAULT NULL,
            hit_count bigint(20) NOT NULL DEFAULT 1,
            first_seen datetime DEFAULT CURRENT_TIMESTAMP,
            last_seen datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            resolved tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY url (url(255)),
            KEY resolved (resolved),
            KEY last_seen (last_seen)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * 创建重定向访问日志表
     */
    public function create_redirect_logs_table() {
        global $wpdb;
        $table_name = $this->redirect_logs_table;
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE IF NOT EXISTS $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            redirect_id bigint(20) NOT NULL,
            source_url varchar(500) NOT NULL,
            target_url varchar(500) NOT NULL,
            referer varchar(500) DEFAULT NULL,
            user_agent varchar(500) DEFAULT NULL,
            ip_address varchar(45) DEFAULT NULL,
            query_string varchar(500) DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY redirect_id (redirect_id),
            KEY source_url (source_url(255)),
            KEY created_at (created_at)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * 创建404详细日志表
     */
    public function create_logs_404_table() {
        global $wpdb;
        $table_name = $this->logs_404_table;
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE IF NOT EXISTS $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            error_id bigint(20) DEFAULT NULL,
            url varchar(500) NOT NULL,
            referer varchar(500) DEFAULT NULL,
            user_agent varchar(500) DEFAULT NULL,
            ip_address varchar(45) DEFAULT NULL,
            query_string varchar(500) DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY error_id (error_id),
            KEY url (url(255)),
            KEY created_at (created_at)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * 创建操作日志表
     */
    public function create_action_logs_table() {
        global $wpdb;
        $table_name = $this->action_logs_table;
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE IF NOT EXISTS $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            action_type varchar(50) NOT NULL,
            action_target varchar(100) DEFAULT NULL,
            action_data text DEFAULT NULL,
            user_id bigint(20) DEFAULT NULL,
            user_ip varchar(45) DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY action_type (action_type),
            KEY created_at (created_at),
            KEY user_id (user_id)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * 安装所有表
     */
    public function install() {
        $this->create_redirects_table();
        $this->create_404_errors_table();
        $this->create_redirect_logs_table();
        $this->create_logs_404_table();
        $this->create_action_logs_table();
        
        // 更新数据库版本
        update_option('qingfeng_rewrite_rules_db_version', '1.1');
    }
    
    /**
     * 检查并更新表结构
     */
    public function maybe_update_tables() {
        $db_version = get_option('qingfeng_rewrite_rules_db_version', '1.0');
        
        if (version_compare($db_version, '1.1', '<')) {
            // 更新重定向表结构
            global $wpdb;
            $table_name = $this->redirects_table;
            
            // 检查并添加新字段
            $columns = $wpdb->get_col("DESC {$table_name}", 0);
            
            if (!in_array('group_name', $columns)) {
                $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN group_name varchar(100) DEFAULT NULL AFTER last_hit");
                $wpdb->query("ALTER TABLE {$table_name} ADD KEY group_name (group_name)");
            }
            
            if (!in_array('tags', $columns)) {
                $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN tags varchar(500) DEFAULT NULL AFTER group_name");
            }
            
            if (!in_array('priority', $columns)) {
                $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN priority int(11) NOT NULL DEFAULT 0 AFTER tags");
                $wpdb->query("ALTER TABLE {$table_name} ADD KEY priority (priority)");
            }
            
            if (!in_array('enabled', $columns)) {
                $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN enabled tinyint(1) NOT NULL DEFAULT 1 AFTER priority");
                $wpdb->query("ALTER TABLE {$table_name} ADD KEY enabled (enabled)");
            }
            
            if (!in_array('response_time', $columns)) {
                $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN response_time decimal(10,3) DEFAULT NULL AFTER enabled");
            }
            
            // 创建操作日志表
            $this->create_action_logs_table();
            
            update_option('qingfeng_rewrite_rules_db_version', '1.1');
        }
    }
    
    /**
     * 添加管理菜单
     */
    public function add_admin_menu() {
        add_submenu_page(
            'tools.php',
            __('重定向规则', 'qingfeng-rewrite-rules-manager'),
            __('重定向规则', 'qingfeng-rewrite-rules-manager'),
            'manage_options',
            'qingfeng-flush-rewrite-rules',
            array($this, 'render_admin_page')
        );
    }
    
    /**
     * 处理刷新重写规则请求
     */
    public function handle_flush_rewrite_rules() {
        if (isset($_POST['flush_rewrite_rules']) && check_admin_referer('qingfeng_flush_rewrite_rules')) {
            flush_rewrite_rules(false);
            add_action('admin_notices', function() {
                echo '<div class="notice notice-success is-dismissible"><p>' . 
                     __('重写规则已刷新！', 'qingfeng-rewrite-rules-manager') . 
                     '</p></div>';
            });
        }
    }
    
    /**
     * 处理重定向操作（添加、编辑、删除）
     */
    public function handle_redirects_actions() {
        global $wpdb;
        
        // 添加重定向
        if (isset($_POST['add_redirect']) && check_admin_referer('qingfeng_add_redirect')) {
            $source_url = sanitize_text_field($_POST['source_url']);
            $target_url = esc_url_raw($_POST['target_url']);
            $status_code = intval($_POST['status_code']);
            $group_name = isset($_POST['group_name']) ? sanitize_text_field($_POST['group_name']) : null;
            $tags = isset($_POST['tags']) ? sanitize_text_field($_POST['tags']) : null;
            $priority = isset($_POST['priority']) ? intval($_POST['priority']) : 0;
            $enabled = isset($_POST['enabled']) ? 1 : 1;
            
            if (!empty($source_url) && !empty($target_url)) {
                // 验证URL格式
                $source_normalized = $this->normalize_url($source_url, true);
                $target_normalized = $this->normalize_url($target_url, false);
                
                // 检查源URL和目标URL是否相同
                if ($source_normalized === $target_normalized) {
                    add_action('admin_notices', function() {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             __('错误：源URL和目标URL不能相同！', 'qingfeng-rewrite-rules-manager') . 
                             '</p></div>';
                    });
                    return;
                }
                
                // 检查是否已存在相同的源URL
                $existing = $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$this->redirects_table} WHERE source_url = %s",
                    $source_normalized
                ));
                
                if ($existing) {
                    add_action('admin_notices', function() {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             __('错误：该源URL已存在！', 'qingfeng-rewrite-rules-manager') . 
                             '</p></div>';
                    });
                    return;
                }
                
                // 检查循环重定向
                $loop_detected = $this->check_redirect_loop($source_normalized, $target_normalized);
                if ($loop_detected) {
                    add_action('admin_notices', function() use ($loop_detected) {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             sprintf(__('错误：%s', 'qingfeng-rewrite-rules-manager'), esc_html($loop_detected)) . 
                             '</p></div>';
                    });
                    return;
                }
                
                // 规范化URL
                $source_url = $source_normalized;
                $target_url = $target_normalized;
                
                $result = $wpdb->insert(
                    $this->redirects_table,
                    array(
                        'source_url' => $source_url,
                        'target_url' => $target_url,
                        'status_code' => $status_code,
                        'group_name' => $group_name,
                        'tags' => $tags,
                        'priority' => $priority,
                        'enabled' => $enabled
                    ),
                    array('%s', '%s', '%d', '%s', '%s', '%d', '%d')
                );
                
                if ($result) {
                    $redirect_id = $wpdb->insert_id;
                    $this->log_action('add_redirect', $redirect_id, json_encode(array(
                        'source_url' => $source_url,
                        'target_url' => $target_url,
                        'status_code' => $status_code,
                        'group_name' => $group_name,
                        'tags' => $tags,
                        'priority' => $priority,
                        'enabled' => $enabled
                    )));
                    
                    // 清除缓存
                    wp_cache_delete('qingfeng_redirects_all', 'qingfeng');
                    wp_cache_delete('qingfeng_redirects_stats', 'qingfeng');
                    
                    add_action('admin_notices', function() {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             __('重定向规则已添加！', 'qingfeng-rewrite-rules-manager') . 
                             '</p></div>';
                    });
                } else {
                    add_action('admin_notices', function() {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             __('添加失败，可能是源URL已存在。', 'qingfeng-rewrite-rules-manager') . 
                             '</p></div>';
                    });
                }
            }
        }
        
        // 编辑重定向
        if (isset($_POST['edit_redirect']) && check_admin_referer('qingfeng_edit_redirect')) {
            $id = intval($_POST['redirect_id']);
            $source_url = sanitize_text_field($_POST['source_url']);
            $target_url = esc_url_raw($_POST['target_url']);
            $status_code = intval($_POST['status_code']);
            $group_name = isset($_POST['group_name']) ? sanitize_text_field($_POST['group_name']) : null;
            $tags = isset($_POST['tags']) ? sanitize_text_field($_POST['tags']) : null;
            $priority = isset($_POST['priority']) ? intval($_POST['priority']) : 0;
            $enabled = isset($_POST['enabled']) ? 1 : 0;
            
            if (!empty($source_url) && !empty($target_url)) {
                // 验证URL格式
                $source_normalized = $this->normalize_url($source_url, true);
                $target_normalized = $this->normalize_url($target_url, false);
                
                // 检查源URL和目标URL是否相同
                if ($source_normalized === $target_normalized) {
                    add_action('admin_notices', function() {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             __('错误：源URL和目标URL不能相同！', 'qingfeng-rewrite-rules-manager') . 
                             '</p></div>';
                    });
                    return;
                }
                
                // 检查是否已存在相同的源URL（排除当前编辑的规则）
                $existing = $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$this->redirects_table} WHERE source_url = %s AND id != %d",
                    $source_normalized,
                    $id
                ));
                
                if ($existing) {
                    add_action('admin_notices', function() {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             __('错误：该源URL已存在！', 'qingfeng-rewrite-rules-manager') . 
                             '</p></div>';
                    });
                    return;
                }
                
                // 检查循环重定向
                $loop_detected = $this->check_redirect_loop($source_normalized, $target_normalized, $id);
                if ($loop_detected) {
                    add_action('admin_notices', function() use ($loop_detected) {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             sprintf(__('错误：%s', 'qingfeng-rewrite-rules-manager'), esc_html($loop_detected)) . 
                             '</p></div>';
                    });
                    return;
                }
                
                // 规范化URL
                $source_url = $source_normalized;
                $target_url = $target_normalized;
                
                $update_data = array(
                        'source_url' => $source_url,
                        'target_url' => $target_url,
                        'status_code' => $status_code
                );
                $update_format = array('%s', '%s', '%d');
                
                // 只有本插件的规则才能更新这些字段
                if (!isset($_POST['from_redirections'])) {
                    $update_data['group_name'] = $group_name;
                    $update_data['tags'] = $tags;
                    $update_data['priority'] = $priority;
                    $update_data['enabled'] = $enabled;
                    $update_format = array('%s', '%s', '%d', '%s', '%s', '%d', '%d');
                }
                
                $result = $wpdb->update(
                    $this->redirects_table,
                    $update_data,
                    array('id' => $id),
                    $update_format,
                    array('%d')
                );
                
                if ($result !== false) {
                    $this->log_action('edit_redirect', $id, json_encode(array(
                        'source_url' => $source_url,
                        'target_url' => $target_url,
                        'group_name' => $group_name,
                        'tags' => $tags,
                        'priority' => $priority,
                        'enabled' => $enabled
                    )));
                    
                    // 清除缓存
                    // 清除所有相关缓存
                    wp_cache_delete('qingfeng_redirects_all', 'qingfeng');
                    wp_cache_delete('qingfeng_redirects_stats', 'qingfeng');
                    // 如果使用对象缓存，清除相关缓存键
                    if (function_exists('wp_cache_flush_group')) {
                        wp_cache_flush_group('qingfeng');
                    }
                    
                    add_action('admin_notices', function() {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             __('重定向规则已更新！', 'qingfeng-rewrite-rules-manager') . 
                             '</p></div>';
                    });
                }
            }
        }
        
        // 删除重定向
        if (isset($_GET['delete_redirect']) && check_admin_referer('qingfeng_delete_redirect')) {
            $id = intval($_GET['delete_redirect']);
            $result = $wpdb->delete($this->redirects_table, array('id' => $id), array('%d'));
            
            if ($result) {
                $this->log_action('delete_redirect', $id, null);
                
                // 清除缓存
                wp_cache_delete('qingfeng_redirects_all', 'qingfeng');
                wp_cache_delete('qingfeng_redirects_stats', 'qingfeng');
                
                add_action('admin_notices', function() {
                    echo '<div class="notice notice-success is-dismissible"><p>' . 
                         __('重定向规则已删除！', 'qingfeng-rewrite-rules-manager') . 
                         '</p></div>';
                });
            }
        }
        
        // 批量删除
        if (isset($_POST['bulk_delete_redirects']) && check_admin_referer('qingfeng_bulk_delete_redirects')) {
            if (isset($_POST['redirect_ids']) && is_array($_POST['redirect_ids'])) {
                $ids = array_map('intval', $_POST['redirect_ids']);
                $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                $result = $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$this->redirects_table} WHERE id IN ($placeholders)",
                    $ids
                ));
                
                if ($result) {
                    add_action('admin_notices', function() use ($result) {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             sprintf(__('已删除 %d 条重定向规则！', 'qingfeng-rewrite-rules-manager'), $result) . 
                             '</p></div>';
                    });
                }
            }
        }
        
        // 重置统计
        if (isset($_POST['reset_stats']) && check_admin_referer('qingfeng_reset_stats')) {
            $id = intval($_POST['redirect_id']);
            $wpdb->update(
                $this->redirects_table,
                array('hit_count' => 0, 'last_hit' => null),
                array('id' => $id),
                array('%d', '%s'),
                array('%d')
            );
            add_action('admin_notices', function() {
                echo '<div class="notice notice-success is-dismissible"><p>' . 
                     __('统计已重置！', 'qingfeng-rewrite-rules-manager') . 
                     '</p></div>';
            });
        }
        
        // 批量导入
        if (isset($_POST['import_redirects']) && check_admin_referer('qingfeng_import_redirects')) {
            if (!empty($_FILES['import_file']['tmp_name'])) {
                $file_path = $_FILES['import_file']['tmp_name'];
                $format = isset($_POST['import_format']) ? sanitize_text_field($_POST['import_format']) : 'csv';
                $result = $this->import_redirects_from_file($file_path, $format);
                
                if ($result['success']) {
                    add_action('admin_notices', function() use ($result) {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             sprintf(__('成功导入 %d 条规则，跳过 %d 条重复规则。', 'qingfeng-rewrite-rules-manager'), 
                                     $result['imported'], $result['skipped']) . 
                             '</p></div>';
                    });
                } else {
                    add_action('admin_notices', function() use ($result) {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             $result['message'] . 
                             '</p></div>';
                    });
                }
            }
        }
        
        // 批量导出
        if (isset($_GET['export_redirects']) && check_admin_referer('qingfeng_export_redirects')) {
            $format = isset($_GET['format']) ? sanitize_text_field($_GET['format']) : 'csv';
            $filters = array();
            if (isset($_GET['group'])) {
                $filters['group'] = sanitize_text_field($_GET['group']);
            }
            if (isset($_GET['enabled'])) {
                $filters['enabled'] = $_GET['enabled'] === '1';
            }
            $this->export_redirects_to_file($format, $filters);
        }
        
        // 备份
        if (isset($_POST['backup_redirects']) && check_admin_referer('qingfeng_backup_redirects')) {
            $backup_file = $this->backup_redirects();
            add_action('admin_notices', function() use ($backup_file) {
                echo '<div class="notice notice-success is-dismissible"><p>' . 
                     sprintf(__('备份已创建：%s', 'qingfeng-rewrite-rules-manager'), basename($backup_file)) . 
                     '</p></div>';
            });
        }
        
        // 恢复
        if (isset($_POST['restore_redirects']) && check_admin_referer('qingfeng_restore_redirects')) {
            if (!empty($_FILES['restore_file']['tmp_name'])) {
                $file_path = $_FILES['restore_file']['tmp_name'];
                $result = $this->restore_redirects($file_path);
                
                if ($result['success']) {
                    add_action('admin_notices', function() use ($result) {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             sprintf(__('成功恢复 %d 条规则，跳过 %d 条重复规则。', 'qingfeng-rewrite-rules-manager'), 
                                     $result['restored'], $result['skipped']) . 
                             '</p></div>';
                    });
                } else {
                    add_action('admin_notices', function() use ($result) {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             $result['message'] . 
                             '</p></div>';
                    });
                }
            }
        }
        
        // 批量启用/禁用
        if (isset($_POST['bulk_enable_redirects']) && check_admin_referer('qingfeng_bulk_enable_redirects')) {
            if (isset($_POST['redirect_ids']) && is_array($_POST['redirect_ids'])) {
                $ids = array_map('intval', $_POST['redirect_ids']);
                $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                $result = $wpdb->query($wpdb->prepare(
                    "UPDATE {$this->redirects_table} SET enabled = 1 WHERE id IN ($placeholders)",
                    $ids
                ));
                
                if ($result) {
                    add_action('admin_notices', function() use ($result) {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             sprintf(__('已启用 %d 条重定向规则！', 'qingfeng-rewrite-rules-manager'), $result) . 
                             '</p></div>';
                    });
                }
            }
        }
        
        if (isset($_POST['bulk_disable_redirects']) && check_admin_referer('qingfeng_bulk_disable_redirects')) {
            if (isset($_POST['redirect_ids']) && is_array($_POST['redirect_ids'])) {
                $ids = array_map('intval', $_POST['redirect_ids']);
                $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                $result = $wpdb->query($wpdb->prepare(
                    "UPDATE {$this->redirects_table} SET enabled = 0 WHERE id IN ($placeholders)",
                    $ids
                ));
                
                if ($result) {
                    $this->log_action('bulk_disable_redirects', null, json_encode(array('count' => $result, 'ids' => $ids)));
                    add_action('admin_notices', function() use ($result) {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             sprintf(__('已禁用 %d 条重定向规则！', 'qingfeng-rewrite-rules-manager'), $result) . 
                             '</p></div>';
                    });
                }
            }
        }
        
        // 批量编辑
        if (isset($_POST['bulk_edit_redirects']) && check_admin_referer('qingfeng_bulk_edit_redirects')) {
            if (isset($_POST['redirect_ids']) && is_array($_POST['redirect_ids'])) {
                $ids = array_map('intval', $_POST['redirect_ids']);
                $update_data = array();
                $update_format = array();
                
                // 分组
                if (isset($_POST['bulk_group_name']) && $_POST['bulk_group_name'] !== '') {
                    $update_data['group_name'] = sanitize_text_field($_POST['bulk_group_name']);
                    $update_format[] = '%s';
                }
                
                // 标签
                if (isset($_POST['bulk_tags']) && $_POST['bulk_tags'] !== '') {
                    $update_data['tags'] = sanitize_text_field($_POST['bulk_tags']);
                    $update_format[] = '%s';
                }
                
                // 优先级
                if (isset($_POST['bulk_priority']) && $_POST['bulk_priority'] !== '') {
                    $update_data['priority'] = intval($_POST['bulk_priority']);
                    $update_format[] = '%d';
                }
                
                // 启用状态
                if (isset($_POST['bulk_enabled']) && $_POST['bulk_enabled'] !== '') {
                    $update_data['enabled'] = intval($_POST['bulk_enabled']);
                    $update_format[] = '%d';
                }
                
                if (!empty($update_data)) {
                    // 构建SET子句和参数
                    $set_clause = array();
                    $set_params = array();
                    
                    foreach ($update_data as $key => $value) {
                        $set_clause[] = "$key = %s";
                        $set_params[] = $value;
                    }
                    $set_clause = implode(', ', $set_clause);
                    
                    // 构建WHERE子句
                    $ids_placeholders = implode(',', array_fill(0, count($ids), '%d'));
                    $where_clause = "WHERE id IN ($ids_placeholders)";
                    
                    // 合并所有参数
                    $all_params = array_merge($set_params, $ids);
                    
                    // 构建完整查询
                    $query = "UPDATE {$this->redirects_table} SET $set_clause $where_clause";
                    
                    // 使用call_user_func_array来动态调用prepare
                    $prepared_query = call_user_func_array(
                        array($wpdb, 'prepare'),
                        array_merge(array($query), $all_params)
                    );
                    
                    $result = $wpdb->query($prepared_query);
                    
                    if ($result !== false) {
                        $this->log_action('bulk_edit_redirects', null, json_encode(array(
                            'count' => $result,
                            'ids' => $ids,
                            'updates' => $update_data
                        )));
                        
                        // 清除缓存
                        wp_cache_delete('qingfeng_redirects_all', 'qingfeng');
                        
                        add_action('admin_notices', function() use ($result) {
                            echo '<div class="notice notice-success is-dismissible"><p>' . 
                                 sprintf(__('已批量更新 %d 条重定向规则！', 'qingfeng-rewrite-rules-manager'), $result) . 
                                 '</p></div>';
                        });
                    }
                } else {
                    add_action('admin_notices', function() {
                        echo '<div class="notice notice-warning is-dismissible"><p>' . 
                             __('请至少选择一个要更新的字段！', 'qingfeng-rewrite-rules-manager') . 
                             '</p></div>';
                    });
                }
            }
        }
        
        // 从 Redirections 插件导入数据
        if (isset($_POST['import_from_redirections']) && check_admin_referer('qingfeng_import_redirections')) {
            if (!$this->has_redirections_plugin) {
                add_action('admin_notices', function() {
                    echo '<div class="notice notice-error is-dismissible"><p>' . 
                         __('未检测到 Redirections 插件！', 'qingfeng-rewrite-rules-manager') . 
                         '</p></div>';
                });
            } else {
                $imported = $this->import_from_redirections();
                if ($imported['success']) {
                    add_action('admin_notices', function() use ($imported) {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             sprintf(__('成功导入 %d 条重定向规则！%d 条因源URL已存在而跳过。', 'qingfeng-rewrite-rules-manager'), 
                                     $imported['imported'], $imported['skipped']) . 
                             '</p></div>';
                    });
                } else {
                    add_action('admin_notices', function() use ($imported) {
                        echo '<div class="notice notice-error is-dismissible"><p>' . 
                             __('导入失败：', 'qingfeng-rewrite-rules-manager') . 
                             esc_html($imported['message']) . 
                             '</p></div>';
                    });
                }
            }
        }
    }
    
    /**
     * 从 Redirections 插件导入重定向数据
     */
    private function import_from_redirections() {
        global $wpdb;
        
        if (!$this->has_redirections_plugin) {
            return array('success' => false, 'message' => __('Redirections 插件不存在', 'qingfeng-rewrite-rules-manager'));
        }
        
        // 先检查表结构，尝试不同的字段组合
        $table_columns = $wpdb->get_col("SHOW COLUMNS FROM {$this->redirections_table}");
        
        // 构建查询字段（根据实际表结构调整）
        $select_fields = array();
        $where_conditions = array();
        
        // 检查字段是否存在并构建查询
        if (in_array('url', $table_columns)) {
            $select_fields[] = 'url';
        } elseif (in_array('source_url', $table_columns)) {
            $select_fields[] = 'source_url as url';
        }
        
        if (in_array('action_data', $table_columns)) {
            $select_fields[] = 'action_data';
        } elseif (in_array('target_url', $table_columns)) {
            $select_fields[] = 'target_url as action_data';
        } elseif (in_array('match_url', $table_columns)) {
            $select_fields[] = 'match_url as action_data';
        }
        
        if (in_array('action_code', $table_columns)) {
            $select_fields[] = 'action_code';
        } elseif (in_array('status_code', $table_columns)) {
            $select_fields[] = 'status_code as action_code';
        }
        
        if (in_array('last_count', $table_columns)) {
            $select_fields[] = 'last_count';
        } elseif (in_array('hit_count', $table_columns)) {
            $select_fields[] = 'hit_count as last_count';
        }
        
        if (in_array('last_access', $table_columns)) {
            $select_fields[] = 'last_access';
        } elseif (in_array('last_hit', $table_columns)) {
            $select_fields[] = 'last_hit as last_access';
        }
        
        if (in_array('created', $table_columns)) {
            $select_fields[] = 'created';
        } elseif (in_array('created_at', $table_columns)) {
            $select_fields[] = 'created_at as created';
        }
        
        if (empty($select_fields)) {
            return array('success' => false, 'message' => __('无法识别 Redirections 插件的表结构', 'qingfeng-rewrite-rules-manager'));
        }
        
        // 构建 WHERE 条件（放宽条件，先获取所有数据）
        if (in_array('status', $table_columns)) {
            $where_conditions[] = "(status = 'enabled' OR status = '1' OR status IS NULL)";
        }
        
        if (in_array('match_type', $table_columns)) {
            $where_conditions[] = "(match_type = 'url' OR match_type IS NULL)";
        }
        
        if (in_array('action_type', $table_columns)) {
            $where_conditions[] = "(action_type = 'url' OR action_type IS NULL)";
        }
        
        // 构建完整查询
        $select_fields[] = 'id';
        $query = "SELECT " . implode(', ', $select_fields) . " FROM {$this->redirections_table}";
        
        if (!empty($where_conditions)) {
            $query .= " WHERE " . implode(' AND ', $where_conditions);
        }
        
        $query .= " ORDER BY id DESC LIMIT 1000";
        
        // 获取所有 Redirections 的重定向规则
        $redirections = $wpdb->get_results($query);
        
        if (empty($redirections)) {
            // 如果还是没有数据，尝试最简单的查询
            $redirections = $wpdb->get_results("SELECT * FROM {$this->redirections_table} LIMIT 1000");
            
            if (empty($redirections)) {
                return array('success' => false, 'message' => __('没有找到可导入的重定向规则。表可能为空或字段结构不匹配。', 'qingfeng-rewrite-rules-manager'));
            }
        }
        
        $imported = 0;
        $skipped = 0;
        
        foreach ($redirections as $redirection) {
            // 获取源URL（尝试多个可能的字段名）
            $source_url_raw = isset($redirection->url) ? $redirection->url : 
                             (isset($redirection->source_url) ? $redirection->source_url : '');
            
            // 获取目标URL（尝试多个可能的字段名）
            $target_url_raw = isset($redirection->action_data) ? $redirection->action_data : 
                            (isset($redirection->target_url) ? $redirection->target_url : 
                            (isset($redirection->match_url) ? $redirection->match_url : ''));
            
            // 如果源URL或目标URL为空，跳过
            if (empty($source_url_raw) || empty($target_url_raw)) {
                $skipped++;
                continue;
            }
            
            // 规范化URL
            $source_url = $this->normalize_url($source_url_raw, true);
            $target_url = $this->normalize_url($target_url_raw, false);
            
            // 获取状态码
            $status_code = isset($redirection->action_code) ? intval($redirection->action_code) : 
                          (isset($redirection->status_code) ? intval($redirection->status_code) : 301);
            if ($status_code < 300 || $status_code > 399) {
                $status_code = 301; // 默认301
            }
            
            // 检查源URL是否已存在
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->redirects_table} WHERE source_url = %s LIMIT 1",
                $source_url
            ));
            
            if ($existing) {
                $skipped++;
                continue;
            }
            
            // 获取统计信息
            $hit_count = isset($redirection->last_count) ? intval($redirection->last_count) : 
                        (isset($redirection->hit_count) ? intval($redirection->hit_count) : 0);
            
            $last_hit = isset($redirection->last_access) ? $redirection->last_access : 
                       (isset($redirection->last_hit) ? $redirection->last_hit : null);
            
            $created_at = isset($redirection->created) ? $redirection->created : 
                         (isset($redirection->created_at) ? $redirection->created_at : current_time('mysql'));
            
            // 导入数据
            $result = $wpdb->insert(
                $this->redirects_table,
                array(
                    'source_url' => $source_url,
                    'target_url' => $target_url,
                    'status_code' => $status_code,
                    'hit_count' => $hit_count,
                    'last_hit' => $last_hit,
                    'created_at' => $created_at
                ),
                array('%s', '%s', '%d', '%d', '%s', '%s')
            );
            
            if ($result) {
                $imported++;
            }
        }
        
        return array(
            'success' => true,
            'imported' => $imported,
            'skipped' => $skipped,
            'total' => count($redirections)
        );
    }
    
    /**
     * 规范化URL
     * 对于源URL：如果是完整URL，提取路径部分（用于匹配）
     * 对于目标URL：如果是相对路径，保留原样（用于重定向时构建完整URL）
     */
    private function normalize_url($url, $is_source = true) {
        // 如果是完整URL
        if (preg_match('#^https?://#', $url)) {
            $parsed = parse_url($url);
            
            if ($is_source) {
                // 源URL：提取路径部分（用于匹配）
                $url = isset($parsed['path']) ? $parsed['path'] : '/';
                if (isset($parsed['query'])) {
                    $url .= '?' . $parsed['query'];
                }
            } else {
                // 目标URL：保留完整URL（用于外部重定向）
                // 如果是当前站点的URL，提取路径；如果是外部URL，保留完整URL
                $current_domain = parse_url(home_url(), PHP_URL_HOST);
                $url_domain = isset($parsed['host']) ? $parsed['host'] : '';
                
                if ($url_domain === $current_domain) {
                    // 当前站点，提取路径
                    $url = isset($parsed['path']) ? $parsed['path'] : '/';
                    if (isset($parsed['query'])) {
                        $url .= '?' . $parsed['query'];
                    }
                } else {
                    // 外部站点，保留完整URL
                    return $url;
                }
            }
        }
        
        // 确保相对路径以 / 开头
        if (substr($url, 0, 1) !== '/' && !preg_match('#^https?://#', $url)) {
            $url = '/' . $url;
        }
        
        return $url;
    }
    
    /**
     * 处理重定向
     */
    public function handle_redirects() {
        global $wpdb;
        
        // 只在前端处理
        if (is_admin()) {
            return;
        }
        
        $request_uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        $url = wp_parse_url(home_url());
        $url_path = isset($url['path']) ? $url['path'] : '';
        
        // 移除站点路径前缀
        if ($url_path && strpos($request_uri, $url_path) === 0) {
            $request_uri = substr($request_uri, strlen($url_path));
        }
        
        // 移除查询字符串
        $request_path = strtok($request_uri, '?');
        
        // 规范化请求路径（与保存时一致）
        $request_path_normalized = $this->normalize_url($request_path, true);
        
        // 调试日志（仅在WP_DEBUG模式下）
        if (defined('WP_DEBUG') && WP_DEBUG && isset($_GET['debug_redirect'])) {
            error_log('Qingfeng Redirect Debug:');
            error_log('  Request URI: ' . $request_uri);
            error_log('  Request Path: ' . $request_path);
            error_log('  Normalized Path: ' . $request_path_normalized);
        }
        
        // 先查找本插件的重定向规则（只查找启用的规则）
        // 尝试精确匹配
        $redirect = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->redirects_table} WHERE source_url = %s AND enabled = 1 ORDER BY priority DESC LIMIT 1",
            $request_path_normalized
        ));
        
        // 如果精确匹配失败，尝试匹配带/不带尾部斜杠的变体
        if (!$redirect) {
            // 尝试添加尾部斜杠
            if (substr($request_path_normalized, -1) !== '/') {
                $redirect = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$this->redirects_table} WHERE source_url = %s AND enabled = 1 ORDER BY priority DESC LIMIT 1",
                    $request_path_normalized . '/'
                ));
            } else {
                // 尝试移除尾部斜杠
                $redirect = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$this->redirects_table} WHERE source_url = %s AND enabled = 1 ORDER BY priority DESC LIMIT 1",
                    rtrim($request_path_normalized, '/')
                ));
            }
        }
        
        // 如果本插件没有匹配，且 Redirections 插件存在，尝试从 Redirections 获取
        if (!$redirect && $this->has_redirections_plugin) {
            $redirection = $wpdb->get_row($wpdb->prepare(
                "SELECT id, url as source_url, action_data as target_url, action_code as status_code,
                        last_count as hit_count, last_access as last_hit
                 FROM {$this->redirections_table} 
                 WHERE url = %s AND status = 'enabled' AND match_type = 'url' AND action_type = 'url'
                 LIMIT 1",
                $request_path_normalized
            ));
            
            // 如果精确匹配失败，尝试匹配带/不带尾部斜杠的变体
            if (!$redirection) {
                if (substr($request_path_normalized, -1) !== '/') {
                    $redirection = $wpdb->get_row($wpdb->prepare(
                        "SELECT id, url as source_url, action_data as target_url, action_code as status_code,
                                last_count as hit_count, last_access as last_hit
                         FROM {$this->redirections_table} 
                         WHERE url = %s AND status = 'enabled' AND match_type = 'url' AND action_type = 'url'
                         LIMIT 1",
                        $request_path_normalized . '/'
                    ));
                } else {
                    $redirection = $wpdb->get_row($wpdb->prepare(
                        "SELECT id, url as source_url, action_data as target_url, action_code as status_code,
                                last_count as hit_count, last_access as last_hit
                         FROM {$this->redirections_table} 
                         WHERE url = %s AND status = 'enabled' AND match_type = 'url' AND action_type = 'url'
                         LIMIT 1",
                        rtrim($request_path_normalized, '/')
                    ));
                }
            }
            
            if ($redirection) {
                // 转换为我们的格式
                $redirect = (object)array(
                    'id' => $redirection->id,
                    'source_url' => $redirection->source_url,
                    'target_url' => $redirection->target_url,
                    'status_code' => $redirection->status_code ?: 301,
                    'hit_count' => $redirection->hit_count ?: 0,
                    'last_hit' => $redirection->last_hit
                );
                
                // 更新 Redirections 的统计
                $wpdb->update(
                    $this->redirections_table,
                    array(
                        'last_count' => ($redirection->hit_count ?: 0) + 1,
                        'last_access' => current_time('mysql')
                    ),
                    array('id' => $redirection->id),
                    array('%d', '%s'),
                    array('%d')
                );
            }
        }
        
        if ($redirect) {
            // 记录开始时间（用于性能监控）
            $start_time = microtime(true);
            
            // 更新统计
            $wpdb->update(
                $this->redirects_table,
                array(
                    'hit_count' => $redirect->hit_count + 1,
                    'last_hit' => current_time('mysql')
                ),
                array('id' => $redirect->id),
                array('%d', '%s'),
                array('%d')
            );
            
            // 记录详细日志
            $this->log_redirect_access($redirect->id, $redirect->source_url, $redirect->target_url);
            
            // 构建目标URL
            $target_url = $redirect->target_url;
            if (substr($target_url, 0, 1) === '/') {
                $target_url = home_url($target_url);
            } elseif (!preg_match('#^https?://#', $target_url)) {
                $target_url = home_url('/' . $target_url);
            }
            
            // 保留查询字符串
            if (isset($_SERVER['QUERY_STRING']) && !empty($_SERVER['QUERY_STRING'])) {
                $separator = strpos($target_url, '?') !== false ? '&' : '?';
                $target_url .= $separator . $_SERVER['QUERY_STRING'];
            }
            
            // 计算响应时间并记录（异步，不阻塞重定向）
            $response_time = (microtime(true) - $start_time) * 1000; // 转换为毫秒
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            $this->record_redirect_performance($redirect->id, $response_time);
            
            // 执行重定向
            wp_redirect($target_url, $redirect->status_code);
            exit;
        }
    }
    
    /**
     * 记录404错误
     */
    public function log_404_error() {
        // 只在前端记录，排除管理后台和API
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        
        // 只记录404错误
        if (!is_404()) {
            return;
        }
        
        global $wpdb;
        
        $request_uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        $url = wp_parse_url(home_url());
        $url_path = isset($url['path']) ? $url['path'] : '';
        
        // 移除站点路径前缀
        if ($url_path && strpos($request_uri, $url_path) === 0) {
            $request_uri = substr($request_uri, strlen($url_path));
        }
        
        // 移除查询字符串
        $request_path = strtok($request_uri, '?');
        
        // 排除一些不需要记录的路径
        $excluded_paths = array(
            '/wp-admin',
            '/wp-content',
            '/wp-includes',
            '/wp-json',
            '/wp-cron',
            '/xmlrpc.php',
            '/favicon.ico',
            '/robots.txt',
            '/.well-known',
        );
        
        foreach ($excluded_paths as $path) {
            if (strpos($request_path, $path) === 0) {
                return;
            }
        }
        
        // 检查是否已存在
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->errors_404_table} WHERE url = %s LIMIT 1",
            $request_path
        ));
        
        if ($existing) {
            // 更新统计
            $wpdb->update(
                $this->errors_404_table,
                array(
                    'hit_count' => $existing->hit_count + 1,
                    'last_seen' => current_time('mysql'),
                    'referer' => isset($_SERVER['HTTP_REFERER']) ? substr($_SERVER['HTTP_REFERER'], 0, 500) : null,
                    'ip_address' => $this->get_client_ip()
                ),
                array('id' => $existing->id),
                array('%d', '%s', '%s', '%s'),
                array('%d')
            );
        } else {
            // 插入新记录
            $result = $wpdb->insert(
                $this->errors_404_table,
                array(
                    'url' => $request_path,
                    'referer' => isset($_SERVER['HTTP_REFERER']) ? substr($_SERVER['HTTP_REFERER'], 0, 500) : null,
                    'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 500) : null,
                    'ip_address' => $this->get_client_ip(),
                    'hit_count' => 1
                ),
                array('%s', '%s', '%s', '%s', '%d')
            );
            
            if ($result) {
                $error_id = $wpdb->insert_id;
            } else {
                $error_id = null;
            }
        }
        
        // 记录详细日志
        $this->log_404_detail($existing ? $existing->id : ($error_id ?? null), $request_path);
    }
    
    /**
     * 获取客户端IP地址
     */
    private function get_client_ip() {
        $ip_keys = array('HTTP_CF_CONNECTING_IP', 'HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'REMOTE_ADDR');
        foreach ($ip_keys as $key) {
            if (array_key_exists($key, $_SERVER) === true) {
                foreach (explode(',', $_SERVER[$key]) as $ip) {
                    $ip = trim($ip);
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                        return $ip;
                    }
                }
            }
        }
        return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    }
    
    /**
     * 记录重定向访问详细日志
     */
    private function log_redirect_access($redirect_id, $source_url, $target_url) {
        global $wpdb;
        
        $wpdb->insert(
            $this->redirect_logs_table,
            array(
                'redirect_id' => $redirect_id,
                'source_url' => $source_url,
                'target_url' => $target_url,
                'referer' => isset($_SERVER['HTTP_REFERER']) ? substr($_SERVER['HTTP_REFERER'], 0, 500) : null,
                'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 500) : null,
                'ip_address' => $this->get_client_ip(),
                'query_string' => isset($_SERVER['QUERY_STRING']) ? substr($_SERVER['QUERY_STRING'], 0, 500) : null
            ),
            array('%d', '%s', '%s', '%s', '%s', '%s', '%s')
        );
    }
    
    /**
     * 记录404详细日志
     */
    private function log_404_detail($error_id, $url) {
        if (!$error_id) {
            return;
        }
        
        global $wpdb;
        
        $wpdb->insert(
            $this->logs_404_table,
            array(
                'error_id' => $error_id,
                'url' => $url,
                'referer' => isset($_SERVER['HTTP_REFERER']) ? substr($_SERVER['HTTP_REFERER'], 0, 500) : null,
                'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 500) : null,
                'ip_address' => $this->get_client_ip(),
                'query_string' => isset($_SERVER['QUERY_STRING']) ? substr($_SERVER['QUERY_STRING'], 0, 500) : null
            ),
            array('%d', '%s', '%s', '%s', '%s', '%s')
        );
    }
    
    /**
     * 处理404错误相关操作
     */
    public function handle_404_actions() {
        global $wpdb;
        
        // 标记为已解决
        if (isset($_GET['resolve_404']) && check_admin_referer('qingfeng_resolve_404')) {
            $id = intval($_GET['resolve_404']);
            $wpdb->update(
                $this->errors_404_table,
                array('resolved' => 1),
                array('id' => $id),
                array('%d'),
                array('%d')
            );
            add_action('admin_notices', function() {
                echo '<div class="notice notice-success is-dismissible"><p>' . 
                     __('404错误已标记为已解决！', 'qingfeng-rewrite-rules-manager') . 
                     '</p></div>';
            });
        }
        
        // 批量标记为已解决
        if (isset($_POST['bulk_resolve_404']) && check_admin_referer('qingfeng_bulk_resolve_404')) {
            if (isset($_POST['404_ids']) && is_array($_POST['404_ids'])) {
                $ids = array_map('intval', $_POST['404_ids']);
                if (!empty($ids)) {
                    $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                    $wpdb->query($wpdb->prepare(
                        "UPDATE {$this->errors_404_table} SET resolved = 1 WHERE id IN ($placeholders)",
                        $ids
                    ));
                    add_action('admin_notices', function() use ($ids) {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             sprintf(__('已标记 %d 条404错误为已解决！', 'qingfeng-rewrite-rules-manager'), count($ids)) . 
                             '</p></div>';
                    });
                }
            }
        }
        
        // 删除404错误
        if (isset($_GET['delete_404']) && check_admin_referer('qingfeng_delete_404')) {
            $id = intval($_GET['delete_404']);
            $wpdb->delete($this->errors_404_table, array('id' => $id), array('%d'));
            add_action('admin_notices', function() {
                echo '<div class="notice notice-success is-dismissible"><p>' . 
                     __('404错误已删除！', 'qingfeng-rewrite-rules-manager') . 
                     '</p></div>';
            });
        }
        
        // 批量删除
        if (isset($_POST['bulk_delete_404']) && check_admin_referer('qingfeng_bulk_delete_404', 'qingfeng_bulk_delete_404_nonce')) {
            if (isset($_POST['404_ids']) && is_array($_POST['404_ids'])) {
                $ids = array_map('intval', $_POST['404_ids']);
                if (!empty($ids)) {
                    $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                    $result = $wpdb->query($wpdb->prepare(
                        "DELETE FROM {$this->errors_404_table} WHERE id IN ($placeholders)",
                        $ids
                    ));
                    add_action('admin_notices', function() use ($result) {
                        echo '<div class="notice notice-success is-dismissible"><p>' . 
                             sprintf(__('已删除 %d 条404错误记录！', 'qingfeng-rewrite-rules-manager'), $result) . 
                             '</p></div>';
                    });
                }
            }
        }
        
        // 清空所有404错误
        if (isset($_POST['clear_all_404']) && check_admin_referer('qingfeng_clear_all_404')) {
            $wpdb->query("TRUNCATE TABLE {$this->errors_404_table}");
            add_action('admin_notices', function() {
                echo '<div class="notice notice-success is-dismissible"><p>' . 
                     __('所有404错误记录已清空！', 'qingfeng-rewrite-rules-manager') . 
                     '</p></div>';
            });
        }
    }
    
    /**
     * 获取404错误列表
     */
    private function get_404_errors($limit = 100, $only_unresolved = false) {
        global $wpdb;
        
        $where = $only_unresolved ? "WHERE resolved = 0" : "";
        return $wpdb->get_results(
            "SELECT * FROM {$this->errors_404_table} $where ORDER BY last_seen DESC, hit_count DESC LIMIT $limit"
        );
    }
    
    /**
     * 获取404错误统计
     */
    private function get_404_stats() {
        global $wpdb;
        
        return array(
            'total' => $wpdb->get_var("SELECT COUNT(*) FROM {$this->errors_404_table}"),
            'unresolved' => $wpdb->get_var("SELECT COUNT(*) FROM {$this->errors_404_table} WHERE resolved = 0"),
            'resolved' => $wpdb->get_var("SELECT COUNT(*) FROM {$this->errors_404_table} WHERE resolved = 1"),
            'total_hits' => $wpdb->get_var("SELECT SUM(hit_count) FROM {$this->errors_404_table}") ?: 0
        );
    }
    
    /**
     * 处理日志相关操作
     */
    public function handle_logs_actions() {
        global $wpdb;
        
        // 导出重定向日志
        if (isset($_GET['export_redirect_logs']) && check_admin_referer('qingfeng_export_redirect_logs')) {
            $this->export_redirect_logs();
        }
        
        // 导出404日志
        if (isset($_GET['export_404_logs']) && check_admin_referer('qingfeng_export_404_logs')) {
            $this->export_404_logs();
        }
        
        // 清理旧日志
        if (isset($_POST['cleanup_logs']) && check_admin_referer('qingfeng_cleanup_logs')) {
            $days = intval($_POST['log_retention_days']);
            update_option('qingfeng_log_retention_days', $days);
            if ($days > 0) {
                $deleted = $this->cleanup_old_logs($days);
                add_action('admin_notices', function() use ($deleted) {
                    echo '<div class="notice notice-success is-dismissible"><p>' . 
                         sprintf(__('已清理 %d 条旧日志记录！', 'qingfeng-rewrite-rules-manager'), $deleted) . 
                         '</p></div>';
                });
            } else {
                add_action('admin_notices', function() {
                    echo '<div class="notice notice-success is-dismissible"><p>' . 
                         __('日志保留设置已保存！', 'qingfeng-rewrite-rules-manager') . 
                         '</p></div>';
                });
            }
        }
    }
    
    /**
     * 清理旧日志
     */
    public function cleanup_old_logs($days = null) {
        global $wpdb;
        
        if ($days === null) {
            $days = intval(get_option('qingfeng_log_retention_days', 30));
        }
        
        if ($days <= 0) {
            return 0;
        }
        
        $date = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        
        // 清理重定向日志
        $deleted_redirect = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->redirect_logs_table} WHERE created_at < %s",
            $date
        ));
        
        // 清理404详细日志
        $deleted_404 = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->logs_404_table} WHERE created_at < %s",
            $date
        ));
        
        return $deleted_redirect + $deleted_404;
    }
    
    /**
     * 获取重定向日志
     */
    private function get_redirect_logs($redirect_id = null, $limit = 100) {
        global $wpdb;
        
        if ($redirect_id) {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$this->redirect_logs_table} 
                 WHERE redirect_id = %d 
                 ORDER BY created_at DESC 
                 LIMIT %d",
                $redirect_id,
                $limit
            ));
        }
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->redirect_logs_table} 
             ORDER BY created_at DESC 
             LIMIT %d",
            $limit
        ));
    }
    
    /**
     * 获取404详细日志
     */
    private function get_404_detail_logs($error_id = null, $limit = 100) {
        global $wpdb;
        
        if ($error_id) {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$this->logs_404_table} 
                 WHERE error_id = %d 
                 ORDER BY created_at DESC 
                 LIMIT %d",
                $error_id,
                $limit
            ));
        }
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->logs_404_table} 
             ORDER BY created_at DESC 
             LIMIT %d",
            $limit
        ));
    }
    
    /**
     * 导出重定向日志为CSV
     */
    private function export_redirect_logs() {
        global $wpdb;
        
        $redirect_id = isset($_GET['redirect_id']) ? intval($_GET['redirect_id']) : null;
        $logs = $this->get_redirect_logs($redirect_id, 10000);
        
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=redirect-logs-' . date('Y-m-d') . '.csv');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        $output = fopen('php://output', 'w');
        
        // 输出BOM以支持中文
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
        
        // 输出表头
        fputcsv($output, array(
            __('ID', 'qingfeng-rewrite-rules-manager'),
            __('重定向ID', 'qingfeng-rewrite-rules-manager'),
            __('源URL', 'qingfeng-rewrite-rules-manager'),
            __('目标URL', 'qingfeng-rewrite-rules-manager'),
            __('来源页面', 'qingfeng-rewrite-rules-manager'),
            __('IP地址', 'qingfeng-rewrite-rules-manager'),
            __('查询字符串', 'qingfeng-rewrite-rules-manager'),
            __('访问时间', 'qingfeng-rewrite-rules-manager')
        ));
        
        // 输出数据
        foreach ($logs as $log) {
            fputcsv($output, array(
                $log->id,
                $log->redirect_id,
                $log->source_url,
                $log->target_url,
                $log->referer ?: '',
                $log->ip_address ?: '',
                $log->query_string ?: '',
                $log->created_at
            ));
        }
        
        fclose($output);
        exit;
    }
    
    /**
     * 导出404日志为CSV
     */
    private function export_404_logs() {
        global $wpdb;
        
        $error_id = isset($_GET['error_id']) ? intval($_GET['error_id']) : null;
        $logs = $this->get_404_detail_logs($error_id, 10000);
        
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=404-logs-' . date('Y-m-d') . '.csv');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        $output = fopen('php://output', 'w');
        
        // 输出BOM以支持中文
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
        
        // 输出表头
        fputcsv($output, array(
            __('ID', 'qingfeng-rewrite-rules-manager'),
            __('错误ID', 'qingfeng-rewrite-rules-manager'),
            __('404 URL', 'qingfeng-rewrite-rules-manager'),
            __('来源页面', 'qingfeng-rewrite-rules-manager'),
            __('IP地址', 'qingfeng-rewrite-rules-manager'),
            __('查询字符串', 'qingfeng-rewrite-rules-manager'),
            __('访问时间', 'qingfeng-rewrite-rules-manager')
        ));
        
        // 输出数据
        foreach ($logs as $log) {
            fputcsv($output, array(
                $log->id,
                $log->error_id ?: '',
                $log->url,
                $log->referer ?: '',
                $log->ip_address ?: '',
                $log->query_string ?: '',
                $log->created_at
            ));
        }
        
        fclose($output);
        exit;
    }
    
    /**
     * 获取所有重定向规则（包括 Redirections 插件的规则）
     */
    private function get_all_redirects($include_redirections = true, $args = array()) {
        global $wpdb;
        
        // 默认参数
        $defaults = array(
            'search' => '',
            'group_name' => '',
            'tags' => '',
            'status_code' => '',
            'enabled' => '',
            'orderby' => 'priority',
            'order' => 'DESC',
            'limit' => 0,
            'offset' => 0,
            'use_cache' => true
        );
        $args = wp_parse_args($args, $defaults);
        
        // 尝试从缓存获取（仅在没有筛选条件时）
        $cache_key = 'qingfeng_redirects_all';
        if ($args['use_cache'] && empty($args['search']) && empty($args['group_name']) && 
            empty($args['tags']) && $args['status_code'] === '' && $args['enabled'] === '' && 
            $args['limit'] == 0 && $args['offset'] == 0) {
            $cached = wp_cache_get($cache_key, 'qingfeng');
            if ($cached !== false) {
                return $cached;
            }
        }
        
        $redirects = array();
        
        // 构建WHERE条件
        $where = array("1=1");
        $where_values = array();
        
        if (!empty($args['search'])) {
            $where[] = "(source_url LIKE %s OR target_url LIKE %s)";
            $search_like = '%' . $wpdb->esc_like($args['search']) . '%';
            $where_values[] = $search_like;
            $where_values[] = $search_like;
        }
        
        if (!empty($args['group_name'])) {
            $where[] = "group_name = %s";
            $where_values[] = $args['group_name'];
        }
        
        if (!empty($args['tags'])) {
            $where[] = "tags LIKE %s";
            $where_values[] = '%' . $wpdb->esc_like($args['tags']) . '%';
        }
        
        if ($args['status_code'] !== '') {
            $where[] = "status_code = %d";
            $where_values[] = intval($args['status_code']);
        }
        
        if ($args['enabled'] !== '') {
            $where[] = "enabled = %d";
            $where_values[] = intval($args['enabled']);
        }
        
        $where_clause = implode(' AND ', $where);
        
        // 构建ORDER BY
        $allowed_orderby = array('priority', 'created_at', 'hit_count', 'last_hit', 'source_url', 'target_url');
        $orderby = in_array($args['orderby'], $allowed_orderby) ? $args['orderby'] : 'priority';
        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';
        
        // 构建LIMIT
        $limit_clause = '';
        if ($args['limit'] > 0) {
            $limit_clause = $wpdb->prepare("LIMIT %d OFFSET %d", $args['limit'], $args['offset']);
        }
        
        // 获取本插件的重定向规则
        $query = "SELECT *, 'qingfeng' as source FROM {$this->redirects_table} WHERE {$where_clause} ORDER BY {$orderby} {$order}";
        if ($limit_clause) {
            $query .= ' ' . $limit_clause;
        }
        
        if (!empty($where_values)) {
            $our_redirects = $wpdb->get_results($wpdb->prepare($query, $where_values));
        } else {
            $our_redirects = $wpdb->get_results($query);
        }
        
        if ($our_redirects) {
            foreach ($our_redirects as $redirect) {
                $redirects[] = $redirect;
            }
        }
        
        // 如果启用了 Redirections 插件兼容，也获取 Redirections 的规则
        if ($include_redirections && $this->has_redirections_plugin) {
            // Redirections 插件使用 action_data 存储目标URL，action_code 存储状态码
            $redirections = $wpdb->get_results(
                "SELECT id, url as source_url, action_data as target_url, 
                        action_code as status_code, last_count as hit_count, 
                        last_access as last_hit, created as created_at,
                        'redirections' as source
                 FROM {$this->redirections_table} 
                 WHERE status = 'enabled' AND match_type = 'url' AND action_type = 'url'
                 ORDER BY created DESC"
            );
            
            if ($redirections) {
                foreach ($redirections as $redirect) {
                    // 应用筛选条件
                    $include = true;
                    if (!empty($args['search'])) {
                        $search = strtolower($args['search']);
                        if (strpos(strtolower($redirect->source_url), $search) === false && 
                            strpos(strtolower($redirect->target_url), $search) === false) {
                            $include = false;
                        }
                    }
                    if ($include) {
                    // 转换 Redirections 的格式到我们的格式
                    $redirect->source_url = $this->normalize_url($redirect->source_url, true);
                    // Redirections 的 action_data 可能包含完整URL或相对路径
                    $redirect->target_url = $this->normalize_url($redirect->target_url, false);
                    // 确保状态码有效
                    if (empty($redirect->status_code)) {
                        $redirect->status_code = 301;
                    }
                    $redirects[] = $redirect;
                    }
                }
            }
        }
        
        // 缓存结果（仅在没有筛选条件时）
        if ($args['use_cache'] && empty($args['search']) && empty($args['group_name']) && 
            empty($args['tags']) && $args['status_code'] === '' && $args['enabled'] === '' && 
            $args['limit'] == 0 && $args['offset'] == 0) {
            wp_cache_set($cache_key, $redirects, 'qingfeng', 3600); // 缓存1小时
        }
        
        return $redirects;
    }
    
    /**
     * 获取重定向统计信息（按分组、标签、状态码）
     */
    private function get_redirects_stats() {
        global $wpdb;
        
        $cache_key = 'qingfeng_redirects_stats';
        $cached = wp_cache_get($cache_key, 'qingfeng');
        if ($cached !== false) {
            return $cached;
        }
        
        $stats = array(
            'total' => 0,
            'enabled' => 0,
            'disabled' => 0,
            'by_status_code' => array(),
            'by_group' => array(),
            'by_tags' => array(),
            'total_hits' => 0
        );
        
        // 获取总数和启用/禁用统计
        $stats['total'] = $wpdb->get_var("SELECT COUNT(*) FROM {$this->redirects_table}");
        $stats['enabled'] = $wpdb->get_var("SELECT COUNT(*) FROM {$this->redirects_table} WHERE enabled = 1");
        $stats['disabled'] = $wpdb->get_var("SELECT COUNT(*) FROM {$this->redirects_table} WHERE enabled = 0");
        $stats['total_hits'] = $wpdb->get_var("SELECT SUM(hit_count) FROM {$this->redirects_table}") ?: 0;
        
        // 按状态码统计
        $status_stats = $wpdb->get_results(
            "SELECT status_code, COUNT(*) as count, SUM(hit_count) as total_hits 
             FROM {$this->redirects_table} 
             GROUP BY status_code 
             ORDER BY count DESC"
        );
        foreach ($status_stats as $stat) {
            $stats['by_status_code'][$stat->status_code] = array(
                'count' => intval($stat->count),
                'total_hits' => intval($stat->total_hits)
            );
        }
        
        // 按分组统计
        $group_stats = $wpdb->get_results(
            "SELECT group_name, COUNT(*) as count, SUM(hit_count) as total_hits 
             FROM {$this->redirects_table} 
             WHERE group_name IS NOT NULL AND group_name != '' 
             GROUP BY group_name 
             ORDER BY count DESC"
        );
        foreach ($group_stats as $stat) {
            $stats['by_group'][$stat->group_name] = array(
                'count' => intval($stat->count),
                'total_hits' => intval($stat->total_hits)
            );
        }
        
        // 按标签统计（需要解析tags字段）
        $all_redirects = $wpdb->get_results(
            "SELECT tags, hit_count FROM {$this->redirects_table} WHERE tags IS NOT NULL AND tags != ''"
        );
        $tag_counts = array();
        foreach ($all_redirects as $redirect) {
            $tags = array_map('trim', explode(',', $redirect->tags));
            foreach ($tags as $tag) {
                if (!empty($tag)) {
                    if (!isset($tag_counts[$tag])) {
                        $tag_counts[$tag] = array('count' => 0, 'total_hits' => 0);
                    }
                    $tag_counts[$tag]['count']++;
                    $tag_counts[$tag]['total_hits'] += intval($redirect->hit_count);
                }
            }
        }
        arsort($tag_counts);
        $stats['by_tags'] = $tag_counts;
        
        // 缓存结果
        wp_cache_set($cache_key, $stats, 'qingfeng', 1800); // 缓存30分钟
        
        return $stats;
    }
    
    /**
     * 获取重定向规则总数（用于分页）
     */
    private function get_redirects_count($include_redirections = true, $args = array()) {
        global $wpdb;
        
        // 默认参数
        $defaults = array(
            'search' => '',
            'group_name' => '',
            'tags' => '',
            'status_code' => '',
            'enabled' => ''
        );
        $args = wp_parse_args($args, $defaults);
        
        // 构建WHERE条件
        $where = array("1=1");
        $where_values = array();
        
        if (!empty($args['search'])) {
            $where[] = "(source_url LIKE %s OR target_url LIKE %s)";
            $search_like = '%' . $wpdb->esc_like($args['search']) . '%';
            $where_values[] = $search_like;
            $where_values[] = $search_like;
        }
        
        if (!empty($args['group_name'])) {
            $where[] = "group_name = %s";
            $where_values[] = $args['group_name'];
        }
        
        if (!empty($args['tags'])) {
            $where[] = "tags LIKE %s";
            $where_values[] = '%' . $wpdb->esc_like($args['tags']) . '%';
        }
        
        if ($args['status_code'] !== '') {
            $where[] = "status_code = %d";
            $where_values[] = intval($args['status_code']);
        }
        
        if ($args['enabled'] !== '') {
            $where[] = "enabled = %d";
            $where_values[] = intval($args['enabled']);
        }
        
        $where_clause = implode(' AND ', $where);
        
        $query = "SELECT COUNT(*) FROM {$this->redirects_table} WHERE {$where_clause}";
        
        if (!empty($where_values)) {
            $count = $wpdb->get_var($wpdb->prepare($query, $where_values));
        } else {
            $count = $wpdb->get_var($query);
        }
        
        // 如果包含 Redirections 插件的规则，需要手动计算
        if ($include_redirections && $this->has_redirections_plugin) {
            $redirections = $wpdb->get_results(
                "SELECT id, url as source_url, action_data as target_url, 
                        action_code as status_code
                 FROM {$this->redirections_table} 
                 WHERE status = 'enabled' AND match_type = 'url' AND action_type = 'url'"
            );
            
            if ($redirections) {
                foreach ($redirections as $redirect) {
                    $include = true;
                    if (!empty($args['search'])) {
                        $search = strtolower($args['search']);
                        if (strpos(strtolower($redirect->source_url), $search) === false && 
                            strpos(strtolower($redirect->target_url), $search) === false) {
                            $include = false;
                        }
                    }
                    if ($include) {
                        $count++;
                    }
                }
            }
        }
        
        return intval($count);
    }
    
    /**
     * 获取所有分组名称
     */
    private function get_all_groups() {
        global $wpdb;
        return $wpdb->get_col(
            "SELECT DISTINCT group_name FROM {$this->redirects_table} WHERE group_name IS NOT NULL AND group_name != '' ORDER BY group_name"
        );
    }
    
    /**
     * 获取所有标签
     */
    private function get_all_tags() {
        global $wpdb;
        $tags = $wpdb->get_col(
            "SELECT tags FROM {$this->redirects_table} WHERE tags IS NOT NULL AND tags != ''"
        );
        $all_tags = array();
        foreach ($tags as $tag_string) {
            $tag_array = array_map('trim', explode(',', $tag_string));
            $all_tags = array_merge($all_tags, $tag_array);
        }
        return array_unique($all_tags);
    }
    
    /**
     * 检查重定向循环
     */
    private function check_redirect_loop($source_url, $target_url, $exclude_id = null) {
        global $wpdb;
        
        // 如果源URL和目标URL相同，直接返回错误
        if ($source_url === $target_url) {
            return __('源URL和目标URL不能相同', 'qingfeng-rewrite-rules-manager');
        }
        
        // 构建查询条件
        $where = "enabled = 1";
        $where_values = array();
        
        if ($exclude_id) {
            $where .= " AND id != %d";
            $where_values[] = $exclude_id;
        }
        
        // 获取所有启用的重定向规则
        $query = "SELECT source_url, target_url FROM {$this->redirects_table} WHERE {$where}";
        if (!empty($where_values)) {
            $redirects = $wpdb->get_results($wpdb->prepare($query, $where_values));
        } else {
            $redirects = $wpdb->get_results($query);
        }
        
        // 构建URL映射
        $url_map = array();
        foreach ($redirects as $redirect) {
            $url_map[$redirect->source_url] = $redirect->target_url;
        }
        
        // 检查新规则是否会导致循环
        $visited = array();
        $current_url = $target_url;
        $path = array($source_url);
        
        while (isset($url_map[$current_url])) {
            if (in_array($current_url, $visited)) {
                // 检测到循环
                $loop_path = array_merge($path, array_slice($visited, array_search($current_url, $visited)));
                return sprintf(__('检测到循环重定向：%s', 'qingfeng-rewrite-rules-manager'), implode(' → ', $loop_path) . ' → ' . $current_url);
            }
            
            $visited[] = $current_url;
            $current_url = $url_map[$current_url];
            
            // 防止无限循环
            if (count($visited) > 20) {
                break;
            }
        }
        
        // 检查新规则的目标URL是否会指向源URL（直接循环）
        if ($target_url === $source_url) {
            return __('目标URL不能指向源URL', 'qingfeng-rewrite-rules-manager');
        }
        
        return false; // 没有检测到循环
    }
    
    /**
     * 获取 Redirections 插件的重定向规则数量
     */
    private function get_redirections_count() {
        if (!$this->has_redirections_plugin) {
            return 0;
        }
        
        global $wpdb;
        return $wpdb->get_var(
            "SELECT COUNT(*) FROM {$this->redirections_table} 
             WHERE status = 'enabled' AND match_type = 'url' AND action_type = 'url'"
        );
    }
    
    /**
     * 获取单个重定向规则
     */
    private function get_redirect($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->redirects_table} WHERE id = %d LIMIT 1",
            $id
        ));
    }
    
    /**
     * 获取默认 URL 规则（兼容主题）
     */
    private function get_default_url_rules() {
        if (function_exists('qingfeng_get_default_url_rules')) {
            return qingfeng_get_default_url_rules();
        }
        return array('help' => 'docs', 'jsq' => 'jsq');
    }
    
    /**
     * 获取 URL 规则（兼容主题）
     */
    private function get_url_rules() {
        if (function_exists('qingfeng_get_url_rules')) {
            return qingfeng_get_url_rules();
        }
        return $this->get_default_url_rules();
    }
    
    /**
     * 检查 Help 文章重写规则
     */
    private function check_help_rewrite_rules() {
        $rules = $this->get_default_url_rules();
        $slug = trim($rules['help']) ?: 'docs';
        
        $id_pattern = '^' . preg_quote($slug, '/') . '/([0-9]+)\.(html|htm)/?$';
        $slug_pattern = '^' . preg_quote($slug, '/') . '/([^/0-9][^/]*)\.(html|htm)/?$';
        
        $rewrite_rules = get_option('rewrite_rules');
        $found_id = false;
        $found_slug = false;
        $rules_found = array();
        
        if ($rewrite_rules) {
            foreach ($rewrite_rules as $pattern => $rewrite) {
                if (preg_match('/' . preg_quote($id_pattern, '/') . '/', $pattern)) {
                    $found_id = true;
                    $rules_found[] = array(
                        'type' => 'ID',
                        'pattern' => $pattern,
                        'rewrite' => $rewrite
                    );
                }
                if (preg_match('/' . preg_quote($slug_pattern, '/') . '/', $pattern)) {
                    $found_slug = true;
                    $rules_found[] = array(
                        'type' => 'Slug',
                        'pattern' => $pattern,
                        'rewrite' => $rewrite
                    );
                }
            }
        }
        
        return array(
            'found_id' => $found_id,
            'found_slug' => $found_slug,
            'rules' => $rules_found,
            'slug' => $slug
        );
    }
    
    /**
     * 获取测试文章
     */
    private function get_test_post($post_id = null, $post_type = 'help') {
        global $wpdb;
        
        if ($post_id) {
            $post = $wpdb->get_row($wpdb->prepare(
                "SELECT ID, post_name, post_title, post_type, post_status, post_date
                 FROM {$wpdb->posts} 
                 WHERE ID = %d 
                 LIMIT 1",
                intval($post_id)
            ));
            return $post ? array($post) : array();
        }
        
        // 获取最近的指定类型文章
        $posts = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_name, post_title, post_type, post_status, post_date
             FROM {$wpdb->posts} 
             WHERE post_type = %s AND post_status = 'publish'
             ORDER BY ID DESC
             LIMIT 10",
            $post_type
        ));
        
        return $posts ? $posts : array();
    }
    
    /**
     * 获取所有自定义文章类型
     */
    private function get_custom_post_types() {
        $post_types = get_post_types(array('public' => true, '_builtin' => false), 'objects');
        return $post_types;
    }
    
    /**
     * 检查所有重写规则
     */
    private function check_all_rewrite_rules() {
        $rewrite_rules = get_option('rewrite_rules');
        $rules_summary = array(
            'total' => $rewrite_rules ? count($rewrite_rules) : 0,
            'by_type' => array(),
            'conflicts' => array()
        );
        
        if ($rewrite_rules) {
            foreach ($rewrite_rules as $pattern => $rewrite) {
                // 分析规则类型
                if (preg_match('/post_type=([^&]+)/', $rewrite, $matches)) {
                    $post_type = $matches[1];
                    if (!isset($rules_summary['by_type'][$post_type])) {
                        $rules_summary['by_type'][$post_type] = 0;
                    }
                    $rules_summary['by_type'][$post_type]++;
                }
            }
        }
        
        return $rules_summary;
    }
    
    /**
     * 批量测试 URL
     */
    private function batch_test_urls($urls) {
        $results = array();
        foreach ($urls as $url) {
            $results[] = array(
                'url' => $url,
                'status' => $this->test_single_url($url)
            );
        }
        return $results;
    }
    
    /**
     * 测试单个 URL
     */
    private function test_single_url($url) {
        $response = wp_remote_get($url, array(
            'timeout' => 5,
            'sslverify' => false,
            'redirection' => 0
        ));
        
        if (is_wp_error($response)) {
            return array('success' => false, 'error' => $response->get_error_message());
        }
        
        $status_code = wp_remote_retrieve_response_code($response);
        return array(
            'success' => $status_code === 200,
            'status_code' => $status_code,
            'is_404' => $status_code === 404
        );
    }
    
    /**
     * 获取重写规则统计
     */
    private function get_rewrite_rules_stats() {
        $rewrite_rules = get_option('rewrite_rules');
        $stats = array(
            'total' => 0,
            'top_priority' => 0,
            'bottom_priority' => 0,
            'post_type_rules' => 0,
            'taxonomy_rules' => 0,
            'page_rules' => 0,
            'other_rules' => 0
        );
        
        if ($rewrite_rules) {
            $stats['total'] = count($rewrite_rules);
            foreach ($rewrite_rules as $pattern => $rewrite) {
                if (strpos($pattern, '^') === 0) {
                    $stats['top_priority']++;
                } else {
                    $stats['bottom_priority']++;
                }
                
                if (strpos($rewrite, 'post_type=') !== false) {
                    $stats['post_type_rules']++;
                } elseif (strpos($rewrite, 'taxonomy=') !== false || strpos($rewrite, 'category_name=') !== false) {
                    $stats['taxonomy_rules']++;
                } elseif (strpos($rewrite, 'pagename=') !== false || strpos($rewrite, 'page_id=') !== false) {
                    $stats['page_rules']++;
                } else {
                    $stats['other_rules']++;
                }
            }
        }
        
        return $stats;
    }
    
    /**
     * 渲染管理页面
     */
    public function render_admin_page() {
        $rules = get_option('rewrite_rules');
        $rules_count = $rules ? count($rules) : 0;
        
        $active_tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'main';
        $help_rules = $this->check_help_rewrite_rules();
        $test_post_id = isset($_GET['test_post_id']) ? intval($_GET['test_post_id']) : null;
        $test_post = $test_post_id ? $this->get_test_post($test_post_id) : null;
        
        $stats = $this->get_rewrite_rules_stats();
        $all_rules_summary = $this->check_all_rewrite_rules();
        $custom_post_types = $this->get_custom_post_types();
        
        ?>
        <style>
        /* 统一表格样式 - 与提示框宽度一致 */
        .wrap {
            max-width: none !important;
        }
        .wrap .card {
            max-width: 100% !important;
            box-sizing: border-box;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            border: 1px solid #ccd0d4;
            border-radius: 4px;
            padding: 20px;
            margin-bottom: 20px;
            background: #fff;
        }
        .wrap .card h2 {
            margin-top: 0;
            padding-bottom: 10px;
            border-bottom: 2px solid #f0f0f1;
            font-size: 20px;
            color: #1d2327;
        }
        .qingfeng-table-wrapper {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            margin: 15px 0;
            padding: 0;
            width: 100%;
            box-sizing: border-box;
            border: 1px solid #c3c4c7;
            border-radius: 4px;
            background: #fff;
        }
        .qingfeng-table-wrapper table.widefat,
        .card table.widefat {
            width: 100% !important;
            margin: 0 !important;
            border-collapse: collapse;
            box-sizing: border-box;
            background: #fff;
        }
        .qingfeng-table-wrapper table.widefat thead,
        .card table.widefat thead {
            background: linear-gradient(to bottom, #f8f9fa 0%, #f0f0f1 100%);
        }
        .qingfeng-table-wrapper table.widefat th,
        .card table.widefat th {
            padding: 12px 15px !important;
            font-weight: 600;
            color: #1d2327;
            text-align: left;
            border-bottom: 2px solid #c3c4c7;
            font-size: 13px;
            line-height: 1.5;
        }
        .qingfeng-table-wrapper table.widefat td,
        .card table.widefat td {
            padding: 12px 15px !important;
            border-bottom: 1px solid #f0f0f1;
            vertical-align: middle;
            font-size: 13px;
            line-height: 1.6;
            color: #2c3338;
        }
        .qingfeng-table-wrapper table.widefat tbody tr,
        .card table.widefat tbody tr {
            transition: background-color 0.15s ease;
        }
        .qingfeng-table-wrapper table.widefat tbody tr:hover,
        .card table.widefat tbody tr:hover {
            background-color: #f6f7f7 !important;
        }
        .qingfeng-table-wrapper table.widefat tbody tr:last-child td,
        .card table.widefat tbody tr:last-child td {
            border-bottom: none;
        }
        .qingfeng-table-wrapper table.widefat th,
        .qingfeng-table-wrapper table.widefat td,
        .card table.widefat th,
        .card table.widefat td {
            word-wrap: break-word;
            overflow-wrap: break-word;
            box-sizing: border-box;
        }
        /* 代码块样式优化 */
        .qingfeng-table-wrapper code,
        .card code {
            background: #f0f0f1 !important;
            padding: 4px 8px !important;
            border-radius: 3px !important;
            font-size: 12px !important;
            font-family: 'Monaco', 'Menlo', 'Ubuntu Mono', 'Consolas', 'source-code-pro', monospace !important;
            color: #2c3338 !important;
            border: 1px solid #dcdcde;
            display: inline-block;
            line-height: 1.5;
        }
        /* 按钮组优化 */
        .wrap .button-group {
            margin: 15px 0;
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        .wrap .button-group .button {
            transition: all 0.2s ease;
            border-radius: 3px;
        }
        .wrap .button-group .button:hover {
            transform: translateY(-1px);
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        /* 状态标签优化 */
        .status-badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .status-badge.resolved {
            background: #d4edda;
            color: #155724;
        }
        .status-badge.unresolved {
            background: #f8d7da;
            color: #721c24;
        }
        .status-badge.active {
            background: #d1ecf1;
            color: #0c5460;
        }
        /* 链接样式优化 */
        .qingfeng-table-wrapper a,
        .card a {
            color: #2271b1;
            text-decoration: none;
            transition: color 0.15s ease;
        }
        .qingfeng-table-wrapper a:hover,
        .card a:hover {
            color: #135e96;
            text-decoration: underline;
        }
        /* 分隔符优化 */
        .qingfeng-table-wrapper .separator,
        .card .separator {
            color: #dcdcde;
            margin: 0 8px;
            font-weight: 300;
        }
        /* 表单元素优化 */
        .wrap input[type="text"],
        .wrap input[type="url"],
        .wrap textarea,
        .wrap select {
            border-radius: 3px;
            border: 1px solid #8c8f94;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        .wrap input[type="text"]:focus,
        .wrap input[type="url"]:focus,
        .wrap textarea:focus,
        .wrap select:focus {
            border-color: #2271b1;
            box-shadow: 0 0 0 1px #2271b1;
            outline: none;
        }
        /* 统计数字样式 */
        .stat-number {
            font-size: 24px;
            font-weight: 600;
            color: #2271b1;
            line-height: 1.2;
        }
        /* 确保所有内容区域与notice框宽度一致 */
        .wrap > * {
            max-width: 100% !important;
        }
        /* 分页按钮优化 - 适中尺寸，易于点击 */
        .tablenav-pages {
            margin: 15px 0 !important;
            padding: 10px 0 !important;
        }
        .tablenav-pages a,
        .tablenav-pages span {
            display: inline-block !important;
            min-width: 32px !important;
            height: 32px !important;
            line-height: 32px !important;
            padding: 0 10px !important;
            margin: 0 3px !important;
            text-align: center !important;
            font-size: 13px !important;
            font-weight: 500 !important;
            border: 1px solid #c3c4c7 !important;
            border-radius: 3px !important;
            background: #fff !important;
            color: #2c3338 !important;
            text-decoration: none !important;
            transition: all 0.2s ease !important;
            cursor: pointer !important;
            box-sizing: border-box !important;
        }
        .tablenav-pages a:hover {
            background: #f0f0f1 !important;
            border-color: #8c8f94 !important;
            color: #2271b1 !important;
            transform: translateY(-1px) !important;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1) !important;
        }
        .tablenav-pages .current {
            background: #2271b1 !important;
            border-color: #2271b1 !important;
            color: #fff !important;
            font-weight: 600 !important;
            cursor: default !important;
        }
        .tablenav-pages .current:hover {
            background: #135e96 !important;
            border-color: #135e96 !important;
            transform: none !important;
            box-shadow: none !important;
        }
        .tablenav-pages .prev,
        .tablenav-pages .next {
            min-width: auto !important;
            padding: 0 12px !important;
            font-weight: 500 !important;
        }
        .tablenav-pages .dots {
            border: none !important;
            background: transparent !important;
            cursor: default !important;
            min-width: auto !important;
            padding: 0 6px !important;
        }
        .tablenav-pages .dots:hover {
            background: transparent !important;
            transform: none !important;
            box-shadow: none !important;
        }
        /* 响应式优化 */
        @media (max-width: 782px) {
            .qingfeng-table-wrapper {
                margin: 10px -10px;
                border-left: none;
                border-right: none;
                border-radius: 0;
            }
            .tablenav-pages a,
            .tablenav-pages span {
                min-width: 30px !important;
                height: 30px !important;
                line-height: 30px !important;
                padding: 0 8px !important;
                font-size: 12px !important;
                margin: 0 2px !important;
            }
            .tablenav-pages .prev,
            .tablenav-pages .next {
                padding: 0 10px !important;
            }
            .qingfeng-table-wrapper table.widefat th,
            .qingfeng-table-wrapper table.widefat td {
                padding: 8px 10px !important;
                font-size: 12px;
            }
        }
        </style>
        <div class="wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
            
            <nav class="nav-tab-wrapper">
                <a href="?page=qingfeng-flush-rewrite-rules&tab=main" 
                   class="nav-tab <?php echo $active_tab === 'main' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('主要功能', 'qingfeng-rewrite-rules-manager'); ?>
                </a>
                <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects" 
                   class="nav-tab <?php echo $active_tab === 'redirects' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('301 重定向', 'qingfeng-rewrite-rules-manager'); ?>
                </a>
                <a href="?page=qingfeng-flush-rewrite-rules&tab=404" 
                   class="nav-tab <?php echo $active_tab === '404' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('404 检测', 'qingfeng-rewrite-rules-manager'); ?>
                    <?php 
                    $stats_404 = $this->get_404_stats();
                    if ($stats_404['unresolved'] > 0): 
                    ?>
                    <span class="update-plugins" style="margin-left: 5px;">
                        <span class="plugin-count"><?php echo $stats_404['unresolved']; ?></span>
                    </span>
                    <?php endif; ?>
                </a>
                <a href="?page=qingfeng-flush-rewrite-rules&tab=stats" 
                   class="nav-tab <?php echo $active_tab === 'stats' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('规则统计', 'qingfeng-rewrite-rules-manager'); ?>
                </a>
                <a href="?page=qingfeng-flush-rewrite-rules&tab=all-rules" 
                   class="nav-tab <?php echo $active_tab === 'all-rules' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('所有规则', 'qingfeng-rewrite-rules-manager'); ?>
                </a>
                <a href="?page=qingfeng-flush-rewrite-rules&tab=batch-test" 
                   class="nav-tab <?php echo $active_tab === 'batch-test' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('批量测试', 'qingfeng-rewrite-rules-manager'); ?>
                </a>
                <a href="?page=qingfeng-flush-rewrite-rules&tab=logs" 
                   class="nav-tab <?php echo $active_tab === 'logs' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('日志查询', 'qingfeng-rewrite-rules-manager'); ?>
                </a>
            </nav>
            
            <?php if ($active_tab === 'main'): ?>
            <div class="card">
                <h2><?php _e('当前状态', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <p><?php printf(__('当前重写规则数量：<strong>%d</strong>', 'qingfeng-rewrite-rules-manager'), $rules_count); ?></p>
                
                <form method="post" style="margin-top: 20px;">
                    <?php wp_nonce_field('qingfeng_flush_rewrite_rules'); ?>
                    <p>
                        <input type="submit" name="flush_rewrite_rules" class="button button-primary" 
                               value="<?php esc_attr_e('刷新重写规则', 'qingfeng-rewrite-rules-manager'); ?>" />
                        <span class="description" style="margin-left: 10px;">
                            <?php _e('点击此按钮将刷新所有重写规则。这通常在修改了自定义文章类型或重写规则后需要执行。', 'qingfeng-rewrite-rules-manager'); ?>
                        </span>
                    </p>
                </form>
            </div>
            
            <div class="card" style="margin-top: 20px;">
                <h2><?php _e('检查 Help 文章重写规则', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <?php
                if ($help_rules['found_id']) {
                    echo '<p style="color:green;">✅ ' . __('找到 ID 格式规则', 'qingfeng-rewrite-rules-manager') . '</p>';
                } else {
                    echo '<p style="color:red;">❌ ' . __('未找到 ID 格式的重写规则！需要刷新重写规则。', 'qingfeng-rewrite-rules-manager') . '</p>';
                }
                
                if ($help_rules['found_slug']) {
                    echo '<p style="color:green;">✅ ' . __('找到 Slug 格式规则', 'qingfeng-rewrite-rules-manager') . '</p>';
                } else {
                    echo '<p style="color:orange;">⚠️ ' . __('未找到 Slug 格式的重写规则。', 'qingfeng-rewrite-rules-manager') . '</p>';
                }
                
                if (!empty($help_rules['rules'])) {
                    echo '<h3>' . __('找到的规则：', 'qingfeng-rewrite-rules-manager') . '</h3>';
                    echo '<div class="qingfeng-table-wrapper"><table class="widefat">';
                    echo '<thead><tr><th>' . __('类型', 'qingfeng-rewrite-rules-manager') . '</th><th>' . __('模式', 'qingfeng-rewrite-rules-manager') . '</th><th>' . __('重写', 'qingfeng-rewrite-rules-manager') . '</th></tr></thead>';
                    echo '<tbody>';
                    foreach ($help_rules['rules'] as $rule) {
                        echo '<tr>';
                        echo '<td>' . esc_html($rule['type']) . '</td>';
                        echo '<td><code>' . esc_html($rule['pattern']) . '</code></td>';
                        echo '<td><code>' . esc_html($rule['rewrite']) . '</code></td>';
                        echo '</tr>';
                    }
                    echo '</tbody></table>';
                }
                ?>
            </div>
            
            <div class="card" style="margin-top: 20px;">
                <h2><?php _e('测试文章', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <p><?php _e('输入文章 ID 进行测试：', 'qingfeng-rewrite-rules-manager'); ?></p>
                <form method="get">
                    <input type="hidden" name="page" value="qingfeng-flush-rewrite-rules" />
                    <input type="number" name="test_post_id" 
                           value="<?php echo $test_post_id ? esc_attr($test_post_id) : ''; ?>" 
                           placeholder="<?php esc_attr_e('输入文章 ID', 'qingfeng-rewrite-rules-manager'); ?>" />
                    <input type="submit" class="button" value="<?php esc_attr_e('检查文章', 'qingfeng-rewrite-rules-manager'); ?>" />
                </form>
                
                <?php
                if ($test_post && !empty($test_post)) {
                    $post = $test_post[0];
                    echo '<h3>' . __('文章信息：', 'qingfeng-rewrite-rules-manager') . '</h3>';
                    echo '<div class="qingfeng-table-wrapper"><table class="widefat">';
                    echo '<tr><th>' . __('ID', 'qingfeng-rewrite-rules-manager') . '</th><td>' . $post->ID . '</td></tr>';
                    echo '<tr><th>' . __('标题', 'qingfeng-rewrite-rules-manager') . '</th><td>' . esc_html($post->post_title) . '</td></tr>';
                    echo '<tr><th>' . __('Slug', 'qingfeng-rewrite-rules-manager') . '</th><td>' . esc_html($post->post_name ?: __('(无)', 'qingfeng-rewrite-rules-manager')) . '</td></tr>';
                    echo '<tr><th>' . __('类型', 'qingfeng-rewrite-rules-manager') . '</th><td>' . esc_html($post->post_type) . '</td></tr>';
                    echo '<tr><th>' . __('状态', 'qingfeng-rewrite-rules-manager') . '</th><td>' . esc_html($post->post_status) . '</td></tr>';
                    echo '<tr><th>' . __('发布日期', 'qingfeng-rewrite-rules-manager') . '</th><td>' . esc_html($post->post_date) . '</td></tr>';
                    echo '</table></div>';
                    
                    if ($post->post_type === 'help' && $post->post_status === 'publish') {
                        $slug = $help_rules['slug'];
                        $id_url = home_url("/{$slug}/{$post->ID}.html");
                        $slug_url = !empty($post->post_name) ? home_url("/{$slug}/{$post->post_name}.html") : '';
                        
                        echo '<h3>' . __('测试 URL：', 'qingfeng-rewrite-rules-manager') . '</h3>';
                        echo '<ul>';
                        echo '<li><strong>' . __('ID 格式：', 'qingfeng-rewrite-rules-manager') . '</strong> <a href="' . esc_url($id_url) . '" target="_blank">' . esc_html($id_url) . '</a></li>';
                        if ($slug_url) {
                            echo '<li><strong>' . __('Slug 格式：', 'qingfeng-rewrite-rules-manager') . '</strong> <a href="' . esc_url($slug_url) . '" target="_blank">' . esc_html($slug_url) . '</a></li>';
                        }
                        echo '</ul>';
                    } else {
                        echo '<p style="color:orange;">⚠️ ' . __('文章类型不是 help 或状态不是 publish', 'qingfeng-rewrite-rules-manager') . '</p>';
                    }
                } elseif ($test_post_id) {
                    echo '<p style="color:red;">❌ ' . __('文章不存在', 'qingfeng-rewrite-rules-manager') . '</p>';
                }
                
                // 显示最近的 help 文章
                $recent_posts = $this->get_test_post();
                if (!empty($recent_posts)) {
                    echo '<h3>' . __('最近的 Help 文章（用于快速测试）：', 'qingfeng-rewrite-rules-manager') . '</h3>';
                    echo '<ul>';
                    $count = 0;
                    foreach ($recent_posts as $post) {
                        if ($count >= 5) break;
                        $slug = $help_rules['slug'];
                        $test_url = home_url("/{$slug}/{$post->ID}.html");
                        echo '<li>';
                        echo '<strong>ID ' . $post->ID . '</strong>: ' . esc_html($post->post_title);
                        echo ' - <a href="' . esc_url($test_url) . '" target="_blank">' . __('测试 URL', 'qingfeng-rewrite-rules-manager') . '</a>';
                        echo ' | <a href="' . esc_url(add_query_arg('test_post_id', $post->ID)) . '">' . __('检查', 'qingfeng-rewrite-rules-manager') . '</a>';
                        echo '</li>';
                        $count++;
                    }
                    echo '</ul>';
                }
                ?>
            </div>
            
            <div class="card" style="margin-top: 20px;">
                <h2><?php _e('使用说明', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <ol>
                    <li><?php _e('修改了自定义文章类型、重写规则或固定链接结构后，需要刷新重写规则。', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('点击"刷新重写规则"按钮即可刷新所有重写规则。', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('如果 URL 仍然 404，请检查重写规则是否正确注册。', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('清除缓存（WordPress、浏览器、CDN）可能有助于解决问题。', 'qingfeng-rewrite-rules-manager'); ?></li>
                </ol>
            </div>
            
            <?php elseif ($active_tab === 'stats'): 
                $redirects_stats = $this->get_redirects_stats();
            ?>
            <div class="card">
                <h2><?php _e('重写规则统计', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <div class="qingfeng-table-wrapper"><table class="widefat">
                    <thead>
                        <tr>
                            <th><?php _e('统计项', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('数量', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong><?php _e('总规则数', 'qingfeng-rewrite-rules-manager'); ?></strong></td>
                            <td><?php echo $stats['total']; ?></td>
                        </tr>
                        <tr>
                            <td><?php _e('高优先级规则（top）', 'qingfeng-rewrite-rules-manager'); ?></td>
                            <td><?php echo $stats['top_priority']; ?></td>
                        </tr>
                        <tr>
                            <td><?php _e('低优先级规则（bottom）', 'qingfeng-rewrite-rules-manager'); ?></td>
                            <td><?php echo $stats['bottom_priority']; ?></td>
                        </tr>
                        <tr>
                            <td><?php _e('文章类型规则', 'qingfeng-rewrite-rules-manager'); ?></td>
                            <td><?php echo $stats['post_type_rules']; ?></td>
                        </tr>
                        <tr>
                            <td><?php _e('分类法规则', 'qingfeng-rewrite-rules-manager'); ?></td>
                            <td><?php echo $stats['taxonomy_rules']; ?></td>
                        </tr>
                        <tr>
                            <td><?php _e('页面规则', 'qingfeng-rewrite-rules-manager'); ?></td>
                            <td><?php echo $stats['page_rules']; ?></td>
                        </tr>
                        <tr>
                            <td><?php _e('其他规则', 'qingfeng-rewrite-rules-manager'); ?></td>
                            <td><?php echo $stats['other_rules']; ?></td>
                        </tr>
                    </tbody>
                </table></div>
                
                <?php if (!empty($all_rules_summary['by_type'])): ?>
                <h3 style="margin-top: 20px;"><?php _e('按文章类型分类：', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <div class="qingfeng-table-wrapper"><table class="widefat">
                    <thead>
                        <tr>
                            <th><?php _e('文章类型', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('规则数量', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($all_rules_summary['by_type'] as $post_type => $count): ?>
                        <tr>
                            <td><code><?php echo esc_html($post_type); ?></code></td>
                            <td><?php echo $count; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>
            
            <div class="card" style="margin-top: 20px;">
                <h2><?php _e('重定向规则统计', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <div class="qingfeng-table-wrapper"><table class="widefat">
                    <thead>
                        <tr>
                            <th><?php _e('统计项', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('数量', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('总访问次数', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong><?php _e('总重定向数', 'qingfeng-rewrite-rules-manager'); ?></strong></td>
                            <td><?php echo $redirects_stats['total']; ?></td>
                            <td><?php echo number_format($redirects_stats['total_hits']); ?></td>
                        </tr>
                        <tr>
                            <td><?php _e('已启用', 'qingfeng-rewrite-rules-manager'); ?></td>
                            <td><?php echo $redirects_stats['enabled']; ?></td>
                            <td>—</td>
                        </tr>
                        <tr>
                            <td><?php _e('已禁用', 'qingfeng-rewrite-rules-manager'); ?></td>
                            <td><?php echo $redirects_stats['disabled']; ?></td>
                            <td>—</td>
                        </tr>
                    </tbody>
                </table></div>
                
                <?php if (!empty($redirects_stats['by_status_code'])): ?>
                <h3 style="margin-top: 20px;"><?php _e('按状态码分类：', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <div class="qingfeng-table-wrapper"><table class="widefat">
                    <thead>
                        <tr>
                            <th><?php _e('状态码', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('规则数量', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('总访问次数', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($redirects_stats['by_status_code'] as $status_code => $stat): ?>
                        <tr>
                            <td><code><?php echo esc_html($status_code); ?></code></td>
                            <td><?php echo $stat['count']; ?></td>
                            <td><?php echo number_format($stat['total_hits']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
                
                <?php if (!empty($redirects_stats['by_group'])): ?>
                <h3 style="margin-top: 20px;"><?php _e('按分组分类：', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <div class="qingfeng-table-wrapper"><table class="widefat">
                    <thead>
                        <tr>
                            <th><?php _e('分组', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('规则数量', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('总访问次数', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($redirects_stats['by_group'] as $group => $stat): ?>
                        <tr>
                            <td><?php echo esc_html($group); ?></td>
                            <td><?php echo $stat['count']; ?></td>
                            <td><?php echo number_format($stat['total_hits']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
                
                <?php if (!empty($redirects_stats['by_tags'])): ?>
                <h3 style="margin-top: 20px;"><?php _e('按标签分类（前10）：', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <div class="qingfeng-table-wrapper"><table class="widefat">
                    <thead>
                        <tr>
                            <th><?php _e('标签', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('规则数量', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('总访问次数', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $tag_count = 0;
                        foreach ($redirects_stats['by_tags'] as $tag => $stat): 
                            if ($tag_count >= 10) break;
                            $tag_count++;
                        ?>
                        <tr>
                            <td><span class="status-badge" style="background-color: #2271b1; color: #fff; padding: 3px 8px; border-radius: 3px; font-size: 11px;"><?php echo esc_html($tag); ?></span></td>
                            <td><?php echo $stat['count']; ?></td>
                            <td><?php echo number_format($stat['total_hits']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php endif; ?>
            </div>
            
            <?php elseif ($active_tab === 'all-rules'): ?>
            <div class="card">
                <h2><?php _e('所有重写规则', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <p><?php _e('显示所有已注册的重写规则（最多显示 100 条）', 'qingfeng-rewrite-rules-manager'); ?></p>
                <?php
                $rewrite_rules = get_option('rewrite_rules');
                if ($rewrite_rules) {
                    $count = 0;
                    ?>
                    <div class="qingfeng-table-wrapper">
                        <table class="widefat">
                            <thead>
                                <tr>
                                    <th><?php _e('优先级', 'qingfeng-rewrite-rules-manager'); ?></th>
                                    <th><?php _e('模式', 'qingfeng-rewrite-rules-manager'); ?></th>
                                    <th><?php _e('重写', 'qingfeng-rewrite-rules-manager'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                    <?php
                    foreach ($rewrite_rules as $pattern => $rewrite) {
                        if ($count >= 100) break;
                        $priority = (strpos($pattern, '^') === 0) ? __('高', 'qingfeng-rewrite-rules-manager') : __('低', 'qingfeng-rewrite-rules-manager');
                        echo '<tr>';
                        echo '<td style="text-align: center; padding: 10px 8px;">' . $priority . '</td>';
                        echo '<td style="padding: 10px 8px;"><code>' . esc_html($pattern) . '</code></td>';
                        echo '<td style="padding: 10px 8px;"><code>' . esc_html($rewrite) . '</code></td>';
                        echo '</tr>';
                        $count++;
                    }
                    ?>
                            </tbody>
                        </table>
                    </div>
                    <?php
                    if (count($rewrite_rules) > 100) {
                        echo '<p style="color: #666; margin-top: 15px;">' . sprintf(__('仅显示前 100 条规则，共有 %d 条规则。', 'qingfeng-rewrite-rules-manager'), count($rewrite_rules)) . '</p>';
                    }
                } else {
                    echo '<p>' . __('没有找到重写规则。', 'qingfeng-rewrite-rules-manager') . '</p>';
                }
                ?>
            </div>
            
            <?php elseif ($active_tab === 'batch-test'): ?>
            <div class="card">
                <h2><?php _e('批量测试 URL', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <p><?php _e('输入多个 URL（每行一个）进行批量测试：', 'qingfeng-rewrite-rules-manager'); ?></p>
                <form method="post">
                    <?php wp_nonce_field('qingfeng_batch_test_urls'); ?>
                    <textarea name="test_urls" rows="10" style="width: 100%; font-family: monospace;" 
                              placeholder="<?php esc_attr_e('http://example.com/page1.html&#10;http://example.com/page2.html', 'qingfeng-rewrite-rules-manager'); ?>"><?php 
                        echo isset($_POST['test_urls']) ? esc_textarea($_POST['test_urls']) : ''; 
                    ?></textarea>
                    <p>
                        <input type="submit" name="batch_test" class="button button-primary" 
                               value="<?php esc_attr_e('开始测试', 'qingfeng-rewrite-rules-manager'); ?>" />
                    </p>
                </form>
                
                <?php
                if (isset($_POST['batch_test']) && check_admin_referer('qingfeng_batch_test_urls')) {
                    $urls_text = isset($_POST['test_urls']) ? trim($_POST['test_urls']) : '';
                    if ($urls_text) {
                        $urls = array_filter(array_map('trim', explode("\n", $urls_text)));
                        if (!empty($urls)) {
                            echo '<h3>' . __('测试结果：', 'qingfeng-rewrite-rules-manager') . '</h3>';
                            echo '<div class="qingfeng-table-wrapper"><table class="widefat">';
                            echo '<thead><tr><th>' . __('URL', 'qingfeng-rewrite-rules-manager') . '</th><th>' . __('状态', 'qingfeng-rewrite-rules-manager') . '</th><th>' . __('HTTP 状态码', 'qingfeng-rewrite-rules-manager') . '</th></tr></thead>';
                            echo '<tbody>';
                            foreach ($urls as $url) {
                                $result = $this->test_single_url($url);
                                echo '<tr>';
                                echo '<td><a href="' . esc_url($url) . '" target="_blank">' . esc_html($url) . '</a></td>';
                                if ($result['success']) {
                                    echo '<td style="color:green;">✅ ' . __('正常', 'qingfeng-rewrite-rules-manager') . '</td>';
                                    echo '<td>' . $result['status_code'] . '</td>';
                                } else {
                                    if (isset($result['is_404']) && $result['is_404']) {
                                        echo '<td style="color:red;">❌ ' . __('404 错误', 'qingfeng-rewrite-rules-manager') . '</td>';
                                    } else {
                                        echo '<td style="color:orange;">⚠️ ' . __('错误', 'qingfeng-rewrite-rules-manager') . '</td>';
                                    }
                                    echo '<td>' . (isset($result['status_code']) ? $result['status_code'] : __('N/A', 'qingfeng-rewrite-rules-manager')) . '</td>';
                                }
                                echo '</tr>';
                            }
                            echo '</tbody></table></div>';
                        }
                    }
                }
                ?>
            </div>
            
            <div class="card" style="margin-top: 20px;">
                <h2><?php _e('自定义文章类型', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <?php if (!empty($custom_post_types)): ?>
                <table class="widefat">
                    <thead>
                        <tr>
                            <th><?php _e('文章类型', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('名称', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('已发布文章数', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th><?php _e('操作', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($custom_post_types as $post_type => $post_type_obj): 
                            $count = wp_count_posts($post_type);
                            $published_count = isset($count->publish) ? $count->publish : 0;
                        ?>
                        <tr>
                            <td><code><?php echo esc_html($post_type); ?></code></td>
                            <td><?php echo esc_html($post_type_obj->label); ?></td>
                            <td><?php echo $published_count; ?></td>
                            <td>
                                <a href="<?php echo admin_url('edit.php?post_type=' . $post_type); ?>">
                                    <?php _e('查看文章', 'qingfeng-rewrite-rules-manager'); ?>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php else: ?>
                <p><?php _e('没有找到自定义文章类型。', 'qingfeng-rewrite-rules-manager'); ?></p>
                <?php endif; ?>
            </div>
            
            <?php elseif ($active_tab === 'redirects'): 
                // 获取筛选参数
                $search = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
                $filter_group = isset($_GET['filter_group']) ? sanitize_text_field($_GET['filter_group']) : '';
                $filter_tags = isset($_GET['filter_tags']) ? sanitize_text_field($_GET['filter_tags']) : '';
                $filter_status = isset($_GET['filter_status']) ? sanitize_text_field($_GET['filter_status']) : '';
                $filter_enabled = isset($_GET['filter_enabled']) ? sanitize_text_field($_GET['filter_enabled']) : '';
                $orderby = isset($_GET['orderby']) ? sanitize_text_field($_GET['orderby']) : 'priority';
                $order = isset($_GET['order']) ? sanitize_text_field($_GET['order']) : 'DESC';
                $paged = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
                $per_page = 20;
                
                // 构建查询参数
                $query_args = array(
                    'search' => $search,
                    'group_name' => $filter_group,
                    'tags' => $filter_tags,
                    'status_code' => $filter_status,
                    'enabled' => $filter_enabled,
                    'orderby' => $orderby,
                    'order' => $order,
                    'limit' => $per_page,
                    'offset' => ($paged - 1) * $per_page
                );
                
                // 获取重定向列表
                $redirects = $this->get_all_redirects(true, $query_args);
                $total_count = $this->get_redirects_count(true, $query_args);
                $total_pages = ceil($total_count / $per_page);
                
                // 获取所有分组和标签（用于筛选下拉框）
                $all_groups = $this->get_all_groups();
                $all_tags = $this->get_all_tags();
                
                $edit_id = isset($_GET['edit_redirect']) ? intval($_GET['edit_redirect']) : 0;
                $edit_source = isset($_GET['edit_source']) ? sanitize_text_field($_GET['edit_source']) : 'qingfeng';
                $edit_redirect = null;
                
                if ($edit_id && $edit_source === 'qingfeng') {
                    $edit_redirect = $this->get_redirect($edit_id);
                } elseif ($edit_id && $edit_source === 'redirections' && $this->has_redirections_plugin) {
                    // 从 Redirections 插件获取
                    global $wpdb;
                    $redirection = $wpdb->get_row($wpdb->prepare(
                        "SELECT * FROM {$this->redirections_table} WHERE id = %d LIMIT 1",
                        $edit_id
                    ));
                    if ($redirection) {
                        $edit_redirect = (object)array(
                            'id' => $redirection->id,
                            'source_url' => $redirection->url,
                            'target_url' => $redirection->action_data,
                            'status_code' => $redirection->action_code ?: 301,
                            'source' => 'redirections'
                        );
                    }
                }
                
                $redirections_count = $this->get_redirections_count();
            ?>
            <div class="card">
                <h2><?php _e('301 重定向管理', 'qingfeng-rewrite-rules-manager'); ?></h2>
                
                <!-- 新功能工具栏 -->
                <div style="margin: 0 0 20px 0; padding: 12px 15px; background: #f8f9fa; border: 1px solid #ddd; border-radius: 4px;">
                    <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                        <span style="font-weight: 600; margin-right: 10px; color: #1d2327;"><?php _e('工具：', 'qingfeng-rewrite-rules-manager'); ?></span>
                        <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects&action=check_chains" class="button button-small">
                            <?php _e('检测重定向链', 'qingfeng-rewrite-rules-manager'); ?>
                        </a>
                        <button type="button" class="button button-small" onclick="document.getElementById('import-form').style.display='block';">
                            <?php _e('批量导入', 'qingfeng-rewrite-rules-manager'); ?>
                        </button>
                        <a href="<?php echo wp_nonce_url('?page=qingfeng-flush-rewrite-rules&tab=redirects&export_redirects=1&format=csv', 'qingfeng_export_redirects'); ?>" class="button button-small">
                            <?php _e('导出CSV', 'qingfeng-rewrite-rules-manager'); ?>
                        </a>
                        <a href="<?php echo wp_nonce_url('?page=qingfeng-flush-rewrite-rules&tab=redirects&export_redirects=1&format=json', 'qingfeng_export_redirects'); ?>" class="button button-small">
                            <?php _e('导出JSON', 'qingfeng-rewrite-rules-manager'); ?>
                        </a>
                        <button type="button" class="button button-small" onclick="document.getElementById('backup-form').style.display='block';">
                            <?php _e('备份规则', 'qingfeng-rewrite-rules-manager'); ?>
                        </button>
                        <button type="button" class="button button-small" onclick="document.getElementById('restore-form').style.display='block';">
                            <?php _e('恢复规则', 'qingfeng-rewrite-rules-manager'); ?>
                        </button>
                    </div>
                </div>
                
                <!-- 导入表单 -->
                <div id="import-form" style="display:none; margin: 15px 0; padding: 15px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
                    <h3><?php _e('批量导入重定向规则', 'qingfeng-rewrite-rules-manager'); ?></h3>
                    <form method="post" enctype="multipart/form-data">
                        <?php wp_nonce_field('qingfeng_import_redirects'); ?>
                        <p>
                            <label><?php _e('选择文件：', 'qingfeng-rewrite-rules-manager'); ?></label><br>
                            <input type="file" name="import_file" accept=".csv,.json" required />
                        </p>
                        <p>
                            <label><?php _e('文件格式：', 'qingfeng-rewrite-rules-manager'); ?></label>
                            <select name="import_format">
                                <option value="csv">CSV</option>
                                <option value="json">JSON</option>
                            </select>
                        </p>
                        <p>
                            <input type="submit" name="import_redirects" class="button button-primary" value="<?php esc_attr_e('导入', 'qingfeng-rewrite-rules-manager'); ?>" />
                            <button type="button" class="button" onclick="document.getElementById('import-form').style.display='none';"><?php _e('取消', 'qingfeng-rewrite-rules-manager'); ?></button>
                        </p>
                        <p class="description">
                            <?php _e('CSV格式：源URL,目标URL,状态码,分组,标签,优先级,启用状态,访问次数,创建时间', 'qingfeng-rewrite-rules-manager'); ?>
                        </p>
                    </form>
                </div>
                
                <!-- 备份表单 -->
                <div id="backup-form" style="display:none; margin: 15px 0; padding: 15px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
                    <h3><?php _e('备份重定向规则', 'qingfeng-rewrite-rules-manager'); ?></h3>
                    <form method="post">
                        <?php wp_nonce_field('qingfeng_backup_redirects'); ?>
                        <p><?php _e('将创建当前所有重定向规则的备份文件。', 'qingfeng-rewrite-rules-manager'); ?></p>
                        <p>
                            <input type="submit" name="backup_redirects" class="button button-primary" value="<?php esc_attr_e('创建备份', 'qingfeng-rewrite-rules-manager'); ?>" />
                            <button type="button" class="button" onclick="document.getElementById('backup-form').style.display='none';"><?php _e('取消', 'qingfeng-rewrite-rules-manager'); ?></button>
                        </p>
                    </form>
                </div>
                
                <!-- 恢复表单 -->
                <div id="restore-form" style="display:none; margin: 15px 0; padding: 15px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
                    <h3><?php _e('恢复重定向规则', 'qingfeng-rewrite-rules-manager'); ?></h3>
                    <form method="post" enctype="multipart/form-data">
                        <?php wp_nonce_field('qingfeng_restore_redirects'); ?>
                        <p>
                            <label><?php _e('选择备份文件：', 'qingfeng-rewrite-rules-manager'); ?></label><br>
                            <input type="file" name="restore_file" accept=".json" required />
                        </p>
                        <p class="description" style="color: #dc3232;">
                            <?php _e('警告：恢复操作会添加备份文件中的所有规则，已存在的规则会被跳过。', 'qingfeng-rewrite-rules-manager'); ?>
                        </p>
                        <p>
                            <input type="submit" name="restore_redirects" class="button button-primary" value="<?php esc_attr_e('恢复', 'qingfeng-rewrite-rules-manager'); ?>" />
                            <button type="button" class="button" onclick="document.getElementById('restore-form').style.display='none';"><?php _e('取消', 'qingfeng-rewrite-rules-manager'); ?></button>
                        </p>
                    </form>
                </div>
                
                <!-- 重定向链检测结果 -->
                <?php if (isset($_GET['action']) && $_GET['action'] === 'check_chains'): 
                    $chain_results = $this->detect_redirect_chains();
                ?>
                <div style="margin: 15px 0; padding: 15px; background: #fff3cd; border-left: 4px solid #ffb900;">
                    <h3><?php _e('重定向链检测结果', 'qingfeng-rewrite-rules-manager'); ?></h3>
                    
                    <?php if (!empty($chain_results['loops'])): ?>
                    <div style="margin: 10px 0;">
                        <h4 style="color: #dc3232;"><?php _e('发现循环重定向：', 'qingfeng-rewrite-rules-manager'); ?></h4>
                        <?php foreach ($chain_results['loops'] as $loop): ?>
                        <div style="padding: 10px; background: #fff; margin: 5px 0; border-radius: 3px;">
                            <strong><?php _e('循环链：', 'qingfeng-rewrite-rules-manager'); ?></strong>
                            <?php echo implode(' → ', array_map(function($url) { return '<code>' . esc_html($url) . '</code>'; }, $loop['chain'])); ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($chain_results['chains'])): ?>
                    <div style="margin: 10px 0;">
                        <h4><?php _e('发现重定向链：', 'qingfeng-rewrite-rules-manager'); ?></h4>
                        <?php foreach ($chain_results['chains'] as $chain): ?>
                        <div style="padding: 10px; background: #fff; margin: 5px 0; border-radius: 3px;">
                            <strong><?php _e('重定向链：', 'qingfeng-rewrite-rules-manager'); ?></strong>
                            <?php echo implode(' → ', array_map(function($url) { return '<code>' . esc_html($url) . '</code>'; }, $chain['chain'])); ?>
                            → <code><?php echo esc_html($chain['final_target']); ?></code>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (empty($chain_results['loops']) && empty($chain_results['chains'])): ?>
                    <p style="color: #46b450;"><?php _e('✓ 未发现重定向链或循环重定向。', 'qingfeng-rewrite-rules-manager'); ?></p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                
                <?php if ($this->has_redirections_plugin): ?>
                <div class="notice notice-info" style="margin: 15px 0;">
                    <p>
                        <strong><?php _e('检测到 Redirections 插件', 'qingfeng-rewrite-rules-manager'); ?></strong><br>
                        <?php printf(__('已检测到 %d 条 Redirections 插件的重定向规则，将一并显示和管理。', 'qingfeng-rewrite-rules-manager'), $redirections_count); ?>
                    </p>
                    <p style="margin-top: 10px;">
                        <form method="post" style="display: inline-block;">
                            <?php wp_nonce_field('qingfeng_import_redirections'); ?>
                            <input type="submit" name="import_from_redirections" class="button button-primary" 
                                   value="<?php esc_attr_e('导入 Redirections 数据到本插件', 'qingfeng-rewrite-rules-manager'); ?>"
                                   onclick="return confirm('<?php esc_attr_e('确定要将 Redirections 插件的所有重定向规则导入到本插件吗？\\n\\n导入后，您可以停用 Redirections 插件。\\n\\n注意：如果源URL已存在，将自动跳过。', 'qingfeng-rewrite-rules-manager'); ?>');" />
                        </form>
                        <span style="margin-left: 10px; color: #666;">
                            <?php _e('导入后可以停用 Redirections 插件', 'qingfeng-rewrite-rules-manager'); ?>
                        </span>
                    </p>
                </div>
                <?php endif; ?>
                
                <?php if ($edit_redirect): 
                    $is_redirections = (isset($edit_redirect->source) && $edit_redirect->source === 'redirections');
                ?>
                <h3><?php _e('编辑重定向', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <?php if ($is_redirections): ?>
                <div class="notice notice-warning">
                    <p><?php _e('此重定向规则来自 Redirections 插件。要编辑此规则，请在 Redirections 插件中编辑，或将其导入到本插件。', 'qingfeng-rewrite-rules-manager'); ?></p>
                </div>
                <?php endif; ?>
                <form method="post" style="margin-bottom: 30px;">
                    <?php wp_nonce_field('qingfeng_edit_redirect'); ?>
                    <input type="hidden" name="redirect_id" value="<?php echo $edit_redirect->id; ?>" />
                    <?php if ($is_redirections): ?>
                    <input type="hidden" name="from_redirections" value="1" />
                    <?php endif; ?>
                    <table class="form-table">
                        <tr>
                            <th><label for="source_url"><?php _e('源 URL（旧URL）', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <input type="text" name="source_url" id="source_url" 
                                       value="<?php echo esc_attr($edit_redirect->source_url); ?>" 
                                       class="regular-text" required 
                                       placeholder="/old-page.html" />
                                <p class="description">
                                    <?php _e('支持两种格式：', 'qingfeng-rewrite-rules-manager'); ?><br>
                                    <?php _e('1. 相对路径：/old-page.html 或 /old-post/（推荐）', 'qingfeng-rewrite-rules-manager'); ?><br>
                                    <?php _e('2. 完整URL：https://yourdomain.com/old-page.html（会自动提取路径部分）', 'qingfeng-rewrite-rules-manager'); ?><br>
                                    <strong><?php _e('示例：', 'qingfeng-rewrite-rules-manager'); ?></strong> 
                                    <code>/docs/123.html</code> 或 <code>http://qfacc.local/docs/123.html</code>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="target_url"><?php _e('目标 URL（新URL）', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <input type="text" name="target_url" id="target_url" 
                                       value="<?php echo esc_attr($edit_redirect->target_url); ?>" 
                                       class="regular-text" required 
                                       placeholder="/new-page.html" />
                                <p class="description">
                                    <?php _e('支持两种格式：', 'qingfeng-rewrite-rules-manager'); ?><br>
                                    <?php _e('1. 相对路径：/new-page.html 或 /new-post/（会自动转换为完整URL）', 'qingfeng-rewrite-rules-manager'); ?><br>
                                    <?php _e('2. 完整URL：https://yourdomain.com/new-page.html 或 https://external-site.com/page', 'qingfeng-rewrite-rules-manager'); ?><br>
                                    <strong><?php _e('示例：', 'qingfeng-rewrite-rules-manager'); ?></strong> 
                                    <code>/docs/188.html</code> 或 <code>http://qfacc.local/docs/188.html</code> 或 <code>https://external.com/page</code>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="status_code"><?php _e('状态码', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <select name="status_code" id="status_code">
                                    <option value="301" <?php selected($edit_redirect->status_code ?? 301, 301); ?>><?php _e('301 - 永久重定向', 'qingfeng-rewrite-rules-manager'); ?></option>
                                    <option value="302" <?php selected($edit_redirect->status_code ?? 301, 302); ?>><?php _e('302 - 临时重定向', 'qingfeng-rewrite-rules-manager'); ?></option>
                                    <option value="307" <?php selected($edit_redirect->status_code ?? 301, 307); ?>><?php _e('307 - 临时重定向（保持方法）', 'qingfeng-rewrite-rules-manager'); ?></option>
                                </select>
                            </td>
                        </tr>
                        <?php if (!$is_redirections): ?>
                        <tr>
                            <th><label for="edit_group_name"><?php _e('分组', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <input type="text" name="group_name" id="edit_group_name" 
                                       value="<?php echo esc_attr($edit_redirect->group_name ?? ''); ?>" 
                                       class="regular-text" />
                            </td>
                        </tr>
                        <tr>
                            <th><label for="edit_priority"><?php _e('优先级', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <input type="number" name="priority" id="edit_priority" 
                                       value="<?php echo esc_attr($edit_redirect->priority ?? 0); ?>" 
                                       class="small-text" min="0" max="999" />
                            </td>
                        </tr>
                        <tr>
                            <th><label for="edit_enabled"><?php _e('启用状态', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="enabled" id="edit_enabled" value="1" 
                                           <?php checked(isset($edit_redirect->enabled) ? $edit_redirect->enabled : 1, 1); ?> />
                                    <?php _e('启用此重定向规则', 'qingfeng-rewrite-rules-manager'); ?>
                                </label>
                            </td>
                        </tr>
                        <?php endif; ?>
                    </table>
                    <p>
                        <?php if (!$is_redirections): ?>
                        <input type="submit" name="edit_redirect" class="button button-primary" 
                               value="<?php esc_attr_e('更新重定向', 'qingfeng-rewrite-rules-manager'); ?>" />
                        <?php endif; ?>
                        <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects" class="button"><?php _e('取消', 'qingfeng-rewrite-rules-manager'); ?></a>
                        <?php if ($is_redirections): ?>
                        <a href="<?php echo admin_url('tools.php?page=redirection.php'); ?>" class="button button-primary">
                            <?php _e('在 Redirections 中编辑', 'qingfeng-rewrite-rules-manager'); ?>
                        </a>
                        <?php endif; ?>
                    </p>
                </form>
                <?php else: 
                    // 检查是否从404错误页面跳转过来
                    $add_from_404 = isset($_GET['add_redirect_from_404']) ? urldecode($_GET['add_redirect_from_404']) : '';
                    $suggest_target = isset($_GET['suggest_target']) ? urldecode($_GET['suggest_target']) : '';
                ?>
                <h3><?php _e('添加新重定向', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <?php if ($add_from_404): ?>
                <div class="notice notice-info" style="margin: 15px 0;">
                    <p><?php printf(__('正在为404错误创建重定向：<code>%s</code>', 'qingfeng-rewrite-rules-manager'), esc_html($add_from_404)); ?></p>
                    <?php if ($suggest_target): ?>
                    <p><?php printf(__('建议目标URL：<code>%s</code>', 'qingfeng-rewrite-rules-manager'), esc_html($suggest_target)); ?></p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <form method="post" style="margin-bottom: 30px;">
                    <?php wp_nonce_field('qingfeng_add_redirect'); ?>
                    <table class="form-table">
                        <tr>
                            <th><label for="source_url"><?php _e('源 URL（旧URL）', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <input type="text" name="source_url" id="source_url" 
                                       value="<?php echo $add_from_404 ? esc_attr($add_from_404) : ''; ?>"
                                       class="regular-text" required 
                                       placeholder="/old-page.html" />
                                <p class="description"><?php _e('例如：/old-page.html 或 /old-post/', 'qingfeng-rewrite-rules-manager'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="target_url"><?php _e('目标 URL（新URL）', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <input type="text" name="target_url" id="target_url" 
                                       value="<?php echo isset($suggest_target) && $suggest_target ? esc_attr($suggest_target) : ''; ?>"
                                       class="regular-text" required 
                                       placeholder="/new-page.html" />
                                <p class="description"><?php _e('例如：/new-page.html 或完整URL：https://example.com/new-page', 'qingfeng-rewrite-rules-manager'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="status_code"><?php _e('状态码', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <select name="status_code" id="status_code">
                                    <option value="301" selected><?php _e('301 - 永久重定向', 'qingfeng-rewrite-rules-manager'); ?></option>
                                    <option value="302"><?php _e('302 - 临时重定向', 'qingfeng-rewrite-rules-manager'); ?></option>
                                    <option value="307"><?php _e('307 - 临时重定向（保持方法）', 'qingfeng-rewrite-rules-manager'); ?></option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="add_group_name"><?php _e('分组', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <input type="text" name="group_name" id="add_group_name" 
                                       class="regular-text" 
                                       placeholder="<?php esc_attr_e('例如：产品页面', 'qingfeng-rewrite-rules-manager'); ?>" />
                            </td>
                        </tr>
                        <tr>
                            <th><label for="add_priority"><?php _e('优先级', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                            <td>
                                <input type="number" name="priority" id="add_priority" 
                                       value="0" class="small-text" min="0" max="999" />
                            </td>
                        </tr>
                    </table>
                    <p>
                        <input type="submit" name="add_redirect" class="button button-primary" 
                               value="<?php esc_attr_e('添加重定向', 'qingfeng-rewrite-rules-manager'); ?>" />
                    </p>
                </form>
                <?php endif; ?>
            </div>
            
            <div class="card" style="margin-top: 20px;">
                <h2 style="margin-bottom: 15px;"><?php _e('重定向列表', 'qingfeng-rewrite-rules-manager'); ?></h2>
                
                <!-- 搜索和筛选栏 -->
                <div style="margin: 0 0 20px 0; padding: 12px 15px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
                    <form method="get" style="display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end;">
                        <input type="hidden" name="page" value="qingfeng-flush-rewrite-rules" />
                        <input type="hidden" name="tab" value="redirects" />
                        
                        <!-- 搜索框 -->
                        <div style="flex: 1; min-width: 180px;">
                            <label style="display: block; margin-bottom: 4px; font-weight: 500; font-size: 12px; color: #50575e;"><?php _e('搜索', 'qingfeng-rewrite-rules-manager'); ?></label>
                            <input type="text" name="s" value="<?php echo esc_attr($search); ?>" 
                                   placeholder="<?php esc_attr_e('搜索URL...', 'qingfeng-rewrite-rules-manager'); ?>" 
                                   class="regular-text" style="width: 100%;" />
                        </div>
                        
                        <!-- 分组筛选 -->
                        <div style="min-width: 130px;">
                            <label style="display: block; margin-bottom: 4px; font-weight: 500; font-size: 12px; color: #50575e;"><?php _e('分组', 'qingfeng-rewrite-rules-manager'); ?></label>
                            <select name="filter_group" class="regular-text" style="width: 100%;">
                                <option value=""><?php _e('全部分组', 'qingfeng-rewrite-rules-manager'); ?></option>
                                <?php foreach ($all_groups as $group): ?>
                                <option value="<?php echo esc_attr($group); ?>" <?php selected($filter_group, $group); ?>>
                                    <?php echo esc_html($group); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <!-- 状态码筛选 -->
                        <div style="min-width: 100px;">
                            <label style="display: block; margin-bottom: 4px; font-weight: 500; font-size: 12px; color: #50575e;"><?php _e('状态码', 'qingfeng-rewrite-rules-manager'); ?></label>
                            <select name="filter_status" class="regular-text" style="width: 100%;">
                                <option value=""><?php _e('全部', 'qingfeng-rewrite-rules-manager'); ?></option>
                                <option value="301" <?php selected($filter_status, '301'); ?>>301</option>
                                <option value="302" <?php selected($filter_status, '302'); ?>>302</option>
                                <option value="307" <?php selected($filter_status, '307'); ?>>307</option>
                            </select>
                        </div>
                        
                        <!-- 启用状态筛选 -->
                        <div style="min-width: 100px;">
                            <label style="display: block; margin-bottom: 4px; font-weight: 500; font-size: 12px; color: #50575e;"><?php _e('启用', 'qingfeng-rewrite-rules-manager'); ?></label>
                            <select name="filter_enabled" class="regular-text" style="width: 100%;">
                                <option value=""><?php _e('全部', 'qingfeng-rewrite-rules-manager'); ?></option>
                                <option value="1" <?php selected($filter_enabled, '1'); ?>><?php _e('已启用', 'qingfeng-rewrite-rules-manager'); ?></option>
                                <option value="0" <?php selected($filter_enabled, '0'); ?>><?php _e('已禁用', 'qingfeng-rewrite-rules-manager'); ?></option>
                            </select>
                        </div>
                        
                        <!-- 排序 -->
                        <div style="min-width: 110px;">
                            <label style="display: block; margin-bottom: 4px; font-weight: 500; font-size: 12px; color: #50575e;"><?php _e('排序', 'qingfeng-rewrite-rules-manager'); ?></label>
                            <select name="orderby" class="regular-text" style="width: 100%;">
                                <option value="priority" <?php selected($orderby, 'priority'); ?>><?php _e('优先级', 'qingfeng-rewrite-rules-manager'); ?></option>
                                <option value="created_at" <?php selected($orderby, 'created_at'); ?>><?php _e('创建时间', 'qingfeng-rewrite-rules-manager'); ?></option>
                                <option value="hit_count" <?php selected($orderby, 'hit_count'); ?>><?php _e('访问次数', 'qingfeng-rewrite-rules-manager'); ?></option>
                                <option value="last_hit" <?php selected($orderby, 'last_hit'); ?>><?php _e('最后访问', 'qingfeng-rewrite-rules-manager'); ?></option>
                                <option value="source_url" <?php selected($orderby, 'source_url'); ?>><?php _e('源URL', 'qingfeng-rewrite-rules-manager'); ?></option>
                            </select>
                        </div>
                        
                        <div style="min-width: 90px;">
                            <label style="display: block; margin-bottom: 4px; font-weight: 500; font-size: 12px; color: #50575e;"><?php _e('顺序', 'qingfeng-rewrite-rules-manager'); ?></label>
                            <select name="order" class="regular-text" style="width: 100%;">
                                <option value="DESC" <?php selected($order, 'DESC'); ?>><?php _e('降序', 'qingfeng-rewrite-rules-manager'); ?></option>
                                <option value="ASC" <?php selected($order, 'ASC'); ?>><?php _e('升序', 'qingfeng-rewrite-rules-manager'); ?></option>
                            </select>
                        </div>
                        
                        <!-- 按钮 -->
                        <div style="display: flex; gap: 8px;">
                            <input type="submit" class="button button-primary" value="<?php esc_attr_e('筛选', 'qingfeng-rewrite-rules-manager'); ?>" />
                            <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects" class="button"><?php _e('重置', 'qingfeng-rewrite-rules-manager'); ?></a>
                        </div>
                    </form>
                    
                    <!-- 显示结果统计 -->
                    <div style="margin-top: 12px; padding-top: 12px; border-top: 1px solid #ddd; display: flex; justify-content: space-between; align-items: center;">
                        <span style="color: #50575e; font-size: 13px;">
                            <strong><?php printf(__('共 %d 条', 'qingfeng-rewrite-rules-manager'), $total_count); ?></strong>
                            <?php if ($total_pages > 1): ?>
                            <span style="color: #8c8f94; margin-left: 8px;"><?php printf(__('第 %d/%d 页', 'qingfeng-rewrite-rules-manager'), $paged, $total_pages); ?></span>
                            <?php endif; ?>
                        </span>
                        <?php if (!empty($redirects)): ?>
                        <span style="color: #8c8f94; font-size: 12px;">
                            <?php _e('每页显示', 'qingfeng-rewrite-rules-manager'); ?> <?php echo $per_page; ?> <?php _e('条', 'qingfeng-rewrite-rules-manager'); ?>
                        </span>
                        <?php endif; ?>
                    </div>
                </div>
                
                <?php if (!empty($redirects)): ?>
                <form method="post" id="redirects-form">
                    <?php wp_nonce_field('qingfeng_bulk_delete_redirects'); ?>
                    <div style="margin-bottom: 15px; padding: 10px 12px; background: #f6f7f7; border: 1px solid #ddd; border-radius: 4px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                        <span style="font-weight: 500; margin-right: 5px; color: #1d2327; font-size: 13px;"><?php _e('批量操作：', 'qingfeng-rewrite-rules-manager'); ?></span>
                        <input type="submit" name="bulk_delete_redirects" class="button button-small" 
                               value="<?php esc_attr_e('删除', 'qingfeng-rewrite-rules-manager'); ?>" 
                               onclick="return confirm('<?php esc_attr_e('确定要删除选中的重定向规则吗？', 'qingfeng-rewrite-rules-manager'); ?>');" />
                        <?php wp_nonce_field('qingfeng_bulk_enable_redirects'); ?>
                        <input type="submit" name="bulk_enable_redirects" class="button button-small" 
                               value="<?php esc_attr_e('启用', 'qingfeng-rewrite-rules-manager'); ?>" />
                        <?php wp_nonce_field('qingfeng_bulk_disable_redirects'); ?>
                        <input type="submit" name="bulk_disable_redirects" class="button button-small" 
                               value="<?php esc_attr_e('禁用', 'qingfeng-rewrite-rules-manager'); ?>" />
                        <button type="button" class="button button-small" onclick="document.getElementById('bulk-edit-form').style.display='block';">
                            <?php _e('批量编辑', 'qingfeng-rewrite-rules-manager'); ?>
                        </button>
                    </div>
                    
                    <!-- 批量编辑表单 -->
                    <div id="bulk-edit-form" style="display:none; margin: 15px 0; padding: 15px; background: #fff; border: 1px solid #ddd; border-radius: 4px;">
                        <h3><?php _e('批量编辑选中项', 'qingfeng-rewrite-rules-manager'); ?></h3>
                        <p class="description"><?php _e('只填写需要更新的字段，留空的字段将保持不变。', 'qingfeng-rewrite-rules-manager'); ?></p>
                        <table class="form-table">
                            <tr>
                                <th><label for="bulk_group_name"><?php _e('分组', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                                <td>
                                    <input type="text" name="bulk_group_name" id="bulk_group_name" 
                                           class="regular-text" 
                                           placeholder="<?php esc_attr_e('留空则不更新', 'qingfeng-rewrite-rules-manager'); ?>" />
                                    <p class="description"><?php _e('留空则不更新此字段', 'qingfeng-rewrite-rules-manager'); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="bulk_priority"><?php _e('优先级', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                                <td>
                                    <input type="number" name="bulk_priority" id="bulk_priority" 
                                           class="small-text" min="0" max="999" 
                                           placeholder="<?php esc_attr_e('留空则不更新', 'qingfeng-rewrite-rules-manager'); ?>" />
                                    <p class="description"><?php _e('留空则不更新此字段', 'qingfeng-rewrite-rules-manager'); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="bulk_enabled"><?php _e('启用状态', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                                <td>
                                    <select name="bulk_enabled" id="bulk_enabled" class="regular-text">
                                        <option value=""><?php _e('不更新', 'qingfeng-rewrite-rules-manager'); ?></option>
                                        <option value="1"><?php _e('启用', 'qingfeng-rewrite-rules-manager'); ?></option>
                                        <option value="0"><?php _e('禁用', 'qingfeng-rewrite-rules-manager'); ?></option>
                                    </select>
                                    <p class="description"><?php _e('选择"不更新"则保持原状态', 'qingfeng-rewrite-rules-manager'); ?></p>
                                </td>
                            </tr>
                        </table>
                        <p>
                            <?php wp_nonce_field('qingfeng_bulk_edit_redirects'); ?>
                            <input type="submit" name="bulk_edit_redirects" class="button button-primary" 
                                   value="<?php esc_attr_e('应用批量编辑', 'qingfeng-rewrite-rules-manager'); ?>" />
                            <button type="button" class="button" onclick="document.getElementById('bulk-edit-form').style.display='none';"><?php _e('取消', 'qingfeng-rewrite-rules-manager'); ?></button>
                        </p>
                    </div>
                    
                    <div class="qingfeng-table-wrapper">
                    <table class="widefat">
                        <thead>
                            <tr>
                                <th style="width: 3% !important;"><input type="checkbox" id="select-all" /></th>
                                <th style="width: 15% !important;">
                                    <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects&orderby=source_url&order=<?php echo $orderby === 'source_url' && $order === 'ASC' ? 'DESC' : 'ASC'; ?><?php echo $search ? '&s=' . urlencode($search) : ''; ?><?php echo $filter_group ? '&filter_group=' . urlencode($filter_group) : ''; ?><?php echo $filter_status ? '&filter_status=' . urlencode($filter_status) : ''; ?><?php echo $filter_enabled !== '' ? '&filter_enabled=' . urlencode($filter_enabled) : ''; ?>">
                                        <?php _e('源 URL', 'qingfeng-rewrite-rules-manager'); ?>
                                        <?php if ($orderby === 'source_url'): ?>
                                        <span><?php echo $order === 'ASC' ? '↑' : '↓'; ?></span>
                                        <?php endif; ?>
                                    </a>
                                </th>
                                <th style="width: 25% !important;"><?php _e('目标 URL', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 6% !important;"><?php _e('状态码', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 6% !important;"><?php _e('分组', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 6% !important;"><?php _e('优先级', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 6% !important;"><?php _e('启用', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 7% !important;">
                                    <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects&orderby=hit_count&order=<?php echo $orderby === 'hit_count' && $order === 'ASC' ? 'DESC' : 'ASC'; ?><?php echo $search ? '&s=' . urlencode($search) : ''; ?><?php echo $filter_group ? '&filter_group=' . urlencode($filter_group) : ''; ?><?php echo $filter_status ? '&filter_status=' . urlencode($filter_status) : ''; ?><?php echo $filter_enabled !== '' ? '&filter_enabled=' . urlencode($filter_enabled) : ''; ?>">
                                        <?php _e('访问次数', 'qingfeng-rewrite-rules-manager'); ?>
                                        <?php if ($orderby === 'hit_count'): ?>
                                        <span><?php echo $order === 'ASC' ? '↑' : '↓'; ?></span>
                                        <?php endif; ?>
                                    </a>
                                </th>
                                <th style="width: 10% !important;">
                                    <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects&orderby=last_hit&order=<?php echo $orderby === 'last_hit' && $order === 'ASC' ? 'DESC' : 'ASC'; ?><?php echo $search ? '&s=' . urlencode($search) : ''; ?><?php echo $filter_group ? '&filter_group=' . urlencode($filter_group) : ''; ?><?php echo $filter_status ? '&filter_status=' . urlencode($filter_status) : ''; ?><?php echo $filter_enabled !== '' ? '&filter_enabled=' . urlencode($filter_enabled) : ''; ?>">
                                        <?php _e('最后访问', 'qingfeng-rewrite-rules-manager'); ?>
                                        <?php if ($orderby === 'last_hit'): ?>
                                        <span><?php echo $order === 'ASC' ? '↑' : '↓'; ?></span>
                                        <?php endif; ?>
                                    </a>
                                </th>
                                <th style="width: 16% !important;"><?php _e('操作', 'qingfeng-rewrite-rules-manager'); ?></th>
                            </tr>
                        </thead>
                    <tbody>
                        <?php foreach ($redirects as $redirect): 
                            $source = isset($redirect->source) ? $redirect->source : 'qingfeng';
                            $is_redirections = ($source === 'redirections');
                            
                            // 处理目标URL显示（截断长URL，但允许显示更多字符）
                            $target_url_display = esc_html($redirect->target_url);
                            $target_url_full = esc_attr($redirect->target_url);
                            if (strlen($target_url_display) > 100) {
                                $target_url_display = substr($target_url_display, 0, 97) . '...';
                            }
                        ?>
                        <tr style="<?php echo $is_redirections ? 'background-color: #f0f8ff;' : ''; ?>">
                            <td style="padding: 10px 8px; text-align: center;">
                                <?php if (!$is_redirections): ?>
                                <input type="checkbox" name="redirect_ids[]" value="<?php echo $redirect->id; ?>" />
                                <?php else: ?>
                                <span style="color: #666;">—</span>
                                <?php endif; ?>
                            </td>
                            <td style="word-break: break-all; padding: 10px 8px;">
                                <code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 12px;"><?php echo esc_html($redirect->source_url); ?></code>
                                <?php if ($is_redirections): ?>
                                <span style="color: #0073aa; font-size: 11px; margin-left: 5px;">(Redirections)</span>
                                <?php endif; ?>
                            </td>
                            <td style="word-break: break-all; padding: 10px 8px;">
                                <code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 12px;" title="<?php echo $target_url_full; ?>">
                                    <?php echo strlen($target_url_display) > 80 ? esc_html(substr($target_url_display, 0, 77)) . '...' : $target_url_display; ?>
                                </code>
                            </td>
                            <td style="text-align: center; padding: 10px 8px;"><?php echo $redirect->status_code; ?></td>
                            <td style="text-align: center; padding: 10px 8px;">
                                <?php if (!$is_redirections && !empty($redirect->group_name)): ?>
                                <span class="status-badge" style="background-color: #2271b1; color: #fff; padding: 3px 8px; border-radius: 3px; font-size: 11px;">
                                    <?php echo esc_html($redirect->group_name); ?>
                                </span>
                                <?php else: ?>
                                <span style="color: #999;">—</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: center; padding: 10px 8px;">
                                <?php if (!$is_redirections): ?>
                                <span style="font-weight: 600; color: <?php echo intval($redirect->priority ?? 0) > 0 ? '#2271b1' : '#666'; ?>;">
                                    <?php echo intval($redirect->priority ?? 0); ?>
                                </span>
                                <?php else: ?>
                                <span style="color: #999;">—</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: center; padding: 10px 8px;">
                                <?php if (!$is_redirections): ?>
                                <span class="status-badge <?php echo (isset($redirect->enabled) && $redirect->enabled) ? 'enabled' : 'disabled'; ?>">
                                    <?php echo (isset($redirect->enabled) && $redirect->enabled) ? __('启用', 'qingfeng-rewrite-rules-manager') : __('禁用', 'qingfeng-rewrite-rules-manager'); ?>
                                </span>
                                <?php else: ?>
                                <span class="status-badge enabled"><?php _e('启用', 'qingfeng-rewrite-rules-manager'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: center; padding: 10px 8px;"><?php echo number_format($redirect->hit_count ?: 0); ?></td>
                            <td style="font-size: 12px; padding: 10px 8px;"><?php echo $redirect->last_hit ? date('Y-m-d H:i', strtotime($redirect->last_hit)) : __('从未', 'qingfeng-rewrite-rules-manager'); ?></td>
                            <td style="font-size: 12px; white-space: nowrap; padding: 10px 8px;">
                                <?php if ($is_redirections): ?>
                                <span style="color: #666;"><?php _e('由 Redirections 插件管理', 'qingfeng-rewrite-rules-manager'); ?></span>
                                <?php else: ?>
                                <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects&edit_redirect=<?php echo $redirect->id; ?>&edit_source=qingfeng">
                                    <?php _e('编辑', 'qingfeng-rewrite-rules-manager'); ?>
                                </a>
                                <span class="separator">|</span>
                                <a href="?page=qingfeng-flush-rewrite-rules&tab=logs&view=redirect&view_id=<?php echo $redirect->id; ?>">
                                    <?php _e('查看日志', 'qingfeng-rewrite-rules-manager'); ?>
                                </a>
                                <span class="separator">|</span>
                                <a href="<?php echo wp_nonce_url('?page=qingfeng-flush-rewrite-rules&tab=redirects&delete_redirect=' . $redirect->id, 'qingfeng_delete_redirect'); ?>" 
                                   onclick="return confirm('<?php esc_attr_e('确定要删除这条重定向规则吗？', 'qingfeng-rewrite-rules-manager'); ?>');">
                                    <?php _e('删除', 'qingfeng-rewrite-rules-manager'); ?>
                                </a>
                                <span class="separator">|</span>
                                <form method="post" style="display:inline;">
                                    <?php wp_nonce_field('qingfeng_reset_stats'); ?>
                                    <input type="hidden" name="redirect_id" value="<?php echo $redirect->id; ?>" />
                                    <input type="submit" name="reset_stats" class="button-link" 
                                           value="<?php esc_attr_e('重置统计', 'qingfeng-rewrite-rules-manager'); ?>" 
                                           onclick="return confirm('<?php esc_attr_e('确定要重置统计信息吗？', 'qingfeng-rewrite-rules-manager'); ?>');" />
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    </table>
                    </div>
                    
                    <!-- 分页 -->
                    <?php if ($total_pages > 1): ?>
                    <div class="tablenav" style="margin-top: 20px; margin-bottom: 20px;">
                        <div class="tablenav-pages">
                            <?php
                            $page_links = paginate_links(array(
                                'base' => add_query_arg('paged', '%#%'),
                                'format' => '',
                                'prev_text' => __('&laquo; 上一页'),
                                'next_text' => __('下一页 &raquo;'),
                                'total' => $total_pages,
                                'current' => $paged,
                                'mid_size' => 2,
                                'end_size' => 1
                            ));
                            echo $page_links;
                            ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </form>
                <script>
                document.getElementById('select-all').addEventListener('change', function() {
                    var checkboxes = document.querySelectorAll('input[name="redirect_ids[]"]');
                    checkboxes.forEach(function(cb) {
                        cb.checked = this.checked;
                    }, this);
                });
                </script>
                <?php else: ?>
                <p><?php _e('还没有添加任何重定向规则。', 'qingfeng-rewrite-rules-manager'); ?></p>
                <?php endif; ?>
            </div>
            
            <?php if ($this->has_redirections_plugin): ?>
            <div class="card" style="margin-top: 20px;">
                <h2><?php _e('Redirections 插件兼容', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <p><?php _e('本插件已检测到 Redirections 插件，并已启用兼容模式：', 'qingfeng-rewrite-rules-manager'); ?></p>
                <ul>
                    <li><?php _e('Redirections 插件的重定向规则会一并显示在列表中（蓝色背景）', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('如果 Redirections 插件没有匹配到重定向，本插件的规则会继续处理', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('Redirections 插件的规则需要在其插件中编辑', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php printf(__('当前检测到 %d 条 Redirections 插件的重定向规则', 'qingfeng-rewrite-rules-manager'), $redirections_count); ?></li>
                </ul>
                <h3><?php _e('导入功能', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <p><?php _e('您可以将 Redirections 插件的所有重定向规则导入到本插件，导入后可以停用 Redirections 插件。', 'qingfeng-rewrite-rules-manager'); ?></p>
                <ul>
                    <li><?php _e('导入时会自动跳过源URL已存在的规则（避免重复）', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('导入后会保留访问统计信息（访问次数、最后访问时间）', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('导入后可以安全停用 Redirections 插件', 'qingfeng-rewrite-rules-manager'); ?></li>
                </ul>
                <p>
                    <a href="<?php echo admin_url('tools.php?page=redirection.php'); ?>" class="button">
                        <?php _e('打开 Redirections 插件管理页面', 'qingfeng-rewrite-rules-manager'); ?>
                    </a>
                </p>
            </div>
            <?php endif; ?>
            
            <div class="card" style="margin-top: 20px;">
                <h2><?php _e('使用说明', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <h3><?php _e('源 URL（旧URL）说明：', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <ul>
                    <li><strong><?php _e('相对路径（推荐）', 'qingfeng-rewrite-rules-manager'); ?>：</strong><?php _e('直接输入路径，如', 'qingfeng-rewrite-rules-manager'); ?> <code>/docs/123.html</code> <?php _e('或', 'qingfeng-rewrite-rules-manager'); ?> <code>/old-page/</code></li>
                    <li><strong><?php _e('完整URL', 'qingfeng-rewrite-rules-manager'); ?>：</strong><?php _e('可以输入完整URL，如', 'qingfeng-rewrite-rules-manager'); ?> <code>http://qfacc.local/docs/123.html</code>，<?php _e('系统会自动提取路径部分用于匹配', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('源URL用于匹配访问者请求的URL，系统会自动提取路径部分进行匹配', 'qingfeng-rewrite-rules-manager'); ?></li>
                </ul>
                
                <h3><?php _e('目标 URL（新URL）说明：', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <ul>
                    <li><strong><?php _e('相对路径', 'qingfeng-rewrite-rules-manager'); ?>：</strong><?php _e('输入路径，如', 'qingfeng-rewrite-rules-manager'); ?> <code>/docs/188.html</code>，<?php _e('系统会自动转换为当前站点的完整URL', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><strong><?php _e('当前站点完整URL', 'qingfeng-rewrite-rules-manager'); ?>：</strong><?php _e('如', 'qingfeng-rewrite-rules-manager'); ?> <code>http://qfacc.local/docs/188.html</code>，<?php _e('系统会自动提取路径部分', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><strong><?php _e('外部站点URL', 'qingfeng-rewrite-rules-manager'); ?>：</strong><?php _e('如', 'qingfeng-rewrite-rules-manager'); ?> <code>https://external-site.com/page</code>，<?php _e('会保留完整URL用于重定向到外部站点', 'qingfeng-rewrite-rules-manager'); ?></li>
                </ul>
                
                <h3><?php _e('其他说明：', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <ul>
                    <li><?php _e('301 重定向是永久重定向，适合用于 URL 永久变更的情况（SEO友好）', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('302 重定向是临时重定向，适合用于临时跳转', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('系统会自动记录每个重定向的访问次数和最后访问时间', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('查询字符串（?参数）会自动保留到目标 URL', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('源URL必须唯一，不能重复添加相同的源URL', 'qingfeng-rewrite-rules-manager'); ?></li>
                </ul>
                
                <h3><?php _e('使用示例：', 'qingfeng-rewrite-rules-manager'); ?></h3>
                <div class="qingfeng-table-wrapper"><table class="widefat" style="margin-top: 10px;">
                    <thead>
                        <tr>
                            <th style="width: 25%;"><?php _e('场景', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 37.5%;"><?php _e('源 URL', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 37.5%;"><?php _e('目标 URL', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td style="vertical-align: middle;"><strong><?php _e('文章URL变更', 'qingfeng-rewrite-rules-manager'); ?></strong></td>
                            <td style="word-break: break-all;"><code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 13px;">/docs/123.html</code></td>
                            <td style="word-break: break-all;"><code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 13px;">/docs/188.html</code></td>
                        </tr>
                        <tr>
                            <td style="vertical-align: middle;"><strong><?php _e('使用完整URL输入', 'qingfeng-rewrite-rules-manager'); ?></strong></td>
                            <td style="word-break: break-all;"><code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 13px;">http://qfacc.local/docs/123.html</code></td>
                            <td style="word-break: break-all;"><code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 13px;">http://qfacc.local/docs/188.html</code></td>
                        </tr>
                        <tr>
                            <td style="vertical-align: middle;"><strong><?php _e('重定向到外部站点', 'qingfeng-rewrite-rules-manager'); ?></strong></td>
                            <td style="word-break: break-all;"><code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 13px;">/old-page/</code></td>
                            <td style="word-break: break-all;"><code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 13px;">https://external-site.com/new-page</code></td>
                        </tr>
                    </tbody>
                </table></div>
            </div>
            
            <?php elseif ($active_tab === '404'): 
                $errors_404 = $this->get_404_errors(100, false);
                $stats_404 = $this->get_404_stats();
            ?>
            <div class="card">
                <h2><?php _e('404 错误检测', 'qingfeng-rewrite-rules-manager'); ?></h2>
                
                <div style="margin: 15px 0; padding: 10px; background: #f0f0f1; border-left: 4px solid #2271b1;">
                    <p style="margin: 0;">
                        <strong><?php _e('统计信息：', 'qingfeng-rewrite-rules-manager'); ?></strong>
                        <?php printf(__('总计 %d 条404错误，其中 %d 条未解决，%d 条已解决。总访问次数：%s', 'qingfeng-rewrite-rules-manager'), 
                                     $stats_404['total'], 
                                     $stats_404['unresolved'], 
                                     $stats_404['resolved'],
                                     number_format($stats_404['total_hits'])); ?>
                    </p>
                </div>
                
                <?php if (!empty($errors_404)): ?>
                <form method="post" id="404-form">
                    <?php wp_nonce_field('qingfeng_bulk_resolve_404'); ?>
                    <?php wp_nonce_field('qingfeng_bulk_delete_404', 'qingfeng_bulk_delete_404_nonce'); ?>
                    <div class="button-group">
                        <input type="submit" name="bulk_resolve_404" class="button" 
                               value="<?php esc_attr_e('批量标记为已解决', 'qingfeng-rewrite-rules-manager'); ?>" />
                        <input type="submit" name="bulk_delete_404" class="button" 
                               value="<?php esc_attr_e('批量删除选中项', 'qingfeng-rewrite-rules-manager'); ?>" 
                               onclick="return confirm('<?php esc_attr_e('确定要删除选中的404错误记录吗？', 'qingfeng-rewrite-rules-manager'); ?>');" />
                        <form method="post" style="display: inline-block;">
                            <?php wp_nonce_field('qingfeng_clear_all_404'); ?>
                            <input type="submit" name="clear_all_404" class="button" 
                                   value="<?php esc_attr_e('清空所有记录', 'qingfeng-rewrite-rules-manager'); ?>" 
                                   onclick="return confirm('<?php esc_attr_e('确定要清空所有404错误记录吗？此操作不可恢复！', 'qingfeng-rewrite-rules-manager'); ?>');" />
                        </form>
                    </div>
                    <div class="qingfeng-table-wrapper">
                <table class="widefat">
                    <thead>
                        <tr>
                                <th style="width: 40px;"><input type="checkbox" id="select-all-404" /></th>
                                <th style="width: 300px;"><?php _e('404 URL', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 120px;"><?php _e('访问次数', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 150px;"><?php _e('首次发现', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 150px;"><?php _e('最后访问', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 200px;"><?php _e('来源页面', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 100px;"><?php _e('状态', 'qingfeng-rewrite-rules-manager'); ?></th>
                                <th style="width: 200px;"><?php _e('操作', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                            <?php foreach ($errors_404 as $error): ?>
                            <tr style="<?php echo $error->resolved ? 'background-color: #f0f0f1; opacity: 0.7;' : ''; ?>">
                                <td style="text-align: center; padding: 10px 8px;">
                                    <input type="checkbox" name="404_ids[]" value="<?php echo $error->id; ?>" />
                                </td>
                                <td style="word-break: break-all; padding: 10px 8px;">
                                    <code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 12px;"><?php echo esc_html($error->url); ?></code>
                                </td>
                                <td style="text-align: center; padding: 10px 8px;">
                                    <strong><?php echo number_format($error->hit_count); ?></strong>
                                </td>
                                <td style="font-size: 12px; padding: 10px 8px;">
                                    <?php echo date('Y-m-d H:i', strtotime($error->first_seen)); ?>
                                </td>
                                <td style="font-size: 12px; padding: 10px 8px;">
                                    <?php echo date('Y-m-d H:i', strtotime($error->last_seen)); ?>
                                </td>
                                <td style="font-size: 11px; padding: 10px 8px; word-break: break-all; max-width: 200px; overflow: hidden; text-overflow: ellipsis;" title="<?php echo esc_attr($error->referer ?: __('直接访问', 'qingfeng-rewrite-rules-manager')); ?>">
                                    <?php echo $error->referer ? esc_html(substr($error->referer, 0, 50)) . '...' : __('直接访问', 'qingfeng-rewrite-rules-manager'); ?>
                                </td>
                                <td style="text-align: center; padding: 10px 8px;">
                                    <?php if ($error->resolved): ?>
                                    <span class="status-badge resolved"><?php _e('已解决', 'qingfeng-rewrite-rules-manager'); ?></span>
                                    <?php else: ?>
                                    <span class="status-badge unresolved"><?php _e('未解决', 'qingfeng-rewrite-rules-manager'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size: 12px; white-space: nowrap; padding: 10px 8px;">
                                    <?php if (!$error->resolved): 
                                        // 获取修复建议
                                        $suggestions_data = $this->get_404_fix_suggestions($error->id);
                                    ?>
                                    <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects&add_redirect_from_404=<?php echo urlencode($error->url); ?>">
                                        <?php _e('创建重定向', 'qingfeng-rewrite-rules-manager'); ?>
                                    </a>
                                    <span class="separator">|</span>
                                    <?php if (!empty($suggestions_data['suggestions'])): ?>
                                    <a href="#" onclick="event.preventDefault(); var el=document.getElementById('suggestions-<?php echo $error->id; ?>'); el.style.display=el.style.display==='none'?'block':'none';">
                                        <?php _e('修复建议', 'qingfeng-rewrite-rules-manager'); ?> (<?php echo count($suggestions_data['suggestions']); ?>)
                                    </a>
                                    <span class="separator">|</span>
                                    
                                    <!-- 修复建议弹窗 -->
                                    <div id="suggestions-<?php echo $error->id; ?>" style="display:none; position:absolute; background:#fff; border:2px solid #2271b1; padding:15px; border-radius:4px; box-shadow:0 2px 10px rgba(0,0,0,0.2); z-index:1000; margin-top:20px; min-width:400px;">
                                        <h4 style="margin-top:0;"><?php _e('修复建议', 'qingfeng-rewrite-rules-manager'); ?></h4>
                                        <ul style="margin:10px 0; padding-left:20px; list-style:disc;">
                                            <?php foreach ($suggestions_data['suggestions'] as $suggestion): ?>
                                            <li style="margin:8px 0;">
                                                <strong><?php echo esc_html($suggestion['reason'] ?? ''); ?></strong><br>
                                                <code style="font-size:11px;"><?php echo esc_html($suggestion['url']); ?></code>
                                                <span style="color:#666; font-size:11px;"> (<?php echo $suggestion['confidence']; ?>% 匹配度)</span><br>
                                                <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects&add_redirect_from_404=<?php echo urlencode($error->url); ?>&suggest_target=<?php echo urlencode($suggestion['url']); ?>" 
                                                   class="button button-small" style="margin-top:5px;">
                                                    <?php _e('使用此建议', 'qingfeng-rewrite-rules-manager'); ?>
                                                </a>
                                            </li>
                                            <?php endforeach; ?>
                                        </ul>
                                        <button type="button" class="button" onclick="document.getElementById('suggestions-<?php echo $error->id; ?>').style.display='none';"><?php _e('关闭', 'qingfeng-rewrite-rules-manager'); ?></button>
                                    </div>
                                    <?php endif; ?>
                                    <?php endif; ?>
                                    <a href="?page=qingfeng-flush-rewrite-rules&tab=logs&view=404&view_id=<?php echo $error->id; ?>" 
                                       style="text-decoration: none; margin-right: 5px;">
                                        <?php _e('查看日志', 'qingfeng-rewrite-rules-manager'); ?>
                                    </a>
                                    <span style="color: #ccc; margin: 0 3px;">|</span>
                                    <a href="<?php echo wp_nonce_url('?page=qingfeng-flush-rewrite-rules&tab=404&resolve_404=' . $error->id, 'qingfeng_resolve_404'); ?>">
                                        <?php _e('标记已解决', 'qingfeng-rewrite-rules-manager'); ?>
                                    </a>
                                    <span class="separator">|</span>
                                    <a href="<?php echo wp_nonce_url('?page=qingfeng-flush-rewrite-rules&tab=404&delete_404=' . $error->id, 'qingfeng_delete_404'); ?>" 
                                       onclick="return confirm('<?php esc_attr_e('确定要删除这条404错误记录吗？', 'qingfeng-rewrite-rules-manager'); ?>');"
                                       style="text-decoration: none;">
                                        <?php _e('删除', 'qingfeng-rewrite-rules-manager'); ?>
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </form>
                <script>
                document.getElementById('select-all-404').addEventListener('change', function() {
                    var checkboxes = document.querySelectorAll('input[name="404_ids[]"]');
                    checkboxes.forEach(function(cb) {
                        cb.checked = this.checked;
                    }, this);
                });
                </script>
                <?php else: ?>
                <p><?php _e('还没有记录到任何404错误。', 'qingfeng-rewrite-rules-manager'); ?></p>
                <?php endif; ?>
            </div>
            
            <div class="card" style="margin-top: 20px;">
                <h2><?php _e('使用说明', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <ul>
                    <li><?php _e('系统会自动记录所有404错误，包括访问次数、来源页面等信息', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('点击"创建重定向"可以快速为404错误创建重定向规则', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('标记为"已解决"后，该404错误会显示为灰色，但不会被删除', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('可以批量标记为已解决或批量删除404错误记录', 'qingfeng-rewrite-rules-manager'); ?></li>
                    <li><?php _e('系统会自动排除WordPress核心路径和常见文件（如favicon.ico、robots.txt等）', 'qingfeng-rewrite-rules-manager'); ?></li>
                </ul>
            </div>
            
            <?php elseif ($active_tab === 'logs'): 
                $log_retention_days = intval(get_option('qingfeng_log_retention_days', 30));
                $view_type = isset($_GET['view']) ? sanitize_text_field($_GET['view']) : 'redirect';
                $view_id = isset($_GET['view_id']) ? intval($_GET['view_id']) : null;
            ?>
            <div class="card">
                <h2><?php _e('日志查询', 'qingfeng-rewrite-rules-manager'); ?></h2>
                <p><?php _e('查看和管理重定向访问日志和404错误日志，支持按条件筛选和导出。', 'qingfeng-rewrite-rules-manager'); ?></p>
                
                <div class="button-group" style="margin: 15px 0;">
                    <a href="?page=qingfeng-flush-rewrite-rules&tab=logs&view=redirect" 
                       class="button <?php echo $view_type === 'redirect' ? 'button-primary' : ''; ?>">
                        <?php _e('重定向日志', 'qingfeng-rewrite-rules-manager'); ?>
                    </a>
                    <a href="?page=qingfeng-flush-rewrite-rules&tab=logs&view=404" 
                       class="button <?php echo $view_type === '404' ? 'button-primary' : ''; ?>">
                        <?php _e('404日志', 'qingfeng-rewrite-rules-manager'); ?>
                    </a>
                    <a href="?page=qingfeng-flush-rewrite-rules&tab=logs&view=settings" 
                       class="button <?php echo $view_type === 'settings' ? 'button-primary' : ''; ?>">
                        <?php _e('日志设置', 'qingfeng-rewrite-rules-manager'); ?>
                    </a>
                </div>
                
                <?php if ($view_type === 'redirect'): 
                    global $wpdb;
                    $redirect_logs = $this->get_redirect_logs($view_id, 100);
                    $redirect_logs_count = $wpdb->get_var("SELECT COUNT(*) FROM {$this->redirect_logs_table}");
                ?>
                <div style="margin: 15px 0; padding: 10px; background: #f0f0f1; border-left: 4px solid #2271b1;">
                    <p style="margin: 0;">
                        <strong><?php _e('统计信息：', 'qingfeng-rewrite-rules-manager'); ?></strong>
                        <?php printf(__('总计 %s 条重定向访问记录', 'qingfeng-rewrite-rules-manager'), number_format($redirect_logs_count)); ?>
                        <?php if ($view_id): ?>
                        | <a href="?page=qingfeng-flush-rewrite-rules&tab=logs&view=redirect"><?php _e('查看全部', 'qingfeng-rewrite-rules-manager'); ?></a>
                        <?php endif; ?>
                    </p>
                </div>
                
                <div style="margin-bottom: 10px;">
                    <a href="<?php echo wp_nonce_url('?page=qingfeng-flush-rewrite-rules&tab=logs&view=redirect&export_redirect_logs=1' . ($view_id ? '&redirect_id=' . $view_id : ''), 'qingfeng_export_redirect_logs'); ?>" 
                       class="button">
                        <?php _e('导出CSV', 'qingfeng-rewrite-rules-manager'); ?>
                    </a>
                </div>
                
                <?php if (!empty($redirect_logs)): ?>
                <div class="qingfeng-table-wrapper">
                <table class="widefat">
                    <thead>
                        <tr>
                            <th style="width: 80px;"><?php _e('ID', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 100px;"><?php _e('重定向ID', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 250px;"><?php _e('源URL', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 300px;"><?php _e('目标URL', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 200px;"><?php _e('来源页面', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 120px;"><?php _e('IP地址', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 150px;"><?php _e('访问时间', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($redirect_logs as $log): ?>
                        <tr>
                            <td style="padding: 10px 8px;"><?php echo $log->id; ?></td>
                            <td style="padding: 10px 8px;">
                                <a href="?page=qingfeng-flush-rewrite-rules&tab=redirects&edit_redirect=<?php echo $log->redirect_id; ?>&edit_source=qingfeng">
                                    <?php echo $log->redirect_id; ?>
                                </a>
                            </td>
                            <td style="word-break: break-all; padding: 10px 8px;">
                                <code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 12px;"><?php echo esc_html($log->source_url); ?></code>
                            </td>
                            <td style="word-break: break-all; padding: 10px 8px;">
                                <code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 12px;" title="<?php echo esc_attr($log->target_url); ?>">
                                    <?php echo strlen($log->target_url) > 50 ? esc_html(substr($log->target_url, 0, 47)) . '...' : esc_html($log->target_url); ?>
                                </code>
                            </td>
                            <td style="font-size: 11px; padding: 10px 8px; word-break: break-all; max-width: 200px; overflow: hidden; text-overflow: ellipsis;" title="<?php echo esc_attr($log->referer ?: __('直接访问', 'qingfeng-rewrite-rules-manager')); ?>">
                                <?php echo $log->referer ? esc_html(substr($log->referer, 0, 50)) . '...' : __('直接访问', 'qingfeng-rewrite-rules-manager'); ?>
                            </td>
                            <td style="font-size: 12px; padding: 10px 8px;"><?php echo esc_html($log->ip_address ?: '-'); ?></td>
                            <td style="font-size: 12px; padding: 10px 8px;"><?php echo date('Y-m-d H:i:s', strtotime($log->created_at)); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php else: ?>
                <p><?php _e('还没有重定向访问记录。', 'qingfeng-rewrite-rules-manager'); ?></p>
                <?php endif; ?>
                
                <?php elseif ($view_type === '404'): 
                    global $wpdb;
                    $logs_404 = $this->get_404_detail_logs($view_id, 100);
                    $logs_404_count = $wpdb->get_var("SELECT COUNT(*) FROM {$this->logs_404_table}");
                ?>
                <div style="margin: 15px 0; padding: 10px; background: #f0f0f1; border-left: 4px solid #2271b1;">
                    <p style="margin: 0;">
                        <strong><?php _e('统计信息：', 'qingfeng-rewrite-rules-manager'); ?></strong>
                        <?php printf(__('总计 %s 条404访问记录', 'qingfeng-rewrite-rules-manager'), number_format($logs_404_count)); ?>
                        <?php if ($view_id): ?>
                        | <a href="?page=qingfeng-flush-rewrite-rules&tab=logs&view=404"><?php _e('查看全部', 'qingfeng-rewrite-rules-manager'); ?></a>
                        <?php endif; ?>
                    </p>
                </div>
                
                <div style="margin-bottom: 10px;">
                    <a href="<?php echo wp_nonce_url('?page=qingfeng-flush-rewrite-rules&tab=logs&view=404&export_404_logs=1' . ($view_id ? '&error_id=' . $view_id : ''), 'qingfeng_export_404_logs'); ?>" 
                       class="button">
                        <?php _e('导出CSV', 'qingfeng-rewrite-rules-manager'); ?>
                    </a>
                </div>
                
                <?php if (!empty($logs_404)): ?>
                <div class="qingfeng-table-wrapper">
                <table class="widefat">
                    <thead>
                        <tr>
                            <th style="width: 80px;"><?php _e('ID', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 100px;"><?php _e('错误ID', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 300px;"><?php _e('404 URL', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 250px;"><?php _e('来源页面', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 120px;"><?php _e('IP地址', 'qingfeng-rewrite-rules-manager'); ?></th>
                            <th style="width: 150px;"><?php _e('访问时间', 'qingfeng-rewrite-rules-manager'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs_404 as $log): ?>
                        <tr>
                            <td style="padding: 10px 8px;"><?php echo $log->id; ?></td>
                            <td style="padding: 10px 8px;">
                                <?php if ($log->error_id): ?>
                                <a href="?page=qingfeng-flush-rewrite-rules&tab=404">
                                    <?php echo $log->error_id; ?>
                                </a>
                                <?php else: ?>
                                -
                                <?php endif; ?>
                            </td>
                            <td style="word-break: break-all; padding: 10px 8px;">
                                <code style="background: #f5f5f5; padding: 3px 6px; border-radius: 3px; font-size: 12px;"><?php echo esc_html($log->url); ?></code>
                            </td>
                            <td style="font-size: 11px; padding: 10px 8px; word-break: break-all; max-width: 250px; overflow: hidden; text-overflow: ellipsis;" title="<?php echo esc_attr($log->referer ?: __('直接访问', 'qingfeng-rewrite-rules-manager')); ?>">
                                <?php echo $log->referer ? esc_html(substr($log->referer, 0, 50)) . '...' : __('直接访问', 'qingfeng-rewrite-rules-manager'); ?>
                            </td>
                            <td style="font-size: 12px; padding: 10px 8px;"><?php echo esc_html($log->ip_address ?: '-'); ?></td>
                            <td style="font-size: 12px; padding: 10px 8px;"><?php echo date('Y-m-d H:i:s', strtotime($log->created_at)); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
                <?php else: ?>
                <p><?php _e('还没有404访问记录。', 'qingfeng-rewrite-rules-manager'); ?></p>
                <?php endif; ?>
                
                <?php elseif ($view_type === 'settings'): ?>
                <div class="card">
                    <h2><?php _e('日志设置', 'qingfeng-rewrite-rules-manager'); ?></h2>
                    <form method="post">
                        <?php wp_nonce_field('qingfeng_cleanup_logs'); ?>
                        <table class="form-table">
                            <tr>
                                <th><label for="log_retention_days"><?php _e('日志保留天数', 'qingfeng-rewrite-rules-manager'); ?></label></th>
                                <td>
                                    <input type="number" name="log_retention_days" id="log_retention_days" 
                                           value="<?php echo esc_attr($log_retention_days); ?>" 
                                           min="0" max="365" class="small-text" />
                                    <p class="description">
                                        <?php _e('设置日志保留天数，超过此天数的日志将被自动清理。设置为0表示永久保留。系统每天会自动清理一次旧日志。', 'qingfeng-rewrite-rules-manager'); ?>
                                    </p>
                                </td>
                            </tr>
                        </table>
                        <p>
                            <input type="submit" name="cleanup_logs" class="button button-primary" 
                                   value="<?php esc_attr_e('保存设置并清理旧日志', 'qingfeng-rewrite-rules-manager'); ?>" />
                        </p>
                    </form>
                    
                    <div style="margin-top: 20px; padding: 15px; background: #fff3cd; border-left: 4px solid #ffb900;">
                        <h3><?php _e('日志统计', 'qingfeng-rewrite-rules-manager'); ?></h3>
                        <ul>
                            <?php global $wpdb; ?>
                            <li><?php printf(__('重定向日志：%s 条', 'qingfeng-rewrite-rules-manager'), number_format($wpdb->get_var("SELECT COUNT(*) FROM {$this->redirect_logs_table}"))); ?></li>
                            <li><?php printf(__('404详细日志：%s 条', 'qingfeng-rewrite-rules-manager'), number_format($wpdb->get_var("SELECT COUNT(*) FROM {$this->logs_404_table}"))); ?></li>
                        </ul>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            
            <?php endif; ?>
        </div>
        <?php
    }
    
    /**
     * 格式化字节数
     */
    private function format_bytes($bytes) {
        if (empty($bytes) || $bytes == 0) return '0 B';
        $units = array('B', 'KB', 'MB', 'GB');
        $i = floor(log($bytes, 1024));
        return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
    }
    
    // ==================== 新增功能开始 ====================
    
    /**
     * 1. 检测重定向链和循环重定向
     */
    private function detect_redirect_chains() {
        global $wpdb;
        $redirects = $this->get_all_redirects(true);
        $chains = array();
        $loops = array();
        
        // 构建URL映射
        $url_map = array();
        foreach ($redirects as $redirect) {
            $source = $this->normalize_url($redirect->source_url, true);
            $target = $this->normalize_url($redirect->target_url, false);
            $url_map[$source] = array(
                'target' => $target,
                'redirect' => $redirect,
                'visited' => false
            );
        }
        
        // 检测链和循环
        foreach ($url_map as $source => $data) {
            if ($data['visited']) continue;
            
            $chain = array();
            $current = $source;
            $visited_in_chain = array();
            
            while (isset($url_map[$current]) && !$url_map[$current]['visited']) {
                $url_map[$current]['visited'] = true;
                $visited_in_chain[$current] = true;
                $chain[] = $current;
                
                $target = $url_map[$current]['target'];
                
                // 检查是否形成循环
                if (isset($visited_in_chain[$target])) {
                    $loop_start = array_search($target, $chain);
                    $loop = array_slice($chain, $loop_start);
                    $loop[] = $target; // 闭合循环
                    $loops[] = array(
                        'chain' => $loop,
                        'redirects' => array_map(function($url) use ($url_map) {
                            return $url_map[$url]['redirect'];
                        }, $loop)
                    );
                    break;
                }
                
                // 检查目标是否也是源URL
                if (isset($url_map[$target])) {
                    $current = $target;
                } else {
                    // 链结束
                    if (count($chain) > 1) {
                        $chains[] = array(
                            'chain' => $chain,
                            'final_target' => $target,
                            'redirects' => array_map(function($url) use ($url_map) {
                                return $url_map[$url]['redirect'];
                            }, $chain)
                        );
                    }
                    break;
                }
            }
        }
        
        return array(
            'chains' => $chains,
            'loops' => $loops
        );
    }
    
    /**
     * 2. 批量导入重定向规则
     */
    private function import_redirects_from_file($file_path, $format = 'csv') {
        global $wpdb;
        $imported = 0;
        $skipped = 0;
        $errors = array();
        
        if (!file_exists($file_path)) {
            return array('success' => false, 'message' => __('文件不存在', 'qingfeng-rewrite-rules-manager'));
        }
        
        $handle = fopen($file_path, 'r');
        if (!$handle) {
            return array('success' => false, 'message' => __('无法打开文件', 'qingfeng-rewrite-rules-manager'));
        }
        
        // 读取第一行作为标题
        $headers = fgetcsv($handle);
        
        while (($data = fgetcsv($handle)) !== false) {
            if (count($data) < 2) continue;
            
            $source_url = trim($data[0]);
            $target_url = trim($data[1]);
            $status_code = isset($data[2]) ? intval($data[2]) : 301;
            $group_name = isset($data[3]) ? trim($data[3]) : null;
            $tags = isset($data[4]) ? trim($data[4]) : null;
            $priority = isset($data[5]) ? intval($data[5]) : 0;
            
            if (empty($source_url) || empty($target_url)) {
                $skipped++;
                continue;
            }
            
            // 规范化URL
            $source_url = $this->normalize_url($source_url, true);
            $target_url = $this->normalize_url($target_url, false);
            
            // 检查是否已存在
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->redirects_table} WHERE source_url = %s LIMIT 1",
                $source_url
            ));
            
            if ($existing) {
                $skipped++;
                continue;
            }
            
            // 插入新规则
            $result = $wpdb->insert(
                $this->redirects_table,
                array(
                    'source_url' => $source_url,
                    'target_url' => $target_url,
                    'status_code' => $status_code,
                    'group_name' => $group_name,
                    'tags' => $tags,
                    'priority' => $priority,
                    'enabled' => 1
                ),
                array('%s', '%s', '%d', '%s', '%s', '%d', '%d')
            );
            
            if ($result) {
                $imported++;
                $this->log_action('import_redirect', $wpdb->insert_id, json_encode(array(
                    'source_url' => $source_url,
                    'target_url' => $target_url
                )));
            } else {
                $errors[] = sprintf(__('导入失败：%s -> %s', 'qingfeng-rewrite-rules-manager'), $source_url, $target_url);
            }
        }
        
        fclose($handle);
        
        return array(
            'success' => true,
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => $errors
        );
    }
    
    /**
     * 3. 批量导出重定向规则
     */
    private function export_redirects_to_file($format = 'csv', $filters = array()) {
        global $wpdb;
        
        $query = "SELECT source_url, target_url, status_code, group_name, tags, priority, enabled, hit_count, created_at 
                  FROM {$this->redirects_table} WHERE 1=1";
        
        if (!empty($filters['group'])) {
            $query .= $wpdb->prepare(" AND group_name = %s", $filters['group']);
        }
        
        if (isset($filters['enabled'])) {
            $query .= $wpdb->prepare(" AND enabled = %d", $filters['enabled'] ? 1 : 0);
        }
        
        $query .= " ORDER BY priority DESC, created_at DESC";
        
        $redirects = $wpdb->get_results($query);
        
        if ($format === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=redirects_' . date('Y-m-d') . '.csv');
            
            $output = fopen('php://output', 'w');
            fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM
            
            // 输出标题
            fputcsv($output, array(
                __('源URL', 'qingfeng-rewrite-rules-manager'),
                __('目标URL', 'qingfeng-rewrite-rules-manager'),
                __('状态码', 'qingfeng-rewrite-rules-manager'),
                __('分组', 'qingfeng-rewrite-rules-manager'),
                __('标签', 'qingfeng-rewrite-rules-manager'),
                __('优先级', 'qingfeng-rewrite-rules-manager'),
                __('启用', 'qingfeng-rewrite-rules-manager'),
                __('访问次数', 'qingfeng-rewrite-rules-manager'),
                __('创建时间', 'qingfeng-rewrite-rules-manager')
            ));
            
            foreach ($redirects as $redirect) {
                fputcsv($output, array(
                    $redirect->source_url,
                    $redirect->target_url,
                    $redirect->status_code,
                    $redirect->group_name ?: '',
                    $redirect->tags ?: '',
                    $redirect->priority,
                    $redirect->enabled ? 1 : 0,
                    $redirect->hit_count,
                    $redirect->created_at
                ));
            }
            
            fclose($output);
            exit;
        } elseif ($format === 'json') {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename=redirects_' . date('Y-m-d') . '.json');
            
            echo json_encode($redirects, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    
    /**
     * 4. 404自动修复建议
     */
    private function get_404_fix_suggestions($error_id = null, $limit = 10) {
        global $wpdb;
        
        if ($error_id) {
            $error = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->errors_404_table} WHERE id = %d LIMIT 1",
                $error_id
            ));
            
            if (!$error) return array();
            
            $url = $error->url;
        } else {
            // 获取热门404错误
            $errors = $wpdb->get_results(
                "SELECT * FROM {$this->errors_404_table} 
                 WHERE resolved = 0 
                 ORDER BY hit_count DESC 
                 LIMIT " . intval($limit)
            );
            
            $suggestions = array();
            foreach ($errors as $error) {
                $suggestions[$error->id] = $this->suggest_fix_for_404($error);
            }
            
            return $suggestions;
        }
        
        return $this->suggest_fix_for_404($error);
    }
    
    /**
     * 为单个404错误提供修复建议
     */
    private function suggest_fix_for_404($error) {
        global $wpdb;
        
        $suggestions = array();
        $url = $error->url;
        $url_path = parse_url($url, PHP_URL_PATH);
        $url_basename = basename($url_path);
        
        // 1. 检查是否有相似的文章
        $similar_posts = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_name, post_type 
             FROM {$wpdb->posts} 
             WHERE post_status = 'publish' 
             AND (post_name LIKE %s OR post_title LIKE %s)
             LIMIT 5",
            '%' . $wpdb->esc_like($url_basename) . '%',
            '%' . $wpdb->esc_like($url_basename) . '%'
        ));
        
        foreach ($similar_posts as $post) {
            $suggestions[] = array(
                'type' => 'similar_post',
                'title' => $post->post_title,
                'url' => get_permalink($post->ID),
                'confidence' => 70,
                'reason' => sprintf(__('找到相似文章：%s', 'qingfeng-rewrite-rules-manager'), $post->post_title)
            );
        }
        
        // 2. 检查是否有重定向到相似URL
        $similar_redirects = $wpdb->get_results($wpdb->prepare(
            "SELECT target_url, hit_count 
             FROM {$this->redirects_table} 
             WHERE target_url LIKE %s 
             ORDER BY hit_count DESC 
             LIMIT 3",
            '%' . $wpdb->esc_like($url_basename) . '%'
        ));
        
        foreach ($similar_redirects as $redirect) {
            $suggestions[] = array(
                'type' => 'similar_redirect',
                'url' => $redirect->target_url,
                'confidence' => 60,
                'reason' => sprintf(__('已有相似重定向规则（访问 %d 次）', 'qingfeng-rewrite-rules-manager'), $redirect->hit_count)
            );
        }
        
        // 3. 检查来源页面，推荐重定向到首页或分类页
        if ($error->referer) {
            $suggestions[] = array(
                'type' => 'homepage',
                'url' => home_url('/'),
                'confidence' => 30,
                'reason' => __('重定向到首页', 'qingfeng-rewrite-rules-manager')
            );
        }
        
        // 按置信度排序
        usort($suggestions, function($a, $b) {
            return $b['confidence'] - $a['confidence'];
        });
        
        return array(
            'error' => $error,
            'suggestions' => array_slice($suggestions, 0, 5)
        );
    }
    
    /**
     * 7. 记录操作日志
     */
    private function log_action($action_type, $target_id = null, $action_data = null) {
        global $wpdb;
        
        $user_id = get_current_user_id();
        $user_ip = $_SERVER['REMOTE_ADDR'] ?? '';
        
        $wpdb->insert(
            $this->action_logs_table,
            array(
                'action_type' => $action_type,
                'action_target' => $target_id ? 'redirect_' . $target_id : null,
                'action_data' => $action_data ? json_encode($action_data) : null,
                'user_id' => $user_id,
                'user_ip' => $user_ip
            ),
            array('%s', '%s', '%s', '%d', '%s')
        );
    }
    
    /**
     * 8. 备份重定向规则
     */
    private function backup_redirects() {
        global $wpdb;
        
        $redirects = $wpdb->get_results("SELECT * FROM {$this->redirects_table}");
        $backup_data = array(
            'version' => '1.0',
            'date' => current_time('mysql'),
            'count' => count($redirects),
            'redirects' => $redirects
        );
        
        $backup_file = wp_upload_dir()['basedir'] . '/qingfeng-redirects-backup-' . date('Y-m-d-His') . '.json';
        file_put_contents($backup_file, json_encode($backup_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        
        $this->log_action('backup', null, json_encode(array('file' => $backup_file, 'count' => count($redirects))));
        
        return $backup_file;
    }
    
    /**
     * 9. 恢复重定向规则
     */
    private function restore_redirects($backup_file) {
        if (!file_exists($backup_file)) {
            return array('success' => false, 'message' => __('备份文件不存在', 'qingfeng-rewrite-rules-manager'));
        }
        
        $backup_data = json_decode(file_get_contents($backup_file), true);
        
        if (!$backup_data || !isset($backup_data['redirects'])) {
            return array('success' => false, 'message' => __('备份文件格式错误', 'qingfeng-rewrite-rules-manager'));
        }
        
        global $wpdb;
        $restored = 0;
        $skipped = 0;
        
        foreach ($backup_data['redirects'] as $redirect) {
            // 检查是否已存在
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->redirects_table} WHERE source_url = %s LIMIT 1",
                $redirect['source_url']
            ));
            
            if ($existing) {
                $skipped++;
                continue;
            }
            
            $wpdb->insert(
                $this->redirects_table,
                array(
                    'source_url' => $redirect['source_url'],
                    'target_url' => $redirect['target_url'],
                    'status_code' => $redirect['status_code'],
                    'group_name' => isset($redirect['group_name']) ? $redirect['group_name'] : null,
                    'tags' => isset($redirect['tags']) ? $redirect['tags'] : null,
                    'priority' => isset($redirect['priority']) ? $redirect['priority'] : 0,
                    'enabled' => isset($redirect['enabled']) ? $redirect['enabled'] : 1
                )
            );
            
            if ($wpdb->insert_id) {
                $restored++;
            }
        }
        
        $this->log_action('restore', null, json_encode(array('file' => $backup_file, 'restored' => $restored, 'skipped' => $skipped)));
        
        return array(
            'success' => true,
            'restored' => $restored,
            'skipped' => $skipped
        );
    }
    
    /**
     * 10. 性能监控 - 记录重定向响应时间
     */
    private function record_redirect_performance($redirect_id, $response_time) {
        global $wpdb;
        
        // 更新平均响应时间（简单移动平均）
        $current = $wpdb->get_var($wpdb->prepare(
            "SELECT response_time FROM {$this->redirects_table} WHERE id = %d",
            $redirect_id
        ));
        
        if ($current === null) {
            $new_avg = $response_time;
        } else {
            // 使用加权平均（新值权重0.3，旧值权重0.7）
            $new_avg = ($current * 0.7) + ($response_time * 0.3);
        }
        
        $wpdb->update(
            $this->redirects_table,
            array('response_time' => $new_avg),
            array('id' => $redirect_id),
            array('%f'),
            array('%d')
        );
    }
}

// 初始化插件
Qingfeng_Rewrite_Rules_Manager::get_instance();

