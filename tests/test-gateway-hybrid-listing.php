<?php
/** Real client/provider DTO boundary for the two planned operations and shared budget. */
require __DIR__ . '/test-gateway-client.php';
require_once dirname( __DIR__ ) . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';

$tests = array();

function wc_get_product( $id ) {
 if ( isset( $GLOBALS['hybrid_local_product_hook'] ) ) { ( $GLOBALS['hybrid_local_product_hook'] )(); }
 $state = $GLOBALS['hybrid_local_product_state'] ?? 'valid';
 if ( 42 === $id && 'missing' === $state ) return false;
 return new class($state,$id) {
  public function __construct(private string $state,private int $id) {}
  public function get_status(){return 42===$this->id&&'draft'===$this->state?'draft':'publish';}
  public function get_catalog_visibility(){return 42===$this->id&&in_array($this->state,array('hidden','catalog','search'),true)?$this->state:'visible';}
  public function is_visible(){return ! (42===$this->id&&'context_refused'===$this->state);}
  public function is_in_stock(){return ! (42===$this->id&&'outofstock'===$this->state);}
 };
}


/** Real-builder captured standard body, independent of the gateway factory. */
function hybrid_listing_body(): array {
 return json_decode( file_get_contents( __DIR__ . '/fixtures/submitted-storefront-body-v1.json' ), true );
}

/** Real transport/client with deterministic time, status and response ports; no sockets. */
function hybrid_listing_client( array &$calls, object $time, ?callable $after_ranking = null, ?callable $facet_reply = null ): XFacets_Gateway_Client {
 xfacets_gateway_reset();
 $GLOBALS['xfacets_gateway_options'][ \XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME ] = xfacets_gateway_committed_assignment();
 $transport = static function( $url, $args ) use ( &$calls, $time, $after_ranking, $facet_reply ) {
  $calls[] = array( 'url'=>$url, 'args'=>$args );
  if ( 'GET' === $args['method'] ) {
   $time->now += 1;
   $status=xfacets_gateway_committed_status();$status['capabilities']['submitted_hybrid_v1']=true;
   return array( 'response'=>array('code'=>200), 'body'=>json_encode($status) );
  }
  $payload=json_decode($args['body'],true);
  if ( 2 === $payload['query_contract_version'] ) {
   if ( null !== $after_ranking ) $after_ranking();
   return array( 'response'=>array('code'=>200),'body'=>file_get_contents(__DIR__.'/fixtures/submitted-search-hybrid-v2.json') );
  }
  if ( null !== $facet_reply ) return $facet_reply($payload);
  $reply=xfacets_gateway_search_response();$reply['language']='de';
  $reply['result']['hits']=array('total'=>array('value'=>0,'relation'=>'eq'),'hits'=>array());
  return array('response'=>array('code'=>200),'body'=>json_encode($reply));
 };
 return new XFacets_Gateway_Client($transport,new XFacets_Test_Gateway_Control_Plane(xfacets_gateway_entitlement(1700000300)),static fn()=>1700000000,true,new XFacets_Submitted_Search_Adapter(),static fn()=>(float)$time->now);
}

$tests['real_builder_profile_accepts_exact_shape_and_rejects_typed_aliases'] = static function():void {
 $policy=new XFacets_Submitted_Search_Adapter();$body=hybrid_listing_body();
 xfacets_true($policy->recognizes_storefront($body,'red trail shoes'),'Actual builder profile was refused.');
 foreach(array(
  static function(&$b){$b['post_filter']['bool']['must'][0]['term']['post_status']=true;},
  static function(&$b){$b['post_filter']['bool']['must_not'][0]['terms']['post_tax.product_visibility.slug']=array(true,true);},
  static function(&$b){$b['query']['bool']['minimum_should_match']=true;},
  static function(&$b){$b['query']['bool']['should'][0]['multi_match']['boost']='4';},
  static function(&$b){$b['size']=12;},
  static function(&$b){$b['from']=1;},
 )as$mutate){$bad=$body;$mutate($bad);xfacets_false($policy->recognizes_storefront($bad,'red trail shoes'),'A noncanonical profile entered the listing.');}
};
$tests['hybrid_uses_one_frozen_ranking_and_one_exact_lexical_facet_operation'] = static function():void {
 $calls=array();$time=(object)array('now'=>0.0);$client=hybrid_listing_client($calls,$time);
 $body=hybrid_listing_body();$pair=$client->search_submitted_listing($body,'de','red trail shoes');
 xfacets_false(is_wp_error($pair),'Two-operation listing failed.');
 xfacets_same('hybrid',$pair['ranking']['search']['mode'],'Ranking changed.');
 xfacets_same(0,$pair['facets']['result']['hits']['total']['value'],'Lexical zero was replaced by candidate count.');
 $posts=array_values(array_filter($calls,static fn($c)=>'POST'===$c['args']['method']));xfacets_count(2,$posts,'Wrong number of planned operations.');
 xfacets_same($body,json_decode($posts[0]['args']['body'],true)['body'],'Original ranking body changed.');
 $exact=$body;$exact['from']=0;$exact['size']=0;$exact['track_total_hits']=true;
 xfacets_same($exact,json_decode($posts[1]['args']['body'],true)['body'],'Facet request changed lexical constraints or aggs.');
 xfacets_same(1,json_decode($posts[1]['args']['body'],true)['query_contract_version'],'Facet read activated semantic work.');
};
$tests['late_second_operation_uses_only_remaining_budget_and_no_late_success'] = static function():void {
 $calls=array();$time=(object)array('now'=>0.0);$client=hybrid_listing_client($calls,$time,static function()use($time){$time->now=37.0;});
 $pair=$client->search_submitted_listing(hybrid_listing_body(),'de','red trail shoes');xfacets_false(is_wp_error($pair),'Remaining budget was discarded.');
 $posts=array_values(array_filter($calls,static fn($c)=>'POST'===$c['args']['method']));xfacets_same(3.0,$posts[1]['args']['timeout'],'Second operation obtained a fresh30s budget.');
 $calls=array();$time->now=0.0;$client=hybrid_listing_client($calls,$time,static function()use($time){$time->now=41.0;});
 xfacets_true(is_wp_error($client->search_submitted_listing(hybrid_listing_body(),'de','red trail shoes')),'An exhausted listing published success.');
 xfacets_count(1,array_filter($calls,static fn($c)=>'POST'===$c['args']['method']),'Expired listing dispatched another product operation.');
};
$tests['facet_failure_is_not_a_retry_and_client_budget_is_restored'] = static function():void {
 $calls=array();$time=(object)array('now'=>0.0);$client=hybrid_listing_client($calls,$time,null,static fn()=>array('response'=>array('code'=>503),'body'=>'{"error":{"code":"fixture_refused"}}'));
 xfacets_error($client->search_submitted_listing(hybrid_listing_body(),'de','red trail shoes'),'xfacets_gateway_fixture_refused','Facet error was hidden by a partial ranking.');
 xfacets_count(2,array_filter($calls,static fn($c)=>'POST'===$c['args']['method']),'Facet error caused a third attempt.');
 $time->now=500.0;$client->search_products(hybrid_listing_body(),'de');
 xfacets_same(30,end($calls)['args']['timeout'],'Reused client retained listing budget.');
};
$tests['fresh_assignment_drift_stops_before_the_facet_operation'] = static function():void {
 $calls=array();$time=(object)array('now'=>0.0);$client=hybrid_listing_client($calls,$time,static function(){ $GLOBALS['xfacets_gateway_options'][\XFacets\Indexables\XFacets_Index_Slot_Assignment::OPTION_NAME]=xfacets_gateway_committed_assignment(2); });
 xfacets_error($client->search_submitted_listing(hybrid_listing_body(),'de','red trail shoes'),'xfacets_gateway_assignment_changed','Cross-assignment facet pairing was accepted.');
 xfacets_count(1,array_filter($calls,static fn($c)=>'POST'===$c['args']['method']),'Assignment drift dispatched a cross-context second operation.');
};
$tests['hybrid_public_DTO_keeps_null_count_separate_from_zero_lexical_count'] = static function():void {
 $calls=array();$time=(object)array('now'=>0.0);$client=hybrid_listing_client($calls,$time);
 $request=new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();$request->search='red trail shoes';$request->submitted_search=$request->search;$request->query_dsl_body=hybrid_listing_body();
 $GLOBALS['xfacets_test_language_context']=array('language'=>'de','locale'=>'de_DE');
 $result=(new XFacets_Gateway_Product_Adapter($client,null,null,null,null,null,true))->search($request);
 xfacets_true($result instanceof \XFacets\Models\XFacets_Submitted_Listing,'Hybrid ranking entered the legacy DTO.');
 xfacets_same(null,$result->count,'Window count masqueraded as catalogue total.');xfacets_same(0,$result->lexical_facets->count,'Exact lexical zero was lost.');xfacets_count(2,$result->items,'Ranked IDs were discarded.');
};
$tests['missing_nonpublic_or_context_hidden_products_refuse_the_whole_ranking'] = static function():void {
 foreach(array('missing','draft','hidden','catalog','search','context_refused','outofstock')as$state){
  $calls=array();$time=(object)array('now'=>0.0);$client=hybrid_listing_client($calls,$time);$GLOBALS['hybrid_local_product_state']=$state;$GLOBALS['xfacets_gateway_options']['woocommerce_hide_out_of_stock_items']='yes';
  $request=new \XFacets\Models\CacheServers\XFacets_Cache_Server_Req();$request->search='red trail shoes';$request->submitted_search=$request->search;$request->query_dsl_body=hybrid_listing_body();$GLOBALS['xfacets_test_language_context']=array('language'=>'de','locale'=>'de_DE');
  $result=(new XFacets_Gateway_Product_Adapter($client,null,null,null,null,null,true))->search($request);
  xfacets_error($result,'xfacets_submitted_products_unavailable','A ranked product was silently removed:'.$state);
  xfacets_count(2,array_filter($calls,static fn($c)=>'POST'===$c['args']['method']),'Render refusal requested replacement products.');
 }
 $GLOBALS['hybrid_local_product_state']='valid';
};
if ( realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
 xfacets_run($tests,'hybrid listing operation tests');
}
