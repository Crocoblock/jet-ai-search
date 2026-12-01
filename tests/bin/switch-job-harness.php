<?php
// Standalone harness for the STORE-001 switching job with fake backends and a fake wpdb.
// Run from the plugin root: php tests/bin/switch-job-harness.php .
define( 'WPINC', 'wp-includes' );
define( 'ABSPATH', '/tmp/' ); define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['hooks'] = [];
$GLOBALS['now_offset'] = 0;

class WP_Error { public $code; public $message; public $data;
	function __construct( $c = '', $m = '', $d = null ) { $this->code = $c; $this->message = $m; $this->data = $d; }
	function get_error_message() { return $this->message; } }
class WP_Post { public $ID; public $post_type = 'post'; public $post_status = 'publish'; public $post_password = '';
	function __construct( $a ) { foreach ( $a as $k => $v ) $this->$k = $v; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function __( $s ) { return $s; }
function _n( $a, $b, $n ) { return 1 === $n ? $a : $b; }
function absint( $v ) { return abs( (int) $v ); }
function maybe_serialize( $v ) { return ( is_array( $v ) || is_object( $v ) ) ? serialize( $v ) : $v; }
function maybe_unserialize( $v ) { if ( is_string( $v ) && preg_match( '/^(a|O|s|i|b):/', $v ) ) { $u = @unserialize( $v ); return false === $u && 'b:0;' !== $v ? $v : $u; } return $v; }
function wp_cache_delete() { return true; }
function wp_generate_password( $n ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
function get_current_blog_id() { return 1; }
function add_action( $h, $cb ) { $GLOBALS['hooks'][ $h ][] = $cb; }
function do_action( $h, ...$a ) { $GLOBALS['actions'][] = [ $h, $a ]; }
function wp_is_post_revision() { return false; }
function wp_is_post_autosave() { return false; }
function get_post( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ] : null; }
function dbDelta( $sql ) { if ( preg_match( '/CREATE TABLE (\S+)/', $sql, $m ) ) $GLOBALS['wpdb']->tables[ $m[1] ] = true; }
function get_option( $n, $d = false ) { $o = $GLOBALS['wpdb']->opts; return array_key_exists( $n, $o ) ? maybe_unserialize( $o[ $n ] ) : $d; }
function update_option( $n, $v ) { $GLOBALS['wpdb']->opts[ $n ] = maybe_serialize( $v ); return true; }
function delete_option( $n ) { unset( $GLOBALS['wpdb']->opts[ $n ] ); return true; }

class Fake_WPDB {
	public $prefix = 'wp_'; public $options_table = 'wp_options'; public $opts = []; public $options = "wp_options"; public $tables = [];
	public $log = []; public $log_id = 0; public $last_error = ''; public $prepared = [];
	public $posts = 'wp_posts';
	
	function esc_like( $s ) { return $s; }
	function get_charset_collate() { return ''; }
	function prepare( $q, ...$args ) { if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0]; $k = 'PREP#' . count( $this->prepared ); $this->prepared[ $k ] = [ $q, array_values( $args ) ]; return $k; }
	private function un( $k ) { return isset( $this->prepared[ $k ] ) ? $this->prepared[ $k ] : [ $k, [] ]; }
	function query( $k ) { list( $q, $a ) = $this->un( $k );
		if ( 0 === strpos( $q, 'DO RELEASE_LOCK' ) ) return 1;
		if ( 0 === strpos( $q, 'INSERT IGNORE INTO wp_options' ) ) { if ( array_key_exists( $a[0], $this->opts ) ) return 0; $this->opts[ $a[0] ] = $a[1]; return 1; }
		if ( 0 === strpos( $q, 'DELETE FROM wp_options' ) ) { if ( isset( $this->opts[ $a[0] ] ) && $this->opts[ $a[0] ] === $a[1] ) { unset( $this->opts[ $a[0] ] ); return 1; } return 0; }
		if ( 0 === strpos( $q, 'UPDATE wp_options' ) ) { if ( isset( $this->opts[ $a[1] ] ) && $this->opts[ $a[1] ] === $a[2] ) { $changed = $a[0] !== $a[2]; $this->opts[ $a[1] ] = $a[0]; return $changed ? 1 : 0; } return 0; } // MySQL counts changed rows only
		throw new Exception( 'query? ' . $q ); }
	function get_results( $k ) { list( $q, $a ) = $this->un( $k );
		if ( false !== strpos( $q, 'SELECT option_name, option_value' ) ) { $r = []; foreach ( $a as $n ) if ( array_key_exists( $n, $this->opts ) ) $r[] = [ 'option_name' => $n, 'option_value' => $this->opts[ $n ] ]; return $r; }
		if ( false !== strpos( $q, 'SELECT ID, op, post_id' ) ) { $r = []; foreach ( $this->log as $row ) if ( $row['token'] === $a[0] && $row['ID'] > $a[1] ) $r[] = $row; return array_slice( $r, 0, $a[2] ); }
		throw new Exception( 'get_results? ' . $q ); }
	function get_var( $k ) { list( $q, $a ) = $this->un( $k );
		if ( 0 === strpos( $q, 'SHOW TABLES' ) ) return isset( $this->tables[ $a[0] ] ) ? $a[0] : null;
		if ( 0 === strpos( $q, 'SELECT GET_LOCK' ) ) return '1';
		if ( false !== strpos( $q, 'COUNT(*)' ) ) return count( $this->scope( $a, 0 ) );
		throw new Exception( 'get_var? ' . $q ); }
	function get_col( $k ) { list( $q, $a ) = $this->un( $k ); $limit = array_pop( $a ); $after = array_pop( $a ); return array_slice( $this->scope( $a, $after ), 0, $limit ); }
	function scope( $types, $after ) { $ids = []; foreach ( $GLOBALS['posts'] as $p ) if ( in_array( $p->post_type, $types, true ) && 'publish' === $p->post_status && '' === $p->post_password && $p->ID > $after ) $ids[] = $p->ID; sort( $ids ); return $ids; }
	function insert( $t, $d ) { if ( empty( $this->tables[ $t ] ) || ! empty( $GLOBALS['log_broken'] ) ) return false; $d['ID'] = ++$this->log_id; $this->log[] = $d; return 1; }
	function delete( $t, $w ) { $this->log = array_values( array_filter( $this->log, function ( $r ) use ( $w ) { return $r['token'] !== $w['token']; } ) ); return 1; }
}
$GLOBALS['wpdb'] = new Fake_WPDB();
$GLOBALS['posts'] = [];

$root = $argv[1];
foreach ( [ 'adapter', 'index-interface', 'target-lifecycle', 'registry', 'switch-log', 'coordinated-index', 'switch-job' ] as $f ) require $root . '/includes/vector-index/' . $f . '.php';
// The job reads the job dimension through Data (API-002).
require $root . '/includes/settings.php'; require $root . '/includes/data.php';

use JET_AI_Search\Vector_Index as V;

class Store { public $posts = []; public $broken = false; }
class Fake_Index implements V\Index_Interface {
	public $s; function __construct( Store $s ) { $this->s = $s; }
	function replace_post_fragments( $id, array $f ) { if ( $this->s->broken ) return new WP_Error( 'x', 'broken' ); if ( ! $f ) { unset( $this->s->posts[ $id ] ); return true; } $this->s->posts[ $id ] = $f; ksort( $this->s->posts ); return true; }
	function read_post_batch( $after, $limit ) { if ( $this->s->broken ) return new WP_Error( 'x', 'unreadable' ); $out = []; foreach ( $this->s->posts as $id => $f ) { if ( $id > $after ) { $out[ $id ] = $f; } } $done = count( $out ) <= $limit; $out = array_slice( $out, 0, $limit, true ); return [ 'posts' => $out, 'next_cursor' => $out ? max( array_keys( $out ) ) : $after, 'done' => $done ]; }
	function delete_post( $id ) { if ( $this->s->broken ) return new WP_Error( 'x', 'broken' ); unset( $this->s->posts[ $id ] ); return true; }
	function count_indexed_posts_by_type() { return []; }
	function clear() { if ( $this->s->broken ) return new WP_Error( 'x', 'broken' ); $this->s->posts = []; return true; }
	function search( array $e, array $o = [] ) { return []; }
	function get_dimension() { return null; }
	function is_complete() { return true; }
}
class Fake_Adapter extends V\Adapter implements V\Target_Lifecycle {
	public $id; public $live; public $targets = []; public $statuses = []; public $activations = 0;
	function __construct( $id ) { $this->id = $id; $this->live = new Store(); }
	function get_id() { return $this->id; } function get_name() { return $this->id; } function get_description() { return ''; }
	function get_setup_instructions() { return []; } function probe() { return [ 'supported' => true ]; }
	function create_index() { return new Fake_Index( $this->live ); }
	function prepare_target( $dimension = null, $replace_live = false ) { $n = count( $this->targets ) + 1; $this->targets[ $n ] = new Store(); return $n; }
	function get_target_index( $t ) { return new Fake_Index( $this->targets[ $t ] ); }
	function get_target_status( $t, $dimension = null ) { return $this->statuses ? array_shift( $this->statuses ) : [ 'status' => 'ready' ]; }
	function activate_target( $t ) { if ( $t !== count( $this->targets ) ) return new WP_Error( 'x', 'not latest' ); $this->live = $this->targets[ $t ]; $this->activations++; return true; }
}
class Fake_Data { public $calls = 0;
	function index_posts( $posts, $index ) { foreach ( $posts as $p ) { $this->calls++; $index->replace_post_fragments( $p->ID, [ [ 'post_id' => $p->ID, 'source' => $p->post_type, 'embedding' => [ 0.1 ], 'fragment' => 'fresh ' . $p->ID ] ] ); } } }

function frag( $id, $v = 'a' ) { return [ [ 'post_id' => $id, 'source' => 'post', 'embedding' => [ 1.0, 2.0 ], 'fragment' => $v ] ]; }

function setup() {
	$GLOBALS['wpdb'] = new Fake_WPDB(); $GLOBALS['posts'] = []; $GLOBALS['actions'] = []; $GLOBALS['log_broken'] = false;
	$r = ( new ReflectionClass( V\Registry::class ) )->newInstanceWithoutConstructor();
	$src = new Fake_Adapter( 'mysql_scan' ); $dst = new Fake_Adapter( 'mariadb_vector' );
	$r->register( $src ); $r->register( $dst );
	for ( $i = 1; $i <= 45; $i++ ) $src->live->posts[ $i ] = frag( $i );
	$job = $r->switch_job(); $job->set_data( new Fake_Data() );
	return [ $r, $src, $dst, $job ];
}
function drive( $job, $max = 100 ) { for ( $i = 0; $i < $max && $job->get_state(); $i++ ) $job->run(); return $i; }
$fails = 0;
function check( $cond, $label ) { global $fails; echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n"; if ( ! $cond ) $fails++; }

// Use small batches through reflection-free approach: the job's BUDGET loop runs all batches in one call,
// so tests that interleave writes call the private advance() via a lease-holding wrapper.
function one_batch( $job ) {
	$m = new ReflectionMethod( $job, 'advance' ); $raw = new ReflectionProperty( $job, 'owned_raw' );
	$read = new ReflectionMethod( $job, 'read_state' ); list( $r, $state ) = $read->invoke( $job );
	$state['owner'] = 'T'; $state['owner_expires'] = time() + 60;
	$swap = new ReflectionMethod( $job, 'swap_state' ); $swap->invokeArgs( $job, [ $r, &$state ] );
	$args = [ &$state ]; $m->invokeArgs( $job, $args );
	if ( null !== $raw->getValue( $job ) ) { $state['owner'] = ''; $state['owner_expires'] = 0; $swap->invokeArgs( $job, [ $raw->getValue( $job ), &$state ] ); }
	return $state;
}

// 1. Normal copy.
list( $r, $src, $dst, $job ) = setup();
check( $job->can_enumerate_source(), 'readable source can be enumerated' );
check( true === $job->start( 'mariadb_vector', 'copy' ), 'switch starts' );
check( is_wp_error( $job->start( 'mariadb_vector', 'copy' ) ), 'second start rejected while pending' );
check( 'mariadb_vector' === $r->get_pending_switch()['id'], 'pending snapshot names target' );
drive( $job );
check( 'mariadb_vector' === $r->get_active_id(), 'active ID published after copy' );
check( $dst->live->posts == $src->live->posts, 'target equals source' );
check( null === $r->get_pending_switch() && null === $r->get_last_switch_error(), 'no pending, no error' );

// 2. Interleaved writes through the coordinated active index.
list( $r, $src, $dst, $job ) = setup();
$job->start( 'mariadb_vector', 'copy' );
one_batch( $job ); // prepare
one_batch( $job ); // copy 1..20
$active = $r->resolve();
check( $active instanceof V\Coordinated_Index, 'resolve() returns coordinated index' );
$active->replace_post_fragments( 5, frag( 5, 'edited' ) );  // already copied
$active->delete_post( 40 );                                   // not yet copied
$active->replace_post_fragments( 100, frag( 100, 'new' ) );   // new post
drive( $job );
check( $dst->live->posts == $src->live->posts, 'target matches committed source after interleaved writes' );
check( 'edited' === $dst->live->posts[5][0]['fragment'] && ! isset( $dst->live->posts[40] ) && isset( $dst->live->posts[100] ), 'edit, delete and insert applied' );
check( empty( $GLOBALS['wpdb']->log ), 'journal purged after switch' );

// 3. Clear during copy restarts the copy.
list( $r, $src, $dst, $job ) = setup();
$job->start( 'mariadb_vector', 'copy' );
one_batch( $job ); one_batch( $job );
$r->resolve()->clear();
$r->resolve()->replace_post_fragments( 7, frag( 7, 'after clear' ) );
drive( $job );
check( array_keys( $dst->live->posts ) === [ 7 ] && 'after clear' === $dst->live->posts[7][0]['fragment'], 'clear invalidates copied work; later writes kept' );

// 4. Readiness pending across requests, then ready.
list( $r, $src, $dst, $job ) = setup();
$dst->statuses = [ [ 'status' => 'pending', 'progress' => 'Building 10%' ], [ 'status' => 'pending', 'progress' => 'Building 60%' ], [ 'status' => 'ready' ] ];
$job->start( 'mariadb_vector', 'copy' );
$job->run();
check( 'mysql_scan' === $r->get_active_id() && false !== strpos( $r->get_pending_switch()['status'], 'Building 10%' ), 'pending readiness keeps switch pending with progress' );
$job->run();
check( 'mysql_scan' === $r->get_active_id() && false !== strpos( $r->get_pending_switch()['status'], 'Building 60%' ), 'still pending on next resumed request' );
$job->run();
check( 'mariadb_vector' === $r->get_active_id() && 1 === $dst->activations, 'activated only after ready' );

// 5. Failed readiness is terminal; retry builds into a clean target.
list( $r, $src, $dst, $job ) = setup();
$dst->statuses = [ [ 'status' => 'failed', 'reason' => 'Index build failed.' ] ];
$job->start( 'mariadb_vector', 'copy' );
drive( $job );
$err = $r->get_last_switch_error();
check( 'mysql_scan' === $r->get_active_id() && null === $r->get_pending_switch(), 'failed target keeps previous selection and releases switch' );
check( $err && 'mariadb_vector' === $err['id'] && 'Index build failed.' === $err['message'], 'diagnostic retained' );
$job->start( 'mariadb_vector', 'copy' );
check( null === $r->get_last_switch_error(), 'new switch clears diagnostic' );
drive( $job );
check( 'mariadb_vector' === $r->get_active_id() && 2 === count( $dst->targets ) && $dst->live->posts == $src->live->posts, 'retry succeeds into a fresh target' );

// 6. Source read failure mid-copy is terminal.
list( $r, $src, $dst, $job ) = setup();
$job->start( 'mariadb_vector', 'copy' );
one_batch( $job ); one_batch( $job );
$src->live->broken = true;
drive( $job );
check( 'mysql_scan' === $r->get_active_id() && $r->get_last_switch_error(), 'unreadable source mid-copy fails, selection kept' );
check( ! $job->can_enumerate_source(), 'unreadable source detected for recovery' );

// 7. Recovery rebuild with scope and reconciliation.
list( $r, $src, $dst, $job ) = setup();
$src->live->broken = true;
foreach ( [ 1 => 'post', 2 => 'page', 3 => 'post', 4 => 'product', 5 => 'post' ] as $id => $type ) $GLOBALS['posts'][ $id ] = new WP_Post( [ 'ID' => $id, 'post_type' => $type ] );
$GLOBALS['posts'][3]->post_password = 'secret';
$job->register_hooks();
$job->start( 'mariadb_vector', 'recovery', [ 'post', 'page' ] );
one_batch( $job ); // prepare
check( 3 === $job->get_state()['total'], 'recovery scope counts eligible posts' );
one_batch( $job ); // rebuild 1,2,5
$GLOBALS['posts'][1]->post_status = 'draft'; $job->on_post_changed( 1 );  // leaves scope
$GLOBALS['posts'][6] = new WP_Post( [ 'ID' => 6, 'post_type' => 'page' ] ); $job->on_post_changed( 6 ); // enters scope
drive( $job );
check( 'mariadb_vector' === $r->get_active_id() && array_keys( $dst->live->posts ) === [ 2, 5, 6 ], 'recovery rebuild reconciles posts entering and leaving scope' );
check( 'fresh 2' === $dst->live->posts[2][0]['fragment'], 'recovery generates fresh fragments' );

// 8. Stale worker cannot checkpoint after takeover.
list( $r, $src, $dst, $job ) = setup();
$job->start( 'mariadb_vector', 'copy' );
$job2 = new V\Switch_Job( $r ); $job2->set_data( new Fake_Data() );
$m = new ReflectionMethod( $job, 'advance' ); $read = new ReflectionMethod( $job, 'read_state' ); $swap = new ReflectionMethod( $job, 'swap_state' );
list( $raw, $st ) = $read->invoke( $job ); $st['owner'] = 'A'; $st['owner_expires'] = time() - 1; $swap->invokeArgs( $job, [ $raw, &$st ] ); // A's lease expired
$job2->run(); // B takes over and finishes (fresh owner)
$lost = false; try { $args = [ &$st ]; $m->invokeArgs( $job, $args ); } catch ( V\Switch_Lost_Ownership $e ) { $lost = true; } catch ( Throwable $e ) { $lost = 'other: ' . get_class( $e ) . ' ' . $e->getMessage(); }
check( 'mariadb_vector' === $r->get_active_id(), 'takeover worker finishes switch' );
check( true === $lost, 'stale worker stops with lost ownership (' . var_export( $lost, true ) . ')' );

// 9. A write that resolved the old backend before publication reaches the new one.
list( $r, $src, $dst, $job ) = setup();
$old = $r->resolve();
$job->start( 'mariadb_vector', 'copy' );
drive( $job );
$old->replace_post_fragments( 200, frag( 200, 'late' ) );
check( isset( $dst->live->posts[200] ), 'late write via old strategy re-applied to new active index' );

// 10. Lost journal write blocks activation.
list( $r, $src, $dst, $job ) = setup();
$job->start( 'mariadb_vector', 'copy' );
one_batch( $job ); one_batch( $job );
$GLOBALS['log_broken'] = true; $r->resolve()->delete_post( 3 ); $GLOBALS['log_broken'] = false;
drive( $job );
check( 'mysql_scan' === $r->get_active_id() && $r->get_last_switch_error(), 'unrecorded change prevents activation' );

// 11. Empty source activates an empty target.
list( $r, $src, $dst, $job ) = setup();
$src->live->posts = [];
$job->start( 'mariadb_vector', 'copy' );
drive( $job );
check( 'mariadb_vector' === $r->get_active_id() && [] === $dst->live->posts, 'empty source activates empty target' );

echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit( $fails ? 1 : 0 );
