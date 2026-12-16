<?php
/**
 * Plugin Name: Tabs Responsive Data Audit (CVE-2026-39776)
 * Description: Read-only audit of data stored by the Tabs Responsive plugin for PHP object-injection payloads (CVE-2026-39776) and other tampering. Adds Tools → Tabs Responsive Audit. Makes no changes to the database. Deactivate and delete when finished.
 * Version: 2.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPLv2 or later
 */

if (!defined('ABSPATH')) {
    exit;
}

/*
 * SAFETY RULES FOR THIS FILE
 * --------------------------
 * The data being audited may contain serialized PHP objects. Decoding them the
 * normal way (get_post_meta(), get_option(), maybe_unserialize(), unserialize()
 * without allowed_classes) would instantiate those objects and could trigger
 * the very exploit we are looking for. So this plugin:
 *   - reads the audited rows only with raw $wpdb SELECTs,
 *   - decodes only with unserialize($s, ['allowed_classes' => false]),
 *   - never writes to the database,
 *   - escapes every stored value on output.
 */

final class TR_Audit_39776 {

    const CAP  = 'manage_options';
    const SLUG = 'tabs-responsive-audit';

    /** Meta keys the Tabs Responsive plugin unserializes. */
    const META_KEYS = ['wpsm_tabs_r_data', 'Tabs_R_Settings', 'wpsm_tabs_r_count', '_responsive_tabs_woo_data', 'responsive_woo_tabs_callback'];

    /** Expected keys per tab in wpsm_tabs_r_data. */
    const TAB_KEYS = ['tabs_title', 'tabs_title_icon', 'enable_single_icon', 'tabs_desc'];

    /** Expected keys in Tabs_R_Settings / Tabs_R_default_Settings. */
    const SETTING_KEYS = [
        'tabs_sec_title', 'show_tabs_title_icon', 'show_tabs_icon_align', 'enable_tabs_border', 'tabs_alignment', 'tabs_position',
        'tabs_margin', 'tabs_content_margin', 'tabs_styles', 'tabs_title_bg_clr', 'tabs_title_icon_clr', 'select_tabs_title_bg_clr',
        'select_tabs_title_icon_clr', 'tabs_desc_bg_clr', 'tabs_desc_font_clr', 'title_size', 'des_size', 'font_family',
        'tabs_animation', 'custom_css', 'tabs_display_on_mob', 'tabs_display_mode_mob',
    ];

    /** Expected keys per WooCommerce product tab. */
    const WOO_TAB_KEYS = ['title', 'icon', 'priority', 'callback', 'content'];

    /** Serialized object / custom-serializable / enum / reference token, incl. legacy "O:+6:" form. */
    const OBJ_RE = '/(?<![A-Za-z0-9_])([OCE]):\+?(\d+):"([^"]{1,255})"/';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_tr_audit_39776_export', [__CLASS__, 'export']);
    }

    public static function menu() {
        add_management_page('Tabs Responsive Audit', 'Tabs Responsive Audit', self::CAP, self::SLUG, [__CLASS__, 'page']);
    }

    /* ------------------------------------------------------------------
     * Safe decoding & detection
     * ---------------------------------------------------------------- */

    /** Class names referenced by serialized object/enum tokens in a raw string. */
    public static function object_tokens($raw) {
        $out = [];
        if (is_string($raw) && preg_match_all(self::OBJ_RE, $raw, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $type = ['O' => 'object', 'C' => 'custom-serialized object', 'E' => 'enum'][$hit[1]];
                $out[] = $type . ' ' . $hit[3];
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Decode a raw DB value without ever instantiating objects. WordPress
     * double-serializes the plugin's serialize()d strings, so unwrap up to
     * 4 layers. Returns ['value' => mixed, 'layers' => int, 'error' => string].
     */
    public static function safe_decode($raw) {
        $value = $raw;
        $layers = 0;
        while (is_string($value) && $layers < 4 && is_serialized($value)) {
            $next = @unserialize(trim($value), ['allowed_classes' => false]);
            if ($next === false && trim($value) !== 'b:0;') {
                return ['value' => $value, 'layers' => $layers, 'error' => 'unserialize failed at layer ' . ($layers + 1) . ' (corrupt or tampered)'];
            }
            $value = $next;
            $layers++;
        }
        return ['value' => $value, 'layers' => $layers, 'error' => ''];
    }

    /** True if the decoded structure contains any (incomplete) object. */
    public static function has_object($v, $depth = 0) {
        if (is_object($v)) return true;
        if (is_array($v) && $depth < 20) {
            foreach ($v as $x) if (self::has_object($x, $depth + 1)) return true;
        }
        return false;
    }

    /** Readable, inert rendering of a decoded value. */
    public static function dump($v) {
        if (is_string($v)) return $v;
        return (string) wp_json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /** Light XSS heuristics for text content (secondary to the object check). */
    public static function html_flags($s) {
        $s = (string) $s;
        $f = [];
        if (preg_match('/<\s*script/i', $s))                         $f[] = 'script tag';
        if (preg_match('/[\s"\'\/]on[a-z]+\s*=/i', $s))              $f[] = 'event handler';
        if (preg_match('/(java|vb)script\s*:/i', $s))                $f[] = 'javascript: URL';
        if (preg_match('/<\s*(object|embed|base|meta|form)\b/i', $s)) $f[] = 'risky tag';
        if (preg_match('/<\?php|<\?=|\beval\s*\(|base64_decode\s*\(/i', $s)) $f[] = 'PHP code';
        return $f;
    }

    /** Structural checks of the decoded value for a known key. */
    public static function shape_flags($key, $v) {
        $f = [];
        switch ($key) {
            case 'wpsm_tabs_r_data':
                if (!is_array($v)) { $f[] = 'expected array, got ' . gettype($v); break; }
                foreach ($v as $i => $tab) {
                    if (!is_array($tab)) { $f[] = "tab $i is " . gettype($tab); continue; }
                    if ($extra = array_diff(array_keys($tab), self::TAB_KEYS)) $f[] = "tab $i unexpected keys: " . implode(', ', $extra);
                    foreach ($tab as $k => $x) {
                        if (!is_scalar($x) && $x !== null) { $f[] = "tab $i.$k is " . gettype($x); continue; }
                        if ($k === 'tabs_desc') { foreach (self::html_flags($x) as $h) $f[] = "tab $i content: $h"; }
                        elseif ((string) $x !== wp_strip_all_tags((string) $x)) $f[] = "tab $i.$k contains HTML";
                    }
                }
                break;
            case 'Tabs_R_Settings':
            case 'Tabs_R_default_Settings':
                if (!is_array($v)) { $f[] = 'expected array, got ' . gettype($v); break; }
                if ($extra = array_diff(array_keys($v), self::SETTING_KEYS)) $f[] = 'unexpected keys: ' . implode(', ', $extra);
                foreach ($v as $k => $x) {
                    if (!is_scalar($x) && $x !== null) { $f[] = "$k is " . gettype($x); continue; }
                    foreach (self::html_flags($x) as $h) $f[] = "$k: $h";
                }
                break;
            case 'wpsm_tabs_r_count':
                if (!preg_match('/^-?\d+$/', (string) (is_scalar($v) ? $v : 'x'))) $f[] = 'not an integer';
                break;
            case '_responsive_tabs_woo_data':
                if (!is_array($v)) { $f[] = 'expected array, got ' . gettype($v); break; }
                foreach ($v as $i => $tab) {
                    if (!is_array($tab)) { $f[] = "tab $i is " . gettype($tab); continue; }
                    if ($extra = array_diff(array_keys($tab), self::WOO_TAB_KEYS)) $f[] = "tab $i unexpected keys: " . implode(', ', $extra);
                    if (!empty($tab['callback'])) $f[] = "tab $i has callback: " . (is_string($tab['callback']) ? $tab['callback'] : gettype($tab['callback']));
                    if (isset($tab['content']) && is_string($tab['content'])) foreach (self::html_flags($tab['content']) as $h) $f[] = "tab $i content: $h";
                }
                break;
            case 'responsive_woo_tabs_callback':
                if ($v !== '' && $v !== null) $f[] = 'callback set: ' . (is_string($v) ? $v : gettype($v));
                break;
        }
        return $f;
    }

    /** Full analysis of one raw DB value. */
    public static function analyse($key, $raw) {
        $flags = [];
        $severity = 'ok';
        foreach (self::object_tokens($raw) as $t) $flags[] = 'Serialized ' . $t;
        $d = self::safe_decode($raw);
        if (self::has_object($d['value'])) $flags[] = 'decoded value contains an object';
        if ($flags) $severity = 'critical';
        // A failed unserialize with no object token is usually corruption (e.g. a search-replace that broke string lengths).
        if ($d['error']) { $flags[] = $d['error']; if ($severity === 'ok') $severity = 'warning'; }
        $shape = $d['error'] ? [] : self::shape_flags($key, $d['value']);
        if ($shape && $severity === 'ok') $severity = 'warning';
        return [
            'severity' => $severity,
            'flags'    => array_merge($flags, $shape),
            'layers'   => $d['layers'],
            'bytes'    => strlen((string) $raw),
            'decoded'  => self::dump($d['value']),
            'raw'      => (string) $raw,
        ];
    }

    /* ------------------------------------------------------------------
     * Data collection (SELECT only)
     * ---------------------------------------------------------------- */

    public static function user_label($id) {
        $u = $id ? get_userdata((int) $id) : false;
        return $u ? $u->user_login . ' (' . implode(', ', $u->roles) . ')' : ($id ? 'user #' . (int) $id . ' (deleted)' : 'unknown');
    }

    public static function collect($deep = false) {
        global $wpdb;
        $r = ['generated' => current_time('mysql'), 'site' => home_url(), 'patch' => [], 'meta' => [], 'duplicates' => [],
              'options' => [], 'deep' => null, 'tab_posts' => [], 'users' => [], 'uploads_php' => []];

        // 0. Is the 2.7 patch active?
        $plugin_file = WP_PLUGIN_DIR . '/tabs-responsive/tabs-responsive.php';
        $hdr = file_exists($plugin_file) ? get_file_data($plugin_file, ['v' => 'Version']) : ['v' => '(not installed)'];
        $r['patch'] = [
            'version'          => $hdr['v'],
            'active'           => is_plugin_active('tabs-responsive/tabs-responsive.php'),
            'safe_unserialize' => function_exists('tabs_r_safe_unserialize'),
            'protected_meta'   => function_exists('tabs_r_protect_meta') && has_filter('is_protected_meta', 'tabs_r_protect_meta') !== false,
        ];

        // 1. Every row of the plugin's meta keys, plus any meta attached to tabs_responsive posts.
        $in = implode(',', array_fill(0, count(self::META_KEYS), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value, p.post_title, p.post_type, p.post_status, p.post_author, p.post_modified
             FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key IN ($in) OR (p.post_type IN ('tabs_responsive','responsive_woo_tabs') AND pm.meta_key NOT LIKE '\\_edit\\_%%' AND pm.meta_key NOT LIKE '\\_wp\\_%%')
             ORDER BY pm.post_id, pm.meta_key, pm.meta_id",
            self::META_KEYS
        ));
        $seen = [];
        foreach ($rows as $row) {
            $a = self::analyse($row->meta_key, $row->meta_value);
            $wrong_type = in_array($row->meta_key, ['wpsm_tabs_r_data', 'Tabs_R_Settings', 'wpsm_tabs_r_count'], true) && $row->post_type !== 'tabs_responsive';
            if ($wrong_type) {
                $a['flags'][] = 'plugin key on a ' . ($row->post_type ?: 'missing') . ' post (not tabs_responsive)';
                if ($a['severity'] === 'ok') $a['severity'] = 'warning';
            }
            if ($row->post_type === null) {
                $a['flags'][] = 'orphaned (post no longer exists)';
                if ($a['severity'] === 'ok') $a['severity'] = 'warning';
            }
            $r['meta'][] = array_merge([
                'meta_id' => (int) $row->meta_id, 'post_id' => (int) $row->post_id, 'key' => $row->meta_key,
                'post_title' => (string) $row->post_title, 'post_type' => (string) $row->post_type, 'status' => (string) $row->post_status,
                'author' => self::user_label($row->post_author), 'modified' => (string) $row->post_modified,
            ], $a);
            $seen[$row->post_id . '|' . $row->meta_key][] = (int) $row->meta_id;
        }

        // 2. Duplicate rows for one key (add-meta creates a second row instead of replacing).
        foreach ($seen as $k => $ids) {
            if (count($ids) > 1) {
                [$pid, $key] = explode('|', $k, 2);
                $r['duplicates'][] = ['post_id' => (int) $pid, 'key' => $key, 'meta_ids' => $ids];
            }
        }

        // 3. Plugin options, read raw.
        $opts = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options}
             WHERE option_name LIKE 'Tabs\\_R\\_%' OR option_name LIKE 'wpsm\\_tabs\\_r%' OR option_name LIKE 'responsive\\_tabs%' OR option_name LIKE 'responsive\\_woo%'
             ORDER BY option_name"
        );
        foreach ($opts as $o) {
            $r['options'][] = array_merge(['name' => $o->option_name], self::analyse($o->option_name, $o->option_value));
        }

        // 4. Optional: site-wide scan of postmeta/options for serialized objects (heavier query).
        if ($deep) {
            $re = '[OCE]:[+]?[0-9]+:"';
            $r['deep'] = ['postmeta' => [], 'options' => []];
            foreach ($wpdb->get_results($wpdb->prepare(
                "SELECT pm.meta_id, pm.post_id, pm.meta_key, LEFT(pm.meta_value, 4000) v, p.post_type FROM {$wpdb->postmeta} pm
                 LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_value REGEXP %s ORDER BY pm.meta_id LIMIT 500", $re)) as $x) {
                $r['deep']['postmeta'][] = ['meta_id' => (int) $x->meta_id, 'post_id' => (int) $x->post_id, 'key' => $x->meta_key, 'post_type' => (string) $x->post_type, 'classes' => self::object_tokens($x->v)];
            }
            foreach ($wpdb->get_results($wpdb->prepare(
                "SELECT option_name, LEFT(option_value, 4000) v FROM {$wpdb->options} WHERE option_value REGEXP %s AND option_name NOT LIKE '\\_transient%%' AND option_name NOT LIKE '\\_site\\_transient%%' ORDER BY option_name LIMIT 500", $re)) as $x) {
                $r['deep']['options'][] = ['name' => $x->option_name, 'classes' => self::object_tokens($x->v)];
            }
        }

        // 5. Tab set posts and who made them.
        foreach ($wpdb->get_results("SELECT ID, post_title, post_status, post_author, post_date, post_modified FROM {$wpdb->posts} WHERE post_type = 'tabs_responsive' ORDER BY post_modified DESC") as $p) {
            $last = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_edit_last' LIMIT 1", $p->ID));
            $r['tab_posts'][] = ['post_id' => (int) $p->ID, 'title' => $p->post_title, 'status' => $p->post_status, 'author' => self::user_label($p->post_author),
                                 'last_editor' => self::user_label($last), 'created' => $p->post_date, 'modified' => $p->post_modified];
        }

        // 6. Accounts that could exploit it (Editor+) or that an attacker may have created.
        foreach (get_users(['role__in' => ['administrator', 'editor', 'shop_manager', 'author'], 'orderby' => 'registered', 'order' => 'DESC']) as $u) {
            $r['users'][] = ['login' => $u->user_login, 'email' => $u->user_email, 'roles' => implode(', ', $u->roles), 'registered' => $u->user_registered,
                             'edit_pages' => user_can($u, 'edit_pages'), 'recent' => strtotime($u->user_registered) > time() - 90 * DAY_IN_SECONDS];
        }

        // 7. Post-exploitation indicator: PHP files in uploads (should be none).
        $up = wp_upload_dir();
        if (!empty($up['basedir']) && is_dir($up['basedir'])) {
            try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($up['basedir'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
            $n = 0;
            foreach ($it as $file) {
                if (++$n > 200000) { $r['uploads_php'][] = ['path' => '(scan stopped after 200,000 files)', 'modified' => '', 'size' => 0]; break; }
                if ($file->isFile() && preg_match('/\.(php\d?|phtml|phar|pht)$/i', $file->getFilename())) {
                    $r['uploads_php'][] = ['path' => substr($file->getPathname(), strlen(ABSPATH)), 'modified' => gmdate('Y-m-d H:i:s', $file->getMTime()), 'size' => $file->getSize()];
                }
            }
            } catch (Exception $e) {
                $r['uploads_php'][] = ['path' => '(scan error: ' . $e->getMessage() . ')', 'modified' => '', 'size' => 0];
            }
        }

        // Summary.
        $sum = ['critical' => 0, 'warning' => 0, 'rows' => count($r['meta']) + count($r['options'])];
        foreach (array_merge($r['meta'], $r['options']) as $x) if ($x['severity'] !== 'ok') $sum[$x['severity']]++;
        $sum['duplicates'] = count($r['duplicates']);
        $sum['uploads_php'] = count($r['uploads_php']);
        $sum['deep'] = $r['deep'] ? count($r['deep']['postmeta']) + count($r['deep']['options']) : null;
        $r['summary'] = $sum;
        return $r;
    }

    /* ------------------------------------------------------------------
     * Output — every stored value is escaped.
     * ---------------------------------------------------------------- */

    private static function badges($sev, $flags) {
        if ($sev === 'ok') return '<span class="tra-ok">OK</span>';
        $out = '';
        foreach ($flags as $f) $out .= '<span class="tra-flag tra-' . esc_attr($sev) . '">' . esc_html($f) . '</span> ';
        return $out;
    }

    private static function value_cell($value, $label = '') {
        $value = (string) $value;
        if ($value === '') return '<em class="tra-muted">(empty)</em>';
        $short = mb_substr(preg_replace('/\s+/', ' ', $value), 0, 120);
        return '<details><summary><code>' . esc_html($short) . (mb_strlen($value) > 120 ? '…' : '') . '</code>' . ($label ? ' <span class="tra-muted">' . esc_html($label) . '</span>' : '') . '</summary><pre>' . esc_html($value) . '</pre></details>';
    }

    private static function yn($b, $good = true) {
        return ($b === $good) ? '<span class="tra-ok">' . ($b ? 'yes' : 'no') . '</span>' : '<span class="tra-flag tra-critical">' . ($b ? 'yes' : 'no') . '</span>';
    }

    public static function page() {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.'));
        }
        $deep = !empty($_GET['deep']) && isset($_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'tr_audit_deep');
        $only = !empty($_GET['flagged']);
        $r = self::collect($deep);
        $s = $r['summary'];
        $base = admin_url('tools.php?page=' . self::SLUG);
        $deep_url = wp_nonce_url(add_query_arg('deep', 1, $base), 'tr_audit_deep');
        $export = wp_nonce_url(admin_url('admin-post.php?action=tr_audit_39776_export' . ($deep ? '&deep=1' : '')), 'tr_audit_39776_export');
        ?>
        <style>
            .tra-flag{display:inline-block;color:#fff;border-radius:3px;padding:1px 6px;margin:1px 0;font-size:11px}
            .tra-critical{background:#d63638}.tra-warning{background:#dba617;color:#1d2327}
            .tra-ok{color:#008a20;font-weight:600}.tra-muted{color:#757575}
            tr.tra-row-critical td{background:#fcf0f1 !important}tr.tra-row-warning td{background:#fcf9e8 !important}
            .tra pre{white-space:pre-wrap;word-break:break-all;max-height:400px;overflow:auto;background:#f6f7f7;padding:8px}
            .tra code{word-break:break-all}
            .tra-card{background:#fff;border:1px solid #c3c4c7;padding:12px 16px;margin:16px 0}
            .tra-summary td{padding:4px 16px 4px 0}
            .tra-verdict{font-size:15px;padding:10px 14px;border-left:4px solid}
        </style>
        <div class="wrap tra">
            <h1>Tabs Responsive — Data Audit (CVE-2026-39776)</h1>
            <p><strong>Read-only.</strong> Nothing is changed or cleaned. Stored values are read with raw SQL and decoded with object creation disabled, so payloads cannot run while you review them; everything is shown escaped.</p>

            <?php
            $bad = $s['critical'] || $s['uploads_php'] || $s['deep'];
            $color = $s['critical'] ? '#d63638' : ($bad || $s['warning'] || $s['duplicates'] ? '#dba617' : '#00a32a');
            $msg = $s['critical'] ? 'Serialized objects or tampered data found in Tabs Responsive storage. Treat as possible compromise: do not delete rows yet, export the report first.'
                 : ($bad ? 'No payloads in Tabs Responsive data, but other indicators need review (see below).'
                 : ($s['warning'] || $s['duplicates'] ? 'No object payloads found. Some values have an unexpected shape; review the warnings.' : 'No object payloads or tampering found in Tabs Responsive data.'));
            ?>
            <div class="tra-card tra-verdict" style="border-left-color:<?php echo esc_attr($color); ?>"><?php echo esc_html($msg); ?></div>

            <div class="tra-card">
                <table class="tra-summary">
                    <tr><td>Rows checked (meta + options)</td><td><strong><?php echo (int) $s['rows']; ?></strong></td></tr>
                    <tr><td>Critical (object payload / corrupt)</td><td><strong style="color:<?php echo $s['critical'] ? '#d63638' : '#008a20'; ?>"><?php echo (int) $s['critical']; ?></strong></td></tr>
                    <tr><td>Warnings (unexpected shape)</td><td><strong><?php echo (int) $s['warning']; ?></strong></td></tr>
                    <tr><td>Duplicate meta rows</td><td><strong><?php echo (int) $s['duplicates']; ?></strong></td></tr>
                    <tr><td>PHP files in uploads</td><td><strong style="color:<?php echo $s['uploads_php'] ? '#d63638' : '#008a20'; ?>"><?php echo (int) $s['uploads_php']; ?></strong></td></tr>
                    <tr><td>Site-wide object scan</td><td><strong><?php echo $s['deep'] === null ? 'not run' : (int) $s['deep'] . ' hit(s)'; ?></strong></td></tr>
                </table>
                <p>
                    <a class="button" href="<?php echo esc_url($only ? $base : add_query_arg('flagged', 1, $base)); ?>"><?php echo $only ? 'Show everything' : 'Show flagged only'; ?></a>
                    <?php if (!$deep) : ?><a class="button" href="<?php echo esc_url($deep_url); ?>">Run site-wide object scan (slower)</a><?php endif; ?>
                    <a class="button button-primary" href="<?php echo esc_url($export); ?>">Download full report (JSON)</a>
                </p>
            </div>

            <h2>1. Patch status</h2>
            <table class="widefat striped" style="max-width:640px"><tbody>
                <tr><td>Tabs Responsive version</td><td><code><?php echo esc_html($r['patch']['version']); ?></code></td></tr>
                <tr><td>Plugin active</td><td><?php echo $r['patch']['active'] ? 'yes' : 'no'; ?></td></tr>
                <tr><td>Safe unserialize helper loaded (2.7 patch)</td><td><?php echo self::yn($r['patch']['safe_unserialize'] || !$r['patch']['active']); ?></td></tr>
                <tr><td>Plugin meta keys protected (2.7 patch)</td><td><?php echo self::yn($r['patch']['protected_meta'] || !$r['patch']['active']); ?></td></tr>
            </tbody></table>

            <h2>2. Plugin post meta</h2>
            <p class="tra-muted">Every row of <code><?php echo esc_html(implode(', ', self::META_KEYS)); ?></code>, plus any other meta on Tabs posts. "Layers" is how many times the value was serialized (2 is normal for this plugin).</p>
            <?php self::rows_table($r['meta'], $only, true); ?>

            <h2>3. Duplicate meta rows</h2>
            <p class="tra-muted">Normally one row per post and key. Extra rows can come from the Custom Fields box / admin-ajax / XML-RPC.</p>
            <?php if ($r['duplicates']) : ?>
                <table class="widefat striped"><thead><tr><th>Post</th><th>Key</th><th>meta_ids</th></tr></thead><tbody>
                <?php foreach ($r['duplicates'] as $d) : ?>
                    <tr class="tra-row-warning"><td>#<?php echo (int) $d['post_id']; ?></td><td><code><?php echo esc_html($d['key']); ?></code></td><td><?php echo esc_html(implode(', ', $d['meta_ids'])); ?></td></tr>
                <?php endforeach; ?></tbody></table>
            <?php else : ?><p><em>None.</em></p><?php endif; ?>

            <h2>4. Plugin options</h2>
            <?php self::rows_table($r['options'], $only, false); ?>

            <?php if ($r['deep'] !== null) : ?>
                <h2>5. Site-wide serialized-object scan</h2>
                <p class="tra-muted">All post meta and non-transient options containing a serialized object (first 500 each). Some plugins legitimately store objects; look for class names you don't recognise, especially on posts or keys that have nothing to do with that plugin.</p>
                <?php foreach (['postmeta' => 'Post meta', 'options' => 'Options'] as $k => $label) : ?>
                    <h3><?php echo esc_html($label); ?> (<?php echo count($r['deep'][$k]); ?>)</h3>
                    <?php if ($r['deep'][$k]) : ?>
                        <table class="widefat striped"><thead><tr><th>Where</th><th>Key</th><th>Classes</th></tr></thead><tbody>
                        <?php foreach ($r['deep'][$k] as $x) : ?>
                            <tr><td><?php echo $k === 'postmeta' ? 'post #' . (int) $x['post_id'] . ' (' . esc_html($x['post_type'] ?: 'orphan') . '), meta_id ' . (int) $x['meta_id'] : 'option'; ?></td>
                                <td><code><?php echo esc_html($k === 'postmeta' ? $x['key'] : $x['name']); ?></code></td>
                                <td><?php echo esc_html(implode(', ', $x['classes'])); ?></td></tr>
                        <?php endforeach; ?></tbody></table>
                    <?php else : ?><p><em>None.</em></p><?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>

            <h2>Tab sets [TABS_R]</h2>
            <table class="widefat striped"><thead><tr><th>ID</th><th>Title</th><th>Status</th><th>Author</th><th>Last edited by</th><th>Created</th><th>Modified</th></tr></thead><tbody>
            <?php foreach ($r['tab_posts'] as $p) : ?>
                <tr><td><?php echo (int) $p['post_id']; ?></td><td><?php echo esc_html($p['title'] ?: '(no title)'); ?></td><td><?php echo esc_html($p['status']); ?></td>
                    <td><?php echo esc_html($p['author']); ?></td><td><?php echo esc_html($p['last_editor']); ?></td><td><?php echo esc_html($p['created']); ?></td><td><?php echo esc_html($p['modified']); ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$r['tab_posts']) echo '<tr><td colspan="7"><em>None.</em></td></tr>'; ?>
            </tbody></table>

            <h2>Accounts (Author and above)</h2>
            <p class="tra-muted">Editors can exploit this CVE. Accounts registered in the last 90 days are highlighted.</p>
            <table class="widefat striped"><thead><tr><th>Login</th><th>Email</th><th>Roles</th><th>Registered</th><th>edit_pages</th></tr></thead><tbody>
            <?php foreach ($r['users'] as $u) : ?>
                <tr class="<?php echo $u['recent'] ? 'tra-row-warning' : ''; ?>"><td><?php echo esc_html($u['login']); ?></td><td><?php echo esc_html($u['email']); ?></td><td><?php echo esc_html($u['roles']); ?></td>
                    <td><?php echo esc_html($u['registered']); ?></td><td><?php echo $u['edit_pages'] ? 'yes' : 'no'; ?></td></tr>
            <?php endforeach; ?></tbody></table>

            <h2>PHP files in uploads</h2>
            <p class="tra-muted">The uploads folder should not contain PHP files; any found here could be a web shell left after code execution.</p>
            <?php if ($r['uploads_php']) : ?>
                <table class="widefat striped"><thead><tr><th>Path</th><th>Modified (UTC)</th><th>Size</th></tr></thead><tbody>
                <?php foreach ($r['uploads_php'] as $f) : ?>
                    <tr class="tra-row-critical"><td><code><?php echo esc_html($f['path']); ?></code></td><td><?php echo esc_html($f['modified']); ?></td><td><?php echo (int) $f['size']; ?></td></tr>
                <?php endforeach; ?></tbody></table>
            <?php else : ?><p><span class="tra-ok">None found.</span></p><?php endif; ?>

            <p class="tra-muted" style="margin-top:24px">Generated <?php echo esc_html($r['generated']); ?>. Deactivate and delete this plugin when you're done.</p>
        </div>
        <?php
    }

    private static function rows_table($rows, $only, $is_meta) {
        $shown = 0;
        echo '<table class="widefat striped"><thead><tr>'
            . ($is_meta ? '<th style="width:200px">Post</th><th>Key</th>' : '<th style="width:260px">Option</th>')
            . '<th>Value (decoded, escaped)</th><th style="width:60px">Layers</th><th style="width:300px">Flags</th></tr></thead><tbody>';
        foreach ($rows as $x) {
            if ($only && $x['severity'] === 'ok') continue;
            $shown++;
            echo '<tr class="tra-row-' . esc_attr($x['severity']) . '">';
            if ($is_meta) {
                $edit = $x['post_type'] ? get_edit_post_link($x['post_id']) : '';
                echo '<td>#' . (int) $x['post_id'] . ' ' . esc_html($x['post_title'] ?: '(no title)') . '<br><span class="tra-muted">' . esc_html($x['post_type'] ?: 'orphan') . ' · meta_id ' . (int) $x['meta_id'] . ' · ' . esc_html($x['modified']) . '<br>author: ' . esc_html($x['author']) . '</span>'
                    . ($edit ? '<br><a href="' . esc_url($edit) . '">Edit</a>' : '') . '</td>';
                echo '<td><code>' . esc_html($x['key']) . '</code></td>';
            } else {
                echo '<td><code>' . esc_html($x['name']) . '</code></td>';
            }
            echo '<td>' . self::value_cell($x['decoded'], $x['bytes'] . ' bytes');
            if ($x['severity'] === 'critical') echo self::value_cell($x['raw'], 'raw DB value');
            echo '</td><td>' . (int) $x['layers'] . '</td><td>' . self::badges($x['severity'], $x['flags']) . '</td></tr>';
        }
        if (!$shown) echo '<tr><td colspan="' . ($is_meta ? 5 : 4) . '"><em>' . ($only ? 'Nothing flagged.' : 'None.') . '</em></td></tr>';
        echo '</tbody></table>';
    }

    public static function export() {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.'), 403);
        }
        check_admin_referer('tr_audit_39776_export');
        $json = wp_json_encode(self::collect(!empty($_GET['deep'])), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="tabs-responsive-audit-39776-' . gmdate('Ymd-His') . '.json"');
        header('X-Content-Type-Options: nosniff');
        echo $json; // JSON download (attachment + nosniff), not rendered as HTML.
        exit;
    }
}

TR_Audit_39776::init();
