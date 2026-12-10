/**
 * @version 1.2.2

	version 1.2.2
	localize i18n

	version 1.2.1
	add confirm button
 */

/**
 * Toast/modal notification helper shared across XKit-based plugins. Renders as either a
 * dismissible corner toast, an inline notice (when `$container` is given), or a centered
 * modal (`template: 'new'`), with an optional confirm button that runs a callback.
 */
let $ = jQuery

export default {

	/**
	 * Show a toast/notice.
	 *
	 * @param {string|Object} args A plain message string, or an options object:
	 * @param {string}        args.message
	 * @param {string}        [args.title] Defaults to the localized "Notice".
	 * @param {string}        [args.type='info'] `info`, `success`, `error`, or `warning`.
	 * @param {jQuery}        [args.$container] Render inline inside this element instead of
	 *                                          as a fixed corner toast on `document.body`.
	 * @param {number|false}  [args.fade=4000]  Auto-dismiss after this many ms, or `false` to
	 *                                          require manual dismissal.
	 * @param {boolean}       [args.confirm_button=false] Show confirm/close buttons instead
	 *                                          of auto-dismissing; requires `cb`.
	 * @param {Function}      [args.cb] Called when the confirm button is clicked.
	 * @param {string}        [args.template] `'new'` for a centered modal-style toast.
	 */
	toast( {
		message,
		title = '',
		type = 'info',
		$container = null,
		fade = 4000,
		confirm_button = false,
		cb = null,
		template = null
	} ) {

		// we've passed the string message only
		if ( typeof arguments[0] != "object" ) {
			message = arguments[0]
		}
		if ( title == '' ) {
			title = xkit_i18n.toasts.Notice
		}
		let dismissible = true
		let footer = ''
		if ( confirm_button ) {
			footer = `
				 <div class="mt-2 pt-2 border-top modal-footer">
			      <button type="button" class="btn-footer-close btn btn-light me-1" >${xkit_i18n.toasts.close}</button>
			      <button type="button" class="btn-confirm btn btn-primary" >${xkit_i18n.toasts.confirm}</button>
			    </div>
			`
			dismissible = false
		}
		let overlay = ''
		if ( !dismissible ) {
			overlay = `<div class="xkit-overlay"></div>`
		}

		let html = '';

		if ( template == 'new' ) {

			let bg_class = '';
			let text_class = '';
			let icon_class = '';

			switch ( type ) {
				case 'error':
					bg_class = 'modal-filled bg-danger'
					icon_class = 'ri-close-circle-line'
					break;
				case 'success':
					bg_class = 'modal-filled bg-success'
					icon_class = 'ri-check-line'
					break;
				case 'info':
					text_class = 'text-info'
					icon_class = 'ri-information-line'
					break;
				case 'warning':
					text_class = 'text-warning'
					icon_class = 'ri-alert-line'
					break;
			}

			html = `<div class="xkit-toast-wrapper modal fade show d-block" tabindex="-1" role="dialog" aria-hidden="true">
					<div class="modal-dialog modal-sm">
						<div class="modal-content ${bg_class}">
							<div class="modal-body p-4">
								<div class="text-center">
									<i class="${icon_class} h1 ${text_class}"></i>
									<h4 class="mt-2">${title}</h4>
									<p class="mt-3">${message}</p>
								</div>
							</div>
						</div>
					</div>
				</div>`
		} else {
			// if we display inline, we hide the header ---> WE HIDE EVERYTHING
			if ( $container == null ) {
				html = `<div class="xkit-toast-wrapper ${$container == null ? 'fixed' : ''} ${dismissible ? 'dismissible' : ''} ${type}">				
					  <div id="xkit-toast" class="toast fade show" role="alert" aria-live="assertive" aria-atomic="true">
						<div class="toast-header ${$container == null ? '' : 'd-none'}">
						  <strong class="me-auto">${title}</strong>
						  <button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Close"></button>
						</div>
						<div class="toast-body">
						  ${message}
						  ${footer}
						</div>
					  </div>
					</div>`
			} else {
				let color_class = '';
				let icon = '';

				switch ( type ) {
					case 'error':
						color_class = 'error'
						icon = `<span class="icon icon-circle-x">
								<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="currentColor" class="bi bi-x-circle" viewBox="0 0 16 16">
									<path d="M8 15A7 7 0 1 1 8 1a7 7 0 0 1 0 14zm0 1A8 8 0 1 0 8 0a8 8 0 0 0 0 16z"/>
									<path d="M4.646 4.646a.5.5 0 0 1 .708 0L8 7.293l2.646-2.647a.5.5 0 0 1 .708.708L8.707 8l2.647 2.646a.5.5 0 0 1-.708.708L8 8.707l-2.646 2.647a.5.5 0 0 1-.708-.708L7.293 8 4.646 5.354a.5.5 0 0 1 0-.708z"/>
								</svg>
							</span>`
						break;
					case 'success':
						color_class = 'success'
						icon = `<span class="icon icon-checked">
								<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="currentColor" class="bi bi-check2-circle" viewBox="0 0 16 16">
	                                <path d="M2.5 8a5.5 5.5 0 0 1 8.25-4.764.5.5 0 0 0 .5-.866A6.5 6.5 0 1 0 14.5 8a.5.5 0 0 0-1 0 5.5 5.5 0 1 1-11 0z"/>
	                                <path d="M15.354 3.354a.5.5 0 0 0-.708-.708L8 9.293 5.354 6.646a.5.5 0 1 0-.708.708l3 3a.5.5 0 0 0 .708 0l7-7z"/>
	                            </svg>
	                        </span>`
						break;
					case 'info':
						color_class = 'info'
						icon = `<span class="icon icon-info-circle">
								<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="currentColor" class="bi bi-info-circle" viewBox="0 0 16 16">
									<path d="M8 15A7 7 0 1 1 8 1a7 7 0 0 1 0 14zm0 1A8 8 0 1 0 8 0a8 8 0 0 0 0 16z"/>
									<path d="m8.93 6.588-2.29.287-.082.38.45.083c.294.07.352.176.288.469l-.738 3.468c-.194.897.105 1.319.808 1.319.545 0 1.178-.252 1.465-.598l.088-.416c-.2.176-.492.246-.686.246-.275 0-.375-.193-.304-.533L8.93 6.588zM9 4.5a1 1 0 1 1-2 0 1 1 0 0 1 2 0z"/>
								</svg>
							</span>`
						break;
					case 'warning':
						color_class = 'warning'
						icon = `<span class="icon icon-exclamation-diamond">
								<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="currentColor" class="bi bi-exclamation-diamond" viewBox="0 0 16 16">
									<path d="M6.95.435c.58-.58 1.52-.58 2.1 0l6.515 6.516c.58.58.58 1.519 0 2.098L9.05 15.565c-.58.58-1.519.58-2.098 0L.435 9.05a1.482 1.482 0 0 1 0-2.098L6.95.435zm1.4.7a.495.495 0 0 0-.7 0L1.134 7.65a.495.495 0 0 0 0 .7l6.516 6.516a.495.495 0 0 0 .7 0l6.516-6.516a.495.495 0 0 0 0-.7L8.35 1.134z"/>
									<path d="M7.002 11a1 1 0 1 1 2 0 1 1 0 0 1-2 0zM7.1 4.995a.905.905 0 1 1 1.8 0l-.35 3.507a.552.552 0 0 1-1.1 0L7.1 4.995z"/>
								</svg>
							</span>`
						break;
				}

				html = `<div class="xkit-toast-wrapper xkit-toast-simple-notifications xfacets-alert xfacets-alert-${color_class}">
								<div class="icon-wrapper">
									${icon}
								</div>
								<div class="text-wrapper">
									<span> ${message} </span>
								</div>
							</div>`
			}
		}

		let $toast = $( html );

		$toast.on( 'click', '.btn-confirm', function () {
			cb()
			removeToast( false )
		} )

		var removeToast = function ( fade = true ) {
			$( '.xkit-overlay' ).remove()
			if ( fade ) {
				$toast.fadeOut( 2000, function () {
					$( this ).remove();
				} );
			} else {
				$toast.remove();
			}

		}

		if ( $container == null ) {
			$container = $( document.body )
		}
		$container.prepend( $toast )

		if ( !dismissible ) {
			$( document.body ).append( overlay )
		}

		if ( fade ) {
			setTimeout( removeToast, fade )
		}
		$toast.on( 'click', '.btn-close, .btn-footer-close', function () {
			removeToast( false )
		} )
	},

	/**
	 * Remove all currently-shown toasts (and any modal overlay) from a container.
	 *
	 * @param {jQuery} [$container] Defaults to `document.body`.
	 */
	remove_toasts( $container = null ) {
		if ( $container == null ) {
			$container = $( document.body )
		}
		$( '.xkit-toast-wrapper', $container ).remove()
		$( '.xkit-overlay' ).remove()
	}
}