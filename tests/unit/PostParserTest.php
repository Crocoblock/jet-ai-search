<?php
namespace JET_AI_Search\Tests\Unit;

use JET_AI_Search\Data;
use JET_AI_Search\Post_Parser;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Post fragment extraction (PARSE-001): cleanup, heading-path sections, balanced sizing, merge,
 * cap, summary and fallback.
 */
class PostParserTest extends TestCase {

	/** @var callable|null */
	private $config_filter = null;

	protected function tear_down() {
		if ( $this->config_filter && function_exists( 'remove_filter' ) ) {
			remove_filter( 'jet-ai-search/parser-config', $this->config_filter );
		}
		$this->config_filter = null;
		parent::tear_down();
	}

	/**
	 * @return string[] Fragment texts.
	 */
	private function parse( $content, $title = 'T', $excerpt = '' ) {
		$rows = ( new Post_Parser() )->get_post_fragments( 7, $title, 'http://example.test/?p=7', $content, 'post', $excerpt );
		foreach ( $rows as $row ) {
			$this->assertSame( 7, $row['post_id'] );
			$this->assertSame( 'post', $row['source'] );
			$this->assertSame( $title, $row['post_title'] );
		}
		return array_column( $rows, 'fragment' );
	}

	/**
	 * Paragraphs of distinct sentences totalling about $length characters.
	 */
	private static function paragraphs( $length, $paragraph = 300, $seed = 'w' ) {
		$html  = '';
		$total = 0;
		$n     = 0;
		while ( $total < $length ) {
			$text = '';
			while ( mb_strlen( $text ) < $paragraph - 40 ) {
				$text .= ucfirst( $seed ) . 'word' . ( $n++ ) . ' lorem ipsum dolor sit amet. ';
			}
			$text   = trim( $text );
			$html  .= '<p>' . $text . '</p>';
			$total += mb_strlen( $text ) + 1;
		}
		return $html;
	}

	public function test_ac01_balanced_split() {
		$fragments = $this->parse( self::paragraphs( 3000 ) );
		$this->assertCount( 3, $fragments, 'Two content fragments plus the opening summary.' );
		foreach ( array_slice( $fragments, 1 ) as $fragment ) {
			$this->assertStringStartsWith( 'T. ', $fragment );
			$this->assertGreaterThanOrEqual( 1200, mb_strlen( $fragment ) );
			$this->assertLessThanOrEqual( 1800, mb_strlen( $fragment ) );
		}
	}

	public function test_ac02_section_within_maximum_stays_whole() {
		$html      = self::paragraphs( 1850 );
		$fragments = $this->parse( $html );
		$this->assertCount( 1, $fragments );
		$this->assertGreaterThan( 1800, mb_strlen( $fragments[0] ) );
	}

	public function test_ac03_hard_maximum() {
		$inputs = [
			self::paragraphs( 9000, 2000 ),
			'<p>' . str_repeat( 'word ', 2000 ) . '</p>',
			'<p>' . str_repeat( 'x', 10000 ) . '</p>',
			'<p>' . str_repeat( 'Довге речення без крапки ', 600 ) . '</p>',
		];
		foreach ( $inputs as $html ) {
			$fragments = $this->parse( $html );
			$this->assertNotEmpty( $fragments );
			foreach ( $fragments as $fragment ) {
				$this->assertLessThanOrEqual( 2400, mb_strlen( $fragment ) );
			}
		}
	}

	public function test_ac04_cap_keeps_first_fragments_and_summary() {
		$html = '';
		for ( $i = 1; $i <= 30; $i++ ) {
			$html .= "<h2>Section $i</h2>" . self::paragraphs( 1500, 300, "s{$i}x" );
		}
		$fragments = $this->parse( $html );
		$this->assertCount( 13, $fragments );
		$this->assertStringStartsNotWith( 'T › Section', $fragments[0], 'Summary first.' );
		for ( $i = 1; $i <= 12; $i++ ) {
			$this->assertStringStartsWith( "T › Section $i. ", $fragments[ $i ] );
		}
	}

	public function test_ac05_small_section_merges_only_when_it_fits() {
		$small = '<h2>Small</h2><p>' . str_repeat( 'tiny text here. ', 9 ) . '</p>';

		$fragments = $this->parse( '<h2>A</h2>' . self::paragraphs( 1500, 300, 'a' ) . $small . '<h2>B</h2>' . self::paragraphs( 1500, 300, 'b' ) );
		$content   = array_slice( $fragments, 1 );
		$this->assertCount( 2, $content );
		$this->assertStringContainsString( 'Small. tiny text here.', implode( "\n", $content ) );

		$big       = function ( $word ) {
			return '<p>' . mb_substr( str_repeat( "$word ipsum dolor sit amet. ", 100 ), 0, 2349 ) . 'x</p>';
		};
		$fragments = $this->parse( '<h2>A</h2>' . $big( 'Alpha' ) . $small . '<h2>B</h2>' . $big( 'Beta' ) );
		$content   = array_slice( $fragments, 1 );
		$this->assertCount( 3, $content );
		$this->assertStringStartsWith( 'T › Small. tiny text here.', $content[1] );
	}

	public function test_ac06_heading_path() {
		$body      = '<p>' . str_repeat( 'Body text sentence. ', 30 ) . '</p>';
		$fragments = $this->parse( '<h2>A</h2><h3>B</h3>' . $body . '<h2>C</h2>' . str_replace( 'Body', 'Other', $body ) );
		$content   = array_slice( $fragments, 1 );
		$this->assertStringStartsWith( 'T › A › B. Body text', $content[0] );
		$this->assertStringStartsWith( 'T › C. Other text', $content[1] );
	}

	public function test_ac07_noise_removal() {
		$html = '<p>Visible intro paragraph with <a href="https://example.com/link">anchor words</a> inside.</p>'
			. '<script>var secret = 1;</script><style>.x{color:red}</style>'
			. '<nav><a href="/">Home</a> <a href="/about">About us</a></nav>'
			. '<iframe src="https://video.example"></iframe>'
			. '<form><label>Your email</label><input name="e"><button>Send now</button></form>'
			. '<figure><img src="photo.jpg" alt="photo_2024_final.jpg"><figcaption>A lake at dawn in spring</figcaption></figure>'
			. '<div class="sharedaddy share-buttons"><span>Share on Facebook</span> <span>Share on X</span></div>'
			. '<p>[gallery ids="1,2"] Gallery follows here [note]noted inner text[/note] end.</p>'
			. '<p>See https://example.com/x or write mail@example.com for details.</p>'
			. '<p>Read more</p>';

		$text = implode( "\n", $this->parse( $html ) );

		foreach ( [ 'secret', 'color:red', 'About us', 'video.example', 'Your email', 'Send now', 'photo_2024', 'Share on', '[gallery', 'ids=', 'https://', 'mail@example.com', 'Read more' ] as $noise ) {
			$this->assertStringNotContainsString( $noise, $text );
		}
		foreach ( [ 'anchor words', 'noted inner text', 'A lake at dawn in spring', 'See or write for details.' ] as $kept ) {
			$this->assertStringContainsString( $kept, $text );
		}
	}

	public function test_ac08_word_boundaries() {
		$text = implode( "\n", $this->parse( '<p>one first</p><p>two second</p><table><tr><td>alpha cell</td><td>beta cell</td></tr></table><p>x <b>bold</b>word y</p>' ) );
		$this->assertStringNotContainsString( 'firsttwo', $text );
		$this->assertStringNotContainsString( 'cellbeta', $text );
		$this->assertStringContainsString( 'alpha cell; beta cell', $text );
		$this->assertStringContainsString( 'bold word', $text );
	}

	public function test_ac09_multibyte() {
		$sentence  = 'Це довге українське речення про пошук за векторами і його якість. ';
		$fragments = $this->parse( '<p>' . str_repeat( $sentence, 95 ) . '</p>', 'Заголовок' );
		$this->assertGreaterThan( 1, count( $fragments ) );
		foreach ( $fragments as $fragment ) {
			$this->assertNotFalse( json_encode( $fragment ) );
			$this->assertTrue( mb_check_encoding( $fragment, 'UTF-8' ) );
			$this->assertLessThanOrEqual( 2400, mb_strlen( $fragment ) );
		}
	}

	public function test_ac10_summary() {
		$fragments = $this->parse( self::paragraphs( 3000 ), 'T', 'A short <b>excerpt</b> of the post.' );
		$this->assertSame( 'T. A short excerpt of the post.', $fragments[0] );

		$fragments = $this->parse( '<p>Only one short paragraph of content here.</p>' );
		$this->assertSame( [ 'T. Only one short paragraph of content here.' ], $fragments );
	}

	public function test_ac11_title_fallback() {
		$this->assertSame( [ 'T' ], $this->parse( '', 'T', '' ) );
		$this->assertSame( [], $this->parse( '', '', '' ) );
	}

	public function test_ac12_duplicates() {
		$repeat    = '<p>Subscribe to our weekly digest for news.</p>';
		$fragments = $this->parse( $repeat . '<p>Main content paragraph about vectors.</p>' . $repeat . $repeat );
		$this->assertSame( 1, substr_count( implode( "\n", $fragments ), 'weekly digest' ) );
	}

	public function test_ac13_config_filter() {
		$this->config_filter = function ( $config ) {
			$config['max_fragments'] = 3;
			return $config;
		};
		add_filter( 'jet-ai-search/parser-config', $this->config_filter );

		$html = '';
		for ( $i = 1; $i <= 6; $i++ ) {
			$html .= "<h2>S$i</h2>" . self::paragraphs( 1500, 300, "c{$i}x" );
		}
		$this->assertCount( 4, $this->parse( $html ), 'Three content fragments plus the summary.' );
	}

	public function test_prepare_helpers_for_filter_callbacks() {
		$parser = new Post_Parser();
		$this->assertSame( 'Tom & Jerry. ', $parser->prepare_heading( 'Tom &amp; Jerry.' ) );
		$this->assertSame( "First line here\nSecond line here", $parser->prepare_fragment( '<p>First line here</p><p>Second line here</p>' ) );
	}

	public function test_paragraphs_without_word_spacing_are_kept() {
		$paragraphs = '<p>設定が完了しました。</p><p>此功能支持全文检索。</p><p>Details</p><p>Some text with spaces.</p>';
		$this->assertSame(
			[ "T. 設定が完了しました。\n此功能支持全文检索。\nSome text with spaces." ],
			$this->parse( $paragraphs )
		);
	}

	public function test_long_unbroken_paragraph_is_split_on_utf8_character_boundaries() {
		$body      = str_repeat( '汉𠀋字', 1250 ) . '終';
		$fragments = $this->parse( '<p>' . $body . '</p><p>Another paragraph.</p>' );
		$this->assertCount( 3, $fragments );
		$this->assertSame(
			$body . "\nAnother paragraph.",
			substr( $fragments[1], strlen( 'T. ' ) ) . substr( $fragments[2], strlen( 'T. ' ) )
		);
	}

	public function test_opening_summary_respects_maximum_including_title() {
		$this->config_filter = function ( $config ) {
			$config['max_length'] = 500;
			return $config;
		};
		add_filter( 'jet-ai-search/parser-config', $this->config_filter );

		$html = self::paragraphs( 3000 );
		foreach ( [ 'T', str_repeat( 'Ж', 551 ) ] as $title ) {
			$fragments = $this->parse( $html, $title );
			$this->assertGreaterThan( 2, count( $fragments ) );
			foreach ( $fragments as $fragment ) {
				$this->assertLessThanOrEqual( 500, mb_strlen( $fragment, 'UTF-8' ) );
			}
			$this->assertStringStartsWith( 'T' === $title ? 'T. Wword0' : str_repeat( 'Ж', 500 ), $fragments[0] );
		}
	}

	public function test_fallback_excludes_boilerplate_and_keeps_short_labels() {
		$this->assertSame( [ 'T' ], $this->parse( '<p>«Read more!»</p>' ) );
		$this->assertSame( [ 'T. Details' ], $this->parse( '<p>Read more</p><p>Details</p>' ) );
		$this->assertSame( [], $this->parse( '<p>Continue reading</p>', '' ) );
	}

	public function test_oversized_paragraph_without_sentence_breaks_is_balanced() {
		$body      = trim( str_repeat( 'word ', 600 ) );
		$fragments = $this->parse( '<p>' . $body . '</p>' );
		$this->assertCount( 3, $fragments );
		foreach ( array_slice( $fragments, 1 ) as $fragment ) {
			$this->assertGreaterThanOrEqual( 1200, mb_strlen( $fragment, 'UTF-8' ) );
			$this->assertLessThanOrEqual( 1800, mb_strlen( $fragment, 'UTF-8' ) );
		}
		$this->assertSame( $body, substr( $fragments[1], 3 ) . ' ' . substr( $fragments[2], 3 ) );
	}

	public function test_title_matching_headings_end_sections() {
		$body = '<h2>INSTALLATION:</h2>' . self::paragraphs( 600, 300, 'opening' )
			. '<h2>Requirements</h2>' . self::paragraphs( 600, 300, 'requirements' )
			. '<h2>Installation</h2>' . self::paragraphs( 600, 300, 'installation' )
			. '<h1>Installation</h1>' . self::paragraphs( 600, 300, 'restart' )
			. '<h3>Next steps</h3>' . self::paragraphs( 600, 300, 'next' );

		$fragments = $this->parse( $body, 'Installation', 'An explicit excerpt.' );
		$this->assertCount( 6, $fragments );
		$this->assertStringStartsWith( 'Installation. Openingword0', $fragments[1] );
		$this->assertStringStartsWith( 'Installation › Requirements. Requirementsword0', $fragments[2] );
		$this->assertStringStartsWith( 'Installation › Installation. Installationword0', $fragments[3] );
		$this->assertStringStartsWith( 'Installation. Restartword0', $fragments[4] );
		$this->assertStringStartsWith( 'Installation › Next steps. Nextword0', $fragments[5] );
	}

	public function test_character_operations_ignore_php_internal_encoding() {
		$encoding = mb_internal_encoding();
		mb_internal_encoding( 'ISO-8859-1' );
		try {
			$title     = str_repeat( 'Ж', 500 );
			$fragments = $this->parse( '<p>Текст для перевірки кодування.</p>', $title );
			$this->assertSame( [ str_repeat( 'Ж', 298 ) . '. Текст для перевірки кодування.' ], $fragments );
			$this->assertNotFalse( json_encode( $fragments ) );
		} finally {
			mb_internal_encoding( $encoding );
		}
	}

	public function test_fragment_callbacks_reuse_the_current_posts_parser_config() {
		$previous_post = $GLOBALS['post'] ?? null;
		$config_calls  = [];

		$this->config_filter = function ( $config, $id, $type ) use ( &$config_calls ) {
			$config_calls[] = [ $id, $type ];
			if ( 'product' === $type ) {
				$config['remove_tags'][] = 'mark';
			}
			return $config;
		};
		add_filter( 'jet-ai-search/parser-config', $this->config_filter, 10, 3 );

		$append_field = function ( $fragments, $post, $parser ) {
			$fragments[] = [
				'fragment' => $parser->prepare_fragment( '<p><mark>Remove this text.</mark> Keep custom field text.</p>' ),
			];
			return $fragments;
		};
		add_filter( 'jet-ai-search/post-fragments', $append_field, 10, 3 );

		try {
			$rows = ( new Data() )->fetch_post( new \WP_Post( (object) [
				'ID'           => 7,
				'post_type'    => 'product',
				'post_title'   => 'T',
				'post_content' => '<p><mark>Remove this text.</mark> Keep body text.</p>',
				'post_excerpt' => '',
				'guid'         => 'http://example.test/?p=7',
			] ) );
		} finally {
			remove_filter( 'jet-ai-search/post-fragments', $append_field );
			$GLOBALS['post'] = $previous_post;
		}

		$this->assertSame( [ [ 7, 'product' ] ], $config_calls );
		$this->assertSame( [ 'T. Keep body text.', 'Keep custom field text.' ], array_column( $rows, 'fragment' ) );
	}
}
