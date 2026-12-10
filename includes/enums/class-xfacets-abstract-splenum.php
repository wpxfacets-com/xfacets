<?php
/**
 * Enum base class.
 *
 * @package XFacets/Enums
 */

namespace XFacets\Enums;

defined( 'ABSPATH' ) || exit;

/**
 * Pre-native-enum "enum" base class: subclasses declare their values as class constants
 * (e.g. `const TAXONOMY = 'taxonomy';`), and this base provides validation and name/value
 * lookups via reflection. Constants are reflected once per subclass and cached in
 * `$constCacheArray` for the life of the request.
 */
abstract class XFacets_Abstract_SPLEnum {
	// If no value is given during object construction this value is used
	const __default = '';

	private static $constCacheArray = null;

	/**
	 * Get all of the calling subclass's constants as `[name => value]`, reflected once and cached.
	 *
	 * @return array
	 */
	public static function getConstants() {
		if ( self::$constCacheArray == null ) {
			self::$constCacheArray = array();
		}
		$calledClass = get_called_class();
		if ( ! array_key_exists( $calledClass, self::$constCacheArray ) ) {
			$reflect                               = new \ReflectionClass( $calledClass );
			self::$constCacheArray[ $calledClass ] = $reflect->getConstants();
		}
		return self::$constCacheArray[ $calledClass ];
	}

	/**
	 * Whether `$name` is one of the subclass's constant names.
	 *
	 * @param string $name
	 * @param bool   $strict Case-sensitive match. Default false (case-insensitive).
	 *
	 * @return bool
	 */
	public static function isValidName( $name, $strict = false ) {
		$constants = self::getConstants();

		if ( $strict ) {
			return array_key_exists( $name, $constants );
		}

		$keys = array_map( 'strtolower', array_keys( $constants ) );
		return in_array( strtolower( $name ), $keys );
	}

	/**
	 * Whether `$value` matches one of the subclass's constant values.
	 *
	 * @param mixed $value
	 * @param bool  $strict Use strict (`===`) comparison. Default true.
	 *
	 * @return bool
	 */
	public static function isValidValue( $value, $strict = true ) {
		$values = array_values( self::getConstants() );
		return in_array( $value, $values, $strict );
	}

	/**
	 * Get a constant's value by its name.
	 *
	 * @param string $name
	 *
	 * @return mixed|false False if `$name` isn't a valid constant name.
	 */
	public static function fromString( $name ) {
		if ( self::isValidName( $name, $strict = true ) ) {
			$constants = self::getConstants();
			return $constants[ $name ];
		}

		return false;
	}

	/**
	 * Get a constant's name by its value.
	 *
	 * @param mixed $value
	 *
	 * @return string|false False if `$value` isn't a valid constant value.
	 */
	public static function toString( $value ) {
		if ( self::isValidValue( $value, $strict = true ) ) {
			return array_search( $value, self::getConstants() );
		}

		return false;
	}
}
