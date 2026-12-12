# wp-framework-woocommerce

The framework's settings, edit-screen and logging helpers carried onto WooCommerce's own screens and APIs, for plugins that extend WooCommerce.

## Requirements

It builds on wp-framework-settings, which brings wp-framework-core, wp-framework-bootstrap and wp-framework-shared. Its `composer.json` holds its PHP floor under `require.php`, its WordPress floor under `extra.requires-wp`, its WooCommerce floor under `extra.requires-wc` and WooCommerce under `extra.requires-plugins`, which a plugin's `Requires PHP`, `Requires at least`, `WC requires at least` and `Requires Plugins` headers meet. `WooCommerceRequirement` checks the plugin's own `WC requires at least` header at runtime.

## Installation

The packages are not on Packagist, and Composer reads repositories only from the plugin's own `composer.json`, so a plugin lists one `vcs` repository for each package of the stack. It requires the package for development only, because it ships a prefixed copy instead:

```json
{
	"require-dev": {
		"ahegyes/wp-framework-woocommerce": "^2.0"
	},
	"repositories": [
		{ "type": "vcs", "url": "https://github.com/ahegyes/wp-framework-bootstrap" },
		{ "type": "vcs", "url": "https://github.com/ahegyes/wp-framework-shared" },
		{ "type": "vcs", "url": "https://github.com/ahegyes/wp-framework-core" },
		{ "type": "vcs", "url": "https://github.com/ahegyes/wp-framework-settings" },
		{ "type": "vcs", "url": "https://github.com/ahegyes/wp-framework-woocommerce" }
	],
	"minimum-stability": "dev",
	"prefer-stable": true
}
```

`prefer-stable` installs the newest release that satisfies `^2.0`, and `minimum-stability` lets Composer take the development branch where no release does.

## Prefixing

WordPress loads every plugin into one PHP process, so each plugin ships the framework prefixed under its own namespace. Two plugins that ship the packages unprefixed fatal with "Cannot redeclare class …" once both load bootstrap's files, and their autoloaded classes resolve to one plugin's copy, chosen by the order the plugins load in, so the other plugin silently runs it. WordPress, WooCommerce (`WC_*`, `wc_*`, `WC()`, `Automattic\WooCommerce\*`) and Action Scheduler (`as_*`, `ActionScheduler*`) symbols stay global, and `Psr\*` is prefixed with the framework, so the plugin's container and logger implement the same prefixed interfaces.

[wordpress-configs](https://github.com/ahegyes/wordpress-configs) prefixes the packages with php-scoper into `vendor-prefixed/` after every development install, and a later `composer install --no-dev` keeps that output, so a build runs both, in that order. It also replaces the framework's text domain with the plugin's `extra.text-domain`, failing the build if any of the framework's survives. WooCommerce's stubs tell it which symbols WooCommerce defines. The plugin adds to its `composer.json`:

```json
{
	"require-dev": {
		"ahegyes/wordpress-configs": "^2.0",
		"humbug/php-scoper": "^0.18",
		"php-stubs/woocommerce-stubs": "^11.3"
	},
	"repositories": [
		{ "type": "vcs", "url": "https://github.com/ahegyes/wordpress-configs" }
	],
	"autoload": {
		"psr-4": { "Acme\\PersonaWooCommerce\\": "src/" },
		"files": [ "vendor-prefixed/scoper-autoload.php" ]
	},
	"scripts": {
		"post-autoload-dump": [ "DeepWebSolutions\\Config\\Composer\\ScopePhpDependencies::postAutoloadDump" ]
	},
	"extra": {
		"scoping-prefix": "Acme\\PersonaWooCommerce\\Scoped",
		"text-domain": "acme-persona-woocommerce"
	}
}
```

Its `scoper.inc.php` names the packages to prefix:

```php
return ( require __DIR__ . '/vendor/ahegyes/wordpress-configs/php/php-scoper/scoper-base.inc.php' )( __DIR__, 'ahegyes/wp-framework-*' );
```

## Usage

`Logging/` extends core's logging and `EditScreen/` settings' object forms, while `ProductData/` and `Setting/` are WooCommerce screens built on settings' `Forms`. A `SettingsTab` adds a WooCommerce settings tab, and a `SettingsSection`, constructed in a `woocommerce_settings_sections_registration` callback, adds a section to an existing one. An `OrderMetaBox` hosts an object form on the order edit screens and stores through `OrderMetaStore`, and `ProductMeta::get_value()` reads a product field's stored value, or a fallback only where the meta is absent.

The plugin's main file defines its file constant and loads bootstrap's prefixed copy as bootstrap's README shows, then requires its autoloader and `functions.php` once the floor check passes.

The helpers need no kernel. On `plugins_loaded` at priority 15, after WooCommerce has loaded, the plugin builds its `PluginIdentity`, checks WooCommerce against the floor its entry file declares, registers a product data tab and adds a settings tab in WooCommerce's filter, where `WC_Settings_Page` exists:

```php
use Acme\PersonaWooCommerce\Packing;
use Acme\PersonaWooCommerce\Scoped\DeepWebSolutions\Framework\Core\PluginIdentity;
use Acme\PersonaWooCommerce\Scoped\DeepWebSolutions\Framework\WooCommerce\Logging\WooCommerceLogger;
use Acme\PersonaWooCommerce\Scoped\DeepWebSolutions\Framework\WooCommerce\ProductData\ProductDataTab;
use Acme\PersonaWooCommerce\Scoped\DeepWebSolutions\Framework\WooCommerce\Setting\SettingsTab;
use Acme\PersonaWooCommerce\Scoped\DeepWebSolutions\Framework\WooCommerce\WooCommerceRequirement;

defined( 'ABSPATH' ) || exit;

add_action(
	'plugins_loaded',
	static function (): void {
		$identity = new PluginIdentity( ACME_PW_FILE, Packing::SLUG, Packing::PREFIX );
		if ( ! WooCommerceRequirement::check( $identity ) ) {
			return;
		}

		new ProductDataTab( $identity, Packing::PREFIX, new Packing() )->register_hooks();
		add_filter(
			'woocommerce_get_settings_pages',
			static function ( array $pages ): array {
				// WooCommerce's settings page class, which the tab extends, exists only once this filter runs.
				$pages[] = new SettingsTab(
					Packing::PREFIX,
					array(
						'label'    => __( 'Packing', 'acme-persona-woocommerce' ),
						'sections' => array( '' => __( 'General', 'acme-persona-woocommerce' ) ),
					),
					new Packing()
				);

				return $pages;
			}
		);
		add_action(
			'woocommerce_update_options_' . Packing::PREFIX,
			static function () use ( $identity ): void {
				new WooCommerceLogger( $identity, 'info' )->info( 'The packing settings were saved.' );
			}
		);
	},
	15
);
```

A definition object declares both tabs' fields as data, which WooCommerce renders, validates and saves:

```php
final class Packing implements ProductDataTabDefinitionInterface, SectionFieldsDefinitionInterface {
	// ...

	#[\Override]
	public function get_section_fields( string $tab_id, string $section_id ): array {
		return array(
			array(
				'type'  => 'text',
				'id'    => 'acme_pw_default_box',
				'title' => __( 'Default box', 'acme-persona-woocommerce' ),
			),
			array(
				'type'  => 'checkbox',
				'id'    => Options::DELETE_DATA,
				'title' => __( 'Data on uninstall', 'acme-persona-woocommerce' ),
				'desc'  => __( 'Delete the packing data when the plugin is uninstalled', 'acme-persona-woocommerce' ),
			),
		);
	}

	// ...

	#[\Override]
	public function get_product_data_tab( string $tab_id, \WC_Product $product ): array {
		return array(
			'label'  => __( 'Packing', 'acme-persona-woocommerce' ),
			'groups' => array(
				array(
					'fields' => array(
						array(
							'type'  => 'text',
							'id'    => self::META_BOX,
							'label' => __( 'Box', 'acme-persona-woocommerce' ),
						),
					),
				),
			),
		);
	}

	// ...
}
```

The plugin's `uninstall.php` runs core's `Uninstaller` as core's README shows, and passes `MetaTypes::DEFINITIONS`, so that a footprint can name the `order` and `order_item` meta kinds, whose WooCommerce tables the definitions name, so the uninstall finds them while WooCommerce is inactive:

```php
Uninstaller::run(
	$acme_pw_identity,
	$acme_pw_footprint,
	array(
		'consent'    => array( 'option' => $acme_pw_consent ),
		'meta_types' => $acme_pw_meta_types,
	)
);
```

## Limitations

A plugin built on the package meets these limitations:

1. Over WC REST, `validate` receives WooCommerce's normalized value: unknown multiselect choices are already dropped and text already sanitized. A rejected value is not stored, but the response echoes it. Grouped `option[key]` ids would bypass that call to `validate`, hence flat ids. WC REST lists only WooCommerce's own field types, so custom-type and `checkboxes` fields are not reachable there. WooCommerce's `rest-api-v4` routes, a feature it ships off, store the fields on its own tabs through `update_option()`, so no `validate` or number bound runs there.
2. A product field's `validate` runs only on the classic product edit form; WC REST `meta_data`, CSV import and CRUD writes store what they are given.
3. WC-rendered controls carry WooCommerce's markup, and the row printed around a custom-type or `checkboxes` field on a WooCommerce settings screen or the product data panel imitates it. On a WooCommerce settings screen a field's `render` callable needs a type WooCommerce does not draw: on one of its own types WooCommerce draws its control and the callable never runs.
4. `ProductDataTab` reports a rejected field in the page's notices, not beside the field, which after the redirect shows its stored value rather than the rejected input.
5. With WooCommerce's beta `settings-ui` feature on, the sections a framework tab defines stay classic, and a framework section registered on any tab renders in its Settings UI, which saves through the same form post. A field the Settings UI's schema refuses, such as a `checkboxes` or custom-type field holding an array or a radio listing disabled choices, renders that section classic, with a `_doing_it_wrong` notice under `WP_DEBUG`; a field it has no control for, such as one of those types holding no array or WooCommerce's `color`, makes the page fail to render and offer WooCommerce's "Use classic settings" link, under which every field saves.
6. On a WooCommerce settings screen a cleared checkbox or multiselect posts nothing, so one the section does not render at save is stored cleared.

## Contract and versioning

The five packages release together under one version, which the [changelog](https://github.com/ahegyes/wordpress-framework/blob/trunk/CHANGELOG.md) records.

The 2.x contract is every public class, interface, enum, method, property and constant, the protected members of non-final classes, and the hook and priority each public callback method is registered on, unless tagged `@internal`. A `protected(set)` property is contract for reading, by its name and declared type. `@internal`, `private` and protected-on-final members are not contract, and an `@internal` symbol serves only its own package, because a caret edge installs a package beside an older or newer release of another. Hook names and their arguments, option and meta keys, REST routes and the path of bootstrap's `load.php` are contract too.

`SettingsSection` follows WooCommerce's experimental settings API, so the methods it inherits, `get_settings_ui_page()`, `get_script_handles()` and `get_save_adapter()`, follow WooCommerce and may change in a minor release.

Releases follow SemVer on this contract from the first tag: a break of it ships as the next major, and internals change in any release. Plugins on different majors run side by side, because each ships its own prefixed copy.

This package is developed in the [wordpress-framework](https://github.com/ahegyes/wordpress-framework) monorepo, which holds its issues and pull requests.
