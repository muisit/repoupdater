<?php
/**
 * Package registry with a fixed list of installed plugins.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Tests\Unit\Fakes;

use RepoUpdater\Package\PackageRegistry;

/**
 * Registry that does not call get_plugins().
 */
final class FakeRegistry extends PackageRegistry {

	/**
	 * @param array<string, array<string, mixed>> $plugins Plugin header data keyed by basename.
	 */
	public function __construct( private array $plugins = array() ) {
	}

	protected function installed_plugins(): array {
		return $this->plugins;
	}
}
