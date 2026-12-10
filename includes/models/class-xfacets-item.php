<?php
/**
 * Generic id/label value object.
 *
 * @package XFacets/Models
 */

namespace XFacets\Models;

defined( 'ABSPATH' ) || exit;

/**
 * A simple id/label pair used to build option lists for the admin UI
 * (facet sources, display types, etc. — see `includes/xfacets-data.php`).
 *
 * @since 1.0.0
 */
class XFacets_Item implements \JsonSerializable {
	/** @var int|string|null $id */
	private $id;

	/** @var string $name */
	private $name;

	/** @var string $code */
	private $code;

	/**
	 * @param int|string|null $id
	 * @param string          $name
	 * @param string          $code
	 */
	public function __construct( $id = null, $name = '', $code = '' ) {
		$this->id   = $id;
		$this->name = $name;
		$this->code = $code;
	}


	/**
	 * @return array
	 */
	public function jsonSerialize(): array {
		return array(
			'id'   => $this->get_id(),
			'name' => $this->get_name(),
			'code' => $this->get_code(),
		);
	}

	/**
	 * Get the item's optional secondary code (unused by any built-in option list; available for extensions).
	 *
	 * @return string
	 */
	public function get_code() {
		return $this->code;
	}

	/**
	 * @param string $code
	 */
	public function set_code( $code ) {
		$this->code = $code;
	}

	/**
	 * Get the item's id, coerced to `0` if it was never set.
	 *
	 * @return int|string
	 */
	public function get_id() {
		return empty( $this->id ) ? 0 : $this->id;
	}

	/**
	 * @param int|string $id
	 */
	public function set_id( $id ) {
		$this->id = $id;
	}

	/**
	 * Get the item's display label.
	 *
	 * @return string
	 */
	public function get_name() {
		return $this->name;
	}

	/**
	 * @param string $name
	 */
	public function set_name( $name ) {
		$this->name = $name;
	}
}
