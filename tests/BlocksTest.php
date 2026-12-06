<?php
use PHPUnit\Framework\TestCase;

/**
 * Gutenberg blocks: which event a block shows, detection of our blocks in content, and the block files.
 */
class BlocksTest extends TestCase {

	protected function tearDown(): void {
		$GLOBALS['twtk_test_filters'] = array();
	}

	public function test_a_chosen_event_wins_over_the_page() {
		$this->assertSame( 12, TWTK_Blocks::event_id_for_block( array( 'eventId' => 12 ), array( 'postId' => 99 ), 77 ) );
	}

	public function test_without_a_choice_the_post_the_block_sits_in_is_used() {
		$this->assertSame( 99, TWTK_Blocks::event_id_for_block( array( 'eventId' => 0 ), array( 'postId' => 99 ), 77 ) );
		$this->assertSame( 99, TWTK_Blocks::event_id_for_block( array(), array( 'postId' => '99' ), 0 ) );
		$this->assertSame( 77, TWTK_Blocks::event_id_for_block( array(), array(), 77 ) );
		$this->assertSame( 0, TWTK_Blocks::event_id_for_block( array(), array(), 0 ) );
	}

	public function test_bad_attribute_values_never_become_an_id() {
		$this->assertSame( 5, TWTK_Blocks::event_id_for_block( array( 'eventId' => '-5' ), array(), 0 ), 'absint, like the shortcode.' );
		$this->assertSame( 0, TWTK_Blocks::event_id_for_block( array( 'eventId' => 'abc' ), array(), 0 ) );
	}

	public function test_the_event_can_be_changed_with_a_filter() {
		$GLOBALS['twtk_test_filters']['twtk_block_event_id'] = array(
			static function ( $event_id ) {
				return $event_id + 1;
			},
		);
		$this->assertSame( 13, TWTK_Blocks::event_id_for_block( array( 'eventId' => 12 ), array(), 0 ) );
	}

	public function test_our_blocks_are_found_in_content() {
		$tickets = '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph --><!-- wp:planit-event-tickets/tickets {"eventId":12} /-->';
		$order   = '<!-- wp:planit-event-tickets/order /-->';
		$this->assertTrue( TWTK_Blocks::content_has_block( $tickets ) );
		$this->assertTrue( TWTK_Blocks::content_has_tickets_block( $tickets ) );
		$this->assertTrue( TWTK_Blocks::content_has_block( $order ) );
		$this->assertFalse( TWTK_Blocks::content_has_tickets_block( $order ), 'The order page block is not a ticket form, so automatic placement is unaffected.' );
		$this->assertFalse( TWTK_Blocks::content_has_block( '<!-- wp:paragraph --><p>[planit_tickets]</p><!-- /wp:paragraph -->' ) );
		$this->assertFalse( TWTK_Blocks::content_has_block( '' ) );
	}

	public function test_block_files_are_valid_and_consistent() {
		$dir = dirname( __DIR__ ) . '/blocks/';
		foreach ( array( 'tickets' => TWTK_Blocks::BLOCK_TICKETS, 'order' => TWTK_Blocks::BLOCK_ORDER ) as $folder => $name ) {
			$json = json_decode( (string) file_get_contents( $dir . $folder . '/block.json' ), true );
			$this->assertIsArray( $json, $folder . ' block.json is valid JSON' );
			$this->assertSame( $name, $json['name'] );
			$this->assertSame( 'planit-event-tickets', $json['textdomain'] );
			$this->assertSame( 3, $json['apiVersion'] );
		}
		$tickets = json_decode( (string) file_get_contents( $dir . 'tickets/block.json' ), true );
		$this->assertSame( 'file:./editor.js', $tickets['editorScript'] );
		$this->assertContains( 'postId', $tickets['usesContext'] );
		$this->assertSame( 'integer', $tickets['attributes']['eventId']['type'] );
		$this->assertFileExists( $dir . 'tickets/editor.js' );

		$js = (string) file_get_contents( $dir . 'tickets/editor.js' );
		$this->assertStringContainsString( "registerBlockType( 'planit-event-tickets/tickets'", $js );
		$this->assertStringContainsString( "registerBlockType( 'planit-event-tickets/order'", $js );

		$this->assertFileExists( $dir . 'tickets/editor.asset.php' );
		$asset = include $dir . 'tickets/editor.asset.php';
		foreach ( array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components', 'wp-data' ) as $handle ) {
			$this->assertContains( $handle, $asset['dependencies'], 'The editor script needs ' . $handle . ' loaded first.' );
		}
	}
}
