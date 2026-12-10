// Admin-wide jQuery UI wiring: settings page tabs (synced to the URL's `tab` param),
// tooltips, checkbox/radio widgets, the filter-mode toggle, and expandable table detail rows.
// (The filter-form editor's modal and drag-to-reorder table moved to the Vue app.)
jQuery(document).ready( function($) {

	// <editor-fold desc="tabs">
	$( ".xfacets #tabs" ).tabs({
		activate: function( event, ui ) {
			let tab = ui.newTab.index()

			const url = new URL( location );
			url.searchParams.set( "tab", tab );

			history.pushState( { tab }, "", url );

			$( '#tab_index', ".xfacets" ).val( tab )
		}
	});
	let get_url_tab = function(){
		const url = new URL(location);
		let url_tab = Number( url.searchParams.get( "tab" ) ) || 0
		return url_tab
	}
	$( ".xfacets #tabs" ).tabs( "option", "active", get_url_tab() );
	// </editor-fold>

	XKIT_Utils.init_tooltips()
	// let $progressbar_selector = $('.xfacets-sync-progress');

	// $progressbar_selector.progressbar({ value: 0 });

	//Set the progress bar disabled in case the user cancels the progress.
	//$progressbar_selector.progressbar( "option", "disabled", true );

	$( ".xfacets-checkboxradio input" ).checkboxradio({
		icon: false
	});
	$( ".xfacets-checkboxradio" ).controlgroup();

	// The filter-form editor's modal and drag-to-reorder table are now handled by the Vue app
	// (assets/vue/src/apps/admin/filter-forms-admin.js), so the old jQuery UI `.dialog()` / `.sortable()`
	// wiring that used to live here has been removed.

	$('.filter-mode-wrapper input').change(function(){
		$(this).parents('td').find('#wp-query-mode-settings-wrapper, #elastic-search-mode-settings-wrapper').hide();

		if ( $(this).is(':checked') ) {
			$(this).parents('td').find('#'+$(this).val()+'-mode-settings-wrapper').show();
		}
	});

	$('a.expand-details-row, tr.expand-details-row').click(function(){
		let $parent_row = $(this).is('tr') ? $(this) : $(this).parents('tr');
		let $parent_table = $(this).parents('table');
		let is_active = $parent_row.hasClass('active');

		$parent_table.find('tr').removeClass('active');

		if ( ! is_active ) {
			$parent_row.next('tr.details').addClass('active');
			$parent_row.addClass('active');
		}
	});

	$('input[name="filter-mode"]').on('change', function(){
		if ( 'elastic-search' === $(this).val() ) {
			$('.elastic-mode-settings-wrapper').removeClass('d-none');
		} else {
			$('.elastic-mode-settings-wrapper').addClass('d-none');
		}
	});

	// Import/export buttons need no JS wiring here: the import button has its own inline
	// onclick (toggles #xfacets-import-forms) and the export button is a plain link.
})
