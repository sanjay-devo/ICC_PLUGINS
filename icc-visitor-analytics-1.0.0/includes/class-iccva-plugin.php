<?php
if (!defined('ABSPATH')) { exit; }

final class ICCVA_Plugin {
    private static ?self $instance = null;
    private string $visitors;
    private string $sessions;
    private string $pageviews;
    private string $emails;
    private string $reports;
    private bool $standalone_buffer_started = false;

    public static function instance(): self {
        if (self::$instance === null) { self::$instance = new self(); }
        return self::$instance;
    }

    private function __construct() {
        global $wpdb;
        $this->visitors = $wpdb->prefix . 'iccva_visitors';
        $this->sessions = $wpdb->prefix . 'iccva_sessions';
        $this->pageviews = $wpdb->prefix . 'iccva_pageviews';
        $this->emails = $wpdb->prefix . 'iccva_email_logs';
        $this->reports = $wpdb->prefix . 'iccva_report_logs';

        add_action('wp_enqueue_scripts', array($this, 'enqueue_tracking'));
        // Capture standalone HTML responses rendered by compatible plugins before they exit.
        add_action('template_redirect', array($this, 'start_standalone_output_tracking'), -1);
        add_action('wp_ajax_iccva_track', array($this, 'track'));
        add_action('wp_ajax_nopriv_iccva_track', array($this, 'track'));
        add_action('plugins_loaded', array($this, 'register_registry_menu'), 20);
        add_action('admin_menu', array($this, 'register_hidden_admin_pages'), 99);
        add_action('admin_enqueue_scripts', array($this, 'admin_assets'));
        add_action('admin_post_iccva_save_settings', array($this, 'save_settings'));
        add_action('admin_post_iccva_test_email', array($this, 'test_email'));
        add_action('admin_post_iccva_delete_all_data', array($this, 'delete_all_data'));
        add_action('admin_post_iccva_export_csv', array($this, 'export_csv'));
        add_action('wp_ajax_iccva_get_session_pages', array($this, 'get_session_pages'));
        add_action('iccva_daily_report_event', array($this, 'send_daily_report'));
        add_action('init', array($this, 'maybe_schedule_report'));
        add_action('init', array($this, 'maybe_upgrade_schema'), 5);
    }

    public static function activate(): void {
        global $wpdb;
        if (version_compare(PHP_VERSION, '8.1', '<')) {
            deactivate_plugins(plugin_basename(ICCVA_FILE));
            wp_die(esc_html__('ICC Visitor Analytics requires PHP 8.1 or newer.', 'icc-visitor-analytics'));
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix;
        $sql = array();
        $sql[] = "CREATE TABLE {$p}iccva_visitors (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            visitor_uuid char(36) NOT NULL,
            ip_address varchar(64) NOT NULL DEFAULT '',
            latitude decimal(10,7) NULL DEFAULT NULL,
            longitude decimal(10,7) NULL DEFAULT NULL,
            country varchar(100) NOT NULL DEFAULT '',
            region varchar(100) NOT NULL DEFAULT '',
            city varchar(100) NOT NULL DEFAULT '',
            device_type varchar(20) NOT NULL DEFAULT 'Unknown',
            browser varchar(80) NOT NULL DEFAULT 'Unknown',
            operating_system varchar(80) NOT NULL DEFAULT 'Unknown',
            user_agent varchar(255) NOT NULL DEFAULT '',
            first_seen datetime NOT NULL,
            last_seen datetime NOT NULL,
            visit_count bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY visitor_uuid (visitor_uuid),
            KEY last_seen (last_seen)
        ) $charset;";
        $sql[] = "CREATE TABLE {$p}iccva_sessions (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_uuid char(36) NOT NULL,
            visitor_id bigint(20) unsigned NOT NULL,
            landing_page text NOT NULL,
            referrer text NOT NULL,
            traffic_source varchar(40) NOT NULL DEFAULT 'Direct',
            started_at datetime NOT NULL,
            last_activity datetime NOT NULL,
            visitor_timezone varchar(64) NOT NULL DEFAULT '',
            pageview_count bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY session_uuid (session_uuid),
            KEY visitor_id (visitor_id),
            KEY started_at (started_at)
        ) $charset;";
        $sql[] = "CREATE TABLE {$p}iccva_pageviews (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            visitor_id bigint(20) unsigned NOT NULL,
            session_id bigint(20) unsigned NOT NULL,
            page_url text NOT NULL,
            page_title varchar(255) NOT NULL DEFAULT '',
            referrer text NOT NULL,
            viewed_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY session_id (session_id),
            KEY viewed_at (viewed_at)
        ) $charset;";
        $sql[] = "CREATE TABLE {$p}iccva_email_logs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_uuid char(36) NOT NULL,
            email_type varchar(30) NOT NULL,
            recipient varchar(190) NOT NULL,
            status varchar(20) NOT NULL,
            sent_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY session_email (session_uuid,email_type),
            KEY sent_at (sent_at)
        ) $charset;";
        $sql[] = "CREATE TABLE {$p}iccva_report_logs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            report_date date NOT NULL,
            recipient varchar(190) NOT NULL,
            status varchar(20) NOT NULL,
            sent_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY report_date (report_date)
        ) $charset;";
        foreach ($sql as $statement) { dbDelta($statement); }
        update_option('iccva_db_version', ICCVA_DB_VERSION);
        if (get_option('iccva_settings', false) === false) {
            add_option('iccva_settings', array(
                'recipient' => get_option('admin_email'),
                'new_visitor_email' => 1,
                'daily_report' => 1,
                'report_time' => '08:00',
                'retention_days' => 30,
                'session_timeout_minutes' => 30,
                'anonymize_ip' => 0,
                'exclude_admins' => 1,
                'consent_required' => 0,
                'collect_location' => 0,
                'delete_on_uninstall' => 0,
            ));
        }
        self::schedule_report();
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook('iccva_daily_report_event');
    }

    private static function schedule_report(): void {
        if (!wp_next_scheduled('iccva_daily_report_event')) {
            $settings = get_option('iccva_settings', array());
            $time = isset($settings['report_time']) ? $settings['report_time'] : '08:00';
            $parts = explode(':', $time);
            $hour = isset($parts[0]) ? (int) $parts[0] : 8;
            $minute = isset($parts[1]) ? (int) $parts[1] : 0;
            $now = current_datetime();
            $next = $now->setTime(max(0, min(23, $hour)), max(0, min(59, $minute)), 0);
            if ($next <= $now) { $next = $next->modify('+1 day'); }
            wp_schedule_event($next->getTimestamp(), 'daily', 'iccva_daily_report_event');
        }
    }

    public function maybe_upgrade_schema(): void {
        global $wpdb;
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$this->visitors}", 0);
        if (is_array($columns) && !in_array('latitude', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->visitors} ADD latitude decimal(10,7) NULL DEFAULT NULL AFTER ip_address");
        }
        if (is_array($columns) && !in_array('longitude', $columns, true)) {
            $wpdb->query("ALTER TABLE {$this->visitors} ADD longitude decimal(10,7) NULL DEFAULT NULL AFTER latitude");
        }
        $session_columns = $wpdb->get_col("SHOW COLUMNS FROM {$this->sessions}", 0);
        if (is_array($session_columns) && !in_array('visitor_timezone', $session_columns, true)) {
            $wpdb->query("ALTER TABLE {$this->sessions} ADD visitor_timezone varchar(64) NOT NULL DEFAULT '' AFTER last_activity");
        }

        $old_version = (string) get_option('iccva_db_version', '1.0.0');
        if (version_compare($old_version, '1.0.1', '<')) {
            // Version 1.0.0 stored WordPress-local wall time in DATETIME columns.
            // Convert those existing values once to UTC so get_date_from_gmt() is correct.
            $offset = (int) wp_timezone()->getOffset(new DateTimeImmutable('now', new DateTimeZone('UTC')));
            if ($offset !== 0) {
                foreach (array(
                    $this->visitors => array('first_seen', 'last_seen'),
                    $this->sessions => array('started_at', 'last_activity'),
                    $this->pageviews => array('viewed_at'),
                    $this->emails => array('sent_at'),
                    $this->reports => array('sent_at'),
                ) as $table => $fields) {
                    foreach ($fields as $field) {
                        $wpdb->query("UPDATE {$table} SET {$field} = DATE_SUB({$field}, INTERVAL " . abs($offset) . " SECOND) WHERE {$field} IS NOT NULL AND {$field} <> '0000-00-00 00:00:00'");
                    }
                }
            }
        }
        update_option('iccva_db_version', ICCVA_DB_VERSION);
    }

    public function maybe_schedule_report(): void {
        if (!wp_next_scheduled('iccva_daily_report_event')) { self::schedule_report(); }
    }

    private function settings(): array {
        $defaults = array('recipient' => get_option('admin_email'), 'new_visitor_email' => 1, 'daily_report' => 1, 'report_time' => '08:00', 'retention_days' => 30, 'session_timeout_minutes' => 30, 'anonymize_ip' => 0, 'exclude_admins' => 1, 'consent_required' => 0,
                'collect_location' => 0, 'delete_on_uninstall' => 0);
        return wp_parse_args(get_option('iccva_settings', array()), $defaults);
    }

    /**
     * Start an output buffer before standalone-page renderers run.
     * Some page-builder plugins echo a complete HTML document and exit before
     * wp_enqueue_scripts/wp_head/wp_footer can run.
     */
    public function start_standalone_output_tracking(): void {
        if ($this->standalone_buffer_started || is_admin() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST) || (function_exists('wp_doing_ajax') && wp_doing_ajax()) || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }

        $queried_object = get_queried_object();
        if (!is_singular() || !($queried_object instanceof WP_Post) || !has_shortcode($queried_object->post_content, 'icc_utility_tool')) {
            return;
        }

        $s = $this->settings();
        if (!empty($s['exclude_admins']) && is_user_logged_in() && current_user_can('manage_options')) {
            return;
        }

        $this->standalone_buffer_started = true;
        // This handler transforms only complete HTML output; it never closes another buffer.
        ob_start(array($this, 'inject_tracking_into_buffered_html'));
    }

    /**
     * Inject the existing tracker into standalone HTML documents.
     * Normal WordPress pages already contain the enqueued tracker and are left untouched.
     */
    public function inject_tracking_into_buffered_html(string $html): string {
        if ($html === '' || stripos($html, '<html') === false || stripos($html, '</body') === false) {
            return $html;
        }

        if (!preg_match('/<div\b[^>]*\bclass=["\'][^"\']*\bicc-utility-tool\b/i', $html)) {
            return $html;
        }

        $has_config = (bool) preg_match('/<script\b[^>]*>[\s\S]*?\bICCVA_TRACK\s*=/i', $html);
        $has_tracker = (bool) preg_match('/<script\b(?=[^>]*\bsrc=["\'][^"\']*(?:iccva-tracker|\/admin\/js\/tracker\.js)(?:[?#][^"\']*)?["\'])[^>]*>/i', $html);
        if ($has_config && $has_tracker) { return $html; }

        $s = $this->settings();
        if (!empty($s['exclude_admins']) && is_user_logged_in() && current_user_can('manage_options')) {
            return $html;
        }

        $config = array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'consentRequired' => (int) $s['consent_required'],
            'collectLocation' => (int) $s['collect_location'],
            'sessionTimeoutMinutes' => max(1, min(1440, (int) $s['session_timeout_minutes'])),
            'brand' => get_bloginfo('name'),
        );

        $json = wp_json_encode(
            $config,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
        );

        if (!$json) {
            return $html;
        }

        $script_url = esc_url(ICCVA_URL . 'admin/js/tracker.js?ver=' . rawurlencode(ICCVA_VERSION));
        $injection = ($has_config ? '' : '<script>window.ICCVA_TRACK=' . $json . ';</script>')
            . ($has_tracker ? '' : '<script defer src="' . $script_url . '"></script>');

        $updated = preg_replace('/<\/body\s*>/i', $injection . '</body>', $html, 1, $count);
        return ($count > 0 && is_string($updated)) ? $updated : $html;
    }

    public function enqueue_tracking(): void {
        if (is_admin()) { return; }
        $s = $this->settings();
        if (!empty($s['exclude_admins']) && is_user_logged_in() && current_user_can('manage_options')) { return; }
        wp_enqueue_script('iccva-tracker', ICCVA_URL . 'admin/js/tracker.js', array(), ICCVA_VERSION, true);
        wp_localize_script('iccva-tracker', 'ICCVA_TRACK', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'consentRequired' => (int) $s['consent_required'],
            'collectLocation' => (int) $s['collect_location'],
            'sessionTimeoutMinutes' => max(1, min(1440, (int) $s['session_timeout_minutes'])),
            'brand' => get_bloginfo('name'),
        ));
    }

    private function get_client_ip(): string {
        // REMOTE_ADDR is the only trusted source by default. Configure trusted proxies at server level if needed.
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    private function classify_device(string $ua): string {
        if (preg_match('/ipad|tablet|kindle|silk/i', $ua)) { return 'Tablet'; }
        if (preg_match('/mobile|iphone|ipod|android.*mobile|windows phone/i', $ua)) { return 'Mobile'; }
        if ($ua !== '') { return 'Desktop'; }
        return 'Unknown';
    }

    private function classify_browser(string $ua): string {
        $checks = array('Edg' => 'Edge', 'OPR' => 'Opera', 'Chrome' => 'Chrome', 'Firefox' => 'Firefox', 'Safari' => 'Safari');
        foreach ($checks as $needle => $name) { if (stripos($ua, $needle) !== false) { return $name; } }
        return 'Unknown';
    }

    private function classify_os(string $ua): string {
        if (stripos($ua, 'Windows') !== false) return 'Windows';
        if (stripos($ua, 'Android') !== false) return 'Android';
        if (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false) return 'iOS';
        if (stripos($ua, 'Mac OS') !== false) return 'macOS';
        if (stripos($ua, 'Linux') !== false) return 'Linux';
        return 'Unknown';
    }

    private function traffic_source(string $referrer, string $url): string {
        $host = $referrer ? (string) wp_parse_url($referrer, PHP_URL_HOST) : '';
        $own = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        if (!$host || strtolower($host) === strtolower($own)) return 'Direct';
        if (preg_match('/google\.|bing\.|yahoo\.|duckduckgo\./i', $host)) return 'Organic Search';
        if (preg_match('/facebook\.|instagram\.|linkedin\.|t\.co|twitter\.|youtube\.|whatsapp\./i', $host)) return 'Social';
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        if (preg_match('/utm_medium=(cpc|ppc|paid)/i', $query)) return 'Paid Campaign';
        if (preg_match('/utm_medium=(email)/i', $query)) return 'Email Campaign';
        return 'Referral';
    }

    /**
     * Accept only valid IANA timezone identifiers sent by the visitor's browser.
     * Existing sessions without a browser timezone fall back to the site's timezone.
     */
    private function visitor_timezone(string $timezone): string {
        $timezone = trim($timezone);
        if ($timezone !== '') {
            try {
                new DateTimeZone($timezone);
                return $timezone;
            } catch (Throwable $e) {
                // Ignore invalid client-supplied timezone values.
            }
        }
        return wp_timezone()->getName();
    }

    /**
     * Format a UTC database timestamp in the visitor's own browser timezone.
     * This avoids depending on the WordPress site's UTC/+05:30 timezone setting.
     */
    private function format_visitor_time(string $utc_datetime, string $timezone, string $format): string {
        try {
            $date = new DateTimeImmutable($utc_datetime, new DateTimeZone('UTC'));
            $zone = new DateTimeZone($this->visitor_timezone($timezone));
            return $date->setTimezone($zone)->format($format);
        } catch (Throwable $e) {
            return wp_date($format, strtotime($utc_datetime . ' UTC'));
        }
    }

    public function track(): void {
        // Public analytics collection must not depend on a WordPress nonce.
        // Cached pages can outlive nonce validity and cause every visitor request to fail.
        // The endpoint remains POST-only and validates visitor/session UUIDs and the same-site page URL.
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { wp_send_json_error(array('message' => 'Invalid request.'), 405); }
        $visitor = isset($_POST['visitor_id']) ? sanitize_text_field(wp_unslash($_POST['visitor_id'])) : '';
        $session = isset($_POST['session_id']) ? sanitize_text_field(wp_unslash($_POST['session_id'])) : '';
        if (!wp_is_uuid($visitor) || !wp_is_uuid($session)) { wp_send_json_error(array('message' => 'Invalid visitor session.'), 400); }
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 255) : '';
        if ($ua === '' || preg_match('/bot|crawler|spider|slurp|headless/i', $ua)) { wp_send_json_success(array('ignored' => true)); }
        $url = isset($_POST['page_url']) ? esc_url_raw(wp_unslash($_POST['page_url'])) : '';
        $title = isset($_POST['page_title']) ? sanitize_text_field(wp_unslash($_POST['page_title'])) : '';
        $referrer = isset($_POST['referrer']) ? esc_url_raw(wp_unslash($_POST['referrer'])) : '';
        $site_host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        if (!$url || strtolower((string) wp_parse_url($url, PHP_URL_HOST)) !== strtolower($site_host)) { wp_send_json_error(array('message' => 'Invalid page URL.'), 400); }
        global $wpdb;
        $client_timestamp_ms = isset($_POST['client_timestamp']) ? absint($_POST['client_timestamp']) : 0;
        $server_timestamp = time();
        // Use the visitor device clock when it is reasonably close to server time.
        // Date.now() is an absolute Unix timestamp, so timezone offsets are not added twice.
        $event_timestamp = ($client_timestamp_ms > 0 && abs(($client_timestamp_ms / 1000) - $server_timestamp) <= DAY_IN_SECONDS)
            ? (int) floor($client_timestamp_ms / 1000)
            : $server_timestamp;
        $now = gmdate('Y-m-d H:i:s', $event_timestamp);
        $visitor_timezone_input = isset($_POST['visitor_timezone']) ? sanitize_text_field(wp_unslash($_POST['visitor_timezone'])) : '';
        $visitor_timezone = $this->visitor_timezone($visitor_timezone_input);
        $ip = $this->get_client_ip();
        $settings = $this->settings();
        $latitude = isset($_POST['latitude']) && is_numeric($_POST['latitude']) ? (float) wp_unslash($_POST['latitude']) : null;
        $longitude = isset($_POST['longitude']) && is_numeric($_POST['longitude']) ? (float) wp_unslash($_POST['longitude']) : null;
        if (empty($settings['collect_location']) || $latitude === null || $longitude === null || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            $latitude = null; $longitude = null;
        }
        if (!empty($settings['anonymize_ip']) && $ip !== '') {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { $parts = explode('.', $ip); $parts[3] = '0'; $ip = implode('.', $parts); }
            elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) { $ip = preg_replace('/:[^:]+$/', ':0000', $ip); }
        }
        $visitor_row = $wpdb->get_row($wpdb->prepare("SELECT id, visit_count FROM {$this->visitors} WHERE visitor_uuid = %s", $visitor));
        if (!$visitor_row) {
            $wpdb->insert($this->visitors, array(
                'visitor_uuid' => $visitor, 'ip_address' => $ip, 'latitude' => $latitude, 'longitude' => $longitude, 'device_type' => $this->classify_device($ua),
                'browser' => $this->classify_browser($ua), 'operating_system' => $this->classify_os($ua), 'user_agent' => $ua,
                'first_seen' => $now, 'last_seen' => $now, 'visit_count' => 1,
            ), array('%s','%s','%f','%f','%s','%s','%s','%s','%s','%s','%d'));
            $visitor_id = (int) $wpdb->insert_id;
        } else {
            $visitor_id = (int) $visitor_row->id;
            $update_data = array('ip_address' => $ip, 'last_seen' => $now, 'visit_count' => (int) $visitor_row->visit_count + 1);
            if ($latitude !== null && $longitude !== null) { $update_data['latitude'] = $latitude; $update_data['longitude'] = $longitude; }
            $wpdb->update($this->visitors, $update_data, array('id' => $visitor_id));
        }
        $session_row = $wpdb->get_row($wpdb->prepare("SELECT id, last_activity FROM {$this->sessions} WHERE session_uuid = %s", $session));
        if (!$session_row) {
            $source = $this->traffic_source($referrer, $url);
            $wpdb->insert($this->sessions, array('session_uuid' => $session, 'visitor_id' => $visitor_id, 'landing_page' => $url, 'referrer' => $referrer, 'traffic_source' => $source, 'started_at' => $now, 'last_activity' => $now, 'visitor_timezone' => $visitor_timezone, 'pageview_count' => 0), array('%s','%d','%s','%s','%s','%s','%s','%s','%d'));
            $session_id = (int) $wpdb->insert_id;
            $this->send_new_session_email($session, $visitor_id, $url, $referrer, $source, $ua, $visitor_timezone, $now);
        } else {
            $session_id = (int) $session_row->id;
            $wpdb->update($this->sessions, array('last_activity' => $now, 'visitor_timezone' => $visitor_timezone), array('id' => $session_id), array('%s','%s'), array('%d'));
        }
        $wpdb->insert($this->pageviews, array('visitor_id' => $visitor_id, 'session_id' => $session_id, 'page_url' => $url, 'page_title' => $title, 'referrer' => $referrer, 'viewed_at' => $now), array('%d','%d','%s','%s','%s','%s'));
        $wpdb->query($wpdb->prepare("UPDATE {$this->sessions} SET pageview_count = pageview_count + 1 WHERE id = %d", $session_id));
        wp_send_json_success(array('recorded' => true));
    }

    private function send_new_session_email(string $session_uuid, int $visitor_id, string $url, string $referrer, string $source, string $ua, string $visitor_timezone, string $visit_time_utc): void {
        $s = $this->settings();
        if (empty($s['new_visitor_email']) || !is_email($s['recipient'])) return;
        global $wpdb;
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->emails} WHERE session_uuid = %s AND email_type = 'new_session'", $session_uuid));
        if ($existing) return;
        $device = $this->classify_device($ua);
        $browser = $this->classify_browser($ua);
        $os = $this->classify_os($ua);
        $coords = $wpdb->get_row($wpdb->prepare("SELECT latitude, longitude FROM {$this->visitors} WHERE id = %d", $visitor_id));
        $map_url = ($coords && $coords->latitude !== null && $coords->longitude !== null)
            ? 'https://www.google.com/maps?q=' . rawurlencode($coords->latitude . ',' . $coords->longitude)
            : '';
        $subject = sprintf('New Website Visitor – %s', get_bloginfo('name'));
        $body = $this->email_shell('New visitor session', '<p style="margin:0 0 18px;color:#475569">A new visitor session was recorded on your website.</p>'.$this->email_rows(array(
            'Visitor ID' => $visitor_id, 'Location' => ($map_url ? 'Browser-authorized precise location' : 'Not available (permission not granted or disabled)'), 'Device' => $device,
            'Browser' => $browser, 'Operating system' => $os, 'Latitude' => ($map_url ? (string) $coords->latitude : 'Not available'), 'Longitude' => ($map_url ? (string) $coords->longitude : 'Not available'), 'Landing page' => $url, 'Traffic source' => $source, 'Referrer' => $referrer ?: 'Direct', 'Visit time' => $this->format_visitor_time($visit_time_utc, $visitor_timezone, 'd M Y, h:i A T'),
        )) . ($map_url ? '<p style="margin:14px 0 0"><a href="'.esc_url($map_url).'" target="_blank" style="color:#2563eb">Open location in Google Maps</a></p>' : '') . '<p style="margin:22px 0 0"><a href="'.esc_url(admin_url('admin.php?page=iccva')).'" style="display:inline-block;background:#ff9933;color:#fff;text-decoration:none;padding:11px 17px;border-radius:6px;font-weight:600">View Analytics</a></p>');
        $sent = wp_mail($s['recipient'], $subject, $body, array('Content-Type: text/html; charset=UTF-8'));
        $wpdb->insert($this->emails, array('session_uuid' => $session_uuid, 'email_type' => 'new_session', 'recipient' => $s['recipient'], 'status' => $sent ? 'accepted' : 'failed', 'sent_at' => gmdate('Y-m-d H:i:s')), array('%s','%s','%s','%s','%s'));
    }

    private function email_rows(array $rows): string {
        $html = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;font-size:14px">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td style="padding:9px 8px;border-bottom:1px solid #eef2f7;color:#64748b;width:38%;vertical-align:top">'.esc_html((string) $label).'</td><td style="padding:9px 8px;border-bottom:1px solid #eef2f7;color:#0f172a;overflow-wrap:anywhere">'.esc_html((string) $value).'</td></tr>';
        }
        return $html . '</table>';
    }

    private function email_shell(string $heading, string $content): string {
        $brand = esc_html(get_bloginfo('name'));
        return '<!doctype html><html><body style="margin:0;padding:24px 10px;background:#f4f6f8;font-family:Arial,Helvetica,sans-serif;color:#0f172a"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#fff;border:1px solid #e8edf2;border-radius:10px;overflow:hidden"><tr><td style="padding:19px 22px;border-bottom:1px solid #edf0f3"><div style="font-size:17px;font-weight:700;color:#0f172a">'.$brand.'</div><div style="font-size:11px;color:#94a3b8;margin-top:4px">ICC VISITOR ANALYTICS</div></td></tr><tr><td style="padding:24px 22px"><h1 style="font-size:20px;line-height:1.3;margin:0 0 16px;color:#0f172a">'.esc_html($heading).'</h1>'.$content.'</td></tr><tr><td style="padding:15px 22px;background:#fafbfc;border-top:1px solid #edf0f3;font-size:11px;color:#94a3b8">'.$brand.' · Visitor Analytics</td></tr></table></td></tr></table></body></html>';
    }

    public function send_daily_report(): void {
        $this->cleanup_expired_data();
        $s = $this->settings();
        if (empty($s['daily_report']) || !is_email($s['recipient'])) return;
        global $wpdb;
        $date = current_time('Y-m-d');
        $already = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->reports} WHERE report_date = %s", $date));
        if ($already) return;
        $local_start = new DateTimeImmutable($date . ' 00:00:00', wp_timezone());
        $local_end = $local_start->modify('+1 day');
        $start = $local_start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $end = $local_end->setTimezone(new DateTimeZone('UTC'))->modify('-1 second')->format('Y-m-d H:i:s');
        $visitors = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_id) FROM {$this->sessions} WHERE started_at BETWEEN %s AND %s", $start, $end));
        $sessions = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->sessions} WHERE started_at BETWEEN %s AND %s", $start, $end));
        $views = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->pageviews} WHERE viewed_at BETWEEN %s AND %s", $start, $end));
        $returning = max(0, $sessions - $visitors);
        $top_pages = $wpdb->get_results($wpdb->prepare("SELECT page_url, COUNT(*) AS hits FROM {$this->pageviews} WHERE viewed_at BETWEEN %s AND %s GROUP BY page_url ORDER BY hits DESC LIMIT 5", $start, $end));
        $sources = $wpdb->get_results($wpdb->prepare("SELECT traffic_source, COUNT(*) AS hits FROM {$this->sessions} WHERE started_at BETWEEN %s AND %s GROUP BY traffic_source ORDER BY hits DESC LIMIT 5", $start, $end));
        $page_html = '<h3 style="font-size:14px;margin:22px 0 8px">Top pages</h3><ol style="padding-left:20px;color:#334155;font-size:13px">';
        foreach ($top_pages as $row) { $page_html .= '<li style="margin:6px 0;overflow-wrap:anywhere">'.esc_html(wp_parse_url($row->page_url, PHP_URL_PATH) ?: '/').' — '.(int) $row->hits.' views</li>'; }
        $page_html .= '</ol><h3 style="font-size:14px;margin:22px 0 8px">Traffic sources</h3><ol style="padding-left:20px;color:#334155;font-size:13px">';
        foreach ($sources as $row) { $page_html .= '<li style="margin:6px 0">'.esc_html($row->traffic_source).' — '.(int) $row->hits.'</li>'; }
        $page_html .= '</ol>';
        $content = '<p style="margin:0 0 16px;color:#64748b;font-size:13px">Summary for '.esc_html($local_start->format('d M Y')).'</p>'.$this->email_rows(array('Visitors' => $visitors, 'Sessions' => $sessions, 'Returning sessions' => $returning, 'Page views' => $views)).$page_html.'<p style="margin:22px 0 0"><a href="'.esc_url(admin_url('admin.php?page=iccva')).'" style="display:inline-block;background:#ff9933;color:#fff;text-decoration:none;padding:11px 17px;border-radius:6px;font-weight:600">View Full Analytics</a></p>';
        $sent = wp_mail($s['recipient'], 'Daily Visitor Analytics – ' . get_bloginfo('name'), $this->email_shell('Daily analytics report', $content), array('Content-Type: text/html; charset=UTF-8'));
        $wpdb->insert($this->reports, array('report_date' => $date, 'recipient' => $s['recipient'], 'status' => $sent ? 'accepted' : 'failed', 'sent_at' => gmdate('Y-m-d H:i:s')), array('%s','%s','%s','%s'));
    }


    private function cleanup_expired_data(): void {
        global $wpdb;
        $days = max(1, min(365, (int) $this->settings()['retention_days']));
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));
        $old_sessions = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$this->sessions} WHERE started_at < %s LIMIT 5000", $cutoff));
        if ($old_sessions) {
            $ids = array_map('absint', $old_sessions);
            $id_list = implode(',', $ids);
            $wpdb->query("DELETE FROM {$this->pageviews} WHERE session_id IN ({$id_list})");
            $wpdb->query("DELETE FROM {$this->sessions} WHERE id IN ({$id_list})");
        }
        $wpdb->query($wpdb->prepare("DELETE FROM {$this->visitors} WHERE last_seen < %s AND id NOT IN (SELECT visitor_id FROM {$this->sessions}) LIMIT 5000", $cutoff));
        $wpdb->query($wpdb->prepare("DELETE FROM {$this->emails} WHERE sent_at < %s LIMIT 5000", $cutoff));
    }

    public function register_registry_menu(): void {
        if (function_exists('icc_plugins_registry_register_v1')) {
            icc_plugins_registry_register_v1('visitor-analytics', ICCVA_FILE, array($this, 'render_dashboard'), 'manage_options');
        } elseif (function_exists('icc_plugins_register')) {
            icc_plugins_register('visitor-analytics', ICCVA_FILE, array($this, 'render_dashboard'), 'manage_options');
        } elseif (function_exists('icc_plugins_registry_register')) {
            icc_plugins_registry_register('visitor-analytics', ICCVA_FILE, array($this, 'render_dashboard'), 'manage_options');
        } else {
            error_log('ICC Visitor Analytics: no compatible ICC Plugins Registry API is available.');
        }
    }

    public function register_hidden_admin_pages(): void {
        add_submenu_page(null, 'All Visitors', 'All Visitors', 'manage_options', 'iccva-visitors', array($this, 'render_visitors'));
        add_submenu_page(null, 'Settings', 'Settings', 'manage_options', 'iccva-settings', array($this, 'render_settings'));
    }

    public function admin_assets(string $hook): void {
        if (strpos($hook, 'iccva') === false) return;
        wp_enqueue_style('iccva-admin', ICCVA_URL . 'admin/css/admin.css', array(), ICCVA_VERSION);
        wp_enqueue_script('iccva-admin', ICCVA_URL . 'admin/js/admin.js', array(), ICCVA_VERSION, true);
        wp_localize_script('iccva-admin', 'ICCVA_ADMIN', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('iccva_admin_pages'),
        ));
    }

    private function admin_header(string $title): void {
        $current_view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'overview';
        if (isset($_GET['page']) && 'iccva-visitors' === sanitize_key(wp_unslash($_GET['page']))) {
            $current_view = 'visitors';
        } elseif (isset($_GET['page']) && 'iccva-settings' === sanitize_key(wp_unslash($_GET['page']))) {
            $current_view = 'settings';
        }

        echo '<div class="wrap iccva-wrap"><h1>'.esc_html($title).'</h1><p class="iccva-subtitle">Website visitor insights for '.esc_html(get_bloginfo('name')).'</p>';
        echo '<nav class="nav-tab-wrapper iccva-nav-tabs" aria-label="Visitor Analytics sections">';
        $tabs = array(
            'overview' => array('Overview', 'admin.php?page=iccva'),
            'visitors' => array('All Visitors', 'admin.php?page=iccva&view=visitors'),
            'settings' => array('Settings', 'admin.php?page=iccva&view=settings'),
        );
        foreach ($tabs as $key => $tab) {
            $active = ($current_view === $key) ? ' nav-tab-active' : '';
            echo '<a class="nav-tab'.$active.'" href="'.esc_url(admin_url($tab[1])).'">'.esc_html($tab[0]).'</a>';
        }
        echo '</nav>';
    }

    public function render_dashboard(): void {
        if (!current_user_can('manage_options')) return;
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'overview';
        if ('visitors' === $view) {
            $this->render_visitors();
            return;
        }
        if ('settings' === $view) {
            $this->render_settings();
            return;
        }
        global $wpdb;
        $today = current_time('Y-m-d');
        $local_day_start = new DateTimeImmutable($today . ' 00:00:00', wp_timezone());
        $local_day_end = $local_day_start->modify('+1 day')->modify('-1 second');
        $start = $local_day_start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $end = $local_day_end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $sessions = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->sessions} WHERE started_at BETWEEN %s AND %s", $start, $end));
        $visitors = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_id) FROM {$this->sessions} WHERE started_at BETWEEN %s AND %s", $start, $end));
        $views = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->pageviews} WHERE viewed_at BETWEEN %s AND %s", $start, $end));
        $active_since = gmdate('Y-m-d H:i:s', time() - 300);
        $active = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->sessions} WHERE last_activity >= %s", $active_since));
        $this->admin_header('Overview');
        echo '<div class="iccva-grid">';
        foreach (array('Today’s visitors' => $visitors, 'Sessions' => $sessions, 'Page views' => $views, 'Active sessions' => $active) as $label => $value) {
            echo '<div class="iccva-card"><div class="iccva-card-label">'.esc_html($label).'</div><div class="iccva-card-value">'.esc_html(number_format_i18n($value)).'</div></div>';
        }
        echo '</div><div class="iccva-panel"><h2>Recent visitor sessions</h2>';
        $rows = $wpdb->get_results("SELECT s.*, v.latitude, v.longitude, v.device_type, v.browser FROM {$this->sessions} s LEFT JOIN {$this->visitors} v ON v.id=s.visitor_id ORDER BY s.started_at DESC LIMIT 12");
        $this->render_session_table($rows);
        echo '</div><p class="iccva-note">Precise location is recorded only when enabled and the visitor grants browser location permission. GPS availability requires HTTPS.</p></div>';
    }

    private function render_session_table(array $rows): void {
        echo '<div class="iccva-table-wrap"><table class="widefat striped"><thead><tr><th>Visitor ID</th><th>Location</th><th>Device</th><th>Browser</th><th>Landing page</th><th>Source</th><th>Pages</th><th>Started</th></tr></thead><tbody>';
        if (!$rows) { echo '<tr><td colspan="8">No visitor sessions recorded yet.</td></tr>'; }
        foreach ($rows as $r) {
            $map_link = ($r->latitude !== null && $r->longitude !== null) ? 'https://www.google.com/maps?q=' . rawurlencode($r->latitude . ',' . $r->longitude) : '';
            $location_html = $map_link ? '<a href="'.esc_url($map_link).'" target="_blank" rel="noopener noreferrer">Open Map</a><br><small>'.esc_html($r->latitude.', '.$r->longitude).'</small>' : 'Not available';
            $landing_path = wp_parse_url($r->landing_page, PHP_URL_PATH) ?: '/';
            $pages_button = '<button type="button" class="button-link iccva-pages-trigger" data-session-id="'.(int) $r->id.'" aria-label="View '.(int) $r->pageview_count.' pages visited">'.(int) $r->pageview_count.'</button>';
            echo '<tr><td>#'.esc_html((string) $r->visitor_id).'</td><td>'.$location_html.'</td><td>'.esc_html($r->device_type).'</td><td>'.esc_html($r->browser).'</td><td><a href="'.esc_url($r->landing_page).'" target="_blank" rel="noopener noreferrer">'.esc_html($landing_path).'</a></td><td>'.esc_html($r->traffic_source).'</td><td>'.$pages_button.'</td><td>'.esc_html($this->format_visitor_time($r->started_at, (string) ($r->visitor_timezone ?? ''), 'd M Y, H:i T')).'</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<div id="iccva-pages-modal" class="iccva-modal" aria-hidden="true"><div class="iccva-modal-backdrop"></div><div class="iccva-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="iccva-pages-title"><div class="iccva-modal-header"><h2 id="iccva-pages-title">Pages visited in this session</h2><button type="button" class="iccva-modal-close" aria-label="Close">&times;</button></div><div class="iccva-modal-content"><p class="iccva-modal-loading">Loading pages…</p></div></div></div>';
    }

    public function get_session_pages(): void {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized.'), 403);
        }
        check_ajax_referer('iccva_admin_pages', 'nonce');
        $session_id = isset($_POST['session_id']) ? absint($_POST['session_id']) : 0;
        if (!$session_id) {
            wp_send_json_error(array('message' => 'Invalid session.'), 400);
        }
        global $wpdb;
        $session = $wpdb->get_row($wpdb->prepare(
            "SELECT id, landing_page, started_at, visitor_timezone FROM {$this->sessions} WHERE id = %d",
            $session_id
        ));
        if (!$session) {
            wp_send_json_error(array('message' => 'Session not found.'), 404);
        }
        $pages = $wpdb->get_results($wpdb->prepare(
            "SELECT page_url, page_title, viewed_at FROM {$this->pageviews} WHERE session_id = %d ORDER BY viewed_at ASC, id ASC",
            $session_id
        ));
        $items = array();
        foreach ($pages as $index => $page) {
            $items[] = array(
                'number' => $index + 1,
                'url' => esc_url_raw($page->page_url),
                'path' => wp_parse_url($page->page_url, PHP_URL_PATH) ?: '/',
                'title' => $page->page_title,
                'visited_at' => $this->format_visitor_time($page->viewed_at, (string) ($session->visitor_timezone ?? ''), 'd M Y, h:i A T'),
            );
        }
        wp_send_json_success(array('pages' => $items));
    }

    public function render_visitors(): void {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        $this->admin_header('All Visitors');
        $rows = $wpdb->get_results("SELECT s.*, v.latitude, v.longitude, v.device_type, v.browser, v.operating_system FROM {$this->sessions} s LEFT JOIN {$this->visitors} v ON v.id=s.visitor_id ORDER BY s.started_at DESC LIMIT 100");
        $this->render_session_table($rows);
        echo '<p><a class="button button-primary" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=iccva_export_csv'), 'iccva_export_csv')).'">Export CSV</a></p></div>';
    }

    public function render_settings(): void {
        if (!current_user_can('manage_options')) return;
        $s = $this->settings();
        $this->admin_header('Settings');
        if (isset($_GET['saved'])) echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
        if (isset($_GET['deleted'])) echo '<div class="notice notice-success is-dismissible"><p>All analytics data deleted. The next new visitor will receive Visitor ID 1.</p></div>';
        if (isset($_GET['test'])) echo '<div class="notice notice-info is-dismissible"><p>'.(sanitize_text_field(wp_unslash($_GET['test'])) === 'success' ? 'WordPress accepted the test email. Check your inbox and spam folder.' : 'WordPress could not hand off the test email. Check your SMTP plugin logs.').'</p></div>';
        echo '<div class="iccva-panel"><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="iccva_save_settings">';
        wp_nonce_field('iccva_save_settings');
        echo '<table class="form-table"><tr><th><label for="iccva-recipient">Report recipient</label></th><td><input id="iccva-recipient" type="email" name="recipient" class="regular-text" value="'.esc_attr($s['recipient']).'" required><p class="description">Uses the SMTP configuration already connected to WordPress.</p></td></tr>';
        $checks = array('new_visitor_email' => 'Email me when a new visitor session starts', 'daily_report' => 'Send daily analytics report', 'consent_required' => 'Require visitor consent before tracking', 'collect_location' => 'Request precise location (browser permission required; HTTPS only)', 'anonymize_ip' => 'Anonymize IP addresses', 'exclude_admins' => 'Exclude logged-in administrators');
        foreach ($checks as $key => $label) echo '<tr><th>'.esc_html($label).'</th><td><label><input type="checkbox" name="'.esc_attr($key).'" value="1" '.checked(!empty($s[$key]), true, false).'> Enabled</label></td></tr>';
        echo '<tr><th><label for="iccva-timeout">Session timeout (minutes)</label></th><td><input id="iccva-timeout" type="number" name="session_timeout_minutes" min="1" max="1440" step="1" value="'.esc_attr((string) $s['session_timeout_minutes']).'"><p class="description">A new session starts after this many minutes without a tracked page visit. A new session triggers a new-visitor-session email if email notifications are enabled. Example: 5 means a return after 5 minutes of inactivity starts a new session.</p></td></tr><tr><th><label for="iccva-time">Daily report time</label></th><td><input id="iccva-time" type="time" name="report_time" value="'.esc_attr($s['report_time']).'"></td></tr><tr><th><label for="iccva-retention">Data retention (days)</label></th><td><input id="iccva-retention" type="number" min="1" max="365" name="retention_days" value="'.esc_attr((string) $s['retention_days']).'"></td></tr><tr><th>Uninstall</th><td><label><input type="checkbox" name="delete_on_uninstall" value="1" '.checked(!empty($s['delete_on_uninstall']), true, false).'> Delete plugin data when uninstalling (off by default)</label></td></tr></table>';
        submit_button('Save Settings'); echo '</form><hr><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="iccva_test_email">'; wp_nonce_field('iccva_test_email'); submit_button('Send Test Email', 'secondary'); echo '</form><hr><h2>Danger Zone</h2><p>Delete every stored visitor, session, page-view and email/report log. All analytics tables will be emptied and their numeric IDs will restart from 1. Your plugin settings will be kept.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" onsubmit="return confirm(\'WARNING: This permanently deletes ALL analytics data and resets Visitor IDs to 1. This cannot be undone. Continue?\');"><input type="hidden" name="action" value="iccva_delete_all_data">'; wp_nonce_field('iccva_delete_all_data'); submit_button('Delete All Analytics', 'delete'); echo '</form></div></div>'; 
    }

    public function save_settings(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('iccva_save_settings');
        $recipient = isset($_POST['recipient']) ? sanitize_email(wp_unslash($_POST['recipient'])) : get_option('admin_email');
        if (!is_email($recipient)) $recipient = get_option('admin_email');
        $old = $this->settings();
        $new = array(
            'recipient' => $recipient,
            'new_visitor_email' => isset($_POST['new_visitor_email']) ? 1 : 0,
            'daily_report' => isset($_POST['daily_report']) ? 1 : 0,
            'consent_required' => isset($_POST['consent_required']) ? 1 : 0,
            'collect_location' => isset($_POST['collect_location']) ? 1 : 0,
            'anonymize_ip' => isset($_POST['anonymize_ip']) ? 1 : 0,
            'exclude_admins' => isset($_POST['exclude_admins']) ? 1 : 0,
            'report_time' => isset($_POST['report_time']) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', wp_unslash($_POST['report_time'])) ? sanitize_text_field(wp_unslash($_POST['report_time'])) : '08:00',
            'retention_days' => isset($_POST['retention_days']) ? max(1, min(365, absint($_POST['retention_days']))) : 30,
            'session_timeout_minutes' => isset($_POST['session_timeout_minutes']) ? max(1, min(1440, absint($_POST['session_timeout_minutes']))) : 30,
            'delete_on_uninstall' => isset($_POST['delete_on_uninstall']) ? 1 : 0,
        );
        update_option('iccva_settings', $new);
        // Clear LiteSpeed page cache so cached localized tracker settings (including timeout) refresh immediately.
        if (did_action('litespeed_init') || defined('LSCWP_V')) { do_action('litespeed_purge_all'); }
        if ($old['report_time'] !== $new['report_time']) { wp_clear_scheduled_hook('iccva_daily_report_event'); self::schedule_report(); }
        wp_safe_redirect(add_query_arg('saved', '1', admin_url('admin.php?page=iccva&view=settings'))); exit;
    }

    public function delete_all_data(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('iccva_delete_all_data');
        global $wpdb;
        // TRUNCATE resets AUTO_INCREMENT, so the next visitor receives Visitor ID 1.
        // Settings are stored in wp_options and are intentionally preserved.
        foreach (array($this->pageviews, $this->sessions, $this->visitors, $this->emails, $this->reports) as $table) {
            $wpdb->query("TRUNCATE TABLE {$table}");
        }
        wp_safe_redirect(add_query_arg('deleted', '1', admin_url('admin.php?page=iccva&view=settings')));
        exit;
    }

    public function test_email(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('iccva_test_email');
        $s = $this->settings();
        $sent = wp_mail($s['recipient'], 'ICC Visitor Analytics – Test Email', $this->email_shell('Email connection test', '<p style="color:#475569;font-size:14px">Your WordPress mail system accepted this test message. If it does not appear in your inbox, check your SMTP plugin logs and spam folder.</p>'), array('Content-Type: text/html; charset=UTF-8'));
        wp_safe_redirect(add_query_arg('test', $sent ? 'success' : 'failed', admin_url('admin.php?page=iccva&view=settings'))); exit;
    }

    public function export_csv(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('iccva_export_csv');
        global $wpdb;
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=icc-visitor-analytics.csv');
        $out = fopen('php://output', 'w');
        fputcsv($out, array('Visitor ID','Device','Browser','Operating System','Landing Page','Traffic Source','Page Views','Started At'));
        $rows = $wpdb->get_results("SELECT s.*, v.latitude, v.longitude, v.device_type, v.browser, v.operating_system FROM {$this->sessions} s LEFT JOIN {$this->visitors} v ON v.id=s.visitor_id ORDER BY s.started_at DESC LIMIT 10000", ARRAY_A);
        foreach ($rows as $r) fputcsv($out, array($r['visitor_id'], $r['device_type'], $r['browser'], $r['operating_system'], $r['landing_page'], $r['traffic_source'], $r['pageview_count'], $this->format_visitor_time($r['started_at'], $r['visitor_timezone'] ?? '', 'd M Y, H:i T')));
        fclose($out); exit;
    }
}
