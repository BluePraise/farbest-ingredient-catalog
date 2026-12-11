<?php
/**
 * One-time migration: "vendor" -> "supplier" (plugin 1.14.0).
 *
 * Renames, in the database: the taxonomy on existing terms, the term and post
 * meta keys (plus the ACF field-key references stored beside them), the synced
 * ACF field-group/field posts, and [fpc_vendors vendors="..."] shortcodes in
 * post content. Idempotent: safe to run again, and it records completion in an
 * option so normal requests pay one option lookup.
 *
 * Run it explicitly with:  wp eval 'FPC_Supplier_Migration::run();'
 */

if (! defined('ABSPATH')) {
    exit;
}

class FPC_Supplier_Migration {

    const OPTION = 'fpc_supplier_rename_done';
    const LOCK   = 'fpc_supplier_rename_lock';

    public static function init() {
        add_action('init', array(__CLASS__, 'maybe_run'), 0);
    }

    public static function maybe_run() {
        if (get_option(self::OPTION)) {
            return;
        }
        self::run();
    }

    /**
     * @return array<string,int> Rows changed per step, for logging / WP-CLI.
     */
    public static function run() {
        global $wpdb;

        // Another request is already migrating: don't race it.
        if (get_transient(self::LOCK)) {
            return array();
        }
        set_transient(self::LOCK, 1, 5 * MINUTE_IN_SECONDS);

        $done = array();

        // 1. Taxonomy on existing terms.
        $done['term_taxonomy'] = (int) $wpdb->query(
            "UPDATE {$wpdb->term_taxonomy} SET taxonomy = 'fpc_supplier' WHERE taxonomy = 'fpc_vendor'"
        );

        // 2. Term meta: keys, and the field-key references ACF stores in the "_" rows.
        $done['termmeta'] = self::rename_meta($wpdb->termmeta, array('vendor_logo', 'vendor_text', 'vendor_url'), 'vendor_', 'supplier_');

        // 3. Post meta on ingredients.
        $done['postmeta'] = self::rename_meta($wpdb->postmeta, array('product_vendors'), 'vendors', 'suppliers');

        // 4. Synced ACF field groups / fields (settings are serialized: rewrite via unserialize).
        $done['acf_posts'] = self::rename_acf_posts();

        // 5. Shortcodes in content.
        $done['shortcodes'] = self::rename_shortcodes();

        wp_cache_flush();
        update_option(self::OPTION, FPC_VERSION, false);
        delete_transient(self::LOCK);

        return $done;
    }

    /**
     * Rename meta keys and the "field_*" reference values on their "_"-prefixed rows.
     * Skips a key if its new name already exists on the same object (re-run safe).
     */
    private static function rename_meta($table, array $keys, $from, $to) {
        global $wpdb;
        $id_col = ($table === $wpdb->termmeta) ? 'term_id' : 'post_id';
        $count  = 0;

        foreach ($keys as $old) {
            $new = str_replace($from, $to, $old);
            foreach (array($old, '_' . $old) as $old_key) {
                $new_key = str_replace($from, $to, $old_key);
                $count  += (int) $wpdb->query($wpdb->prepare(
                    "UPDATE {$table} m SET m.meta_key = %s
                     WHERE m.meta_key = %s
                       AND NOT EXISTS (SELECT 1 FROM (SELECT {$id_col} FROM {$table} WHERE meta_key = %s) x WHERE x.{$id_col} = m.{$id_col})",
                    $new_key,
                    $old_key,
                    $new_key
                ));
            }
            // "_supplier_logo" rows hold the ACF field key as their value.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET meta_value = %s WHERE meta_key = %s AND meta_value = %s",
                'field_' . $new,
                '_' . $new,
                'field_' . $old
            ));
        }

        return $count;
    }

    private static function rename_acf_posts() {
        global $wpdb;
        $count = 0;

        $rows = $wpdb->get_results(
            "SELECT ID, post_name, post_title, post_excerpt, post_content, post_parent FROM {$wpdb->posts}
             WHERE post_type IN ('acf-field-group', 'acf-field')
               AND (post_name LIKE '%vendor%' OR post_excerpt LIKE '%vendor%' OR post_title LIKE '%endor%' OR post_content LIKE '%vendor%')"
        );

        foreach ($rows as $row) {
            $content = maybe_unserialize($row->post_content);
            $content = self::replace_deep($content);

            $count += (int) $wpdb->update(
                $wpdb->posts,
                array(
                    'post_name'    => self::swap($row->post_name),
                    'post_title'   => self::swap($row->post_title),
                    'post_excerpt' => self::swap($row->post_excerpt),
                    'post_content' => maybe_serialize($content),
                ),
                array('ID' => $row->ID)
            );
            clean_post_cache((int) $row->ID);
        }

        return $count;
    }

    private static function rename_shortcodes() {
        global $wpdb;
        $count = 0;

        $rows = $wpdb->get_results(
            "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_content LIKE '%[fpc_vendors%'"
        );

        foreach ($rows as $row) {
            $new = preg_replace_callback(
                '/\[fpc_vendors\b[^\]]*\]/',
                function ($m) {
                    return str_replace(array('[fpc_vendors', ' vendors='), array('[fpc_suppliers', ' suppliers='), $m[0]);
                },
                $row->post_content
            );
            if ($new !== $row->post_content) {
                $count += (int) $wpdb->update($wpdb->posts, array('post_content' => $new), array('ID' => $row->ID));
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
}
