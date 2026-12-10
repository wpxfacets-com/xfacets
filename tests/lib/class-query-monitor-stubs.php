<?php
/**
 * Minimal stand-ins for the Query Monitor base classes the XFacets panel extends.
 *
 * Only the surface `class-xfacets-debug-controller.php` actually touches is reproduced, and it
 * mirrors Query Monitor 4.0.7: `QM_Collector::$data` is a dynamic-property DTO, `id()` prefixes
 * the raw id with `qm-`, and `menu()` reports the *unprefixed* id as the panel key — which is
 * what makes the container element `#qm-xfacets-container`.
 *
 * Declared lazily so a test can first assert the "Query Monitor is not installed" path.
 *
 * @package XFacets/Tests
 */

namespace {

	function xfacets_declare_query_monitor_stubs(): void {
		if ( class_exists( 'QM_Collectors' ) ) {
			return;
		}

		eval(
			'
			#[\AllowDynamicProperties]
			class QM_Data_Fallback {}

			abstract class QM_Collector {
				public $data;
				public $id = "";
				public $concerned_filters = array();
				public $concerned_actions = array();

				public function __construct() {
					$this->data = new QM_Data_Fallback();
				}

				final public function id() {
					return "qm-" . $this->id;
				}

				public function process() {}
			}

			abstract class QM_Output {
				public $collector;

				public function __construct( QM_Collector $collector ) {
					$this->collector = $collector;
				}

				abstract public function get_output();

				public function get_collector() {
					return $this->collector;
				}
			}

			abstract class QM_Output_Html extends QM_Output {
				public static $client_side_rendered = false;

				public function get_output() {
					ob_start();
					$this->output();

					return (string) ob_get_clean();
				}

				protected function menu( array $args ) {
					return array_merge(
						array( "id" => $this->collector->id, "panel" => $this->collector->id ),
						$args
					);
				}
			}

			abstract class QM_Output_Headers extends QM_Output {
				public function output() {
					foreach ( $this->get_output() as $key => $value ) {
						$GLOBALS["xfacets_test_headers"][ "X-QM-" . $this->collector->id . "-" . str_replace( "_", "-", $key ) ] = $value;
					}
				}
			}

			class QM_Collectors {
				public static $items = array();

				public static function add( $collector ) {
					self::$items[ $collector->id ] = $collector;
				}

				public static function get( $id ) {
					return self::$items[ $id ] ?? null;
				}
			}
			'
		);
	}
}
