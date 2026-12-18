<?php
/**
 * Raised when a downloaded package cannot be installed.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Updater;

/**
 * Invalid package layout.
 */
class SourceException extends \RuntimeException {
}
