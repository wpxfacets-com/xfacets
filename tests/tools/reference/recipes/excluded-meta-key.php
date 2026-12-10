<?php
add_filter(
	'xfacets_excluded_meta_keys',
	function ( array $keys ) {
		$keys[] = 'supplier_cost';

		return $keys;
	}
);
