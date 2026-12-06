/**
 * Editor side of the PlanIt Event Tickets blocks.
 *
 * Plain JavaScript on purpose: no build step, so what is in the plugin is what runs.
 * The front end is rendered by PHP (see includes/class-twtk-blocks.php); the editor only
 * shows a placeholder so nothing in the editor can submit an order.
 */
( function ( wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var TextControl = wp.components.TextControl;
	var Placeholder = wp.components.Placeholder;
	var useSelect = wp.data.useSelect;

	function eventOptions( records ) {
		var options = [
			{
				value: '0',
				label: __( 'The event this page belongs to', 'planit-event-tickets' )
			}
		];
		( records || [] ).forEach( function ( record ) {
			var title = record.title && record.title.rendered ? record.title.rendered : '';
			options.push( {
				value: String( record.id ),
				label: ( title || __( '(no title)', 'planit-event-tickets' ) ) + ' (#' + record.id + ')'
			} );
		} );
		return options;
	}

	registerBlockType( 'planit-event-tickets/tickets', {
		edit: function ( props ) {
			var eventId = props.attributes.eventId || 0;
			var records = useSelect( function ( select ) {
				return select( 'core' ).getEntityRecords( 'postType', 'twec_event', {
					per_page: 100,
					orderby: 'title',
					order: 'asc',
					_fields: 'id,title'
				} );
			}, [] );
			var options = eventOptions( records );
			var control = records && records.length
				? el( SelectControl, {
					label: __( 'Event', 'planit-event-tickets' ),
					value: String( eventId ),
					options: options,
					onChange: function ( value ) {
						props.setAttributes( { eventId: parseInt( value, 10 ) || 0 } );
					}
				} )
				: el( TextControl, {
					label: __( 'Event ID (0 for the current event)', 'planit-event-tickets' ),
					type: 'number',
					value: eventId,
					onChange: function ( value ) {
						props.setAttributes( { eventId: parseInt( value, 10 ) || 0 } );
					}
				} );
			var chosen = options.filter( function ( option ) {
				return option.value === String( eventId );
			} )[ 0 ];

			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el( PanelBody, { title: __( 'Tickets', 'planit-event-tickets' ) }, control )
				),
				el(
					Placeholder,
					{
						icon: 'tickets-alt',
						label: __( 'Event Tickets', 'planit-event-tickets' ),
						instructions: __( 'Visitors see the ticket selection and checkout form here. Choose the event in the block settings, or leave it on the event this page belongs to.', 'planit-event-tickets' )
					},
					el( 'p', null, chosen ? chosen.label : ( '#' + eventId ) )
				)
			);
		},
		save: function () {
			return null;
		}
	} );

	registerBlockType( 'planit-event-tickets/order', {
		edit: function () {
			return el(
				'div',
				useBlockProps(),
				el( Placeholder, {
					icon: 'tickets-alt',
					label: __( 'Ticket Order', 'planit-event-tickets' ),
					instructions: __( 'Buyers see their order and tickets here when they open the link in their tickets email. Place this block on one page of your site.', 'planit-event-tickets' )
				} )
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp ) );
