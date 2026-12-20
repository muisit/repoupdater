<?php
/**
 * Minimal WP-CLI for unit tests: records output, and error() throws instead of exiting.
 *
 * @package RepoUpdater
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting, WordPress.NamingConventions.PrefixAllGlobals, Generic.CodeAnalysis.UnusedFunctionParameter, Universal.Namespaces, Universal.Files.SeparateFunctionsFromOO

namespace {
	class WP_CLI {
		/** @var array<int, mixed> */
		public static array $output = array();

		public static function log( string $message ): void {
			self::$output[] = $message;
		}

		public static function success( string $message ): void {
			self::$output[] = $message;
		}

		public static function warning( string $message ): void {
			self::$output[] = $message;
		}

		public static function error( string $message ): never {
			throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}

namespace WP_CLI\Utils {
	/**
	 * @param array<int, array<string, mixed>> $items  Rows.
	 * @param array<int, string>               $fields Fields.
	 */
	function format_items( string $format, array $items, array $fields ): void {
		\WP_CLI::$output[] = compact( 'format', 'items', 'fields' );
	}
}
