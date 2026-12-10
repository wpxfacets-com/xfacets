<template>
	<header class="xkit-appbar">
		<a class="xkit-logo" :href="urls.filter_forms">
			<span class="xkit-logo__mark" aria-hidden="true"></span>
			XFacets
		</a>
		<nav :aria-label="t( 'XFacets navigation' )">
			<a :href="urls.filter_forms" :class="{ 'is-active': active === 'filter-forms' }" :aria-current="active === 'filter-forms' ? 'page' : undefined">{{ t( 'Filters' ) }}</a>
			<a :href="urls.elastic_server" :class="{ 'is-active': active === 'elastic-server' }" :aria-current="active === 'elastic-server' ? 'page' : undefined">{{ t( 'Elastic Server' ) }}</a>
			<a :href="urls.sync" :class="{ 'is-active': active === 'sync' }" :aria-current="active === 'sync' ? 'page' : undefined">{{ t( 'Sync' ) }}</a>
			<a :href="urls.settings" :class="{ 'is-active': active === 'settings' }" :aria-current="active === 'settings' ? 'page' : undefined">{{ t( 'Settings' ) }}</a>
		</nav>
		<div class="xkit-appbar__right">
			<span class="xkit-plan">{{ plan === 'pro' ? t( 'Pro' ) : t( 'Free' ) }}</span>
			<span class="xkit-version">v{{ version }}</span>
		</div>
	</header>
</template>

<script setup>
// Same order as the WordPress submenu (XFacets_Admin_Menus::admin_menu()). Elastic Server is always
// listed: it hosts the connection settings, so it must be reachable before a connection works.
defineProps( {
	active: { type: String, required: true },
	urls: { type: Object, required: true },
	version: { type: String, required: true },
	plan: { type: String, default: 'free' },
	t: { type: Function, required: true },
} )
</script>
