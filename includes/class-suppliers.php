<?php
/**
 * Suppliers: shared data + rendering, and the [fpc_suppliers] shortcode.
 *
 * Suppliers are `fpc_supplier` taxonomy terms carrying ACF fields:
 * supplier_logo (image array), supplier_text (tagline), supplier_url (website);
 * the description is the term's built-in Description (Suppliers admin screen).
 * Both the single-ingredient template and the banner shortcode read supplier
 * data through get_term_data(), so an edit to a supplier updates every place.
 */

if (! defined('ABSPATH')) {
    exit;
}

class FPC_Suppliers {

    const TAXONOMY = 'fpc_supplier';

    public static function init() {
        add_shortcode('fpc_suppliers', array(__CLASS__, 'shortcode'));
    }

    /**
     * Normalised data for one supplier term.
     *
     * @param WP_Term $term Supplier term.
     * @return array{name:string,slug:string,logo:array,tagline:string,description:string,url:string}
     */
    public static function get_term_data($term) {
        $ref  = self::TAXONOMY . '_' . $term->term_id;
        $has  = function_exists('get_field');
        $logo = $has ? get_field('supplier_logo', $ref) : null;
        $tagline = $has ? get_field('supplier_text', $ref) : '';
        $url  = $has ? get_field('supplier_url', $ref) : '';

        return array(
            'name' => $term->name,
            'slug' => $term->slug,
            'logo' => is_array($logo) ? $logo : array(),
            'tagline' => is_string($tagline) ? $tagline : '',
            'description' => (string) $term->description,
            'url'  => is_string($url) ? esc_url_raw($url, array('http', 'https')) : '',
        );
    }

    /**
     * Suppliers to show, in display order.
     *
     * With $slugs, the order given is kept and unknown slugs are skipped.
     * Without, all suppliers, alphabetical. Empty suppliers (no ingredients) included.
     *
     * @param string[] $slugs Supplier slugs, or empty for all.
     * @return array[] List of get_term_data() arrays.
     */
    public static function get_suppliers(array $slugs = array()) {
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
     * [fpc_suppliers suppliers="slug-a,slug-b" layout="strip|grid|cards" show="logo,name,tagline,description"
     *              link="yes|no" grayscale="yes|no" heading=""]
     */
    public static function shortcode($atts) {
        $atts = shortcode_atts(array(
            'suppliers' => '',
            'layout'    => 'strip',
            'show'      => 'logo',
            'link'      => 'yes',
            'grayscale' => '',
            'heading'   => '',
        ), $atts, 'fpc_suppliers');

        $slugs  = array_values(array_filter(array_map('sanitize_title', explode(',', $atts['suppliers']))));
        $layout = in_array($atts['layout'], array('strip', 'grid', 'cards'), true) ? $atts['layout'] : 'strip';
        $show   = array_intersect(array_map('trim', explode(',', strtolower($atts['show']))), array('logo', 'name', 'tagline', 'description'));
        $show   = $show ? $show : array('logo');
        $link   = self::is_yes($atts['link'], true);
        // Cards show full-colour logos by default; strip and grid use grayscale-until-hover.
        $gray   = self::is_yes($atts['grayscale'], 'cards' !== $layout);

        $suppliers = self::get_suppliers($slugs);
        if (! $suppliers) {
            return '';
        }

        self::enqueue_styles();

        $classes = 'fpc-suppliers fpc-suppliers--' . $layout . ($gray ? ' fpc-suppliers--gray' : '');
        $out     = '<div class="' . esc_attr($classes) . '">';
        if ('' !== trim($atts['heading'])) {
            $out .= '<h2 class="fpc-suppliers__heading">' . esc_html($atts['heading']) . '</h2>';
        }
        $out .= '<ul class="fpc-suppliers__list">';
        foreach ($suppliers as $supplier) {
            $out .= '<li class="fpc-suppliers__item">'
                . ('cards' === $layout ? self::render_card($supplier, $show, $link) : self::render_item($supplier, $show, $link))
                . '</li>';
        }
        $out .= '</ul></div>';

        return $out;
    }

    private static function render_item(array $supplier, array $show, $link) {
        $inner = '';
        $logo  = $supplier['logo'];

        if (in_array('logo', $show, true) && ! empty($logo['url'])) {
            $alt    = ! empty($logo['alt']) ? $logo['alt'] : $supplier['name'];
            $inner .= '<img class="fpc-suppliers__logo" src="' . esc_url($logo['url']) . '" alt="' . esc_attr($alt) . '" loading="lazy">';
        }
        // Name is shown on request, and as the fallback when no logo is available.
        $logo_shown = '' !== $inner;
        if (in_array('name', $show, true) || ! $logo_shown) {
            $inner .= '<span class="fpc-suppliers__name">' . esc_html($supplier['name']) . '</span>';
        }
        if (in_array('tagline', $show, true) && '' !== $supplier['tagline']) {
            $inner .= '<span class="fpc-suppliers__tagline">' . esc_html($supplier['tagline']) . '</span>';
        }

        // Outside the link on purpose: a long description shouldn't be one big click target.
        $description = '';
        if (in_array('description', $show, true) && '' !== trim($supplier['description'])) {
            $description = '<div class="fpc-suppliers__description">' . wp_kses_post(wpautop($supplier['description'])) . '</div>';
        }

        if ($link && '' !== $supplier['url']) {
            return '<a class="fpc-suppliers__link" href="' . esc_url($supplier['url']) . '" target="_blank" rel="noopener noreferrer">'
                . $inner
                . '<span class="screen-reader-text"> ' . esc_html(sprintf(
                    /* translators: %s: supplier name */
                    __('%s (opens in a new tab)', 'farbest-catalog'),
                    $supplier['name']
                )) . '</span></a>' . $description;
        }

        return '<div class="fpc-suppliers__link">' . $inner . '</div>' . $description;
    }

    /**
     * "cards" layout: logo on top, then a dark card holding the tagline,
     * description and, pinned to the bottom, the supplier's domain as a link.
     */
    private static function render_card(array $supplier, array $show, $link) {
        $url      = $link ? $supplier['url'] : '';
        $new_tab  = ' target="_blank" rel="noopener noreferrer"';
        $logo     = $supplier['logo'];
        $top      = '';

        if (in_array('logo', $show, true) && ! empty($logo['url'])) {
            $alt  = ! empty($logo['alt']) ? $logo['alt'] : $supplier['name'];
            $top .= '<img class="fpc-suppliers__logo" src="' . esc_url($logo['url']) . '" alt="' . esc_attr($alt) . '" loading="lazy">';
        }
        if (in_array('name', $show, true) || '' === $top) {
            $top .= '<span class="fpc-suppliers__name">' . esc_html($supplier['name']) . '</span>';
        }
        // The logo links to the supplier too. Its accessible name is the image alt / supplier name,
        // so the visible domain link below carries the "new tab" hint on its own.
        $top = '' !== $url
            ? '<a class="fpc-suppliers__link" href="' . esc_url($url) . '"' . $new_tab . '>' . $top . '</a>'
            : '<div class="fpc-suppliers__link">' . $top . '</div>';

        $body = '';
        if (in_array('tagline', $show, true) && '' !== $supplier['tagline']) {
            $body .= '<p class="fpc-suppliers__tagline">' . esc_html($supplier['tagline']) . '</p>';
        }
        if (in_array('description', $show, true) && '' !== trim($supplier['description'])) {
            $body .= '<div class="fpc-suppliers__description">' . wp_kses_post(wpautop($supplier['description'])) . '</div>';
        }
        if ('' !== $url) {
            $host  = preg_replace('/^www\./i', '', (string) wp_parse_url($url, PHP_URL_HOST));
            $body .= '<a class="fpc-suppliers__url" href="' . esc_url($url) . '"' . $new_tab . '>'
                . esc_html($host)
                . '<span class="screen-reader-text"> ' . esc_html(sprintf(
                    /* translators: %s: supplier name */
                    __('%s website (opens in a new tab)', 'farbest-catalog'),
                    $supplier['name']
                )) . '</span></a>';
        }

        return $top . ('' !== $body ? '<div class="fpc-suppliers__card">' . $body . '</div>' : '');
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
        $path = FPC_PLUGIN_DIR . 'assets/css/suppliers.css';
        if (file_exists($path)) {
            wp_enqueue_style('farbest-suppliers', FPC_PLUGIN_URL . 'assets/css/suppliers.css', array(), (string) filemtime($path));
        }
    }
}
