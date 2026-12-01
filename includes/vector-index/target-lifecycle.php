<?php
namespace JET_AI_Search\Vector_Index;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Target lifecycle a backend offers to the switching job (STORE-001, "Target lifecycle").
 *
 * The switching job prepares an empty target, copies the source into the target index,
 * waits until the target is ready and then activates it. Publishing the active backend ID
 * is the switching job's responsibility, not the backend's.
 *
 * A target is identified by the opaque value prepare_target() returns.
 */
interface Target_Lifecycle {

	/**
	 * Create an empty target index for the current site, isolated from the backend's
	 * active index and from other sites. Never changes the active backend ID or the source.
	 *
	 * @param  int|null $dimension    Embedding dimension D the target is built for (API-002), one of
	 *                                Data::EMBEDDING_DIMENSIONS. Null uses the current setting.
	 * @param  bool     $replace_live True when a re-index rebuilds the active backend in place. Backends
	 *                                with generations ignore it: a new generation never touches the live
	 *                                one. A backend with a single index refuses to prepare it while it is
	 *                                active unless this is true.
	 * @return int|\WP_Error Target identifier, or an error. A failed target can never be activated.
	 */
	public function prepare_target( $dimension = null, $replace_live = false );

	/**
	 * Shared index operations bound to a prepared target.
	 *
	 * @param  int $target
	 * @return Index_Interface|\WP_Error
	 */
	public function get_target_index( $target );

	/**
	 * Readiness of a target. Has no time limit: only a reported error or missing storage fails it.
	 *
	 * @param  int      $target
	 * @param  int|null $dimension D the job built the target for (API-002). When given, a target whose
	 *                             recorded dimension differs is failed, whatever the current setting is.
	 * @return array {
	 *     @type string    $status   pending, ready or failed.
	 *     @type string    $progress User-facing progress text (pending).
	 *     @type string    $reason   Safe reason (failed).
	 *     @type \WP_Error $error    Error with diagnostic data (failed only).
	 * }
	 */
	public function get_target_status( $target, $dimension = null );

	/**
	 * Make a ready target the index the backend's strategy uses. Refused unless ready.
	 *
	 * @param  int $target
	 * @return true|\WP_Error
	 */
	public function activate_target( $target );

}
