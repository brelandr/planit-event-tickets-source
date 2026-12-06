<?php
/**
 * Block editor blocks: Event Tickets and Ticket Order.
 *
 * Both are server-rendered and reuse the same renderers as the [planit_tickets] and
 * [planit_tickets_order] shortcodes, so a page behaves the same whichever you use.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the blocks and answers "does this content use them?".
 */
class TWTK_Blocks {

	const BLOCK_TICKETS = 'planit-event-tickets/tickets';
	const BLOCK_ORDER   = 'planit-event-tickets/order';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register both blocks.
	 *
	 * @return void
	 */
	public static function register() {
		register_block_type(
			TWTK_PLUGIN_DIR . 'blocks/tickets',
			array( 'render_callback' => array( __CLASS__, 'render_tickets' ) )
		);
		register_block_type(
			TWTK_PLUGIN_DIR . 'blocks/order',
			array( 'render_callback' => array( __CLASS__, 'render_order' ) )
		);
	}

	/**
	 * Which event the block shows: the chosen one, else the post the block sits in.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @param array<string,mixed> $context    Block context (postId).
	 * @param int                 $fallback   Current post ID when the context has none.
	 * @return int
	 */
	public static function event_id_for_block( array $attributes, array $context, $fallback = 0 ) {
		$event_id = isset( $attributes['eventId'] ) ? absint( $attributes['eventId'] ) : 0;
		if ( 0 === $event_id && isset( $context['postId'] ) ) {
			$event_id = absint( $context['postId'] );
		}
		if ( 0 === $event_id ) {
			$event_id = absint( $fallback );
		}
		/**
		 * Change the event a Tickets block shows.
		 *
		 * @param int                 $event_id   Event ID (0 shows nothing).
		 * @param array<string,mixed> $attributes Block attributes.
		 */
		return absint( apply_filters( 'twtk_block_event_id', $event_id, $attributes ) );
	}

	/**
	 * Does this post content contain one of our blocks?
	 *
	 * @param string $content Post content.
	 * @return bool
	 */
	public static function content_has_block( $content ) {
		return has_block( self::BLOCK_TICKETS, (string) $content ) || has_block( self::BLOCK_ORDER, (string) $content );
	}

	/**
	 * Does this post content contain the Tickets block specifically?
	 *
	 * @param string $content Post content.
	 * @return bool
	 */
	public static function content_has_tickets_block( $content ) {
		return has_block( self::BLOCK_TICKETS, (string) $content );
	}

	/**
	 * Render the Event Tickets block.
	 *
	 * The purchase form is built from a template that escapes every value where it prints it.
	 * wp_kses_post() cannot be applied on top: it would strip the form controls. The shortcode
	 * returns the same markup in the same way.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @param string              $content    Saved content (unused; the block is dynamic).
	 * @param WP_Block|null       $block      Block instance.
	 * @return string
	 */
	public static function render_tickets( $attributes, $content = '', $block = null ) {
		unset( $content );
		$context  = ( $block instanceof WP_Block && is_array( $block->context ) ) ? $block->context : array();
		$event_id = self::event_id_for_block( (array) $attributes, $context, (int) get_the_ID() );
		$html     = TWTK_Public::render_for_event( $event_id );
		if ( '' === $html ) {
			if ( current_user_can( 'edit_posts' ) ) {
				return '<div ' . get_block_wrapper_attributes() . '><p class="twtk-notice">' . esc_html__( 'Event Tickets: nothing to show yet. Choose a published event that has active ticket types.', 'planit-event-tickets' ) . '</p></div>';
			}
			return '';
		}
		return '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
	}

	/**
	 * Render the Ticket Order block (the buyer's order page).
	 *
	 * @return string
	 */
	public static function render_order() {
		return '<div ' . get_block_wrapper_attributes() . '>' . TWTK_Public::shortcode_order() . '</div>';
	}
}
