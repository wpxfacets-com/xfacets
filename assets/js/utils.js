/**
 * `window.XKIT_Utils` — shared jQuery-era helpers used across the admin scripts and legacy
 * frontend JS: toasts (merged in from ./toasts), URL/query-string helpers, blockUI wrapper,
 * form enable/disable, and tooltip init.
 */
import toasts from '../vendor/xkit/toasts/toasts'

window.XKIT_Utils = Object.assign( {}, toasts );

( function( $ ) {

	/**
	 * Whether a value is defined (not `undefined`).
	 *
	 * @param {*} input
	 * @returns {boolean}
	 */
	XKIT_Utils.isset = function(input) {
		return typeof input !== 'undefined';
	}

	/**
	 * Get a query-string parameter from the current page URL.
	 *
	 * @param {string} name
	 * @returns {string|false} The value, or `false` if not present.
	 */
	XKIT_Utils.getUrlVar = function (name) {
		var url_vars = window.location.search.replace('?', '').split('&');
		for (var i = 0; i < url_vars.length; i++) {
			var item = url_vars[i].split('=');
			if (item[0] === name) {
				return item[1];
			}
		}
		return false;
	}

	/**
	 * Build a query string from an object, skipping empty values, optionally prefixing each key.
	 *
	 * @param {Object} obj
	 * @param {string} [prefix]
	 * @returns {string}
	 */
	XKIT_Utils.serialize = function(obj, prefix) {
		var str = [];
		var prefix = XKIT_Utils.isset(prefix) ? prefix : '';
		for (var p in obj) {
			if ('' != obj[p]) { // Needs to be "!=" instead of "!=="
				str.push(prefix + encodeURIComponent(p) + '=' + encodeURIComponent(obj[p]));
			}
		}
		return str.join('&');
	}

	/**
	 * Show a small blocking spinner overlay over an element (jquery.blockUI).
	 *
	 * @param {jQuery|Element|string} $element
	 */
	XKIT_Utils.blockUI = function( $element ){
		$('.blockOverlay').removeClass(['full', 'small']);
		$('.blockMsg').removeClass(['full', 'small']);

		let $message = '<div class="small-spinner"></div>';

		$($element).block({
			message: $message,
			overlayCSS: {
				background: '#fff',
				opacity: 0.8
			},
			css: {
				background: 'transparent',
				border: 'none',
			}
		});
	}

	/**
	 * Disable a submit button/input, adding the `.disabled` class for styling.
	 *
	 * @param {jQuery} $element
	 */
	XKIT_Utils.disable_submit = function( $element ){
		$element.prop( 'disabled', true )
		$element.addClass( 'disabled' )
	}

	/**
	 * Re-enable a submit button/input disabled via `disable_submit()`.
	 *
	 * @param {jQuery} $element
	 */
	XKIT_Utils.enable_submit = function( $element ){
		$element.prop( 'disabled', false )
		$element.removeClass( 'disabled' )
	}

	/**
	 * Smooth-scroll the viewport to bring an element into view.
	 *
	 * @param {jQuery|Element} $element
	 */
	XKIT_Utils.scroll_to_element = function( $element ){
		let element = $element instanceof jQuery ? $element[0] : $element;
		if ( ! element ) {
			return;
		}
		element.scrollIntoView( { behavior: 'smooth' } );
	}

	/**
	 * Init jQuery UI tooltips on any `[data-tooltip]` elements in the document. No-op if
	 * jQuery UI's tooltip widget isn't loaded.
	 */
	XKIT_Utils.init_tooltips = function( $element ){
		if ( typeof jQuery(document).tooltip != 'function' ) {
			return
		}
		jQuery(document).tooltip( {
			items: '[data-tooltip]'
		})
	}

} ) ( jQuery );

// Capitalizes the first letter of a string, e.g. 'foo'.capitalize() === 'Foo'.
Object.defineProperty(String.prototype, 'capitalize', {
	value: function() {
		return this.charAt(0).toUpperCase() + this.slice(1);
	},
	enumerable: false
});