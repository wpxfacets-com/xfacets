<?php
add_filter(
	'xfacets_search_bar_runtime_config',
	function ( array $config ) {
		$config['show_recent']      = false;
		$config['completion_limit'] = 8;

		return $config;
	}
);
