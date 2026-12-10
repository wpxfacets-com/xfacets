<?php
/**
 * Stub for the progress bar WP-CLI returns from \WP_CLI\Utils\make_progress_bar().
 * It lives in wp-cli/php-cli-tools, which the WP-CLI stub package does not cover.
 */

namespace cli\progress;

class Bar {

	/** @return void */
	public function tick( $increment = 1, $msg = null ) {}

	/** @return void */
	public function finish() {}
}
