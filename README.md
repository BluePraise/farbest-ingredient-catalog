# Farbest Product Catalog

Custom WordPress plugin replacing WooCommerce with a streamlined ingredient catalog solution featuring advanced filtering, child-category refinement, search, and automated email routing.

## Overview

- **Client**: Farbest (via BeckerGuerry)
- **Version**: 1.17.1
- **WordPress**: 6.0+
- **PHP**: 7.4+
- **Dependencies**: Advanced Custom Fields Pro

## Features

- Custom Post Type for ingredients with comprehensive ACF field groups
- Taxonomy system for ingredient categories, claims, certifications, and applications
- React-powered filtering and search interface
- Child-category filter box: when a parent category with children of its own is active (category archive or picked on the landing page), a checkbox box appears below the active filters, letting visitors narrow to one or several of that parent's child categories
- Automated email routing based on sales representative codes
- Contact form with product sheet and quote requests
- REST API endpoints for frontend integration
- Canonical ingredient archive at `/ingredients/` with plugin-owned hero/layout
- Template override system for theme customization
- WP-CLI migration tool for WooCommerce products

## Installation

1. Upload the plugin to `/wp-content/plugins/farbest-product-catalog/`
2. Install Advanced Custom Fields Pro if not already installed
3. Activate the plugin through WordPress admin
4. Configure email routing in Ingredients → Main Settings (rep code mapping, CC list)
5. Run `npm install` and `npm run build` to compile React assets

## Development

### Build Assets

```bash
# Install dependencies
npm install

# Development mode (watch)
npm start

# Production build
npm run build

# Production build + versioned deploy zip
npm run deploy
```

### File Structure

```
farbest-product-catalog/
├── farbest-product-catalog.php    # Main plugin file
├── acf-json/                      # ACF Local JSON field groups (source of truth)
├── includes/                      # PHP classes
│   ├── class-post-types.php
│   ├── class-taxonomies.php
│   ├── class-acf-fields.php
│   ├── class-icons.php
│   ├── class-contact-form.php
│   ├── class-email-routing.php
│   ├── class-template-loader.php
│   └── class-migration.php        # WP-CLI only
├── templates/                     # Template files
│   ├── single-ingredient.php
│   ├── archive-ingredient.php
│   └── contact-form.php
├── assets/
│   ├── src/                       # React source
│   │   ├── index.js
│   │   ├── utils.js
│   │   └── components/            # ProductGrid, ProductFilter, ProductSearch
│   ├── build/                     # Compiled React bundle (npm run build)
│   ├── css/                       # Front-end styles (catalog.css, archive.css) + admin
│   └── js/                         # Admin + tab-switching JS (no build step)
└── package.json
```

## Usage

### Ingredients

Add ingredients through WordPress admin under **Ingredients → Add New**. Each entry includes:

- Basic information (title, description, featured image)
- Product details (applications, packaging, product sheet PDF)
- Benefit columns (ACF repeater — the canonical benefits source)
- Sales representative routing codes

### Embedding the Grid

The React grid powers the `/ingredients/` archive and category pages automatically. It can also be placed on any page with the shortcode:

```php
[fpc_ingredients category="dairy-protein" search="no"]
```

- `category` — an `fpc_category` slug to pre-scope the grid (optional; empty shows all)
- `search` — `"yes"`/`"no"` to force the search box. Default: hidden when a category is set, shown otherwise

Only one grid per page is supported. Category content zones let editors compose additional content (FAQ accordions, callouts, any Kadence blocks) via Pages linked on the category term.

### Child-Category Filtering

When a parent category with child categories of its own is active — on a parent category archive (`/ingredients/plant-protein/`) or after picking a parent in the Ingredients dropdown on the landing page — a checkbox box appears below the active filter pills:

- **Unchecked** — results show the whole parent category
- **One child checked** — results narrow to that child
- **Several children checked** — results show the union ("any of them")
- Sibling children stay selectable while another is checked
- Unchecking the last checked child keeps the parent active — same page, full parent results
- "Clear category" removes the parent (and its picked children); on category archives it returns to the main ingredients page so the hero stays in sync

Backend behavior: a parent plus one or more of its own direct children is folded into a single `IN` (union) clause; unrelated category picks still AND together.

### Contact Form

Insert contact form using shortcode:

```php
[fpc_contact_form product_id="123"]
```

Or use in templates:

```php
<?php echo do_shortcode('[fpc_contact_form product_id="' . get_the_ID() . '"]'); ?>
```

### Email Routing

Configure representative email routing in **Ingredients → Main Settings**:

```
101|john@farbest.com
102|jane@farbest.com
```

### Migration

Migrate WooCommerce products using WP-CLI:

```bash
# Dry run (no changes)
wp farbest migrate --dry-run

# Migrate all products
wp farbest migrate

# Migrate limited number
wp farbest migrate --limit=50
```

## Template Customization

Override templates by copying them to your theme:

```
your-theme/
├── farbest-catalog/
│   ├── single-ingredient.php
│   ├── archive-ingredient.php
│   └── contact-form.php
```

## REST API Endpoints

### Get Ingredients

```
GET /wp-json/farbest/v1/ingredients
```

Parameters:
- `categories` - Filter by ingredient category slug(s); a parent plus one or more of its own children unions the children ("any of them"), unrelated picks AND together
- `claims` - Filter by claim slug(s)
- `certifications` - Filter by certification slug(s)
- `applications` - Filter by application slug(s)
- `search` - Search term
- `orderby` - Sort field (`name` or `date`)
- `order` - Sort direction (`ASC` or `DESC`)
- `page` - Page number
- `per_page` - Results per page (default: 12)

The response includes per-facet counts (`facets`) that drive the filter dropdowns and the child-category box; counts are disjunctive per facet (context-scoped, own selection excluded — except categories).

### Get Single Ingredient

```
GET /wp-json/farbest/v1/ingredients/{id}
```

### Get Filter Options

```
GET /wp-json/farbest/v1/filter-options
```

Returns all categories (with `parent_id` for parent/child resolution), parent categories, claims, certifications (with logo/visibility fields), and applications.

### Submit Contact Form

```
POST /wp-json/farbest/v1/submit-contact
```

## Hooks & Filters

### Filters

- `fpc_email_subject` - Customize email subject
- `fpc_email_message` - Customize email message

## Support

For support, contact BeckerGuerry development team.

## License

GPL v2 or later
