<?php
/**
 * Admin notices that survive a redirect.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Admin;

/**
 * Stores notices per user until the next page view.
 */
class Notices {

	private const PREFIX = 'repoupdater_notices_';

	/**
	 * Queues a notice for the current user.
	 *
	 * @param string $type    success, error, warning or info.
	 * @param string $message Plain text message.
	 */
	public function add( string $type, string $message ): void {
		$key       = $this->key();
		$notices   = get_transient( $key );
		$notices   = is_array( $notices ) ? $notices : array();
		$notices[] = array(
			'type'    => in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info',
			'message' => $message,
		);
		set_transient( $key, $notices, 300 );
	}

	/**
	 * Prints and clears the queued notices.
	 */
	public function render(): void {
		$key     = $this->key();
		$notices = get_transient( $key );
		if ( ! is_array( $notices ) ) {
			return;
		}
		delete_transient( $key );
		foreach ( $notices as $notice ) {
			if ( ! is_array( $notice ) ) {
				continue;
			}
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( (string) ( $notice['type'] ?? 'info' ) ),
				esc_html( (string) ( $notice['message'] ?? '' ) )
			);
		}
	}

	/**
	 * Transient key for the current user.
	 */
	private function key(): string {
		return self::PREFIX . get_current_user_id();
	}
}
