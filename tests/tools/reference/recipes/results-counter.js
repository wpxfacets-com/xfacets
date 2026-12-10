let lastRequestId = null;

document.addEventListener( 'xfacets:results-updated', ( event ) => {
	// One event arrives per results container; act once per listing.
	if ( event.detail.requestId === lastRequestId ) {
		return;
	}
	lastRequestId = event.detail.requestId;

	const counter = document.querySelector( '.my-product-counter' );
	if ( counter ) {
		counter.textContent = 0 === event.detail.count
			? 'No products match'
			: event.detail.count + ' products';
	}
} );
