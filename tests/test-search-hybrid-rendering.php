<?php
/** Unknown-count Woo rendering contexts: restore caller state, keep ordering, and bound window links. */
define('ABSPATH',dirname(__DIR__,4).'/');
require __DIR__.'/lib/assertions.php';
require dirname(__DIR__).'/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require dirname(__DIR__).'/includes/models/class-xfacets-submitted-listing.php';
$GLOBALS['render_hooks']=array();
function render_key($callback){return is_object($callback)?spl_object_hash($callback):(is_array($callback)?implode('::',$callback):$callback);}
function add_action($hook,$callback,$priority=10,$args=1){$GLOBALS['render_hooks'][$hook][$priority][render_key($callback)]=$callback;return true;}
function add_filter(...$args){return add_action(...$args);}
function has_action($hook,$callback){$rows=$GLOBALS['render_hooks'][$hook]??array();ksort($rows);foreach($rows as$p=>$calls)if(isset($calls[render_key($callback)]))return $p;return false;}
function remove_filter($hook,$callback,$priority=10){return remove_action($hook,$callback,$priority);}
function remove_action($hook,$callback,$priority=10){unset($GLOBALS['render_hooks'][$hook][$priority][render_key($callback)]);return true;}
function apply_filters($hook,$value,...$args){return $value;}
function wc_setup_loop($args){$GLOBALS['woocommerce_loop']=array_merge($GLOBALS['woocommerce_loop']??array(),$args);}
function wc_get_default_products_per_row(){return 4;}
function xfacets_get_requested_page(){return $GLOBALS['render_requested_page']??1;}
function xfacets_get_products_per_page(){return $GLOBALS['render_requested_limit']??10;}
function xfacets_get_facet_prefix(){return 'f_';}
function xfacets_get_requested_sort(){return 'relevance-desc';}
function xfacets_get_search_bar_results_page_status(){return array('url'=>'https://shop.test/store/?add-to-cart=123');}
function is_wp_error($value){return false;}
function __($value,$domain=null){return $value;}
function esc_html__($value,$domain=null){return $value;}
function esc_attr__($value,$domain=null){return $value;}
function esc_attr($value){return $value;}
function wp_slash($value){return $value;}
function wp_die($message,$title,$args){throw new RuntimeException('ordering unavailable', $args['response']);}
function wp_kses_post($value){return $value;}
function remove_query_arg($keys,$url=false){$GLOBALS['render_removed_page_keys']=$keys;return 'https://shop.test/store/';}
function add_query_arg(...$args){if(is_array($args[0])){$GLOBALS['render_public_query_args']=$args[0];return 'https://shop.test/store/?xfacets_q=synthetic&lang=en&f_sort=relevance-desc';}$GLOBALS['render_link_base']=$args[2];return $args[2].'&f_paged=%#%';}
function paginate_links($args){$GLOBALS['render_pagination']=$args;return '<ul class="page-numbers"><li>window</li></ul>';}
function wc_review_ratings_enabled(){return true;}
function wc_get_template($name,$args){unset($args['catalog_orderby_options']['relevance']);$GLOBALS['render_ordering']=array($name,$args);$GLOBALS['render_ordering_get']=$_GET;if(!empty($GLOBALS['render_ordering_throw']))throw new RuntimeException('controlled ordering failure');echo !empty($GLOBALS['render_ordering_invalid'])?'<form><select name="custom"></select></form>':'<form class="woocommerce-ordering"><select name="orderby" class="orderby"></select></form>';}
require dirname(__DIR__).'/includes/extensions/class-xfacets-woocommerce.php';

function render_fixture(int $available=2,int $from=0,int $size=10): \XFacets\Models\XFacets_Submitted_Listing {
 $returned=min($size,max(0,$available-$from));
 $hits=array_fill(0,$returned,array('_source'=>array('post_id'=>41)));
 return new \XFacets\Models\XFacets_Submitted_Listing(array('result'=>array('hits'=>array('hits'=>$hits)),'search'=>array('mode'=>'hybrid','reason'=>null,'window'=>array('limit'=>100,'available'=>$available,'returned'=>$returned,'has_more'=>$from+$returned<$available,'catalogue_total'=>null))),(static function(){$result=new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();$result->search_language='en';return $result;})(),$from,$size,'synthetic');
}
function render_baseline():array {
 $GLOBALS['wp_query']=(object)array('found_posts'=>88,'max_num_pages'=>9,'posts_per_page'=>10,'page'=>1);
 $GLOBALS['woocommerce_loop']=array('total'=>88,'custom'=>'preserved','per_page'=>10);
 foreach(array('woocommerce_result_count'=>array('woocommerce_before_shop_loop',21),'woocommerce_catalog_ordering'=>array('woocommerce_before_shop_loop',32),'woocommerce_pagination'=>array('woocommerce_after_shop_loop',11),'wc_no_products_found'=>array('woocommerce_no_products_found',12))as$callback=>$hook)add_action($hook[0],$callback,$hook[1]);
 return array($GLOBALS['woocommerce_loop'],clone $GLOBALS['wp_query']);
}
$tests=array();
$tests['hybrid_scope_restores_exact_query_loop_and_callbacks_after_failure']=static function():void {
 [$loop,$query]=render_baseline();$original_post=(object)array('ID'=>91);$GLOBALS['post']=$original_post;$context=XFacets_Woocommerce::begin_submitted_render(render_fixture());
 try{$GLOBALS['post']=(object)array('ID'=>92);xfacets_same(null,$GLOBALS['woocommerce_loop']['total'],'Candidate count entered Woo total.');xfacets_same(false,has_action('woocommerce_before_shop_loop','woocommerce_result_count'),'Native exact-count callback survived.');throw new RuntimeException('controlled render failure');}
 catch(RuntimeException $error){xfacets_same('controlled render failure',$error->getMessage(),'Wrong failure.');}
 finally{XFacets_Woocommerce::restore_submitted_render($context);}
 xfacets_true($GLOBALS['post']===$original_post,'Caller post reference leaked after exception.');xfacets_same($loop,$GLOBALS['woocommerce_loop'],'Caller loop state leaked.');xfacets_same(get_object_vars($query),get_object_vars($GLOBALS['wp_query']),'Caller query state leaked.');xfacets_false(XFacets_Woocommerce::has_submitted_listing(),'Caller retained hybrid mode.');xfacets_same(21,has_action('woocommerce_before_shop_loop','woocommerce_result_count'),'Original callback priority was not restored.');
};
$tests['nested_lexical_query_and_render_do_not_clear_outer_hybrid_context']=static function():void {
 render_baseline();$outer=XFacets_Woocommerce::begin_submitted_render(render_fixture());$outer_loop=$GLOBALS['woocommerce_loop'];
 $lexical=new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();$lexical->count=7;
 XFacets_Woocommerce::set_woocommerce_loop_from_page_facets($lexical);xfacets_same($outer_loop,$GLOBALS['woocommerce_loop'],'Nested query replaced outer loop.');
 $GLOBALS['render_requested_page']=3;$GLOBALS['render_requested_limit']=20;$inner=XFacets_Woocommerce::begin_submitted_render(null);XFacets_Woocommerce::set_woocommerce_loop_from_page_facets($lexical);xfacets_same(7,$GLOBALS['woocommerce_loop']['total'],'Nested lexical rendering was suppressed.');
 XFacets_Woocommerce::restore_submitted_render($inner);xfacets_true(XFacets_Woocommerce::has_submitted_listing(),'Outer hybrid mode lost.');xfacets_same($outer_loop,$GLOBALS['woocommerce_loop'],'Outer hybrid loop was not restored.');xfacets_same(10,$GLOBALS['wp_query']->posts_per_page,'Nested limit leaked.');xfacets_same(1,$GLOBALS['wp_query']->page,'Nested page leaked.');xfacets_same(false,has_action('woocommerce_before_shop_loop','woocommerce_result_count'),'Nested exact callback leaked outward.');
 XFacets_Woocommerce::restore_submitted_render($outer);unset($GLOBALS['render_requested_page'],$GLOBALS['render_requested_limit']);
};
$tests['hybrid_ordering_reuses_native_template_without_fabricating_total']=static function():void {
 render_baseline();$_GET=array('f_paged'=>2,'f_page'=>2,'f_sort'=>'relevance','orderby'=>'price','add-to-cart'=>91);$original_get=$_GET;$scope=XFacets_Woocommerce::begin_submitted_render(render_fixture());ob_start();XFacets_Woocommerce::submitted_ordering();$html=ob_get_clean();
 xfacets_contains('woocommerce-ordering',$html,'Existing sort control disappeared.');xfacets_contains('name="f_sort"',$html,'Native form order never reaches the existing normalized sort parser.');xfacets_same(array('xfacets_q'=>'synthetic','f_page'=>1,'lang'=>'en'),$GLOBALS['render_ordering_get'],'Native ordering retained stale page/sort or side-effect fields.');xfacets_same($original_get,$_GET,'Ordering leaked its query-field view.');xfacets_same('loop/orderby.php',$GLOBALS['render_ordering'][0],'A competing ordering template was introduced.');xfacets_true(isset($GLOBALS['render_ordering'][1]['catalog_orderby_options']['price']),'Price sorting disappeared.');xfacets_same('relevance-desc',$GLOBALS['render_ordering'][1]['orderby'],'Current hybrid order was mislabeled.');xfacets_same('Search relevance',$GLOBALS['render_ordering'][1]['catalog_orderby_options']['relevance-desc'],'A theme removing the generic relevance option hid current ranking.');xfacets_same(null,$GLOBALS['woocommerce_loop']['total'],'Ordering manufactured a count.');XFacets_Woocommerce::restore_submitted_render($scope);
};
$tests['native_ordering_restores_query_fields_and_buffers_on_template_failure']=static function():void {
 render_baseline();$_GET=array('f_paged'=>2,'orderby'=>'price');$original=$_GET;$scope=XFacets_Woocommerce::begin_submitted_render(render_fixture());$level=ob_get_level();$GLOBALS['render_ordering_throw']=true;
 try{XFacets_Woocommerce::submitted_ordering();throw new RuntimeException('Expected ordering failure.');}catch(RuntimeException $error){xfacets_same('controlled ordering failure',$error->getMessage(),'Wrong ordering failure.');}finally{unset($GLOBALS['render_ordering_throw']);XFacets_Woocommerce::restore_submitted_render($scope);}
 xfacets_same($original,$_GET,'Failed ordering leaked its query-field view.');xfacets_same($level,ob_get_level(),'Failed ordering leaked a buffer.');
};
$tests['unsupported_ordering_override_fails_closed_after_restoring_query_fields']=static function():void {
 render_baseline();$_GET=array('f_paged'=>2);$original=$_GET;$scope=XFacets_Woocommerce::begin_submitted_render(render_fixture());$GLOBALS['render_ordering_invalid']=true;
 try{XFacets_Woocommerce::submitted_ordering();throw new RuntimeException('Expected unavailable ordering.');}catch(RuntimeException $error){xfacets_same(503,$error->getCode(),'An incompatible select rendered silently.');}finally{unset($GLOBALS['render_ordering_invalid']);XFacets_Woocommerce::restore_submitted_render($scope);}
 xfacets_same($original,$_GET,'Unsupported ordering leaked query fields.');
};
$tests['window_navigation_and_empty_text_do_not_claim_catalogue_totals']=static function():void {
 render_baseline();$scope=XFacets_Woocommerce::begin_submitted_render(render_fixture(100,90,10));ob_start();XFacets_Woocommerce::submitted_result_count();XFacets_Woocommerce::submitted_pagination();$html=ob_get_clean();xfacets_contains('Catalogue total is unavailable.',$html,'Unknown total was hidden.');xfacets_same(10,$GLOBALS['render_pagination']['total'],'Unreachable candidate page advertised.');xfacets_same(10,$GLOBALS['render_pagination']['current'],'Wrong final candidate page.');xfacets_same(array('f_page','f_paged','rest_route','add-to-cart','_wpnonce'),$GLOBALS['render_removed_page_keys'],'A stale higher-priority page parameter survived.');xfacets_same('https://shop.test/store/?xfacets_q=synthetic&lang=en&f_sort=relevance-desc',$GLOBALS['render_link_base'],'Other ranking context was dropped.');xfacets_same(array('xfacets_q'=>'synthetic','lang'=>'en','f_sort'=>'relevance-desc'),$GLOBALS['render_public_query_args'],'REST or side-effect arguments leaked into public navigation.');XFacets_Woocommerce::restore_submitted_render($scope);
 $scope=XFacets_Woocommerce::begin_submitted_render(render_fixture(0));ob_start();XFacets_Woocommerce::submitted_empty_window();$html=ob_get_clean();xfacets_contains('this search window',$html,'Empty window claimed no catalogue matches.');xfacets_same(null,$GLOBALS['woocommerce_loop']['total'],'Empty window became exact catalogue zero.');XFacets_Woocommerce::restore_submitted_render($scope);
};
$tests['render_scope_preserves_absent_dynamic_query_fields_and_query_identity']=static function():void {
 render_baseline();unset($GLOBALS['post']);unset($GLOBALS['wp_query']->page,$GLOBALS['wp_query']->posts_per_page);$original=$GLOBALS['wp_query'];$scope=XFacets_Woocommerce::begin_submitted_render(render_fixture());$GLOBALS['post']=(object)array('ID'=>92);$GLOBALS['wp_query']->page=8;$GLOBALS['wp_query']->posts_per_page=20;$GLOBALS['wp_query']=(object)array('found_posts'=>500);XFacets_Woocommerce::restore_submitted_render($scope);xfacets_false(array_key_exists('post',$GLOBALS),'Absent caller post became a fabricated global.');xfacets_true($GLOBALS['wp_query']===$original,'Caller query reference was lost.');xfacets_false(property_exists($original,'page'),'Absent caller page became a fabricated field.');xfacets_false(property_exists($original,'posts_per_page'),'Absent caller limit became a fabricated field.');
};
$tests['wide_window_final_page_and_empty_window_keep_truthful_navigation'] = static function (): void {
 foreach ( array( array( 100, 96, 4, 3 ), array( 99, 96, 3, 3 ), array( 96, 96, 0, 2 ) ) as list( $available, $from, $returned, $pages ) ) {
  render_baseline(); $listing = render_fixture( $available, $from, 48 );
  $scope = XFacets_Woocommerce::begin_submitted_render( $listing );
  try {
   ob_start(); XFacets_Woocommerce::submitted_pagination(); $html = ob_get_clean();
   xfacets_same( $pages, $GLOBALS['render_pagination']['total'], 'Final partial page was dropped or invented.' );
   xfacets_same( 3, $GLOBALS['render_pagination']['current'], 'Final page offset changed.' );
   xfacets_count( $returned, $listing->items, 'Partial slice item count changed.' );
   xfacets_same( null, $GLOBALS['woocommerce_loop']['total'], 'Wide window became an exact catalogue total.' );
  } finally { XFacets_Woocommerce::restore_submitted_render( $scope ); }
 }
};
xfacets_run($tests,'hybrid Woo rendering tests');
