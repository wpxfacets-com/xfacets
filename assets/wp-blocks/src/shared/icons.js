/**
 * Shared SVG icons for XFacets Gutenberg blocks.
 *
 * Kept lightweight (plain JSX `<svg>` elements) so block registration and editor
 * surfaces share identical iconography without adding icon-pack dependencies.
 */

export const filterFormIcon = (
	<svg
		viewBox="0 0 24 24"
		width="24"
		height="24"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
		strokeLinecap="round"
		aria-hidden="true"
		focusable="false"
	>
		<path d="M4 6h16M7 12h10M10 18h4" />
	</svg>
);

export const searchResultsIcon = (
	<svg
		viewBox="0 0 24 24"
		width="24"
		height="24"
		fill="none"
		stroke="currentColor"
		strokeWidth="1.9"
		aria-hidden="true"
		focusable="false"
	>
		<rect x="3" y="3" width="7" height="7" rx="1.2" />
		<rect x="14" y="3" width="7" height="7" rx="1.2" />
		<rect x="3" y="14" width="7" height="7" rx="1.2" />
		<rect x="14" y="14" width="7" height="7" rx="1.2" />
	</svg>
);
