import { createI18n } from 'vue-i18n'

// WordPress already resolves __() to the current site locale server-side
// (via WPML/Loco/etc), so we only need a single locale here fed straight
// from window.xkit_i18n.facets (registered in class-xfacets-main.php).
const i18n = createI18n({
	locale: 'current',
	fallbackLocale: 'current',
	messages: {
		current: window.xkit_i18n?.facets ?? {}
	}
})

export default i18n
