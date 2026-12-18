<?php
/**
 * Raised when an HTTP request fails.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

namespace RepoUpdater\Http;

/**
 * Transport error or unexpected HTTP status.
 */
class HttpException extends \RuntimeException {
}
