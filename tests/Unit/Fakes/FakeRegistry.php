<?php
/**
 * Package registry with fixed lists of installed plugins and themes.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit\Fakes;

use RepoUpdater\Package\PackageRegistry;

/**
 * Registry that does not call get_plugins() or wp_get_themes().
 */
final class FakeRegistry extends PackageRegistry {

	/**
	 * @param array<string, array<string, mixed>> $plugins Plugin header data keyed by basename.
	 * @param array<string, array<string, mixed>> $themes  Theme header data keyed by stylesheet.
	 */
	public function __construct( private array $plugins = array(), private array $themes = array() ) {
	}

	protected function installed_plugins(): array {
		return $this->plugins;
	}

	protected function installed_theme_names(): array {
		return array_keys( $this->themes );
	}

	protected function theme_headers( string $stylesheet ): ?array {
		return $this->themes[ $stylesheet ] ?? null;
	}
}
