<?php
/**
 * Plugin Name: Tabs Responsive Data Audit
 * Description: Read-only audit of data stored by the Tabs Responsive plugin (CVE-2026-65550). Adds Tools → Tabs Responsive Audit. Makes no changes to the database. Deactivate and delete when finished.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPLv2 or later
 */

if (!defined('ABSPATH')) {
    exit;
}

final class TR_Audit {

    const CAP  = 'manage_options';
    const SLUG = 'tabs-responsive-audit';

    /** Field keys expected in each per-product tab array. */
    const TAB_KEYS = ['title', 'icon', 'priority', 'callback', 'content'];

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_tr_audit_export', [__CLASS__, 'export']);
    }

    public static function menu() {
        add_management_page('Tabs Responsive Audit', 'Tabs Responsive Audit', self::CAP, self::SLUG, [__CLASS__, 'page']);
    }

    /* ------------------------------------------------------------------
     * Detection
     * ---------------------------------------------------------------- */

    public static function flags($value) {
        $s = is_scalar($value) || $value === null ? (string) $value : maybe_serialize($value);
        $f = [];
        if (preg_match('/<\s*script/i', $s))                                        $f[] = 'script tag';
        if (preg_match('/[\s"\'\/]on[a-z]+\s*=/i', $s))                             $f[] = 'event handler';
        if (preg_match('/(java|vb)script\s*:/i', $s))                               $f[] = 'javascript: URL';
        if (preg_match('/<\s*(iframe|object|embed|svg|math|base|meta|link|style|form|input|button|textarea)\b/i', $s)) $f[] = 'risky tag';
        if (preg_match('/data\s*:\s*text\/html|srcdoc\s*=/i', $s))                  $f[] = 'data/srcdoc';
        if (preg_match('/&#x?[0-9a-f]+;?|%3c|\\\\u003c|\\\\x3c/i', $s))             $f[] = 'encoded chars';
        if (preg_match('/\b(eval|atob|fromCharCode|document\.cookie|fetch\s*\(|XMLHttpRequest|localStorage)\b/i', $s)) $f[] = 'JS keyword';
        return $f;
    }

    /** Flags for fields that should be plain text (title, icon, priority). */
    public static function plain_flags($value, $numeric = false) {
        $s = (string) $value;
        $f = self::flags($s);
        if ($s !== wp_strip_all_tags($s)) $f[] = 'contains HTML';
        if ($numeric && $s !== '' && !preg_match('/^\d+$/', $s)) $f[] = 'not a number';
        return array_values(array_unique($f));
    }

    public static function callback_flags($cb) {
        if ($cb === '' || $cb === null) return [];
        $f = ['callback set'];
        if (!is_string($cb)) { $f[] = 'non-string (' . gettype($cb) . ')'; return $f; }
        if (is_callable($cb)) $f[] = 'callable now';
        if (preg_match('/^(system|exec|shell_exec|passthru|popen|proc_open|assert|eval|create_function|call_user_func\w*|file_put_contents|fwrite|unlink|include|require|phpinfo|base64_decode|wp_set_auth_cookie|wp_create_user|wp_insert_user|update_option|add_role)$/i', trim($cb))) {
            $f[] = 'DANGEROUS function';
        }
        return $f;
    }

    /* ------------------------------------------------------------------
     * Data collection (SELECT only)
     * ---------------------------------------------------------------- */

    public static function user_label($id) {
        $u = $id ? get_userdata((int) $id) : false;
        return $u ? $u->user_login . ' (' . implode(', ', $u->roles) . ')' : ($id ? 'user #' . (int) $id . ' (deleted)' : 'unknown');
    }

    public static function collect() {
        global $wpdb;
        $r = ['generated' => current_time('mysql'), 'site' => home_url(), 'product_tabs' => [], 'layouts' => [], 'global_tabs' => [], 'shortcode_tabs' => [], 'options' => [], 'users' => []];

        // 1. Per-product custom tabs.
        $rows = $wpdb->get_results(
            "SELECT pm.meta_id, pm.post_id, pm.meta_value, p.post_title, p.post_status, p.post_modified, p.post_type
             FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_responsive_tabs_woo_data' ORDER BY pm.post_id"
        );
        foreach ($rows as $row) {
            $data = maybe_unserialize($row->meta_value);
            $item = [
                'post_id' => (int) $row->post_id, 'meta_id' => (int) $row->meta_id,
                'product' => $row->post_title, 'status' => $row->post_status, 'post_type' => $row->post_type,
                'modified' => $row->post_modified, 'last_editor' => self::user_label(get_post_meta($row->post_id, '_edit_last', true)),
                'tabs' => [], 'problem' => '',
            ];
            if (!is_array($data)) {
                $item['problem'] = 'Stored value is not an array (' . gettype($data) . ')';
                $item['raw'] = $row->meta_value;
            } else {
                foreach ($data as $i => $t) {
                    $t = (array) $t;
                    $tab = ['index' => $i, 'fields' => [], 'extra_keys' => array_values(array_diff(array_keys($t), self::TAB_KEYS))];
                    foreach (self::TAB_KEYS as $k) {
                        $v = $t[$k] ?? '';
                        switch ($k) {
                            case 'callback': $fl = self::callback_flags($v); break;
                            case 'content':  $fl = self::flags($v); break;
                            case 'priority': $fl = self::plain_flags($v, true); break;
                            default:         $fl = self::plain_flags($v);
                        }
                        $tab['fields'][$k] = ['value' => is_scalar($v) ? (string) $v : maybe_serialize($v), 'flags' => $fl];
                    }
                    $item['tabs'][] = $tab;
                }
            }
            $r['product_tabs'][] = $item;
        }

        // 2. Layout selection per product (should be a numeric post ID).
        foreach ($wpdb->get_results("SELECT meta_value v, COUNT(*) n FROM {$wpdb->postmeta} WHERE meta_key = '_responsive_tabs_woo_layouts' GROUP BY meta_value") as $l) {
            $r['layouts'][] = ['value' => $l->v, 'count' => (int) $l->n, 'flags' => self::plain_flags($l->v, true)];
        }

        // 3. Global WooCommerce tabs (CPT responsive_woo_tabs).
        $meta_keys = ['responsive_woo_tabs_icon' => 'icon', 'responsive_woo_tabs_callback' => 'callback', 'responsive_woo_tabs_activation' => 'activation',
                      'responsive_woo_tabs_priority' => 'priority', 'responsive_woo_tabs_condition' => 'condition', 'responsive_woo_tabs_singular_id' => 'singular_id',
                      'responsive_woo_tabs_archive' => 'archive', 'responsive_woo_tabs_products_cat' => 'products_cat', 'responsive_woo_tabs_products_tags' => 'products_tags'];
        foreach ($wpdb->get_results("SELECT ID, post_title, post_status, post_author, post_modified, post_content FROM {$wpdb->posts} WHERE post_type = 'responsive_woo_tabs' ORDER BY ID") as $p) {
            $g = ['post_id' => (int) $p->ID, 'status' => $p->post_status, 'author' => self::user_label($p->post_author), 'modified' => $p->post_modified,
                  'fields' => [
                      'title'   => ['value' => $p->post_title, 'flags' => self::plain_flags($p->post_title)],
                      'content' => ['value' => $p->post_content, 'flags' => self::flags($p->post_content)],
                  ]];
            foreach ($meta_keys as $mk => $label) {
                $v = get_post_meta($p->ID, $mk, true);
                $sv = is_scalar($v) ? (string) $v : maybe_serialize($v);
                $g['fields'][$label] = ['value' => $sv, 'flags' => $label === 'callback' ? self::callback_flags($v) : self::flags($sv)];
            }
            $r['global_tabs'][] = $g;
        }

        // 4. Core [TABS_R] shortcode tab sets (CPT tabs_responsive). Core save path sanitizes, but older data may predate that.
        foreach ($wpdb->get_results("SELECT ID, post_title, post_status, post_author, post_modified FROM {$wpdb->posts} WHERE post_type = 'tabs_responsive' ORDER BY ID") as $p) {
            $data = maybe_unserialize(get_post_meta($p->ID, 'wpsm_tabs_r_data', true));
            $settings = maybe_unserialize(get_post_meta($p->ID, 'Tabs_R_Settings', true));
            $s = ['post_id' => (int) $p->ID, 'title' => $p->post_title, 'status' => $p->post_status, 'author' => self::user_label($p->post_author), 'modified' => $p->post_modified, 'tabs' => [], 'settings_flags' => []];
            foreach (is_array($data) ? $data : [] as $i => $t) {
                $t = (array) $t;
                $s['tabs'][] = ['index' => $i, 'fields' => [
                    'title' => ['value' => (string) ($t['tabs_title'] ?? ''), 'flags' => self::plain_flags($t['tabs_title'] ?? '')],
                    'icon'  => ['value' => (string) ($t['tabs_title_icon'] ?? ''), 'flags' => self::plain_flags($t['tabs_title_icon'] ?? '')],
                    'content' => ['value' => (string) ($t['tabs_desc'] ?? ''), 'flags' => self::flags($t['tabs_desc'] ?? '')],
                ]];
            }
            if (is_array($settings)) {
                foreach ($settings as $k => $v) {
                    $fl = self::flags(is_scalar($v) ? (string) $v : maybe_serialize($v));
                    if ($fl) $s['settings_flags'][$k] = ['value' => is_scalar($v) ? (string) $v : maybe_serialize($v), 'flags' => $fl];
                }
            }
            $r['shortcode_tabs'][] = $s;
        }

        // 5. Plugin options.
        foreach ($wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'responsive\\_tabs%' OR option_name LIKE 'responsive\\_vc\\_tabs%' OR option_name LIKE 'Tabs\\_R\\_%' OR option_name LIKE '\\_transient\\_responsive\\_vc\\_tabs%' ORDER BY option_name") as $o) {
            $fl = self::flags($o->option_value);
            if ($o->option_name === 'responsive_tabs_woocommerce_customize_default_tabs') {
                $cust = json_decode(stripslashes($o->option_value), true);
                foreach (is_array($cust) ? $cust : [] as $tk => $tv) {
                    if (!empty($tv['callback'])) $fl[] = 'callback on default tab "' . $tk . '": ' . implode(', ', self::callback_flags($tv['callback']));
                }
            }
            $r['options'][] = ['name' => $o->option_name, 'value' => $o->option_value, 'flags' => $fl];
        }

        // 6. Users who could have written product/tab data.
        foreach (get_users(['role__in' => ['administrator', 'shop_manager', 'editor'], 'orderby' => 'login']) as $u) {
            $r['users'][] = ['login' => $u->user_login, 'roles' => implode(', ', $u->roles), 'registered' => $u->user_registered,
                             'unfiltered_html' => user_can($u, 'unfiltered_html'), 'edit_products' => user_can($u, 'edit_products')];
        }

        // Summary.
        $count = function ($fields) { $n = 0; foreach ($fields as $f) if (!empty($f['flags'])) $n++; return $n; };
        $sum = ['products' => count($r['product_tabs']), 'product_tabs' => 0, 'flagged_fields' => 0, 'callbacks' => 0, 'global_tabs' => count($r['global_tabs']), 'shortcode_sets' => count($r['shortcode_tabs'])];
        foreach ($r['product_tabs'] as $pt) { foreach ($pt['tabs'] as $t) { $sum['product_tabs']++; $sum['flagged_fields'] += $count($t['fields']); if ($t['fields']['callback']['value'] !== '') $sum['callbacks']++; } }
        foreach ($r['global_tabs'] as $g) { $sum['flagged_fields'] += $count($g['fields']); if ($g['fields']['callback']['value'] !== '') $sum['callbacks']++; }
        foreach ($r['shortcode_tabs'] as $s) { foreach ($s['tabs'] as $t) $sum['flagged_fields'] += $count($t['fields']); $sum['flagged_fields'] += count($s['settings_flags']); }
        foreach ($r['layouts'] as $l) if ($l['flags']) $sum['flagged_fields']++;
        foreach ($r['options'] as $o) if ($o['flags']) $sum['flagged_fields']++;
        $r['summary'] = $sum;
        return $r;
    }

    /* ------------------------------------------------------------------
     * Output — every stored value is escaped with esc_html().
     * ---------------------------------------------------------------- */

    private static function badges($flags) {
        if (!$flags) return '<span class="tra-ok">OK</span>';
        $out = '';
        foreach ($flags as $f) $out .= '<span class="tra-flag">' . esc_html($f) . '</span> ';
        return $out;
    }

    private static function value_cell($value) {
        $value = (string) $value;
        if ($value === '') return '<em class="tra-muted">(empty)</em>';
        $short = mb_substr(preg_replace('/\s+/', ' ', $value), 0, 140);
        if (mb_strlen($value) <= 140) return '<code>' . esc_html($value) . '</code>';
        return '<details><summary><code>' . esc_html($short) . '…</code> <span class="tra-muted">(' . (int) mb_strlen($value) . ' chars, click to expand)</span></summary><pre>' . esc_html($value) . '</pre></details>';
    }

    private static function fields_table($fields) {
        echo '<table class="widefat striped tra-fields"><thead><tr><th style="width:110px">Field</th><th>Stored value (escaped)</th><th style="width:240px">Flags</th></tr></thead><tbody>';
        foreach ($fields as $k => $f) {
            echo '<tr class="' . ($f['flags'] ? 'tra-bad' : '') . '"><td><strong>' . esc_html($k) . '</strong></td><td>' . self::value_cell($f['value']) . '</td><td>' . self::badges($f['flags']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    public static function page() {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.'));
        }
        $r = self::collect();
        $s = $r['summary'];
        $only_flagged = !empty($_GET['flagged']);
        $base = admin_url('tools.php?page=' . self::SLUG);
        $export = wp_nonce_url(admin_url('admin-post.php?action=tr_audit_export'), 'tr_audit_export');
        ?>
        <style>
            .tra-flag{display:inline-block;background:#d63638;color:#fff;border-radius:3px;padding:1px 6px;margin:1px 0;font-size:11px}
            .tra-ok{color:#008a20;font-weight:600}
            .tra-muted{color:#757575}
            .tra-bad td{background:#fcf0f1 !important}
            .tra-fields pre{white-space:pre-wrap;word-break:break-all;max-height:400px;overflow:auto;background:#f6f7f7;padding:8px}
            .tra-fields code{word-break:break-all}
            .tra-card{background:#fff;border:1px solid #c3c4c7;padding:12px 16px;margin:16px 0}
            .tra-summary td{padding:4px 16px 4px 0}
            .tra-section h3{margin-top:24px}
        </style>
        <div class="wrap">
            <h1>Tabs Responsive — Data Audit</h1>
            <p><strong>Read-only.</strong> This page only reads the database; it does not change or clean anything. All stored values below are shown escaped, so any payloads are displayed as text and do not run.</p>

            <div class="tra-card">
                <table class="tra-summary">
                    <tr><td>Products with custom tabs</td><td><strong><?php echo (int) $s['products']; ?></strong> (<?php echo (int) $s['product_tabs']; ?> tabs)</td></tr>
                    <tr><td>Global WooCommerce tabs</td><td><strong><?php echo (int) $s['global_tabs']; ?></strong></td></tr>
                    <tr><td>Shortcode tab sets [TABS_R]</td><td><strong><?php echo (int) $s['shortcode_sets']; ?></strong></td></tr>
                    <tr><td>Stored callbacks</td><td><strong><?php echo (int) $s['callbacks']; ?></strong></td></tr>
                    <tr><td>Flagged fields</td><td><strong style="color:<?php echo $s['flagged_fields'] ? '#d63638' : '#008a20'; ?>"><?php echo (int) $s['flagged_fields']; ?></strong></td></tr>
                </table>
                <p>
                    <?php if ($only_flagged) : ?>
                        <a class="button" href="<?php echo esc_url($base); ?>">Show everything</a>
                    <?php else : ?>
                        <a class="button" href="<?php echo esc_url(add_query_arg('flagged', 1, $base)); ?>">Show flagged only</a>
                    <?php endif; ?>
                    <a class="button button-primary" href="<?php echo esc_url($export); ?>">Download full report (JSON)</a>
                </p>
                <p class="tra-muted">Flags are heuristics: "risky tag" (e.g. an iframe) may be a legitimate embed, and "contains HTML" in a title is suspicious but not always malicious. Review each flagged value before cleaning anything.</p>
            </div>

            <div class="tra-section">
                <h2>1. Per-product custom tabs</h2>
                <p class="tra-muted">Postmeta <code>_responsive_tabs_woo_data</code>. This is the data affected by CVE-2026-65550.</p>
                <?php
                $shown = 0;
                foreach ($r['product_tabs'] as $p) {
                    $has = $p['problem'] !== '';
                    foreach ($p['tabs'] as $t) { foreach ($t['fields'] as $f) if ($f['flags']) $has = true; if ($t['extra_keys']) $has = true; }
                    if ($only_flagged && !$has) continue;
                    $shown++;
                    $edit = get_edit_post_link($p['post_id']);
                    echo '<h3>Product #' . (int) $p['post_id'] . ': ' . esc_html($p['product'] ?: '(no title)') . '</h3>';
                    echo '<p class="tra-muted">Status: ' . esc_html($p['status']) . ' · Type: ' . esc_html($p['post_type']) . ' · Modified: ' . esc_html($p['modified']) . ' · Last edited by: ' . esc_html($p['last_editor']);
                    if ($edit) echo ' · <a href="' . esc_url($edit) . '">Edit product</a>';
                    echo '</p>';
                    if ($has && $p['problem']) { echo '<p><span class="tra-flag">' . esc_html($p['problem']) . '</span></p>' . self::value_cell($p['raw'] ?? ''); }
                    foreach ($p['tabs'] as $t) {
                        echo '<h4>Tab ' . esc_html((string) $t['index']) . '</h4>';
                        if ($t['extra_keys']) echo '<p><span class="tra-flag">unexpected keys: ' . esc_html(implode(', ', $t['extra_keys'])) . '</span></p>';
                        self::fields_table($t['fields']);
                    }
                }
                if (!$shown) echo '<p><em>' . ($only_flagged ? 'No flagged product tabs.' : 'No products have custom tab data.') . '</em></p>';
                ?>

                <h2>2. Product layout selection</h2>
                <p class="tra-muted">Postmeta <code>_responsive_tabs_woo_layouts</code>. Should be a numeric ID.</p>
                <?php
                if ($r['layouts']) {
                    echo '<table class="widefat striped tra-fields"><thead><tr><th>Value</th><th>Products</th><th>Flags</th></tr></thead><tbody>';
                    foreach ($r['layouts'] as $l) {
                        if ($only_flagged && !$l['flags']) continue;
                        echo '<tr class="' . ($l['flags'] ? 'tra-bad' : '') . '"><td>' . self::value_cell($l['value']) . '</td><td>' . (int) $l['count'] . '</td><td>' . self::badges($l['flags']) . '</td></tr>';
                    }
                    echo '</tbody></table>';
                } else {
                    echo '<p><em>None.</em></p>';
                }
                ?>

                <h2>3. Global WooCommerce tabs</h2>
                <p class="tra-muted">Post type <code>responsive_woo_tabs</code>.</p>
                <?php
                $shown = 0;
                foreach ($r['global_tabs'] as $g) {
                    $has = false; foreach ($g['fields'] as $f) if ($f['flags']) $has = true;
                    if ($only_flagged && !$has) continue;
                    $shown++;
                    echo '<h3>Global tab #' . (int) $g['post_id'] . '</h3><p class="tra-muted">Status: ' . esc_html($g['status']) . ' · Author: ' . esc_html($g['author']) . ' · Modified: ' . esc_html($g['modified']) . '</p>';
                    self::fields_table($g['fields']);
                }
                if (!$shown) echo '<p><em>' . ($only_flagged ? 'No flagged global tabs.' : 'None.') . '</em></p>';
                ?>

                <h2>4. Shortcode tab sets [TABS_R]</h2>
                <p class="tra-muted">Post type <code>tabs_responsive</code>. The plugin's core save path already sanitizes these, but older data may have been saved before that.</p>
                <?php
                $shown = 0;
                foreach ($r['shortcode_tabs'] as $st) {
                    $has = (bool) $st['settings_flags'];
                    foreach ($st['tabs'] as $t) foreach ($t['fields'] as $f) if ($f['flags']) $has = true;
                    if ($only_flagged && !$has) continue;
                    $shown++;
                    echo '<h3>Tab set #' . (int) $st['post_id'] . ': ' . esc_html($st['title'] ?: '(no title)') . '</h3><p class="tra-muted">Status: ' . esc_html($st['status']) . ' · Author: ' . esc_html($st['author']) . ' · Modified: ' . esc_html($st['modified']) . ' · ' . count($st['tabs']) . ' tab(s)</p>';
                    if ($st['settings_flags']) { echo '<h4>Flagged settings</h4>'; self::fields_table($st['settings_flags']); }
                    foreach ($st['tabs'] as $t) {
                        $th = false; foreach ($t['fields'] as $f) if ($f['flags']) $th = true;
                        if ($only_flagged && !$th) continue;
                        echo '<h4>Tab ' . esc_html((string) $t['index']) . '</h4>';
                        self::fields_table($t['fields']);
                    }
                }
                if (!$shown) echo '<p><em>' . ($only_flagged ? 'No flagged shortcode tabs.' : 'None.') . '</em></p>';
                ?>

                <h2>5. Plugin options</h2>
                <?php
                if ($r['options']) {
                    echo '<table class="widefat striped tra-fields"><thead><tr><th style="width:280px">Option</th><th>Value (escaped)</th><th style="width:240px">Flags</th></tr></thead><tbody>';
                    foreach ($r['options'] as $o) {
                        if ($only_flagged && !$o['flags']) continue;
                        echo '<tr class="' . ($o['flags'] ? 'tra-bad' : '') . '"><td><code>' . esc_html($o['name']) . '</code></td><td>' . self::value_cell($o['value']) . '</td><td>' . self::badges($o['flags']) . '</td></tr>';
                    }
                    echo '</tbody></table>';
                } else {
                    echo '<p><em>None.</em></p>';
                }
                ?>

                <h2>6. Users who can edit products or tabs</h2>
                <p class="tra-muted">Administrators, shop managers and editors. Use this together with the "last edited by" and "author" values above.</p>
                <table class="widefat striped"><thead><tr><th>Login</th><th>Roles</th><th>Registered</th><th>unfiltered_html</th><th>edit_products</th></tr></thead><tbody>
                <?php foreach ($r['users'] as $u) : ?>
                    <tr><td><?php echo esc_html($u['login']); ?></td><td><?php echo esc_html($u['roles']); ?></td><td><?php echo esc_html($u['registered']); ?></td><td><?php echo $u['unfiltered_html'] ? 'yes' : 'no'; ?></td><td><?php echo $u['edit_products'] ? 'yes' : 'no'; ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            </div>
            <p class="tra-muted" style="margin-top:24px">Generated <?php echo esc_html($r['generated']); ?>. Deactivate and delete this plugin when you're done.</p>
        </div>
        <?php
    }

    public static function export() {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.'), 403);
        }
        check_admin_referer('tr_audit_export');
        $json = wp_json_encode(self::collect(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="tabs-responsive-audit-' . gmdate('Ymd-His') . '.json"');
        header('X-Content-Type-Options: nosniff');
        echo $json; // JSON download (attachment + nosniff), not rendered as HTML.
        exit;
    }
}

TR_Audit::init();
