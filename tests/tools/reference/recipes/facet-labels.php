<?php
add_filter(
	'xfacets_facet_values',
	function ( array $values, array $facet ) {
		// Only the facet that reads the `gift_wrap` meta field.
		if ( 'meta_field' !== $facet['source'] || 'gift_wrap' !== $facet['source_value'] ) {
			return $values;
		}

		// Fixed English labels. A translated callback must use the third argument's
		// `language` or `locale`, not the current WordPress locale.
		$labels = array(
			'yes' => 'Gift wrap available',
			'no'  => 'No gift wrap',
		);

		foreach ( $values as $index => $row ) {
			if ( isset( $labels[ (string) $row['slug'] ] ) ) {
				$values[ $index ]['label'] = $labels[ (string) $row['slug'] ];
			}
		}

		return $values;
	},
	10,
	2
);
