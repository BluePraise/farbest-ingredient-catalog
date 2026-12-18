<?php
/**
 * One-time migration: "vendor" -> "supplier" (plugin 1.14.0, fixed in 1.14.1).
 *
 * Renames, in the database: the taxonomy on existing terms, the term and post
 * meta keys (plus the ACF field-key references stored beside them), the synced
 * ACF field-group/field posts, and [fpc_vendors vendors="..."] shortcodes in
 * post content.
 *
 * - Idempotent: safe to run again.
 * - The "done" flag is only set when every step ran without a database error.
 * - Runs automatically on the first request after an upgrade, and can be run
 *   (or inspected) from Tools -> Supplier migration, no SSH needed.
 * - WP-CLI:  wp eval 'print_r(FPC_Supplier_Migration::run());'
 */

if (! defined('ABSPATH')) {
    exit;
}

class FPC_Supplier_Migration {

    const OPTION = 'fpc_supplier_rename_done';
    const RESULT = 'fpc_supplier_rename_result';
    const LOCK   = 'fpc_supplier_rename_lock';
    const PAGE   = 'fpc-supplier-migration';

    /** Must be called while the plugin loads: the `init` hook below is priority 0. */
    public static function init() {
        add_action('init', array(__CLASS__, 'maybe_run'), 0);
        add_action('admin_menu', array(__CLASS__, 'add_page'));
        add_action('admin_notices', array(__CLASS__, 'maybe_notice'));
    }

    public static function maybe_run() {
        if (get_option(self::OPTION)) {
            return;
        }
        self::run();
    }

    /**
     * @return array{steps:array<string,int>,errors:string[]}
     */
    public static function run() {
        // Another request is already migrating: don't race it.
        if (get_transient(self::LOCK)) {
            return array('steps' => array(), 'errors' => array('Another migration run is in progress.'));
        }
        set_transient(self::LOCK, 1, 5 * MINUTE_IN_SECONDS);

        $errors = array();
        $steps  = array();

        try {
            // 1. Taxonomy on existing terms.
            $steps['term_taxonomy'] = self::query(
                "UPDATE {$GLOBALS['wpdb']->term_taxonomy} SET taxonomy = 'fpc_supplier' WHERE taxonomy = 'fpc_vendor'",
                $errors
            );

            // 2. Term meta: keys, and the field-key references ACF stores in the "_" rows.
            $steps['termmeta'] = self::rename_meta($GLOBALS['wpdb']->termmeta, array('vendor_logo', 'vendor_text', 'vendor_url'), 'vendor_', 'supplier_', $errors);

            // 3. Post meta on ingredients.
            $steps['postmeta'] = self::rename_meta($GLOBALS['wpdb']->postmeta, array('product_vendors'), 'vendors', 'suppliers', $errors);

            // 4. Synced ACF field groups / fields.
            $steps['acf_posts'] = self::rename_acf_posts($errors);

            // 5. Shortcodes in content.
            $steps['shortcodes'] = self::rename_shortcodes($errors);

            wp_cache_flush();
        } finally {
            delete_transient(self::LOCK);
        }

        $result = array('steps' => $steps, 'errors' => $errors, 'time' => time());
        update_option(self::RESULT, $result, false);

        if ($errors) {
            error_log('[farbest-catalog] supplier migration finished with errors: ' . implode(' | ', $errors));
        } else {
            update_option(self::OPTION, FPC_VERSION, false);
        }

        return $result;
    }

    /** Run a write query; record (not hide) a failure. Returns rows affected. */
    private static function query($sql, array &$errors) {
        global $wpdb;
        $wpdb->last_error = '';
        $result = $wpdb->query($sql);
        if (false === $result || '' !== $wpdb->last_error) {
            $errors[] = 'SQL failed: ' . $wpdb->last_error . ' -- ' . substr($sql, 0, 120);
            return 0;
        }
        return (int) $result;
    }

    /**
     * Rename meta keys and the "field_*" reference values on their "_"-prefixed rows.
     * Skips a key if its new name already exists on the same object (re-run safe).
     */
    private static function rename_meta($table, array $keys, $from, $to, array &$errors) {
        global $wpdb;
        $id_col = ($table === $wpdb->termmeta) ? 'term_id' : 'post_id';
        $count  = 0;

        foreach ($keys as $old) {
            $new = str_replace($from, $to, $old);
            foreach (array($old, '_' . $old) as $old_key) {
                $new_key = str_replace($from, $to, $old_key);
                $count  += self::query($wpdb->prepare(
                    "UPDATE {$table} m SET m.meta_key = %s
                     WHERE m.meta_key = %s
                       AND NOT EXISTS (SELECT 1 FROM (SELECT {$id_col} FROM {$table} WHERE meta_key = %s) x WHERE x.{$id_col} = m.{$id_col})",
                    $new_key,
                    $old_key,
                    $new_key
                ), $errors);
            }
            // "_supplier_logo" rows hold the ACF field key as their value.
            self::query($wpdb->prepare(
                "UPDATE {$table} SET meta_value = %s WHERE meta_key = %s AND meta_value = %s",
                'field_' . $new,
                '_' . $new,
                'field_' . $old
            ), $errors);
        }

        return $count;
    }

    /**
     * Synced ACF posts. If the new-named post already exists (the admin clicked
     * "Sync available" before this ran) the old vendor post is removed instead of
     * renamed, so ACF never sees two groups/fields with the same key.
     */
    private static function rename_acf_posts(array &$errors) {
        global $wpdb;
        $count = 0;

        $rows = $wpdb->get_results(
            "SELECT ID, post_type, post_name, post_title, post_excerpt, post_content FROM {$wpdb->posts}
             WHERE post_type IN ('acf-field-group', 'acf-field')
               AND (post_name LIKE '%vendor%' OR post_excerpt LIKE '%vendor%' OR post_title LIKE '%endor%' OR post_content LIKE '%vendor%')"
        );

        foreach ((array) $rows as $row) {
            $new_name = self::swap($row->post_name);

            if ($new_name !== $row->post_name) {
                $twin = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s AND ID <> %d LIMIT 1",
                    $row->post_type,
                    $new_name,
                    $row->ID
                ));
                if ($twin) {
                    if ('acf-field-group' === $row->post_type) {
                        // Keep any child field that has no twin of its own: hand it to the surviving group.
                        $count += self::query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_parent = %d WHERE post_parent = %d", $twin, $row->ID), $errors);
                    }
                    wp_delete_post((int) $row->ID, true);
                    $count++;
                    continue;
                }
            }

            $content = self::replace_deep(maybe_unserialize($row->post_content));
            $updated = $wpdb->update(
                $wpdb->posts,
                array(
                    'post_name'    => $new_name,
                    'post_title'   => self::swap($row->post_title),
                    'post_excerpt' => self::swap($row->post_excerpt),
                    'post_content' => maybe_serialize($content),
                ),
                array('ID' => $row->ID)
            );
            if (false === $updated) {
                $errors[] = 'Could not update ACF post ' . (int) $row->ID . ': ' . $wpdb->last_error;
            } else {
                $count += (int) $updated;
            }
            clean_post_cache((int) $row->ID);
        }

        return $count;
    }

    private static function rename_shortcodes(array &$errors) {
        global $wpdb;
        $count = 0;

        $rows = $wpdb->get_results(
            "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_content LIKE '%[fpc_vendors%'"
        );

        foreach ((array) $rows as $row) {
            $new = preg_replace_callback(
                '/\[fpc_vendors\b[^\]]*\]/',
                function ($m) {
                    return str_replace(array('[fpc_vendors', ' vendors='), array('[fpc_suppliers', ' suppliers='), $m[0]);
                },
                $row->post_content
            );
            if ($new !== $row->post_content) {
                $updated = $wpdb->update($wpdb->posts, array('post_content' => $new), array('ID' => $row->ID));
                if (false === $updated) {
                    $errors[] = 'Could not update post ' . (int) $row->ID . ': ' . $wpdb->last_error;
                } else {
                    $count += (int) $updated;
                }
                clean_post_cache((int) $row->ID);
            }
        }

        return $count;
    }

    private static function replace_deep($value) {
        if (is_array($value)) {
            return array_map(array(__CLASS__, 'replace_deep'), $value);
        }
        return is_string($value) ? self::swap($value) : $value;
    }

    private static function swap($text) {
        return str_replace(
            array('Vendors', 'Vendor', 'vendors', 'vendor'),
            array('Suppliers', 'Supplier', 'suppliers', 'supplier'),
            (string) $text
        );
    }

    // ── Admin: status + manual run (no SSH needed) ──────────────────────────

    /** Rows still using the old names: the real measure of "is it migrated". */
    private static function legacy_counts() {
        global $wpdb;
        return array(
            'Supplier terms still on the old taxonomy' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'fpc_vendor'"),
            'Supplier fields still on old term meta'   => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE meta_key LIKE '%vendor%'"),
            'Ingredient links still on old meta'       => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ('product_vendors', '_product_vendors')"),
        );
    }

    public static function add_page() {
        add_management_page(
            __('Supplier migration', 'farbest-catalog'),
            __('Supplier migration', 'farbest-catalog'),
            'manage_options',
            self::PAGE,
            array(__CLASS__, 'render_page')
        );
    }

    public static function maybe_notice() {
        if (! current_user_can('manage_options') || get_option(self::OPTION)) {
            return;
        }
        if (array_sum(self::legacy_counts()) === 0) {
            return;
        }
        printf(
            '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
            esc_html__('Farbest Catalog: supplier data still uses the old "vendor" names, so suppliers will look empty.', 'farbest-catalog'),
            esc_url(admin_url('tools.php?page=' . self::PAGE)),
            esc_html__('Run the supplier migration', 'farbest-catalog')
        );
    }

    public static function render_page() {
        if (! current_user_can('manage_options')) {
            return;
        }

        $result = null;
        if (isset($_POST['fpc_run_supplier_migration'])) {
            check_admin_referer('fpc_run_supplier_migration');
            $result = self::run();
        }

        $legacy = self::legacy_counts();
        $stored = get_option(self::RESULT);
        $show   = $result ? $result : (is_array($stored) ? $stored : null);

        echo '<div class="wrap"><h1>' . esc_html__('Supplier migration', 'farbest-catalog') . '</h1>';
        echo '<p>' . esc_html__('Renames the old "vendor" data to "supplier". Safe to run more than once. Take a database backup first.', 'farbest-catalog') . '</p>';

        echo '<table class="widefat striped" style="max-width:560px"><tbody>';
        foreach ($legacy as $label => $n) {
            printf('<tr><td>%s</td><td><strong>%d</strong></td></tr>', esc_html($label), $n);
        }
        printf(
            '<tr><td>%s</td><td><strong>%s</strong></td></tr>',
            esc_html__('Marked complete', 'farbest-catalog'),
            get_option(self::OPTION) ? esc_html__('Yes', 'farbest-catalog') : esc_html__('No', 'farbest-catalog')
        );
        echo '</tbody></table>';

        if ($show) {
            echo '<h2>' . esc_html($result ? __('Result of this run', 'farbest-catalog') : __('Last run', 'farbest-catalog')) . '</h2><ul>';
            foreach ((array) $show['steps'] as $step => $n) {
                printf('<li>%s: %d</li>', esc_html($step), (int) $n);
            }
            echo '</ul>';
            foreach ((array) $show['errors'] as $err) {
                printf('<div class="notice notice-error inline"><p>%s</p></div>', esc_html($err));
            }
        }

        echo '<form method="post" style="margin-top:1em">';
        wp_nonce_field('fpc_run_supplier_migration');
        submit_button(__('Run migration now', 'farbest-catalog'), 'primary', 'fpc_run_supplier_migration', false);
        echo '</form></div>';
    }
}
