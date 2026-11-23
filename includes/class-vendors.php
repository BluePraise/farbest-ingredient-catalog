<?php
/**
 * Vendors: shared data + rendering, and the [fpc_vendors] shortcode.
 *
 * Vendors are `fpc_vendor` taxonomy terms carrying ACF fields:
 * vendor_logo (image array), vendor_text (caption), vendor_url (website).
 * Both the single-ingredient template and the banner shortcode read vendor
 * data through get_term_data(), so an edit to a vendor updates every place.
 */

if (! defined('ABSPATH')) {
    exit;
}

class FPC_Vendors {

    const TAXONOMY = 'fpc_vendor';

    public static function init() {
        add_shortcode('fpc_vendors', array(__CLASS__, 'shortcode'));
    }

    /**
     * Normalised data for one vendor term.
     *
     * @param WP_Term $term Vendor term.
     * @return array{name:string,slug:string,logo:array,text:string,url:string}
     */
    public static function get_term_data($term) {
        $ref  = self::TAXONOMY . '_' . $term->term_id;
        $has  = function_exists('get_field');
        $logo = $has ? get_field('vendor_logo', $ref) : null;
        $text = $has ? get_field('vendor_text', $ref) : '';
        $url  = $has ? get_field('vendor_url', $ref) : '';

        return array(
            'name' => $term->name,
            'slug' => $term->slug,
            'logo' => is_array($logo) ? $logo : array(),
            'text' => is_string($text) ? $text : '',
            'url'  => is_string($url) ? esc_url_raw($url, array('http', 'https')) : '',
        );
    }

    /**
     * Vendors to show, in display order.
     *
     * With $slugs, the order given is kept and unknown slugs are skipped.
     * Without, all vendors, alphabetical. Empty vendors (no ingredients) included.
     *
     * @param string[] $slugs Vendor slugs, or empty for all.
     * @return array[] List of get_term_data() arrays.
     */
    public static function get_vendors(array $slugs = array()) {
        $args = array(
            'taxonomy'   => self::TAXONOMY,
            'hide_empty' => false,
            'orderby'    => 'name',
            'order'      => 'ASC',
        );
        if ($slugs) {
            $args['slug'] = $slugs;
        }

        $terms = get_terms($args);
        if (is_wp_error($terms) || empty($terms)) {
            return array();
        }

        if ($slugs) {
            $position = array_flip($slugs);
            usort($terms, function ($a, $b) use ($position) {
                return $position[$a->slug] <=> $position[$b->slug];
            });
        }

        return array_map(array(__CLASS__, 'get_term_data'), $terms);
    }

    /**
     * [fpc_vendors vendors="slug-a,slug-b" layout="strip|grid" show="logo,name,caption"
     *              link="yes|no" grayscale="yes|no" heading=""]
     */
    public static function shortcode($atts) {
        $atts = shortcode_atts(array(
            'vendors'   => '',
            'layout'    => 'strip',
            'show'      => 'logo',
            'link'      => 'yes',
            'grayscale' => 'yes',
            'heading'   => '',
        ), $atts, 'fpc_vendors');

        $slugs  = array_values(array_filter(array_map('sanitize_title', explode(',', $atts['vendors']))));
        $layout = in_array($atts['layout'], array('strip', 'grid'), true) ? $atts['layout'] : 'strip';
        $show   = array_intersect(array_map('trim', explode(',', strtolower($atts['show']))), array('logo', 'name', 'caption'));
        $show   = $show ? $show : array('logo');
        $link   = self::is_yes($atts['link'], true);
        $gray   = self::is_yes($atts['grayscale'], true);

        $vendors = self::get_vendors($slugs);
        if (! $vendors) {
            return '';
        }

        self::enqueue_styles();

        $classes = 'fpc-vendors fpc-vendors--' . $layout . ($gray ? ' fpc-vendors--gray' : '');
        $out     = '<div class="' . esc_attr($classes) . '">';
        if ('' !== trim($atts['heading'])) {
            $out .= '<h2 class="fpc-vendors__heading">' . esc_html($atts['heading']) . '</h2>';
        }
        $out .= '<ul class="fpc-vendors__list">';
        foreach ($vendors as $vendor) {
            $out .= '<li class="fpc-vendors__item">' . self::render_item($vendor, $show, $link) . '</li>';
        }
        $out .= '</ul></div>';

        return $out;
    }

    private static function render_item(array $vendor, array $show, $link) {
        $inner = '';
        $logo  = $vendor['logo'];

        if (in_array('logo', $show, true) && ! empty($logo['url'])) {
            $alt    = ! empty($logo['alt']) ? $logo['alt'] : $vendor['name'];
            $inner .= '<img class="fpc-vendors__logo" src="' . esc_url($logo['url']) . '" alt="' . esc_attr($alt) . '" loading="lazy">';
        }
        // Name is shown on request, and as the fallback when no logo is available.
        $logo_shown = '' !== $inner;
        if (in_array('name', $show, true) || ! $logo_shown) {
            $inner .= '<span class="fpc-vendors__name">' . esc_html($vendor['name']) . '</span>';
        }
        if (in_array('caption', $show, true) && '' !== $vendor['text']) {
            $inner .= '<span class="fpc-vendors__caption">' . esc_html($vendor['text']) . '</span>';
        }

        if ($link && '' !== $vendor['url']) {
            return '<a class="fpc-vendors__link" href="' . esc_url($vendor['url']) . '" target="_blank" rel="noopener noreferrer">'
                . $inner
                . '<span class="screen-reader-text"> ' . esc_html(sprintf(
                    /* translators: %s: vendor name */
                    __('%s (opens in a new tab)', 'farbest-catalog'),
                    $vendor['name']
                )) . '</span></a>';
        }

        return '<div class="fpc-vendors__link">' . $inner . '</div>';
    }

    private static function is_yes($value, $default) {
        $value = strtolower(trim((string) $value));
        if (in_array($value, array('yes', 'true', '1'), true)) {
            return true;
        }
        if (in_array($value, array('no', 'false', '0'), true)) {
            return false;
        }
        return $default;
    }

    private static function enqueue_styles() {
        $path = FPC_PLUGIN_DIR . 'assets/css/vendors.css';
        if (file_exists($path)) {
            wp_enqueue_style('farbest-vendors', FPC_PLUGIN_URL . 'assets/css/vendors.css', array(), (string) filemtime($path));
        }
    }
}
