/**
 * Version: 1.2.5

	1.2.5
	convert to export bundle

	1.2.4
	set invalid single $ field

	1.2.3
	added maybe_print_errors()
	added checkbox required validation

	1.2.2
	added .is-valid
	fix required validation

 */

let $ = jQuery

/**
 * A single form field being validated: tracks its own valid/invalid state and error
 * messages, and applies Bootstrap-style validation classes (`is-valid`/`is-invalid`) to it.
 */
class Field {
	selector = null
	$el = null
	valid = true
	error_messages = []
	validations = []

	constructor() {

	}

	/**
	 * Run this field's validations (skipped if already invalid, hidden, or disabled),
	 * marking it valid/invalid and collecting error messages as it goes.
	 */
	check() {
		// if already invalid, skip
		if ( ! this.valid ) {
			return;
		}
		if ( ! this.$el.is( ':visible' ) ||  this.$el.is( ':disabled' ) ) {
			return
		}

		this.$el.parent().addClass('was-validated')

		if ( this.$el.is(':invalid' ) || this.$el.attr( 'aria-invalid' ) == 'true' ) {
			this.set_invalid()
			return;
		}

		let field_instance = this
		field_instance.validations.forEach( function ( validation ) {

			let check = null, validation_slug = null
			if ( typeof validation == 'object' ) {
				validation_slug = validation.slug
				check = validation.is_valid( field_instance )
			} else {
				validation_slug = validation
				check = Checks[validation_slug].is_valid( field_instance )
			}

			if ( check !== true ) {
				field_instance.set_invalid(validation_slug, check)
			} else {
				field_instance.$el.parent().addClass('is-valid')
				field_instance.$el.addClass('is-valid')
			}
		} )
	}
	/**
	 * Reset this field back to a clean, unvalidated state.
	 */
	clear_validation() {
		this.valid = true
		this.error_messages = []
		this.$el[0].setCustomValidity( '' )
		this.$el.removeAttr( 'aria-invalid' )
		this.$el.parent().removeClass('was-validated is-invalid is-valid')
		this.$el.removeClass('is-invalid is-valid')
	}

	/**
	 * Mark this field as invalid, optionally recording which validation failed and why.
	 *
	 * @param {string} [validation] Validation slug, set as the field's native `setCustomValidity`.
	 * @param {string} [message] Human-readable error message, appended to `error_messages`.
	 */
	set_invalid(validation = null, message = null) {
		this.$el.parent().addClass('was-validated')

		this.valid = false
		if ( validation ) {
			this.$el[0].setCustomValidity( validation )
		}
		// this.$el.attr( 'aria-invalid', true )
		this.$el.parent().addClass( 'is-invalid' )
		this.$el.addClass( 'is-invalid' )
		if ( typeof message == "string" ) {
			this.error_messages.push( message )
		}
	}

}

/**
 * Client-side HTML5 form validator: wraps a set of field selectors (each with its own list
 * of named validation checks — see `Checks` below) and reports/renders errors via
 * `XKIT_Utils.toast()`.
 */
export default class {
	fields = {}
	$wrapper = null

	/**
	 * @param {Object} args
	 * @param {Array<string|{selector: string, validations: Array}>} args.fields Field
	 *        selectors to validate (relative to `$wrapper`). A plain string defaults to the
	 *        `'required'` validation; pass `{selector, validations}` for custom checks.
	 * @param {jQuery} args.$wrapper Container the field selectors are scoped to.
	 */
	constructor( args = {fields: [], $wrapper: null} ) {
		let instance = this
		instance.fields = {}
		instance.$wrapper = args.$wrapper

		let parse_fields = function () {
			args.fields.forEach( function ( item ) {
				let validations = ['required']
				let selector = ''
				if ( typeof item == 'object' ) {
					selector = item.selector
					validations = item.validations
				} else {
					selector = item
				}
				let $field = $( selector, instance.$wrapper )
				if ( !$field.length ) {
					return;
				}

				for ( let elem of $field ) {
					let field = new Field()
					field.$el = $( elem )
					field.selector = selector
					field.validations = validations

					instance.fields[uuidv4()] = field
				}

			} )
		}

		parse_fields()
	}

	/**
	 * Validate all fields and, if any are invalid, show a toast listing every error message
	 * and scroll to the first invalid field.
	 *
	 * @returns {boolean|undefined} `false` when validation failed, otherwise `undefined`.
	 */
	maybe_print_errors() {
		let instance = this
		XKIT_Utils.remove_toasts( instance.$wrapper )
		if ( !instance.check() ) {
			let msgs = [xkit_i18n.invalid_form_fields].concat( instance.get_error_messages() );
			XKIT_Utils.toast( {
				message: `<ul class="list-unstyled"><li>${msgs.join( '</li><li>' )}</li></ul>`,
				$container: instance.$wrapper
			} )
			let $first_invalid_field = instance.get_invalid_fields()[0]
			XKIT_Utils.scroll_to_element( $first_invalid_field.$el );
			return false;
		}
	}

	/**
	 * Clear and re-run validation on every field.
	 *
	 * @returns {boolean} Whether all fields are valid.
	 */
	check() {
		this.clear()

		Object.entries( this.fields ).forEach( function ( [index, field] ) {
			field.check()
		} )

		return this.is_valid()
	}

	/**
	 * @returns {Field[]}
	 */
	get_invalid_fields() {
		let fields = []

		for ( let [index, field] of Object.entries( this.fields ) ) {
			if ( !field.valid ) {
				fields.push( field )
			}
		}

		return fields
	}
	/**
	 * @returns {string[]} Every error message across all invalid fields.
	 */
	get_error_messages() {
		let msgs = []

		for ( let field of this.get_invalid_fields() ) {
			for ( let error_message of field.error_messages ) {
				msgs.push( error_message )
			}
		}

		return msgs
	}

	/**
	 * @returns {boolean}
	 */
	is_valid() {
		if ( this.get_invalid_fields().length ) {
			console.log( this.get_invalid_fields() )
			return false;
		}
		return true
	}

	/**
	 * Reset every field back to a clean, unvalidated state.
	 */
	clear() {
		Object.entries( this.fields ).forEach( function ( [index, field] ) {
			field.clear_validation()
		} )
	}

	/**
	 * Force-mark arbitrary elements as invalid, without going through a `Validator` instance
	 * (e.g. for server-side validation errors returned from an AJAX response).
	 *
	 * @param {jQuery|jQuery[]} $fields One or more jQuery collections.
	 */
	static set_invalid( $fields ) {
		if ( !Array.isArray( $fields ) ) {
			$fields = [$fields]
		}

		for ( let $field of $fields ) {
			for ( let elem of $field ) {
				let field = new Field()
				field.$el = $( elem )
				// field.selector = selector
				// field.validations = validations
				field.set_invalid()
			}

		}
	}

	/**
	 * Clear the invalid/valid state of arbitrary elements, without going through a
	 * `Validator` instance.
	 *
	 * @param {jQuery|jQuery[]} $fields One or more jQuery collections.
	 */
	static clear_fields( $fields ) {
		if ( !Array.isArray( $fields ) ) {
			$fields = [$fields]
		}

		for ( let $field of $fields ) {
			for ( let elem of $field ) {
				let field = new Field()
				field.$el = $( elem )
				// field.selector = selector
				// field.validations = validations
				field.clear_validation()
			}

		}
	}
}

// Named validation checks, referenced by slug from a field's `validations` list.
let Checks = {}
Checks['required'] = {
	is_valid: function( field ) {
		if ( field.$el.is(':checkbox') && ! field.$el.is(':checked') ) {
			return false
		} else if ( field.$el.val() == null || field.$el.val().trim() == '' ) {
			return false
		}
		return true
	}
}

// <editor-fold desc="uuidv4">
// Vendored inline from the `uuid` npm package (v4 generation) — third-party code, not
// authored for this plugin. Used only to key each Field instance in `this.fields`.
let uuidv4 = function(options, buf, offset) {

	options = options || {};
	const rnds = options.random || (options.rng || rng)(); // Per 4.4, set bits for version and `clock_seq_hi_and_reserved`

	rnds[6] = rnds[6] & 0x0f | 0x40;
	rnds[8] = rnds[8] & 0x3f | 0x80; // Copy bytes to buffer, if provided

	if (buf) {
		offset = offset || 0;

		for (let i = 0; i < 16; ++i) {
			buf[offset + i] = rnds[i];
		}

		return buf;
	}

	return unsafeStringify(rnds);
}

const rnds8Pool = new Uint8Array(256); // # of random values to pre-allocate

let poolPtr = rnds8Pool.length;
function rng() {
	if (poolPtr > rnds8Pool.length - 16) {
		// Crypto.randomFillSync(rnds8Pool);
		crypto.getRandomValues(rnds8Pool);
		poolPtr = 0;
	}

	return rnds8Pool.slice(poolPtr, poolPtr += 16);
}

const byteToHex = [];

for (let i = 0; i < 256; ++i) {
	byteToHex.push((i + 0x100).toString(16).slice(1));
}

function unsafeStringify(arr, offset = 0) {
	// Note: Be careful editing this code!  It's been tuned for performance
	// and works in ways you may not expect. See https://github.com/uuidjs/uuid/pull/434
	return byteToHex[arr[offset + 0]] + byteToHex[arr[offset + 1]] + byteToHex[arr[offset + 2]] + byteToHex[arr[offset + 3]] + '-' + byteToHex[arr[offset + 4]] + byteToHex[arr[offset + 5]] + '-' + byteToHex[arr[offset + 6]] + byteToHex[arr[offset + 7]] + '-' + byteToHex[arr[offset + 8]] + byteToHex[arr[offset + 9]] + '-' + byteToHex[arr[offset + 10]] + byteToHex[arr[offset + 11]] + byteToHex[arr[offset + 12]] + byteToHex[arr[offset + 13]] + byteToHex[arr[offset + 14]] + byteToHex[arr[offset + 15]];
}
// </editor-fold>
