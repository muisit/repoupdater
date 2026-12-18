<?php
/**
 * Constants defined at runtime that PHPStan cannot discover on its own.
 *
 * @package RepoUpdater
 */

declare(strict_types=1);

define( 'REPOUPDATER_VERSION', '0.0.0' );
define( 'REPOUPDATER_FILE', __DIR__ . '/../repoupdater.php' );
define( 'REPOUPDATER_DIR', dirname( __DIR__ ) );
