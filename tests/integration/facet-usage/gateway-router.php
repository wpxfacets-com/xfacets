<?php
/**
 * `php -S` router for the integration runtime's gateway container.
 *
 * Runs the real es-gateway application exactly as its `public/index.php` front controller does:
 * the production configuration and the default `ApplicationFactory::create()` composition, with no
 * substituted backend or clock.
 *
 * Runs inside the gateway container only; see runtime.sh.
 */

declare(strict_types=1);

use XFacets\Gateway\ApplicationFactory;
use XFacets\Gateway\Infrastructure\Config\Config;
use XFacets\Gateway\Infrastructure\Config\ConfigException;

require '/srv/es-gateway/vendor/autoload.php';

try {
	$config = Config::fromEnvironment();
} catch ( ConfigException $exception ) {
	$config = null;
}

ApplicationFactory::create( $config )->run();
