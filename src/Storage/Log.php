<?php
/**
 * Activity log.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Storage;

/**
 * Ring buffer of the last entries in a non-autoloaded option.
 *
 * Never pass tokens or URLs with credentials to it.
 *
 * @phpstan-type LogEntry array{time: int, level: string, subject: string, message: string}
 */
class Log {

	public const OPTION = 'repoupdater_log';

	public const MAX_ENTRIES = 50;

	public const INFO  = 'info';
	public const ERROR = 'error';
	public const DEBUG = 'debug';

	/**
	 * Constructor.
	 *
	 * @param Settings|null $settings Settings; debug entries are only kept when debug logging is on.
	 */
	public function __construct( private readonly ?Settings $settings = null ) {
	}

	/**
	 * Adds an informational entry.
	 *
	 * @param string $subject What it is about, e.g. "acme/my-plugin".
	 * @param string $message Message.
	 */
	public function info( string $subject, string $message ): void {
		$this->add( self::INFO, $subject, $message );
	}

	/**
	 * Adds an error entry.
	 *
	 * @param string $subject What it is about.
	 * @param string $message Message.
	 */
	public function error( string $subject, string $message ): void {
		$this->add( self::ERROR, $subject, $message );
	}

	/**
	 * Adds a verbose entry, only when debug logging is enabled.
	 *
	 * @param string $subject What it is about.
	 * @param string $message Message.
	 */
	public function debug( string $subject, string $message ): void {
		if ( null !== $this->settings && $this->settings->debug_log() ) {
			$this->add( self::DEBUG, $subject, $message );
		}
	}

	/**
	 * Returns the entries, newest first.
	 *
	 * @return array<int, LogEntry>
	 */
	public function entries(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$entries = array();
		foreach ( $stored as $entry ) {
			if ( is_array( $entry ) ) {
				$entries[] = array(
					'time'    => (int) ( $entry['time'] ?? 0 ),
					'level'   => (string) ( $entry['level'] ?? self::INFO ),
					'subject' => (string) ( $entry['subject'] ?? '' ),
					'message' => (string) ( $entry['message'] ?? '' ),
				);
			}
		}
		return array_reverse( $entries );
	}

	/**
	 * Removes all entries.
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Appends an entry and drops the oldest ones beyond MAX_ENTRIES.
	 *
	 * @param string $level   Level.
	 * @param string $subject Subject.
	 * @param string $message Message.
	 */
	private function add( string $level, string $subject, string $message ): void {
		$entries   = array_reverse( $this->entries() );
		$entries[] = array(
			'time'    => time(),
			'level'   => $level,
			'subject' => $subject,
			'message' => $message,
		);
		update_option( self::OPTION, array_slice( $entries, -self::MAX_ENTRIES ), false );
	}
}
