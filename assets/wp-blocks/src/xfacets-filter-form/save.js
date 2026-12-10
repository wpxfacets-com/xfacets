/**
 * This block is fully server-rendered (see `render.php`, driven by `block.json`'s `render`),
 * so nothing needs to be serialized into `post_content` — `null` avoids saving stale static
 * markup that never actually gets displayed.
 *
 * @see https://developer.wordpress.org/block-editor/reference-guides/block-api/block-edit-save/#save
 *
 * @return {null}
 */
export default function save() {
	return null;
}
