<?php
// This file is generated. Do not modify it manually.
return array(
	'xfacets-filter-form' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'xfacets/filter-form',
		'version' => '0.1.0',
		'title' => 'XFacets Filter Form',
		'category' => 'widgets',
		'icon' => 'filter',
		'description' => 'Displays the site\'s default XFacets filter form.',
		'example' => array(
			
		),
		'supports' => array(
			'html' => false
		),
		'textdomain' => 'xfacets',
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'render' => 'file:./render.php'
	),
	'xfacets-search-bar' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'xfacets/search-bar',
		'version' => '0.1.0',
		'title' => 'XFacets Search Bar',
		'category' => 'widgets',
		'icon' => 'search',
		'description' => 'Displays the global XFacets product Search Bar with autosuggest.',
		'supports' => array(
			'html' => false,
			'className' => true
		),
		'textdomain' => 'xfacets',
		'editorScript' => 'file:./index.js',
		'render' => 'file:./render.php'
	),
	'xfacets-search-results' => array(
		'$schema' => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion' => 3,
		'name' => 'xfacets/search-results',
		'version' => '0.1.0',
		'title' => 'XFacets Search Results',
		'category' => 'widgets',
		'icon' => 'search',
		'description' => 'Displays the WooCommerce product search results filtered by the XFacets Filter Form block.',
		'example' => array(
			
		),
		'supports' => array(
			'html' => false
		),
		'textdomain' => 'xfacets',
		'editorScript' => 'file:./index.js',
		'editorStyle' => 'file:./index.css',
		'render' => 'file:./render.php'
	)
);
