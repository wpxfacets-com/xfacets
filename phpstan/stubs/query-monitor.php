<?php
/**
 * Minimal stubs for Query Monitor, which is an optional third-party plugin with no stub package.
 *
 * tests/lib/class-query-monitor-stubs.php cannot serve this purpose: it declares its classes lazily
 * inside a function so a test can first assert the "Query Monitor is not installed" path, and
 * PHPStan only sees declarations at file scope.
 *
 * Mirrors Query Monitor 4.0.7 — only the surface class-xfacets-debug-controller.php touches.
 */

abstract class QM_Collector {

	/** @var object */
	public $data;

	/** @var string */
	public $id;

	/** @return string */
	public function id() {}

	/** @return string */
	public function name() {}

	/** @return void */
	public function process() {}
}

class QM_Collectors {

	/** @return void */
	public static function add( QM_Collector $collector ) {}

	/** @return QM_Collector|null */
	public static function get( string $id ) {}
}

/**
 * @template TCollector of QM_Collector
 */
abstract class QM_Output {

	/** @var TCollector */
	protected $collector;

	/** @param TCollector $collector */
	public function __construct( QM_Collector $collector ) {}

	/** @return TCollector */
	public function get_collector() {}

	/** @return void */
	public function output() {}
}

/**
 * @template TCollector of QM_Collector
 * @extends QM_Output<TCollector>
 */
abstract class QM_Output_Html extends QM_Output {

	/** @return array<string,mixed> */
	public function admin_menu( array $menu ) {}

	/** @return array<string,mixed> */
	public function menu( array $menu ) {}

	/** @return void */
	protected function before_tabular_output( $id = null, $title = null ) {}

	/** @return void */
	protected function after_tabular_output() {}
}

/**
 * @template TCollector of QM_Collector
 * @extends QM_Output<TCollector>
 */
abstract class QM_Output_Headers extends QM_Output {
}
