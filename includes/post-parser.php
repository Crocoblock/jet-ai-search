<?php
namespace JET_AI_Search;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Parse a post into embedding fragments (spec PARSE-001).
 *
 * Pipeline: clean the HTML into heading and paragraph blocks, group the blocks into sections by
 * heading path, size every section into balanced fragments prefixed with the title and heading
 * path, merge undersized fragments, cap the count per post and add a summary fragment.
 *
 * All lengths are Unicode characters.
 */
class Post_Parser {

	/**
	 * Separator between the title and heading path entries in a prefix.
	 */
	const PATH_SEPARATOR = ' › ';

	private $result   = [];
	private $defaults = [];
	private $source   = '';
	private $config   = null;

	public function __construct() {
		if ( ! extension_loaded( 'mbstring' ) || ! class_exists( '\DOMDocument', false ) ) {
			throw new \RuntimeException( __( 'Jet AI Search needs the PHP mbstring and DOM extensions to index posts.', 'jet-ai-search' ) );
		}
	}

	/**
	 * Default configuration, filterable through `jet-ai-search/parser-config`.
	 *
	 * @return array
	 */
	public static function default_config() {
		return [
			'target_length'     => 1800,
			'max_length'        => 2400,
			'min_length'        => 400,
			'max_fragments'     => 12,
			'summary_length'    => 600,
			'max_prefix_length' => 300,
			'remove_tags'       => [
				'script', 'style', 'noscript', 'template', 'iframe', 'object', 'embed', 'video',
				'audio', 'canvas', 'svg', 'math', 'img', 'picture', 'form', 'input', 'select',
				'textarea', 'button', 'nav', 'aside', 'header', 'footer', 'pre',
			],
			'noise_pattern'     => '/(?:^|[\s_-])(?:share|sharing|social|related|ad|ads|advert|advertisement|sponsor|sponsored|breadcrumbs?|toc|ez-toc|table-of-contents|newsletter|subscribe|cookie|comments|comment-respond|author-box|screen-reader-text|sr-only)(?:$|[\s_-])/i',
			'boilerplate'       => [
				'read more', 'continue reading', 'click here', 'learn more', 'share', 'share this',
				'share this post', 'tweet', 'pin it', 'print', 'table of contents', 'contents',
				'advertisement', 'related posts', 'related articles', 'you may also like',
				'leave a comment', 'leave a reply', 'subscribe', 'back to top', 'skip to content',
			],
		];
	}

	/**
	 * Resolve and validate the configuration for one post.
	 *
	 * @param  int    $post_id
	 * @param  string $type
	 * @return array
	 */
	public function get_config( $post_id = 0, $type = '' ) {

		$defaults = self::default_config();
		$config   = $defaults;

		if ( function_exists( 'apply_filters' ) ) {
			$config = apply_filters( 'jet-ai-search/parser-config', $config, $post_id, $type );
		}

		if ( ! is_array( $config ) ) {
			$config = $defaults;
		}

		foreach ( [ 'target_length', 'max_length', 'min_length', 'max_fragments', 'summary_length', 'max_prefix_length' ] as $key ) {
			$value          = isset( $config[ $key ] ) ? $config[ $key ] : null;
			$config[ $key ] = ( is_numeric( $value ) && (int) $value > 0 ) ? (int) $value : $defaults[ $key ];
		}

		foreach ( [ 'remove_tags', 'boilerplate' ] as $key ) {
			if ( ! isset( $config[ $key ] ) || ! is_array( $config[ $key ] ) ) {
				$config[ $key ] = $defaults[ $key ];
			}
			$config[ $key ] = array_values( array_filter( array_map( function ( $item ) {
				return is_string( $item ) ? mb_strtolower( trim( $item ), 'UTF-8' ) : '';
			}, $config[ $key ] ), 'strlen' ) );
		}

		if ( empty( $config['noise_pattern'] ) || ! is_string( $config['noise_pattern'] )
			|| false === @preg_match( $config['noise_pattern'], '' ) // phpcs:ignore WordPress.PHP.NoSilencedErrors
		) {
			$config['noise_pattern'] = $defaults['noise_pattern'];
		}

		if ( $config['min_length'] >= $config['max_length'] ) {
			$config['min_length'] = max( 1, $config['max_length'] - 1 );
		}

		$config['target_length']     = min( max( $config['target_length'], $config['min_length'] + 1 ), $config['max_length'] );
		$config['max_prefix_length'] = min( $config['max_prefix_length'], max( 1, $config['max_length'] - 1 ) );

		return $config;
	}

	public function set_stack_defaults( $defaults = [] ) {
		$this->defaults = array_merge( [ 'source' => $this->source ], $defaults );
	}

	/**
	 * Append a row when its fragment is nonempty. $force_stack is kept for compatibility.
	 */
	public function stack_result( $item = [], $force_stack = false ) {
		if ( ! empty( $item['fragment'] ) && $this->is_valid_fragment( $item['fragment'] ) ) {
			$item['fragment'] = trim( $item['fragment'] );
			$this->result[]   = array_merge( $this->defaults, $item );
		}
	}

	public function reset_results() {
		$this->result = [];
	}

	public function get_result() {
		return $this->result;
	}

	public function is_valid_fragment( $fragment ) {
		return is_string( $fragment ) && '' !== trim( $fragment );
	}

	/**
	 * Parse one post into fragments.
	 *
	 * @param  int    $ID      Post ID.
	 * @param  string $title   Post title.
	 * @param  string $link    Post GUID.
	 * @param  string $content Post content after `the_content`.
	 * @param  string $type    Post type.
	 * @param  string $excerpt Raw post excerpt.
	 * @return array           Rows: summary first, then content fragments in document order.
	 */
	public function get_post_fragments( $ID, $title, $link, $content, $type, $excerpt = '' ) {

		$this->result = [];
		$this->config = $this->get_config( $ID, $type );

		$this->set_stack_defaults( [
			'post_id'    => $ID,
			'post_url'   => $link,
			'post_title' => $title,
			'source'     => $type,
		] );

		$config         = $this->config;
		$title_text     = $this->heading_text( (string) $title );
		$cleaned_blocks = $this->extract_blocks( (string) $content );
		$blocks         = $this->remove_labels( $cleaned_blocks );
		$sections       = $this->build_sections( $blocks, $title_text );

		$fragments = [];

		foreach ( $sections as $section ) {
			$prefix = $this->build_prefix( $title_text, $section['path'] );
			foreach ( $this->size_section( $prefix, $section['paragraphs'] ) as $body ) {
				$fragments[] = $this->render( $title_text, [ [ 'path' => $section['path'], 'body' => $body ] ] );
			}
		}

		$fragments = $this->merge_small( $fragments, $title_text );
		$fragments = array_slice( $fragments, 0, $config['max_fragments'] );
		$texts     = array_column( $fragments, 'text' );

		$summary = $this->build_summary( $title, (string) $excerpt, $blocks, count( $texts ) );

		if ( '' !== $summary && ! in_array( $summary, $texts, true ) ) {
			array_unshift( $texts, $summary );
		}

		if ( empty( $texts ) ) {
			$cleaned  = implode( ' ', array_column( $cleaned_blocks, 'text' ) );
			$fallback = '' === $cleaned ? $title_text : trim( $this->prepare_heading( $title ) . $cleaned );

			if ( '' !== $fallback ) {
				$texts[] = $this->truncate( $fallback, $config['max_length'] );
			}
		}

		foreach ( $texts as $text ) {
			$this->stack_result( [ 'fragment' => $text ] );
		}

		$this->set_stack_defaults();

		// Keep the post config for prepare_fragment() calls in the fragment filter.
		return $this->result;
	}

	/**
	 * Normalize a title or heading: plain text, no trailing period, followed by '. ' when nonempty.
	 *
	 * @param  string $input_heading
	 * @return string
	 */
	public function prepare_heading( $input_heading ) {

		$result = $this->heading_text( (string) $input_heading );

		if ( '' !== $result ) {
			$result .= '. ';
		}

		return $result;
	}

	/**
	 * Clean HTML (PARSE-001 stage 1) and return the kept blocks as newline-separated plain text.
	 *
	 * @param  string $input_part
	 * @return string
	 */
	public function prepare_fragment( $input_part ) {

		$owns_config = null === $this->config;

		if ( $owns_config ) {
			$this->config = $this->get_config();
		}

		try {
			$blocks = $this->remove_labels( $this->extract_blocks( (string) $input_part ) );
			return implode( "\n", array_column( $blocks, 'text' ) );
		} finally {
			if ( $owns_config ) {
				$this->config = null;
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Stage 1. Clean
	 * ------------------------------------------------------------------ */

	/**
	 * Convert HTML into heading and paragraph blocks.
	 *
	 * @param  string $html
	 * @return array  List of [ 'type' => 'heading'|'p', 'level' => int, 'text' => string ].
	 */
	private function extract_blocks( $html ) {

		$html = $this->scrub( $html );

		if ( '' === trim( $html ) ) {
			return [];
		}

		$config = $this->config;
		$doc    = new \DOMDocument();
		$errors = libxml_use_internal_errors( true );

		$doc->loadHTML(
			'<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>',
			LIBXML_NONET
		);

		libxml_clear_errors();
		libxml_use_internal_errors( $errors );

		$body = $doc->getElementsByTagName( 'body' )->item( 0 );

		if ( ! $body ) {
			return [];
		}

		$this->remove_noise( $doc, $body, $config );

		$blocks = [];
		$buffer = '';

		$this->walk( $body, $blocks, $buffer );
		$this->flush( $blocks, $buffer );

		$seen   = [];
		$result = [];

		foreach ( $blocks as $block ) {

			if ( 'heading' === $block['type'] ) {
				$result[] = $block;
				continue;
			}

			$lower = mb_strtolower( $block['text'], 'UTF-8' );
			$bare  = preg_replace( '/^[\p{P}\s|>]+|(?<![\p{P}\s|>])[\p{P}\s|>]+$/u', '', $lower );

			if ( in_array( $bare, $config['boilerplate'], true ) ) {
				continue;
			}

			if ( isset( $seen[ $lower ] ) ) {
				continue;
			}

			$seen[ $lower ] = true;
			$result[]       = $block;
		}

		return $result;
	}

	/**
	 * Ignore short labels while keeping prose in scripts commonly written without spaces.
	 */
	private function remove_labels( array $blocks ) {
		return array_filter( $blocks, function ( $block ) {
			if ( 'heading' === $block['type'] ) {
				return true;
			}

			$text = $block['text'];
			return preg_match( '/[\p{L}\p{N}]/u', $text ) && (
				mb_strlen( $text, 'UTF-8' ) > 24
				|| preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', $text )
				|| preg_match_all( '/\S*[\p{L}\p{N}]\S*/u', $text ) >= 2
			);
		} );
	}

	/**
	 * Remove noise elements by tag and by class or id.
	 */
	private function remove_noise( \DOMDocument $doc, \DOMElement $body, array $config ) {

		$remove = [];

		foreach ( $config['remove_tags'] as $tag ) {
			foreach ( $body->getElementsByTagName( $tag ) as $node ) {
				$remove[] = $node;
			}
		}

		$this->detach( $remove );

		$total  = mb_strlen( trim( $body->textContent ), 'UTF-8' );
		$xpath  = new \DOMXPath( $doc );
		$remove = [];

		foreach ( $xpath->query( './/*[@class or @id]', $body ) as $node ) {

			$attributes = trim( $node->getAttribute( 'class' ) . ' ' . $node->getAttribute( 'id' ) );

			if ( '' === $attributes || ! preg_match( $config['noise_pattern'], $attributes ) ) {
				continue;
			}

			// A wrapper holding most of the post (e.g. "entry-content share-enabled") is not noise.
			if ( $total > 0 && mb_strlen( trim( $node->textContent ), 'UTF-8' ) > $total / 2 ) {
				continue;
			}

			$remove[] = $node;
		}

		$this->detach( $remove );
	}

	private function detach( array $nodes ) {
		foreach ( $nodes as $node ) {
			if ( $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
	}

	/**
	 * Walk the DOM in document order, emitting heading and paragraph blocks.
	 */
	private function walk( \DOMNode $node, array &$blocks, &$buffer ) {

		static $block_tags = [
			'p', 'div', 'section', 'article', 'main', 'blockquote', 'li', 'dt', 'dd', 'figcaption',
			'caption', 'address', 'details', 'summary', 'ul', 'ol', 'dl', 'table', 'thead',
			'tbody', 'tfoot', 'figure', 'hr', 'body', 'center',
		];

		foreach ( $node->childNodes as $child ) {

			if ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
				$buffer .= $child->nodeValue;
				continue;
			}

			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}

			$tag = strtolower( $child->nodeName );

			if ( preg_match( '/^h([1-6])$/', $tag, $match ) ) {
				$this->flush( $blocks, $buffer );
				$text = $this->normalize_text( $this->inline_text( $child ) );
				if ( '' !== $text ) {
					$blocks[] = [ 'type' => 'heading', 'level' => (int) $match[1], 'text' => $text ];
				}
				continue;
			}

			if ( 'br' === $tag ) {
				$this->flush( $blocks, $buffer );
				continue;
			}

			if ( 'tr' === $tag ) {
				$this->flush( $blocks, $buffer );
				$cells = [];
				foreach ( $child->childNodes as $cell ) {
					if ( XML_ELEMENT_NODE === $cell->nodeType ) {
						$text = $this->normalize_text( $this->inline_text( $cell ) );
						if ( '' !== $text ) {
							$cells[] = $text;
						}
					}
				}
				$buffer = implode( '; ', $cells );
				$this->flush( $blocks, $buffer );
				continue;
			}

			if ( in_array( $tag, $block_tags, true ) ) {
				$this->flush( $blocks, $buffer );
				$this->walk( $child, $blocks, $buffer );
				$this->flush( $blocks, $buffer );
				continue;
			}

			// Inline element: keep text apart from its neighbours.
			$buffer .= ' ';
			$this->walk( $child, $blocks, $buffer );
			$buffer .= ' ';
		}
	}

	/**
	 * Text of a node with a space at every element boundary.
	 */
	private function inline_text( \DOMNode $node ) {

		$text = '';

		foreach ( $node->childNodes as $child ) {
			if ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
				$text .= $child->nodeValue;
			} elseif ( XML_ELEMENT_NODE === $child->nodeType ) {
				$text .= ' ' . $this->inline_text( $child ) . ' ';
			}
		}

		return $text;
	}

	private function flush( array &$blocks, &$buffer ) {

		$text   = $this->normalize_text( $buffer );
		$buffer = '';

		if ( '' !== $text ) {
			$blocks[] = [ 'type' => 'p', 'level' => 0, 'text' => $text ];
		}
	}

	/**
	 * Normalize plain text (PARSE-001 stage 1.5). Entities are already decoded by the DOM.
	 *
	 * @param  string $text
	 * @return string
	 */
	private function normalize_text( $text ) {

		$text = $this->scrub( (string) $text );

		$replacements = [
			// No-break and other Unicode spaces.
			'/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u' => ' ',
			// Zero-width characters, soft hyphen and control characters.
			'/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' => '',
			// Unexpanded shortcode tags; text between tags stays.
			'/\[\/?[a-zA-Z][\w-]*(?:\s[^\[\]]*)?\/?\]/u' => ' ',
			// URLs.
			'~(?:\b[a-z][a-z0-9+.\-]*://|\bwww\.)[^\s<>"\']+~iu' => ' ',
			// Email addresses.
			'/[^\s@<>()\[\]"\',;:]+@[^\s@<>()\[\]"\',;:]+\.[\p{L}]{2,}/u' => ' ',
			// Decorative runs.
			'/[\-_=*~#•·|>]{3,}/u' => ' ',
			// Whitespace.
			'/\s+/u' => ' ',
		];

		foreach ( $replacements as $pattern => $replacement ) {
			$replaced = preg_replace( $pattern, $replacement, $text );
			$text     = null === $replaced ? $text : $replaced;
		}

		$text = trim( $text );

		// Leading list bullets.
		$text = preg_replace( '/^(?:[•·▪◦‣*\-–—]+\s+)+/u', '', $text );

		return trim( (string) $text );
	}

	/**
	 * Plain text of a title or heading without trailing punctuation.
	 */
	private function heading_text( $html ) {

		$text = $this->scrub( (string) $html );
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = $this->normalize_text( $text );

		return rtrim( $text, " .:" );
	}

	private function scrub( $text ) {
		return function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
	}

	/* ---------------------------------------------------------------------
	 * Stage 2. Section
	 * ------------------------------------------------------------------ */

	/**
	 * Group paragraph blocks into sections by heading path.
	 *
	 * @return array List of [ 'path' => string[], 'paragraphs' => string[] ].
	 */
	private function build_sections( array $blocks, $title_text ) {

		$path          = [];
		$sections      = [];
		$current       = null;
		$first_heading = true;
		$title_lc      = mb_strtolower( $title_text, 'UTF-8' );

		foreach ( $blocks as $block ) {

			if ( 'heading' === $block['type'] ) {

				$text = rtrim( $block['text'], ' .:' );

				if ( '' === $text ) {
					continue;
				}

				while ( ! empty( $path ) && end( $path )['level'] >= $block['level'] ) {
					array_pop( $path );
				}

				$omit = ( $first_heading || 1 === $block['level'] ) && mb_strtolower( $text, 'UTF-8' ) === $title_lc;
				if ( ! $omit ) {
					$path[] = [ 'level' => $block['level'], 'text' => $text ];
				}

				$first_heading = false;
				$current       = null;
				continue;
			}

			if ( null === $current ) {
				$sections[] = [
					'path'       => array_column( $path, 'text' ),
					'paragraphs' => [],
				];
				$current = count( $sections ) - 1;
			}

			$sections[ $current ]['paragraphs'][] = $block['text'];
		}

		return $sections;
	}

	/**
	 * `Title › H2 › H3. ` within max_prefix_length.
	 */
	private function build_prefix( $title_text, array $path ) {

		$parts = array_values( array_filter( array_merge( [ $title_text ], $path ), 'strlen' ) );

		if ( empty( $parts ) ) {
			return '';
		}

		$limit = $this->config['max_prefix_length'];
		if ( $limit < 3 ) {
			return 2 === $limit ? mb_substr( $parts[0], 0, 1, 'UTF-8' ) . ' ' : '';
		}

		$prefix = $this->terminate( implode( self::PATH_SEPARATOR, $parts ) );

		if ( mb_strlen( $prefix, 'UTF-8' ) > $limit && count( $parts ) > 2 ) {
			$prefix = $this->terminate( implode( self::PATH_SEPARATOR, [ $parts[0], '…', end( $parts ) ] ) );
		}

		if ( mb_strlen( $prefix, 'UTF-8' ) > $limit ) {
			$prefix = $this->cut_at_word( rtrim( $prefix ), $limit - 2 ) . '. ';
		}

		return $prefix;
	}

	/* ---------------------------------------------------------------------
	 * Stage 3. Size
	 * ------------------------------------------------------------------ */

	/**
	 * Split one section into balanced bodies, each at most max_length minus the prefix.
	 *
	 * @return string[]
	 */
	private function size_section( $prefix, array $paragraphs ) {

		$config      = $this->config;
		$prefix_len  = mb_strlen( $prefix, 'UTF-8' );
		$max_body    = max( 1, $config['max_length'] - $prefix_len );
		$target_body = max( 1, $config['target_length'] - $prefix_len );
		$body        = implode( "\n", $paragraphs );
		$body_len    = mb_strlen( $body, 'UTF-8' );

		if ( 0 === $body_len ) {
			return [];
		}

		$count = (int) max( 1, ceil( $body_len / $max_body ), round( $body_len / $target_body ) );

		if ( 1 === $count && $body_len <= $max_body ) {
			return [ $body ];
		}

		$goal         = $body_len / $count;
		$split_goal   = min( $max_body, (int) ceil( $goal ) );
		$pieces       = [];
		$current      = '';
		$current_len = 0;

		foreach ( $paragraphs as $paragraph ) {
			foreach ( $this->split_long( $paragraph, $max_body, $split_goal ) as list( $text, $separator, $length ) ) {
				$with     = $current_len + strlen( $separator ) + $length;
				$overflow = $with > $max_body;
				$closer   = count( $pieces ) < $count - 1 && abs( $current_len - $goal ) <= abs( $with - $goal );

				if ( $current_len && ( $overflow || $closer ) ) {
					$pieces[]     = $current;
					$current_len = 0;
				}

				if ( $current_len ) {
					$current    .= $separator . $text;
					$current_len = $with;
				} else {
					$current     = $text;
					$current_len = $length;
				}
			}
		}

		if ( '' !== $current ) {
			$pieces[] = $current;
		}

		return $pieces;
	}

	/**
	 * Split oversized paragraphs into sentences, then at a word or character boundary near the goal.
	 *
	 * @return \Generator Units with their preceding separator and character length.
	 */
	private function split_long( $text, $limit, $goal ) {

		$length = mb_strlen( $text, 'UTF-8' );
		if ( $length <= $limit ) {
			yield [ $text, "\n", $length ];
			return;
		}

		$sentences = preg_split( '/(?<=[.!?…]) +|(?<=[。！？]) */u', $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE );
		$end       = null;

		foreach ( $sentences ?: [ [ $text, 0 ] ] as list( $sentence, $start ) ) {
			$separator = null === $end ? "\n" : ( $start > $end ? ' ' : '' );
			$end       = $start + strlen( $sentence );
			$remaining = mb_strlen( $sentence, 'UTF-8' );
			$offset    = 0;

			while ( $remaining > $limit ) {
				// A UTF-8 character needs at most four bytes. Keep each scan within this window.
				$window = substr( $sentence, $offset, 4 * $goal );
				$piece  = mb_substr( $window, 0, $goal, 'UTF-8' );
				$next   = $offset + strlen( $piece );
				$length = $goal;

				if ( ' ' !== $sentence[ $next ] ) {
					$space = strrpos( $piece, ' ' );
					if ( false !== $space ) {
						$piece  = substr( $piece, 0, $space );
						$length = mb_strlen( $piece, 'UTF-8' );
						$next   = $offset + $space;
					}
				}

				yield [ $piece, $separator, $length ];

				$separator = ' ' === $sentence[ $next ] ? ' ' : '';
				$offset    = $next + strlen( $separator );
				$remaining -= $length + strlen( $separator );
			}

			yield [ substr( $sentence, $offset ), $separator, $remaining ];
		}
	}

	/**
	 * Render a fragment from its parts. The prefix uses the path the parts share; a part whose path
	 * goes deeper starts with the remaining headings as an inline lead.
	 *
	 * @param  string $title_text
	 * @param  array  $parts List of [ 'path' => string[], 'body' => string ] in document order.
	 * @return array  [ 'parts' => array, 'text' => string ].
	 */
	private function render( $title_text, array $parts ) {

		$common = $parts[0]['path'];

		foreach ( $parts as $part ) {
			$shared = [];
			foreach ( $common as $index => $heading ) {
				if ( ! isset( $part['path'][ $index ] ) || $part['path'][ $index ] !== $heading ) {
					break;
				}
				$shared[] = $heading;
			}
			$common = $shared;
		}

		$bodies = [];

		foreach ( $parts as $part ) {
			$rest     = array_slice( $part['path'], count( $common ) );
			$lead     = empty( $rest ) ? '' : $this->terminate( implode( self::PATH_SEPARATOR, $rest ) );
			$bodies[] = $lead . $part['body'];
		}

		return [
			'parts' => $parts,
			'text'  => trim( $this->build_prefix( $title_text, $common ) . implode( "\n", $bodies ) ),
		];
	}

	/**
	 * Text followed by '. ', or by a space when it already ends with sentence punctuation.
	 */
	private function terminate( $text ) {
		$text = rtrim( $text );
		return preg_match( '/[.!?…:]$/u', $text ) ? $text . ' ' : $text . '. ';
	}

	/**
	 * Merge fragments shorter than min_length into a neighbour when the result fits.
	 */
	private function merge_small( array $fragments, $title_text ) {

		$config = $this->config;
		$i      = 0;

		while ( $i < count( $fragments ) ) {

			if ( count( $fragments ) < 2 || mb_strlen( $fragments[ $i ]['text'], 'UTF-8' ) >= $config['min_length'] ) {
				$i++;
				continue;
			}

			$candidates = [];

			foreach ( [ $i - 1, $i + 1 ] as $j ) {
				if ( isset( $fragments[ $j ] ) ) {
					$candidates[ $j ] = mb_strlen( $fragments[ $j ]['text'], 'UTF-8' );
				}
			}

			asort( $candidates );
			$merged = false;

			foreach ( array_keys( $candidates ) as $j ) {

				$parts = $j < $i
					? array_merge( $fragments[ $j ]['parts'], $fragments[ $i ]['parts'] )
					: array_merge( $fragments[ $i ]['parts'], $fragments[ $j ]['parts'] );

				$candidate = $this->render( $title_text, $parts );

				if ( mb_strlen( $candidate['text'], 'UTF-8' ) > $config['max_length'] ) {
					continue;
				}

				$first = min( $i, $j );
				array_splice( $fragments, $first, 2, [ $candidate ] );
				$i      = $first;
				$merged = true;
				break;
			}

			if ( ! $merged ) {
				$i++;
			}
		}

		return $fragments;
	}

	/* ---------------------------------------------------------------------
	 * Summary
	 * ------------------------------------------------------------------ */

	private function build_summary( $title, $excerpt, array $blocks, $content_count ) {

		$config  = $this->config;
		$heading = $this->prepare_heading( $title );

		$excerpt_blocks = $this->remove_labels( $this->extract_blocks( $excerpt ) );
		$excerpt_text   = implode( ' ', array_column( $excerpt_blocks, 'text' ) );

		if ( '' !== $excerpt_text ) {
			return trim( $this->truncate( $heading . $excerpt_text, $config['max_length'] ) );
		}

		if ( $content_count < 2 ) {
			return '';
		}

		$limit   = min( $config['summary_length'], $config['max_length'] - mb_strlen( $heading, 'UTF-8' ) );
		$opening = '';

		foreach ( $blocks as $block ) {
			if ( 'p' !== $block['type'] ) {
				continue;
			}
			$opening = '' === $opening ? $block['text'] : $opening . ' ' . $block['text'];
			if ( mb_strlen( $opening, 'UTF-8' ) >= $limit ) {
				break;
			}
		}

		if ( '' === $opening ) {
			return '';
		}

		if ( $limit < 1 ) {
			return trim( $this->truncate( $heading, $config['max_length'] ) );
		}

		return trim( $heading . $this->truncate( $opening, $limit ) );
	}

	/**
	 * Cut text to $limit characters at a sentence end, else a word boundary, else exactly.
	 */
	private function truncate( $text, $limit ) {

		if ( mb_strlen( $text, 'UTF-8' ) <= $limit ) {
			return $text;
		}

		$cut = mb_substr( $text, 0, $limit, 'UTF-8' );

		if ( preg_match_all( '/[.!?…。！？](?=\s|$)/u', $cut, $matches, PREG_OFFSET_CAPTURE ) ) {
			$last     = end( $matches[0] );
			$position = mb_strlen( substr( $cut, 0, $last[1] ), 'UTF-8' ) + 1;
			if ( $position >= $limit / 2 ) {
				return mb_substr( $cut, 0, $position, 'UTF-8' );
			}
		}

		return $this->cut_at_word( $text, $limit );
	}

	private function cut_at_word( $text, $limit ) {

		if ( mb_strlen( $text, 'UTF-8' ) <= $limit ) {
			return $text;
		}

		$cut   = mb_substr( $text, 0, $limit, 'UTF-8' );
		$space = mb_strrpos( $cut, ' ', 0, 'UTF-8' );

		return ( false !== $space && $space > 0 ) ? rtrim( mb_substr( $cut, 0, $space, 'UTF-8' ) ) : $cut;
	}
}
