/**
 * Registers the `xfacets/filter-form` Gutenberg block.
 */
import { registerBlockType } from '@wordpress/blocks';

import './editor.css';
import Edit from './edit';
import metadata from './block.json';
import { filterFormIcon } from '../shared/icons';

registerBlockType( metadata.name, {
	icon: filterFormIcon,
	edit: Edit,
} );
