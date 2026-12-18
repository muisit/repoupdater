<?php
/**
 * Plugin settings.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Storage;

/**
 * Reads and sanitizes the repoupdater_settings option.
 *
 * @phpstan-type SettingsArray array{cache_ttl_hours: int, debug_log: bool}
 */
class Settings {

	public const OPTION = 'repoupdater_settings';

	public const MIN_TTL_HOURS     = 1;
	public const MAX_TTL_HOURS     = 168;
	public const DEFAULT_TTL_HOURS = 6;

	/**
	 * All settings with defaults applied.
	 *
	 * @return SettingsArray
	 */
	public function all(): array {
		return self::sanitize( get_option( self::OPTION, array() ) );
	}

	/**
	 * Cache time-to-live in seconds.
	 */
	public function cache_ttl(): int {
		return $this->all()['cache_ttl_hours'] * 3600;
	}

	/**
	 * Whether verbose entries go to the log.
	 */
	public function debug_log(): bool {
		return $this->all()['debug_log'];
	}

	/**
	 * Sanitizes raw input (from the settings form or the database).
	 *
	 * @param mixed $input Raw value.
	 * @return SettingsArray
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();

		$ttl = isset( $input['cache_ttl_hours'] ) && is_numeric( $input['cache_ttl_hours'] )
			? (int) $input['cache_ttl_hours']
			: self::DEFAULT_TTL_HOURS;

		return array(
			'cache_ttl_hours' => max( self::MIN_TTL_HOURS, min( self::MAX_TTL_HOURS, $ttl ) ),
			'debug_log'       => ! empty( $input['debug_log'] ),
		);
	}
}
