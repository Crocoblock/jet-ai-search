<?php
/**
 * Loopback fake of the OpenAI embeddings endpoint, run as a `php -S` router script (API-002 tests).
 *
 * Every request body is appended as one JSON line to "$JET_AI_SEARCH_FAKE_DIR/requests.jsonl".
 * The optional "$JET_AI_SEARCH_FAKE_DIR/provider.json" scripts the answer:
 * - { "length": n }   return n numbers per vector instead of the requested `dimensions`;
 * - { "fail_on": n }  answer the n-th request (counted from 1) with a provider error.
 * - { "delay_ms": n } wait n milliseconds before answering (to observe a job mid-run).
 *
 * Vectors are deterministic bag-of-words embeddings: each lowercase word adds 1 to the
 * coordinate crc32(word) mod D, and the result is normalized. Texts that share a word are close.
 * Without `dimensions` the fake answers with 1536 numbers, like the real model.
 */

require dirname( __DIR__ ) . '/includes/fake-vector.php';

$dir  = getenv( 'JET_AI_SEARCH_FAKE_DIR' );
$body = file_get_contents( 'php://input' );
$data = json_decode( $body, true );

file_put_contents( $dir . '/requests.jsonl', $body . "\n", FILE_APPEND | LOCK_EX );

$script = is_file( $dir . '/provider.json' ) ? json_decode( file_get_contents( $dir . '/provider.json' ), true ) : [];
$count  = count( file( $dir . '/requests.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) );

header( 'Content-Type: application/json' );

if ( ! empty( $script['delay_ms'] ) ) {
	usleep( 1000 * (int) $script['delay_ms'] );
}

if ( ! empty( $script['fail_on'] ) && (int) $script['fail_on'] === $count ) {
	echo json_encode( [ 'error' => [ 'message' => 'Injected provider outage.' ] ] );
	return true;
}

$dimension = isset( $data['dimensions'] ) ? (int) $data['dimensions'] : 1536;
$length    = isset( $script['length'] ) ? (int) $script['length'] : $dimension;
$inputs    = is_array( $data['input'] ?? null ) ? $data['input'] : [ (string) ( $data['input'] ?? '' ) ];
$items     = [];

foreach ( array_values( $inputs ) as $position => $text ) {
	$items[] = [ 'object' => 'embedding', 'index' => $position, 'embedding' => jet_ai_search_fake_vector( (string) $text, $length ) ];
}

echo json_encode( [ 'object' => 'list', 'data' => $items, 'model' => $data['model'] ?? '' ] );
return true;
