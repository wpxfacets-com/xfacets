/**
 * Registers the `xfacets/search-results` Gutenberg block.
 */
import { registerBlockType } from '@wordpress/blocks';

import './editor.css';
import Edit from './edit';
import metadata from './block.json';
import { searchResultsIcon } from '../shared/icons';

registerBlockType( metadata.name, {
	icon: searchResultsIcon,
	edit: Edit,
} );
