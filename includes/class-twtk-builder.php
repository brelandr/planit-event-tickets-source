<?php
/**
 * Event recipe API: validate, apply, export and duplicate a complete ticketed event (SPEC §13).
 *
 * A recipe is plain JSON. `apply()` is idempotent: it finds the event it made before by the recipe key and
 * the types, question sets and waivers by their keys, so applying twice updates instead of duplicating.
 * Callers authorise the request (capability) before calling; the builder never trusts the recipe's HTML.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables; table names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recipe builder.
 */
class TWTK_Builder {

	const SCHEMA   = 1;
	const KEY_META = '_twtk_recipe_key';
	const MAP_META = '_twtk_recipe_map';
	const TPL_META = '_twtk_recipe_template';
	const KEY_RE   = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

	// ------------------------------------------------------------------ Templates.

	/**
	 * Shipped recipe templates (R-102), filterable.
	 *
	 * Each template is a recipe without an event title and dates; see build_from_template().
	 *
	 * @return array<string,array{label:string,description:string,recipe:array<string,mixed>}>
	 */
	public static function templates() {
		$release = array(
			'key'            => 'release',
			'title'          => __( 'Terms and release', 'planit-event-tickets' ),
			'body_html'      => '<p>' . __( 'Edit this text before you publish. By registering you agree to follow the event rules and release the organisers from claims arising from your participation.', 'planit-event-tickets' ) . '</p>',
			'checkbox_label' => __( 'I have read and agree to the terms and release.', 'planit-event-tickets' ),
		);

		$templates = array(
			'car-show'        => array(
				'label'       => __( 'Car show', 'planit-event-tickets' ),
				'description' => __( 'Show car registration, free spectators and an optional T-shirt.', 'planit-event-tickets' ),
				'recipe'      => array(
					'schema'        => self::SCHEMA,
					'template'      => 'car-show',
					'event'         => array( 'description' => '' ),
					'ticket_types'  => array(
						array(
							'key'           => 'show-car',
							'name'          => __( 'Show car registration', 'planit-event-tickets' ),
							'admits'        => 2,
							'price_minor'   => 3000,
							'capacity'      => 150,
							'max_per_order' => 5,
							'question_set'  => 'show-car',
							'waiver'        => 'release',
						),
						array(
							'key'         => 'spectator',
							'name'        => __( 'Spectator', 'planit-event-tickets' ),
							'admits'      => 1,
							'price_minor' => 0,
							'capacity'    => 0,
						),
					),
					'addons'        => array(
						array(
							'key'          => 'tshirt',
							'name'         => __( 'Event T-shirt', 'planit-event-tickets' ),
							'price_minor'  => 2000,
							'question_set' => 'shirt',
						),
					),
					'question_sets' => array(
						array(
							'key'           => 'show-car',
							'name'          => __( 'Show car details', 'planit-event-tickets' ),
							'preset_fields' => array( 'contact', 'vehicle' ),
						),
						array(
							'key'           => 'shirt',
							'name'          => __( 'T-shirt size', 'planit-event-tickets' ),
							'preset_fields' => array( 'shirt_size' ),
						),
					),
					'waivers'       => array( $release ),
					'publish'       => 'draft',
				),
			),
			'trail-run'       => array(
				'label'       => __( 'Trail run or rally', 'planit-event-tickets' ),
				'description' => __( 'Participant entries with emergency contact and shirt size, plus free spectators.', 'planit-event-tickets' ),
				'recipe'      => array(
					'schema'        => self::SCHEMA,
					'template'      => 'trail-run',
					'event'         => array( 'description' => '' ),
					'ticket_types'  => array(
						array(
							'key'           => 'participant',
							'name'          => __( 'Participant', 'planit-event-tickets' ),
							'admits'        => 1,
							'price_minor'   => 3500,
							'capacity'      => 200,
							'max_per_order' => 8,
							'question_set'  => 'participant',
							'waiver'        => 'release',
						),
						array(
							'key'         => 'spectator',
							'name'        => __( 'Spectator', 'planit-event-tickets' ),
							'admits'      => 1,
							'price_minor' => 0,
							'capacity'    => 0,
						),
					),
					'question_sets' => array(
						array(
							'key'           => 'participant',
							'name'          => __( 'Participant details', 'planit-event-tickets' ),
							'preset_fields' => array( 'contact', 'emergency_contact', 'shirt_size', 'team' ),
						),
					),
					'waivers'       => array( $release ),
					'publish'       => 'draft',
				),
			),
			'charity-ride'    => array(
				'label'       => __( 'Charity ride', 'planit-event-tickets' ),
				'description' => __( 'Rider and passenger tickets, with a lunch add-on.', 'planit-event-tickets' ),
				'recipe'      => array(
					'schema'        => self::SCHEMA,
					'template'      => 'charity-ride',
					'event'         => array( 'description' => '' ),
					'ticket_types'  => array(
						array(
							'key'           => 'rider',
							'name'          => __( 'Rider', 'planit-event-tickets' ),
							'admits'        => 1,
							'price_minor'   => 5000,
							'capacity'      => 0,
							'max_per_order' => 10,
							'question_set'  => 'rider',
							'waiver'        => 'release',
						),
						array(
							'key'           => 'passenger',
							'name'          => __( 'Passenger', 'planit-event-tickets' ),
							'admits'        => 1,
							'price_minor'   => 2500,
							'capacity'      => 0,
							'max_per_order' => 10,
							'question_set'  => 'passenger',
							'waiver'        => 'release',
						),
					),
					'addons'        => array(
						array(
							'key'          => 'lunch',
							'name'         => __( 'Lunch', 'planit-event-tickets' ),
							'price_minor'  => 1500,
							'question_set' => 'lunch',
						),
					),
					'question_sets' => array(
						array(
							'key'           => 'rider',
							'name'          => __( 'Rider details', 'planit-event-tickets' ),
							'preset_fields' => array( 'contact', 'emergency_contact', 'vehicle', 'shirt_size' ),
						),
						array(
							'key'           => 'passenger',
							'name'          => __( 'Passenger details', 'planit-event-tickets' ),
							'preset_fields' => array( 'emergency_contact', 'shirt_size' ),
						),
						array(
							'key'           => 'lunch',
							'name'          => __( 'Lunch choices', 'planit-event-tickets' ),
							'preset_fields' => array( 'dietary' ),
						),
					),
					'waivers'       => array( $release ),
					'publish'       => 'draft',
				),
			),
			'vendor-sponsor'  => array(
				'label'       => __( 'Vendor and sponsor day', 'planit-event-tickets' ),
				'description' => __( 'Vendor spaces and sponsor packages with the questions a coordinator needs, plus free attendees.', 'planit-event-tickets' ),
				'recipe'      => array(
					'schema'        => self::SCHEMA,
					'template'      => 'vendor-sponsor',
					'event'         => array( 'description' => '' ),
					'ticket_types'  => array(
						array(
							'key'           => 'vendor-space',
							'name'          => __( 'Vendor space', 'planit-event-tickets' ),
							'admits'        => 2,
							'price_minor'   => 7500,
							'capacity'      => 40,
							'max_per_order' => 2,
							'question_set'  => 'vendor',
							'waiver'        => 'release',
						),
						array(
							'key'           => 'sponsor-package',
							'name'          => __( 'Sponsor package', 'planit-event-tickets' ),
							'admits'        => 4,
							'price_minor'   => 25000,
							'capacity'      => 10,
							'max_per_order' => 1,
							'question_set'  => 'vendor',
						),
						array(
							'key'         => 'attendee',
							'name'        => __( 'Attendee', 'planit-event-tickets' ),
							'admits'      => 1,
							'price_minor' => 0,
							'capacity'    => 0,
						),
					),
					'question_sets' => array(
						array(
							'key'           => 'vendor',
							'name'          => __( 'Business details', 'planit-event-tickets' ),
							'preset_fields' => array( 'contact' ),
							'custom'        => array(
								array(
									'id'       => 'business_name',
									'type'     => 'text',
									'label'    => __( 'Business name', 'planit-event-tickets' ),
									'required' => true,
									'door'     => true,
								),
								array(
									'id'    => 'booth_needs',
									'type'  => 'textarea',
									'label' => __( 'What do you need at your space (power, tables, tent)?', 'planit-event-tickets' ),
								),
							),
						),
					),
					'waivers'       => array( $release ),
					'publish'       => 'draft',
				),
			),
			'meeting-banquet' => array(
				'label'       => __( 'Meeting or banquet', 'planit-event-tickets' ),
				'description' => __( 'Member and guest seats, a table of eight, meal and accessibility questions.', 'planit-event-tickets' ),
				'recipe'      => array(
					'schema'        => self::SCHEMA,
					'template'      => 'meeting-banquet',
					'event'         => array( 'description' => '' ),
					'ticket_types'  => array(
						array(
							'key'           => 'member',
							'name'          => __( 'Member', 'planit-event-tickets' ),
							'admits'        => 1,
							'price_minor'   => 3500,
							'capacity'      => 0,
							'max_per_order' => 10,
							'question_set'  => 'guest',
						),
						array(
							'key'           => 'guest',
							'name'          => __( 'Guest', 'planit-event-tickets' ),
							'admits'        => 1,
							'price_minor'   => 4500,
							'capacity'      => 0,
							'max_per_order' => 10,
							'question_set'  => 'guest',
						),
						array(
							'key'           => 'table-of-8',
							'name'          => __( 'Table of eight', 'planit-event-tickets' ),
							'admits'        => 8,
							'price_minor'   => 28000,
							'capacity'      => 20,
							'max_per_order' => 2,
							'question_set'  => 'guest',
						),
					),
					'question_sets' => array(
						array(
							'key'           => 'guest',
							'name'          => __( 'Guest details', 'planit-event-tickets' ),
							'preset_fields' => array( 'dietary', 'accessibility' ),
						),
					),
					'publish'       => 'draft',
				),
			),
		);

		/**
		 * Filter the shipped recipe templates.
		 *
		 * @param array<string,array> $templates Slug => label, description and recipe.
		 */
		return (array) apply_filters( 'twtk_recipe_templates', $templates );
	}

	/**
	 * A complete recipe from a template and the event details.
	 *
	 * @param string              $slug  Template slug.
	 * @param array<string,mixed> $event title, start, end, description, capacity, venue (name, address), key.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function build_from_template( $slug, array $event ) {
		$all = self::templates();
		if ( ! isset( $all[ $slug ]['recipe'] ) || ! is_array( $all[ $slug ]['recipe'] ) ) {
			return new WP_Error( 'twtk_template', __( 'That template does not exist.', 'planit-event-tickets' ) );
		}
		$recipe          = $all[ $slug ]['recipe'];
		$recipe['event'] = array_merge( isset( $recipe['event'] ) && is_array( $recipe['event'] ) ? $recipe['event'] : array(), $event );
		if ( empty( $recipe['template'] ) ) {
			$recipe['template'] = (string) $slug;
		}
		return $recipe;
	}

	// ------------------------------------------------------------------ Validation.

	/**
	 * Check a recipe and list every problem with its location.
	 *
	 * @param mixed $recipe Decoded recipe.
	 * @return string[] Empty when the recipe is valid.
	 */
	public static function validate( $recipe ) {
		$errors = array();
		if ( ! is_array( $recipe ) ) {
			return array( self::problem( '$', __( 'The recipe must be a JSON object.', 'planit-event-tickets' ) ) );
		}
		if ( ! isset( $recipe['schema'] ) || self::SCHEMA !== $recipe['schema'] ) {
			$errors[] = self::problem( 'schema', __( 'must be the number 1.', 'planit-event-tickets' ) );
		}
		$tz = wp_timezone();

		// Event.
		$event = isset( $recipe['event'] ) && is_array( $recipe['event'] ) ? $recipe['event'] : null;
		if ( null === $event ) {
			$errors[] = self::problem( 'event', __( 'is required and must be an object.', 'planit-event-tickets' ) );
			$event    = array();
		}
		if ( ! isset( $event['title'] ) || ! is_string( $event['title'] ) || '' === trim( $event['title'] ) ) {
			$errors[] = self::problem( 'event.title', __( 'is required.', 'planit-event-tickets' ) );
		} elseif ( strlen( $event['title'] ) > 200 ) {
			$errors[] = self::problem( 'event.title', __( 'must be 200 characters or fewer.', 'planit-event-tickets' ) );
		}
		$start = self::parse_when( isset( $event['start'] ) ? $event['start'] : null, $tz );
		$end   = self::parse_when( isset( $event['end'] ) ? $event['end'] : null, $tz );
		if ( null === $start ) {
			$errors[] = self::problem( 'event.start', __( 'must be a date (2027-04-24) or date and time (2027-04-24T09:00:00-05:00).', 'planit-event-tickets' ) );
		}
		if ( null === $end ) {
			$errors[] = self::problem( 'event.end', __( 'must be a date (2027-04-24) or date and time (2027-04-24T16:00:00-05:00).', 'planit-event-tickets' ) );
		}
		if ( $start && $end && self::event_end( $end ) < self::event_start( $start ) ) {
			$errors[] = self::problem( 'event.end', __( 'must not be before the start.', 'planit-event-tickets' ) );
		}
		if ( isset( $event['capacity'] ) && ! self::is_count( $event['capacity'] ) ) {
			$errors[] = self::problem( 'event.capacity', __( 'must be a whole number, 0 or more.', 'planit-event-tickets' ) );
		}
		if ( isset( $event['key'] ) && ( ! is_string( $event['key'] ) || ! preg_match( self::KEY_RE, $event['key'] ) ) ) {
			$errors[] = self::problem( 'event.key', __( 'may use lowercase letters, numbers, hyphens and underscores (64 characters at most).', 'planit-event-tickets' ) );
		}
		if ( isset( $recipe['key'] ) && ( ! is_string( $recipe['key'] ) || ! preg_match( self::KEY_RE, $recipe['key'] ) ) ) {
			$errors[] = self::problem( 'key', __( 'may use lowercase letters, numbers, hyphens and underscores (64 characters at most).', 'planit-event-tickets' ) );
		}
		if ( isset( $event['venue'] ) ) {
			if ( ! is_array( $event['venue'] ) || ! isset( $event['venue']['name'] ) || ! is_string( $event['venue']['name'] ) || '' === trim( $event['venue']['name'] ) ) {
				$errors[] = self::problem( 'event.venue.name', __( 'is required when a venue is given.', 'planit-event-tickets' ) );
			}
		}

		// Question sets, waivers.
		$set_keys = array();
		foreach ( self::list_of( $recipe, 'question_sets', $errors ) as $i => $set ) {
			$path = 'question_sets[' . $i . ']';
			if ( ! is_array( $set ) ) {
				$errors[] = self::problem( $path, __( 'must be an object.', 'planit-event-tickets' ) );
				continue;
			}
			$key = self::check_key( $set, $path, $set_keys, $errors );
			if ( null !== $key ) {
				$set_keys[ $key ] = true;
			}
			$built = self::build_questions( $set );
			foreach ( $built['errors'] as $message ) {
				$errors[] = self::problem( $path, $message );
			}
			if ( empty( $built['questions'] ) && empty( $built['errors'] ) ) {
				$errors[] = self::problem( $path, __( 'needs at least one preset field or custom question.', 'planit-event-tickets' ) );
			}
		}
		$waiver_keys = array();
		foreach ( self::list_of( $recipe, 'waivers', $errors ) as $i => $waiver ) {
			$path = 'waivers[' . $i . ']';
			if ( ! is_array( $waiver ) ) {
				$errors[] = self::problem( $path, __( 'must be an object.', 'planit-event-tickets' ) );
				continue;
			}
			$key = self::check_key( $waiver, $path, $waiver_keys, $errors );
			if ( null !== $key ) {
				$waiver_keys[ $key ] = true;
			}
			if ( ! isset( $waiver['title'] ) || ! is_string( $waiver['title'] ) || '' === trim( $waiver['title'] ) ) {
				$errors[] = self::problem( $path . '.title', __( 'is required.', 'planit-event-tickets' ) );
			}
			if ( ! isset( $waiver['body_html'] ) || ! is_string( $waiver['body_html'] ) || '' === trim( wp_strip_all_tags( $waiver['body_html'] ) ) ) {
				$errors[] = self::problem( $path . '.body_html', __( 'is required.', 'planit-event-tickets' ) );
			}
		}

		// Ticket types and add-ons share one key space.
		$type_keys = array();
		$sections  = array(
			'ticket_types' => 'ticket',
			'addons'       => 'addon',
		);
		foreach ( $sections as $section => $kind ) {
			foreach ( self::list_of( $recipe, $section, $errors ) as $i => $type ) {
				$path = $section . '[' . $i . ']';
				if ( ! is_array( $type ) ) {
					$errors[] = self::problem( $path, __( 'must be an object.', 'planit-event-tickets' ) );
					continue;
				}
				self::validate_type( $type, $kind, $path, $type_keys, $set_keys, $waiver_keys, $tz, $errors );
			}
		}
		if ( empty( $recipe['ticket_types'] ) || ! is_array( $recipe['ticket_types'] ) ) {
			$errors[] = self::problem( 'ticket_types', __( 'needs at least one ticket type.', 'planit-event-tickets' ) );
		}

		// Emails, refund text, publish.
		if ( isset( $recipe['emails'] ) ) {
			if ( ! is_array( $recipe['emails'] ) ) {
				$errors[] = self::problem( 'emails', __( 'must be an object.', 'planit-event-tickets' ) );
			} else {
				if ( isset( $recipe['emails']['confirmation_intro'] ) && ! is_string( $recipe['emails']['confirmation_intro'] ) ) {
					$errors[] = self::problem( 'emails.confirmation_intro', __( 'must be text.', 'planit-event-tickets' ) );
				}
				if ( isset( $recipe['emails']['notify'] ) ) {
					if ( ! is_array( $recipe['emails']['notify'] ) ) {
						$errors[] = self::problem( 'emails.notify', __( 'must be a list of email addresses.', 'planit-event-tickets' ) );
					} else {
						foreach ( $recipe['emails']['notify'] as $i => $address ) {
							if ( ! is_string( $address ) || ! is_email( $address ) ) {
								$errors[] = self::problem( 'emails.notify[' . $i . ']', __( 'is not a valid email address.', 'planit-event-tickets' ) );
							}
						}
					}
				}
			}
		}
		if ( isset( $recipe['refund_policy_text'] ) && ! is_string( $recipe['refund_policy_text'] ) ) {
			$errors[] = self::problem( 'refund_policy_text', __( 'must be text.', 'planit-event-tickets' ) );
		}
		if ( isset( $recipe['publish'] ) && ! in_array( $recipe['publish'], array( 'draft', 'publish' ), true ) ) {
			$errors[] = self::problem( 'publish', __( 'must be "draft" or "publish".', 'planit-event-tickets' ) );
		}
		return $errors;
	}

	/**
	 * Check one ticket type or add-on.
	 *
	 * @param array<string,mixed> $type        Type.
	 * @param string              $kind        ticket or addon.
	 * @param string              $path        Location for messages.
	 * @param array<string,bool>  $type_keys   Keys seen so far (updated).
	 * @param array<string,bool>  $set_keys    Defined question set keys.
	 * @param array<string,bool>  $waiver_keys Defined waiver keys.
	 * @param DateTimeZone        $tz          Site timezone.
	 * @param string[]            $errors      Collected problems (updated).
	 * @return void
	 */
	private static function validate_type( array $type, $kind, $path, array &$type_keys, array $set_keys, array $waiver_keys, DateTimeZone $tz, array &$errors ) {
		$key = self::check_key( $type, $path, $type_keys, $errors );
		if ( null !== $key ) {
			$type_keys[ $key ] = true;
		}
		if ( ! isset( $type['name'] ) || ! is_string( $type['name'] ) || '' === trim( $type['name'] ) ) {
			$errors[] = self::problem( $path . '.name', __( 'is required.', 'planit-event-tickets' ) );
		} elseif ( strlen( $type['name'] ) > 190 ) {
			$errors[] = self::problem( $path . '.name', __( 'must be 190 characters or fewer.', 'planit-event-tickets' ) );
		}
		if ( isset( $type['kind'] ) && $kind !== $type['kind'] ) {
			$errors[] = self::problem( $path . '.kind', 'ticket' === $kind ? __( 'must be "ticket" here; put add-ons under "addons".', 'planit-event-tickets' ) : __( 'must be "addon" here.', 'planit-event-tickets' ) );
		}
		if ( ! isset( $type['price_minor'] ) || ! self::is_count( $type['price_minor'] ) ) {
			$errors[] = self::problem( $path . '.price_minor', __( 'is required: a whole number of the smallest currency unit (cents), 0 or more.', 'planit-event-tickets' ) );
		}
		foreach ( array( 'capacity', 'min_per_order', 'max_per_order' ) as $field ) {
			if ( isset( $type[ $field ] ) && ! self::is_count( $type[ $field ] ) ) {
				$errors[] = self::problem( $path . '.' . $field, __( 'must be a whole number, 0 or more.', 'planit-event-tickets' ) );
			}
		}
		if ( 'ticket' === $kind && isset( $type['admits'] ) && ( ! self::is_count( $type['admits'] ) || (int) $type['admits'] < 1 ) ) {
			$errors[] = self::problem( $path . '.admits', __( 'must be a whole number, 1 or more.', 'planit-event-tickets' ) );
		}
		$min = isset( $type['min_per_order'] ) && self::is_count( $type['min_per_order'] ) ? (int) $type['min_per_order'] : 1;
		$max = isset( $type['max_per_order'] ) && self::is_count( $type['max_per_order'] ) && (int) $type['max_per_order'] > 0 ? (int) $type['max_per_order'] : 10;
		if ( $min > $max ) {
			$errors[] = self::problem( $path . '.min_per_order', __( 'cannot be more than max_per_order.', 'planit-event-tickets' ) );
		}
		if ( isset( $type['status'] ) && ! in_array( $type['status'], array( 'active', 'hidden' ), true ) ) {
			$errors[] = self::problem( $path . '.status', __( 'must be "active" or "hidden".', 'planit-event-tickets' ) );
		}
		$from = null;
		$to   = null;
		if ( isset( $type['sale_start'] ) && '' !== $type['sale_start'] ) {
			$from = self::parse_when( $type['sale_start'], $tz );
			if ( null === $from ) {
				$errors[] = self::problem( $path . '.sale_start', __( 'must be a date or a date and time.', 'planit-event-tickets' ) );
			}
		}
		if ( isset( $type['sale_end'] ) && '' !== $type['sale_end'] ) {
			$to = self::parse_when( $type['sale_end'], $tz );
			if ( null === $to ) {
				$errors[] = self::problem( $path . '.sale_end', __( 'must be a date or a date and time.', 'planit-event-tickets' ) );
			}
		}
		if ( $from && $to && self::event_end( $to ) <= self::event_start( $from ) ) {
			$errors[] = self::problem( $path . '.sale_end', __( 'must be after sale_start.', 'planit-event-tickets' ) );
		}
		if ( isset( $type['price_tiers'] ) ) {
			if ( ! is_array( $type['price_tiers'] ) ) {
				$errors[] = self::problem( $path . '.price_tiers', __( 'must be a list.', 'planit-event-tickets' ) );
			} else {
				foreach ( $type['price_tiers'] as $t => $tier ) {
					$tier_path = $path . '.price_tiers[' . $t . ']';
					if ( ! is_array( $tier ) || null === self::parse_when( isset( $tier['until'] ) ? $tier['until'] : null, $tz ) ) {
						$errors[] = self::problem( $tier_path . '.until', __( 'must be a date or a date and time.', 'planit-event-tickets' ) );
					}
					if ( ! is_array( $tier ) || ! isset( $tier['price_minor'] ) || ! self::is_count( $tier['price_minor'] ) ) {
						$errors[] = self::problem( $tier_path . '.price_minor', __( 'must be a whole number of the smallest currency unit, 0 or more.', 'planit-event-tickets' ) );
					}
				}
			}
		}
		$set_ref = self::question_set_ref( $type );
		if ( isset( $type['questions'] ) && ( ! is_array( $type['questions'] ) || count( $type['questions'] ) > 1 ) ) {
			$errors[] = self::problem( $path . '.questions', __( 'use "question_set" with one question set key.', 'planit-event-tickets' ) );
		} elseif ( '' !== $set_ref && ! isset( $set_keys[ $set_ref ] ) ) {
			$errors[] = self::problem( $path . '.question_set', sprintf( /* translators: %s: key */ __( 'refers to "%s", which is not in question_sets.', 'planit-event-tickets' ), $set_ref ) );
		}
		if ( isset( $type['waiver'] ) && '' !== $type['waiver'] && ( ! is_string( $type['waiver'] ) || ! isset( $waiver_keys[ $type['waiver'] ] ) ) ) {
			$errors[] = self::problem( $path . '.waiver', sprintf( /* translators: %s: key */ __( 'refers to "%s", which is not in waivers.', 'planit-event-tickets' ), is_string( $type['waiver'] ) ? $type['waiver'] : '?' ) );
		}
	}

	/**
	 * The question set key a type refers to (`question_set`, or a one-item `questions` list).
	 *
	 * @param array<string,mixed> $type Type.
	 * @return string
	 */
	private static function question_set_ref( array $type ) {
		if ( isset( $type['question_set'] ) && is_string( $type['question_set'] ) ) {
			return $type['question_set'];
		}
		if ( isset( $type['questions'] ) && is_array( $type['questions'] ) && 1 === count( $type['questions'] ) && is_string( reset( $type['questions'] ) ) ) {
			return (string) reset( $type['questions'] );
		}
		return '';
	}

	/**
	 * Validate a `key` field. Returns the key when usable.
	 *
	 * @param array<string,mixed> $item   Item.
	 * @param string              $path   Location.
	 * @param array<string,bool>  $seen   Keys already used.
	 * @param string[]            $errors Problems (updated).
	 * @return string|null
	 */
	private static function check_key( array $item, $path, array $seen, array &$errors ) {
		if ( ! isset( $item['key'] ) || ! is_string( $item['key'] ) || ! preg_match( self::KEY_RE, $item['key'] ) ) {
			$errors[] = self::problem( $path . '.key', __( 'is required: lowercase letters, numbers, hyphens and underscores (64 characters at most).', 'planit-event-tickets' ) );
			return null;
		}
		if ( isset( $seen[ $item['key'] ] ) ) {
			$errors[] = self::problem( $path . '.key', sprintf( /* translators: %s: key */ __( '"%s" is used twice.', 'planit-event-tickets' ), $item['key'] ) );
			return null;
		}
		return $item['key'];
	}

	/**
	 * Optional list at a key; reports a wrong type.
	 *
	 * @param array<string,mixed> $recipe Recipe.
	 * @param string              $name   Key.
	 * @param string[]            $errors Problems (updated).
	 * @return array<int,mixed>
	 */
	private static function list_of( array $recipe, $name, array &$errors ) {
		if ( ! isset( $recipe[ $name ] ) ) {
			return array();
		}
		if ( ! is_array( $recipe[ $name ] ) || ( array() !== $recipe[ $name ] && array_keys( $recipe[ $name ] ) !== range( 0, count( $recipe[ $name ] ) - 1 ) ) ) {
			$errors[] = self::problem( $name, __( 'must be a list.', 'planit-event-tickets' ) );
			return array();
		}
		return $recipe[ $name ];
	}

	/**
	 * "path: message".
	 *
	 * @param string $path    Location.
	 * @param string $message Message.
	 * @return string
	 */
	private static function problem( $path, $message ) {
		return $path . ': ' . $message;
	}

	/**
	 * Whole number, 0 or more. Floats and fractional strings are rejected: money is never a float.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_count( $value ) {
		if ( is_int( $value ) ) {
			return $value >= 0;
		}
		return is_string( $value ) && (bool) preg_match( '/^\d{1,9}$/', $value );
	}

	/**
	 * Parse a recipe date or date-time.
	 *
	 * @param mixed        $value Value.
	 * @param DateTimeZone $tz    Site timezone for values without an offset.
	 * @return array{dt:DateTimeImmutable,date_only:bool}|null
	 */
	private static function parse_when( $value, DateTimeZone $tz ) {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})([T ]\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:?\d{2})?)?$/', $value, $m ) ) {
			return null;
		}
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		try {
			$dt = new DateTimeImmutable( $value, $tz );
		} catch ( Exception $e ) {
			return null;
		}
		return array(
			'dt'        => $dt->setTimezone( $tz ),
			'date_only' => ! isset( $m[4] ),
		);
	}

	/**
	 * Start moment (a date-only start is the start of that day).
	 *
	 * @param array{dt:DateTimeImmutable,date_only:bool} $when Parsed value.
	 * @return int
	 */
	private static function event_start( array $when ) {
		return $when['date_only'] ? $when['dt']->setTime( 0, 0, 0 )->getTimestamp() : $when['dt']->getTimestamp();
	}

	/**
	 * End moment (a date-only end is the end of that day).
	 *
	 * @param array{dt:DateTimeImmutable,date_only:bool} $when Parsed value.
	 * @return int
	 */
	private static function event_end( array $when ) {
		return $when['date_only'] ? $when['dt']->setTime( 23, 59, 59 )->getTimestamp() : $when['dt']->getTimestamp();
	}

	/**
	 * Questions of a set from its preset fields and custom questions.
	 *
	 * @param array<string,mixed> $set Recipe question set.
	 * @return array{questions:array<int,array<string,mixed>>,errors:string[]}
	 */
	private static function build_questions( array $set ) {
		$errors  = array();
		$merged  = array();
		$presets = TWTK_Questions::presets();
		if ( isset( $set['preset_fields'] ) ) {
			if ( ! is_array( $set['preset_fields'] ) ) {
				$errors[] = __( 'preset_fields must be a list.', 'planit-event-tickets' );
			} else {
				foreach ( $set['preset_fields'] as $preset_key ) {
					if ( ! is_string( $preset_key ) || ! isset( $presets[ $preset_key ] ) ) {
						$errors[] = sprintf(
							/* translators: 1: preset key, 2: list of valid keys */
							__( 'preset field "%1$s" does not exist. Available: %2$s.', 'planit-event-tickets' ),
							is_string( $preset_key ) ? $preset_key : '?',
							implode( ', ', array_keys( $presets ) )
						);
						continue;
					}
					foreach ( (array) $presets[ $preset_key ]['questions'] as $question ) {
						$merged[] = $question;
					}
				}
			}
		}
		if ( isset( $set['custom'] ) ) {
			if ( ! is_array( $set['custom'] ) ) {
				$errors[] = __( 'custom must be a list of questions.', 'planit-event-tickets' );
			} else {
				foreach ( $set['custom'] as $question ) {
					$merged[] = $question;
				}
			}
		}
		if ( ! empty( $errors ) ) {
			return array(
				'questions' => array(),
				'errors'    => $errors,
			);
		}
		if ( empty( $merged ) ) {
			return array(
				'questions' => array(),
				'errors'    => array(),
			);
		}
		return TWTK_Questions::normalize_definition( $merged );
	}

	// ------------------------------------------------------------------ Apply.

	/**
	 * Create or update the event a recipe describes. Safe to run again.
	 *
	 * @param array<string,mixed> $recipe A recipe.
	 * @param array<string,mixed> $args   event_id (update this event), allow_publish (bool, default: the user can publish posts),
	 *                                    map_seed (sets and waivers to reuse: {sets:{key:id}, waivers:{key:family_id}}).
	 * @return array<string,mixed>|WP_Error event_id, created, status, types (key => id), warnings.
	 */
	public static function apply( array $recipe, array $args = array() ) {
		/**
		 * Filter a recipe before it is validated and applied.
		 *
		 * @param array<string,mixed> $recipe Recipe.
		 * @param array<string,mixed> $args   Arguments.
		 */
		$recipe = (array) apply_filters( 'twtk_recipe_before_apply', $recipe, $args );

		$problems = self::validate( $recipe );
		if ( ! empty( $problems ) ) {
			return new WP_Error( 'twtk_recipe_invalid', __( 'The recipe has problems.', 'planit-event-tickets' ), array( 'errors' => $problems ) );
		}

		$tz       = wp_timezone();
		$event_in = $recipe['event'];
		$warnings = array();
		$key      = self::event_key( $recipe );

		$allow_publish = isset( $args['allow_publish'] ) ? (bool) $args['allow_publish'] : current_user_can( 'publish_posts' );
		$want_publish  = isset( $recipe['publish'] ) && 'publish' === $recipe['publish'] && $allow_publish;

		// 1. The event: an explicit target, the one this key made before, or a new draft.
		$event_id = isset( $args['event_id'] ) ? absint( $args['event_id'] ) : 0;
		if ( $event_id > 0 ) {
			$existing = get_post( $event_id );
			if ( ! $existing || 'twec_event' !== $existing->post_type ) {
				return new WP_Error( 'twtk_event', __( 'That event could not be found.', 'planit-event-tickets' ) );
			}
		} else {
			$event_id = self::find_event( $key );
		}
		$created = $event_id < 1;
		$post    = array(
			'post_type'    => 'twec_event',
			'post_title'   => sanitize_text_field( (string) $event_in['title'] ),
			'post_content' => isset( $event_in['description'] ) && is_string( $event_in['description'] ) ? wp_kses_post( $event_in['description'] ) : '',
		);
		if ( $created ) {
			$post['post_status'] = $want_publish ? 'publish' : 'draft';
			$event_id            = wp_insert_post( wp_slash( $post ), true );
		} else {
			$post['ID'] = $event_id;
			if ( $want_publish ) {
				$post['post_status'] = 'publish';
			}
			if ( ! isset( $event_in['description'] ) ) {
				unset( $post['post_content'] );
			}
			$event_id = wp_update_post( wp_slash( $post ), true );
		}
		if ( is_wp_error( $event_id ) || (int) $event_id < 1 ) {
			return is_wp_error( $event_id ) ? $event_id : new WP_Error( 'twtk_event', __( 'The event could not be saved.', 'planit-event-tickets' ) );
		}
		$event_id = (int) $event_id;

		// 2. Dates and venue (PlanIt's own meta).
		$start = self::parse_when( $event_in['start'], $tz );
		$end   = self::parse_when( $event_in['end'], $tz );
		if ( $start && $end ) {
			$all_day = $start['date_only'] && $end['date_only'];
			update_post_meta( $event_id, '_twec_event_all_day', $all_day ? '1' : '0' );
			update_post_meta( $event_id, '_twec_event_start_date', $start['dt']->format( $all_day ? 'Y-m-d 00:00:00' : 'Y-m-d H:i:s' ) );
			update_post_meta( $event_id, '_twec_event_end_date', $end['dt']->format( $all_day ? 'Y-m-d 23:59:59' : 'Y-m-d H:i:s' ) );
			update_post_meta( $event_id, '_twec_event_start_time', $all_day ? '00:00:00' : $start['dt']->format( 'H:i:s' ) );
			update_post_meta( $event_id, '_twec_event_end_time', $all_day ? '23:59:59' : $end['dt']->format( 'H:i:s' ) );
		}
		if ( isset( $event_in['venue'] ) && is_array( $event_in['venue'] ) ) {
			$venue_id = self::ensure_venue( $event_in['venue'] );
			if ( $venue_id > 0 ) {
				update_post_meta( $event_id, '_twec_event_venue', $venue_id );
			}
		}

		// 3. Keys and the map from recipe keys to rows.
		update_post_meta( $event_id, self::KEY_META, $key );
		if ( ! empty( $recipe['template'] ) && is_string( $recipe['template'] ) ) {
			update_post_meta( $event_id, self::TPL_META, sanitize_key( $recipe['template'] ) );
		}
		$map = self::read_map( $event_id );
		if ( isset( $args['map_seed'] ) && is_array( $args['map_seed'] ) ) {
			foreach ( array( 'sets', 'waivers' ) as $section ) {
				if ( empty( $map[ $section ] ) && isset( $args['map_seed'][ $section ] ) && is_array( $args['map_seed'][ $section ] ) ) {
					$map[ $section ] = array_map( 'absint', $args['map_seed'][ $section ] );
				}
			}
		}

		// 4. Question sets and waivers.
		$set_ids = array();
		foreach ( isset( $recipe['question_sets'] ) ? $recipe['question_sets'] : array() as $set ) {
			$built = self::build_questions( $set );
			$name  = isset( $set['name'] ) && is_string( $set['name'] ) && '' !== trim( $set['name'] ) ? $set['name'] : $event_in['title'] . ' - ' . $set['key'];
			$prior = isset( $map['sets'][ $set['key'] ] ) ? (int) $map['sets'][ $set['key'] ] : 0;
			$id    = TWTK_Questions::save_set( $prior, $name, $built['questions'] );
			if ( is_wp_error( $id ) && $prior > 0 ) {
				$id = TWTK_Questions::save_set( 0, $name, $built['questions'] );
			}
			if ( is_wp_error( $id ) ) {
				$warnings[] = $set['key'] . ': ' . $id->get_error_message();
				continue;
			}
			$set_ids[ $set['key'] ]     = (int) $id;
			$map['sets'][ $set['key'] ] = (int) $id;
		}
		$waiver_ids = array();
		foreach ( isset( $recipe['waivers'] ) ? $recipe['waivers'] : array() as $waiver ) {
			$data   = array(
				'title'          => $waiver['title'],
				'body_html'      => $waiver['body_html'],
				'checkbox_label' => isset( $waiver['checkbox_label'] ) && is_string( $waiver['checkbox_label'] ) ? $waiver['checkbox_label'] : '',
				'per_ticket'     => ! empty( $waiver['per_ticket'] ),
				'require_name'   => ! empty( $waiver['require_name'] ),
			);
			$prior  = isset( $map['waivers'][ $waiver['key'] ] ) ? (int) $map['waivers'][ $waiver['key'] ] : 0;
			$row_id = TWTK_Waivers::save( $data, $prior );
			if ( is_wp_error( $row_id ) && $prior > 0 && 'twtk_missing' === $row_id->get_error_code() ) {
				$row_id = TWTK_Waivers::save( $data, 0 );
			}
			if ( is_wp_error( $row_id ) ) {
				$warnings[] = $waiver['key'] . ': ' . $row_id->get_error_message();
				continue;
			}
			$row                              = TWTK_Waivers::get( (int) $row_id );
			$family                           = $row && (int) $row['family_id'] > 0 ? (int) $row['family_id'] : (int) $row_id;
			$waiver_ids[ $waiver['key'] ]     = $family;
			$map['waivers'][ $waiver['key'] ] = $family;
		}

		// 5. Ticket types and add-ons.
		$currency = TWTK_Gateway_Stripe::currency();
		$types    = array();
		$order    = 0;
		foreach ( array( 'ticket_types', 'addons' ) as $section ) {
			foreach ( isset( $recipe[ $section ] ) ? $recipe[ $section ] : array() as $item ) {
				++$order;
				$result = self::save_type( $event_id, $item, 'ticket_types' === $section ? 'ticket' : 'addon', $order, $currency, $map, $set_ids, $waiver_ids, $tz );
				if ( is_wp_error( $result['id'] ) ) {
					$warnings[] = $item['key'] . ': ' . $result['id']->get_error_message();
					continue;
				}
				$types[ $item['key'] ]        = (int) $result['id'];
				$map['types'][ $item['key'] ] = (int) $result['id'];
				$warnings                     = array_merge( $warnings, $result['warnings'] );
			}
		}

		// 6. Event-wide limit, emails, refund text.
		if ( isset( $event_in['capacity'] ) ) {
			if ( ! TWTK_Capacity::set_event_capacity( $event_id, (int) $event_in['capacity'] ) ) {
				$warnings[] = __( 'The overall ticket limit was not changed: more tickets are already sold or on hold.', 'planit-event-tickets' );
			}
		}
		if ( isset( $recipe['emails'] ) && is_array( $recipe['emails'] ) ) {
			if ( isset( $recipe['emails']['confirmation_intro'] ) ) {
				update_post_meta( $event_id, TWTK_Settings::EVENT_INTRO_META, sanitize_textarea_field( (string) $recipe['emails']['confirmation_intro'] ) );
			}
			if ( isset( $recipe['emails']['notify'] ) ) {
				update_post_meta( $event_id, TWTK_Settings::EVENT_NOTIFY_META, TWTK_Settings::sanitize_email_list( implode( ',', (array) $recipe['emails']['notify'] ) ) );
			}
		}
		if ( isset( $recipe['refund_policy_text'] ) ) {
			update_post_meta( $event_id, TWTK_Refunds::EVENT_POLICY_META, sanitize_textarea_field( (string) $recipe['refund_policy_text'] ) );
		}

		update_post_meta( $event_id, self::MAP_META, wp_json_encode( $map ) );

		$post_now = get_post( $event_id );
		$result   = array(
			'event_id' => $event_id,
			'created'  => $created,
			'status'   => $post_now && isset( $post_now->post_status ) ? (string) $post_now->post_status : '',
			'types'    => $types,
			'warnings' => $warnings,
		);

		/**
		 * Fires after a recipe has been applied.
		 *
		 * @param int                 $event_id Event ID.
		 * @param array<string,mixed> $recipe   Recipe.
		 * @param array<string,mixed> $result   Result.
		 */
		do_action( 'twtk_recipe_applied', $event_id, $recipe, $result );
		return $result;
	}

	/**
	 * Create or update one ticket type or add-on.
	 *
	 * @param int                 $event_id   Event ID.
	 * @param array<string,mixed> $item       Recipe item.
	 * @param string              $kind       ticket or addon.
	 * @param int                 $order      Sort order.
	 * @param string              $currency   Currency.
	 * @param array<string,mixed> $map        Key map (read).
	 * @param array<string,int>   $set_ids    Question set key => ID.
	 * @param array<string,int>   $waiver_ids Waiver key => family ID.
	 * @param DateTimeZone        $tz         Site timezone.
	 * @return array{id:int|WP_Error,warnings:string[]}
	 */
	private static function save_type( $event_id, array $item, $kind, $order, $currency, array $map, array $set_ids, array $waiver_ids, DateTimeZone $tz ) {
		$warnings = array();
		$input    = array(
			'kind'          => $kind,
			'name'          => $item['name'],
			'description'   => isset( $item['description'] ) && is_string( $item['description'] ) ? $item['description'] : '',
			'price_minor'   => (int) $item['price_minor'],
			'capacity'      => isset( $item['capacity'] ) ? (int) $item['capacity'] : 0,
			'min_per_order' => isset( $item['min_per_order'] ) ? (int) $item['min_per_order'] : 1,
			'max_per_order' => isset( $item['max_per_order'] ) ? (int) $item['max_per_order'] : 10,
			'status'        => isset( $item['status'] ) ? $item['status'] : 'active',
			'sort_order'    => $order,
		);
		if ( 'ticket' === $kind ) {
			$input['admits'] = isset( $item['admits'] ) ? (int) $item['admits'] : 1;
		}
		if ( ! empty( $item['sale_start'] ) ) {
			$when                = self::parse_when( $item['sale_start'], $tz );
			$input['sale_start'] = $when ? ( $when['date_only'] ? $when['dt']->format( 'Y-m-d 00:00:00' ) : $when['dt']->format( 'Y-m-d H:i:s' ) ) : '';
		}
		if ( ! empty( $item['sale_end'] ) ) {
			$when              = self::parse_when( $item['sale_end'], $tz );
			$input['sale_end'] = $when ? ( $when['date_only'] ? $when['dt']->format( 'Y-m-d 23:59:59' ) : $when['dt']->format( 'Y-m-d H:i:s' ) ) : '';
		}
		$tiers = array();
		if ( ! empty( $item['price_tiers'] ) && is_array( $item['price_tiers'] ) ) {
			foreach ( $item['price_tiers'] as $tier ) {
				$when = self::parse_when( $tier['until'], $tz );
				if ( ! $when ) {
					continue;
				}
				$moment  = $when['date_only'] ? $when['dt']->setTime( 23, 59, 59 ) : $when['dt'];
				$tiers[] = array(
					'until'       => $moment->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
					'price_minor' => (int) $tier['price_minor'],
				);
			}
			usort(
				$tiers,
				static function ( $a, $b ) {
					return strcmp( $a['until'], $b['until'] );
				}
			);
		}
		$input['price_tiers']     = $tiers;
		$set_ref                  = self::question_set_ref( $item );
		$input['question_set_id'] = '' !== $set_ref && isset( $set_ids[ $set_ref ] ) ? $set_ids[ $set_ref ] : 0;
		$input['waiver_id']       = ! empty( $item['waiver'] ) && isset( $waiver_ids[ $item['waiver'] ] ) ? $waiver_ids[ $item['waiver'] ] : 0;

		$clean = TWTK_Ticket_Types::sanitize( $input, $currency );
		if ( ! empty( $clean['errors'] ) ) {
			return array(
				'id'       => new WP_Error( 'twtk_type', implode( ' ', $clean['errors'] ) ),
				'warnings' => $warnings,
			);
		}
		$data = $clean['data'];

		$prior = isset( $map['types'][ $item['key'] ] ) ? (int) $map['types'][ $item['key'] ] : 0;
		$row   = $prior > 0 ? TWTK_Ticket_Types::get( $prior ) : null;
		if ( $row && (int) $row['event_id'] === (int) $event_id ) {
			$updated = TWTK_Ticket_Types::update( $prior, $data );
			if ( is_wp_error( $updated ) ) {
				$warnings[] = $item['key'] . ': ' . $updated->get_error_message();
			}
			return array(
				'id'       => $prior,
				'warnings' => $warnings,
			);
		}
		return array(
			'id'       => TWTK_Ticket_Types::create( $event_id, $data ),
			'warnings' => $warnings,
		);
	}

	/**
	 * The recipe key for an event: explicit, or made from the title and start date.
	 *
	 * @param array<string,mixed> $recipe Validated recipe.
	 * @return string
	 */
	public static function event_key( array $recipe ) {
		if ( ! empty( $recipe['key'] ) ) {
			return (string) $recipe['key'];
		}
		if ( ! empty( $recipe['event']['key'] ) ) {
			return (string) $recipe['event']['key'];
		}
		$title = sanitize_title( (string) $recipe['event']['title'] );
		$day   = substr( (string) $recipe['event']['start'], 0, 10 );
		return substr( ( '' !== $title ? $title : 'event' ) . '-' . $day, 0, 64 );
	}

	/**
	 * The event a key made before.
	 *
	 * @param string $key Recipe key.
	 * @return int Event ID or 0.
	 */
	private static function find_event( $key ) {
		$ids = get_posts(
			array(
				'post_type'      => 'twec_event',
				'post_status'    => 'any',
				'meta_key'       => self::KEY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One lookup by the recipe key.
				'meta_value'     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One lookup by the recipe key.
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		return is_array( $ids ) && ! empty( $ids ) ? (int) reset( $ids ) : 0;
	}

	/**
	 * Find or create a venue by name.
	 *
	 * @param array<string,mixed> $venue name and optional address.
	 * @return int Venue post ID or 0.
	 */
	private static function ensure_venue( array $venue ) {
		$name = sanitize_text_field( (string) $venue['name'] );
		$ids  = get_posts(
			array(
				'post_type'      => 'twec_venue',
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'title'          => $name,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		if ( is_array( $ids ) && ! empty( $ids ) ) {
			return (int) reset( $ids );
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => 'twec_venue',
					'post_title'  => $name,
					'post_status' => 'publish',
				)
			),
			true
		);
		if ( is_wp_error( $id ) || (int) $id < 1 ) {
			return 0;
		}
		if ( isset( $venue['address'] ) && is_string( $venue['address'] ) && '' !== trim( $venue['address'] ) ) {
			update_post_meta( (int) $id, '_twec_venue_address', sanitize_text_field( $venue['address'] ) );
		}
		return (int) $id;
	}

	/**
	 * Stored map of recipe keys to rows for an event.
	 *
	 * @param int $event_id Event ID.
	 * @return array{types:array<string,int>,sets:array<string,int>,waivers:array<string,int>}
	 */
	public static function read_map( $event_id ) {
		$raw     = get_post_meta( (int) $event_id, self::MAP_META, true );
		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$decoded = is_array( $decoded ) ? $decoded : array();
		return array(
			'types'   => isset( $decoded['types'] ) && is_array( $decoded['types'] ) ? array_map( 'absint', $decoded['types'] ) : array(),
			'sets'    => isset( $decoded['sets'] ) && is_array( $decoded['sets'] ) ? array_map( 'absint', $decoded['sets'] ) : array(),
			'waivers' => isset( $decoded['waivers'] ) && is_array( $decoded['waivers'] ) ? array_map( 'absint', $decoded['waivers'] ) : array(),
		);
	}

	// ------------------------------------------------------------------ Export and duplicate.

	/**
	 * A recipe that describes an existing event (R-101).
	 *
	 * @param int $event_id Event ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function export( $event_id ) {
		$out = self::export_with_map( $event_id );
		return is_wp_error( $out ) ? $out : $out['recipe'];
	}

	/**
	 * Export plus the set and waiver IDs behind the keys (used by duplicate to reuse them).
	 *
	 * @param int $event_id Event ID.
	 * @return array{recipe:array<string,mixed>,sets:array<string,int>,waivers:array<string,int>}|WP_Error
	 */
	private static function export_with_map( $event_id ) {
		$event_id = (int) $event_id;
		$post     = get_post( $event_id );
		if ( ! $post || 'twec_event' !== $post->post_type ) {
			return new WP_Error( 'twtk_event', __( 'That event could not be found.', 'planit-event-tickets' ) );
		}
		$tz  = wp_timezone();
		$map = self::read_map( $event_id );

		$all_day  = '1' === (string) get_post_meta( $event_id, '_twec_event_all_day', true );
		$start    = (string) get_post_meta( $event_id, '_twec_event_start_date', true );
		$end      = (string) get_post_meta( $event_id, '_twec_event_end_date', true );
		$event    = array(
			'title'       => (string) $post->post_title,
			'start'       => self::export_when( $start, $all_day, $tz ),
			'end'         => self::export_when( $end, $all_day, $tz ),
			'description' => (string) $post->post_content,
		);
		$venue_id = (int) get_post_meta( $event_id, '_twec_event_venue', true );
		if ( $venue_id > 0 && get_post( $venue_id ) ) {
			$venue = array( 'name' => (string) get_the_title( $venue_id ) );
			$addr  = (string) get_post_meta( $venue_id, '_twec_venue_address', true );
			if ( '' !== $addr ) {
				$venue['address'] = $addr;
			}
			$event['venue'] = $venue;
		}
		$limit             = TWTK_Capacity::event_limit( $event_id );
		$event['capacity'] = $limit ? $limit['capacity'] : 0;

		$recipe = array(
			'schema' => self::SCHEMA,
			'event'  => $event,
		);
		$tpl    = (string) get_post_meta( $event_id, self::TPL_META, true );
		if ( '' !== $tpl ) {
			$recipe['template'] = $tpl;
		}

		$rev_types = array_flip( $map['types'] );
		$rev_sets  = array_flip( $map['sets'] );
		$rev_wv    = array_flip( $map['waivers'] );
		$used_keys = array();
		$sets_out  = array();
		$wv_out    = array();
		$set_key   = array();
		$wv_key    = array();
		$types_out = array();
		$addons    = array();
		$sets_map  = array();
		$wv_map    = array();

		foreach ( TWTK_Ticket_Types::get_for_event( $event_id, array( 'active', 'hidden' ) ) as $type ) {
			$id                = (int) $type['id'];
			$key               = isset( $rev_types[ $id ] ) ? (string) $rev_types[ $id ] : self::unique_key( sanitize_title( (string) $type['name'] ), $used_keys );
			$used_keys[ $key ] = true;

			$item = array(
				'key'  => $key,
				'name' => (string) $type['name'],
			);
			if ( 'ticket' === $type['kind'] ) {
				$item['admits'] = (int) $type['admits'];
			}
			$item['price_minor'] = (int) $type['price_minor'];
			$tiers               = array();
			foreach ( TWTK_Ticket_Types::tiers( $type ) as $tier ) {
				$until = isset( $tier['until'] ) ? strtotime( (string) $tier['until'] ) : false;
				if ( false === $until ) {
					continue;
				}
				$local   = ( new DateTimeImmutable( '@' . $until ) )->setTimezone( $tz );
				$tiers[] = array(
					'until'       => '23:59:59' === $local->format( 'H:i:s' ) ? $local->format( 'Y-m-d' ) : $local->format( 'Y-m-d\TH:i:s' ),
					'price_minor' => (int) $tier['price_minor'],
				);
			}
			if ( ! empty( $tiers ) ) {
				$item['price_tiers'] = $tiers;
			}
			$item['capacity']      = (int) $type['capacity'];
			$item['min_per_order'] = (int) $type['min_per_order'];
			$item['max_per_order'] = (int) $type['max_per_order'];
			foreach ( array(
				'sale_start' => 'sale_start_gmt',
				'sale_end'   => 'sale_end_gmt',
			) as $field => $column ) {
				if ( ! empty( $type[ $column ] ) ) {
					$local = ( new DateTimeImmutable( (string) $type[ $column ], new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
					if ( 'sale_start' === $field && '00:00:00' === $local->format( 'H:i:s' ) ) {
						$item[ $field ] = $local->format( 'Y-m-d' );
					} elseif ( 'sale_end' === $field && '23:59:59' === $local->format( 'H:i:s' ) ) {
						$item[ $field ] = $local->format( 'Y-m-d' );
					} else {
						$item[ $field ] = $local->format( 'Y-m-d\TH:i:s' );
					}
				}
			}
			if ( '' !== trim( (string) $type['description'] ) ) {
				$item['description'] = (string) $type['description'];
			}
			if ( 'hidden' === $type['status'] ) {
				$item['status'] = 'hidden';
			}

			$set_id = (int) $type['question_set_id'];
			if ( $set_id > 0 ) {
				if ( ! isset( $set_key[ $set_id ] ) ) {
					$set = TWTK_Questions::get_set( $set_id );
					if ( $set ) {
						$k                  = isset( $rev_sets[ $set_id ] ) ? (string) $rev_sets[ $set_id ] : self::unique_key( 'qs-' . $set_id, $used_keys );
						$used_keys[ $k ]    = true;
						$set_key[ $set_id ] = $k;
						$sets_map[ $k ]     = $set_id;
						$sets_out[]         = array(
							'key'           => $k,
							'name'          => (string) $set['name'],
							'preset_fields' => array(),
							'custom'        => array_values( $set['questions'] ),
						);
					}
				}
				if ( isset( $set_key[ $set_id ] ) ) {
					$item['question_set'] = $set_key[ $set_id ];
				}
			}
			$waiver_id = (int) $type['waiver_id'];
			if ( $waiver_id > 0 ) {
				$current = TWTK_Waivers::current( $waiver_id );
				if ( $current ) {
					$family = (int) $current['family_id'] > 0 ? (int) $current['family_id'] : (int) $current['id'];
					if ( ! isset( $wv_key[ $family ] ) ) {
						$k                 = isset( $rev_wv[ $family ] ) ? (string) $rev_wv[ $family ] : self::unique_key( 'waiver-' . $family, $used_keys );
						$used_keys[ $k ]   = true;
						$wv_key[ $family ] = $k;
						$wv_map[ $k ]      = $family;
						$wv_out[]          = array(
							'key'            => $k,
							'title'          => (string) $current['title'],
							'body_html'      => (string) $current['body_html'],
							'checkbox_label' => (string) $current['checkbox_label'],
							'per_ticket'     => (bool) $current['per_ticket'],
							'require_name'   => (bool) $current['require_name'],
						);
					}
					$item['waiver'] = $wv_key[ $family ];
				}
			}

			if ( 'addon' === $type['kind'] ) {
				$addons[] = $item;
			} else {
				$types_out[] = $item;
			}
		}
		$recipe['ticket_types'] = $types_out;
		if ( ! empty( $addons ) ) {
			$recipe['addons'] = $addons;
		}
		if ( ! empty( $sets_out ) ) {
			$recipe['question_sets'] = $sets_out;
		}
		if ( ! empty( $wv_out ) ) {
			$recipe['waivers'] = $wv_out;
		}

		$emails = array();
		$intro  = trim( (string) get_post_meta( $event_id, TWTK_Settings::EVENT_INTRO_META, true ) );
		if ( '' !== $intro ) {
			$emails['confirmation_intro'] = $intro;
		}
		$notify = trim( (string) get_post_meta( $event_id, TWTK_Settings::EVENT_NOTIFY_META, true ) );
		if ( '' !== $notify ) {
			$emails['notify'] = array_values( array_filter( array_map( 'trim', explode( ',', $notify ) ) ) );
		}
		if ( ! empty( $emails ) ) {
			$recipe['emails'] = $emails;
		}
		$policy = trim( (string) get_post_meta( $event_id, TWTK_Refunds::EVENT_POLICY_META, true ) );
		if ( '' !== $policy ) {
			$recipe['refund_policy_text'] = $policy;
		}
		$recipe['publish'] = 'draft';

		return array(
			'recipe'  => $recipe,
			'sets'    => $sets_map,
			'waivers' => $wv_map,
		);
	}

	/**
	 * A stored PlanIt datetime as a recipe date or date-time.
	 *
	 * @param string       $stored  `Y-m-d H:i:s` in the site timezone.
	 * @param bool         $all_day All-day event.
	 * @param DateTimeZone $tz      Site timezone.
	 * @return string
	 */
	private static function export_when( $stored, $all_day, DateTimeZone $tz ) {
		if ( '' === $stored ) {
			return '';
		}
		try {
			$dt = new DateTimeImmutable( $stored, $tz );
		} catch ( Exception $e ) {
			return '';
		}
		return $all_day ? $dt->format( 'Y-m-d' ) : $dt->format( 'Y-m-d\TH:i:s' );
	}

	/**
	 * A key not used yet.
	 *
	 * @param string              $base Wanted key.
	 * @param array<string,mixed> $used Keys in use.
	 * @return string
	 */
	private static function unique_key( $base, array $used ) {
		$base = '' === $base ? 'item' : substr( $base, 0, 58 );
		$key  = $base;
		$n    = 2;
		while ( isset( $used[ $key ] ) ) {
			$key = $base . '-' . $n;
			++$n;
		}
		return $key;
	}

	/**
	 * Copy an event with its tickets, add-ons, questions and waivers into a new draft (R-101).
	 *
	 * Dates move by the shift. Sold counts, orders and tickets are not copied. Question sets and waivers are shared with the
	 * original so acceptance history stays in one family.
	 *
	 * @param int                 $event_id Source event ID.
	 * @param array<string,mixed> $args     shift (e.g. "+1 year", "+0 days"), title.
	 * @return array<string,mixed>|WP_Error Same shape as apply().
	 */
	public static function duplicate( $event_id, array $args = array() ) {
		$shift = isset( $args['shift'] ) ? trim( (string) $args['shift'] ) : '+1 year';
		if ( ! preg_match( '/^[+-]?\d{1,4} (day|days|week|weeks|month|months|year|years)$/', $shift ) ) {
			return new WP_Error( 'twtk_shift', __( 'Use a shift like "+1 year", "+2 weeks" or "+0 days".', 'planit-event-tickets' ) );
		}
		$out = self::export_with_map( $event_id );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		$tz     = wp_timezone();
		$recipe = $out['recipe'];

		$recipe['event']['title'] = isset( $args['title'] ) && '' !== trim( (string) $args['title'] )
			? sanitize_text_field( (string) $args['title'] )
			/* translators: %s: event title */
			: sprintf( __( '%s (copy)', 'planit-event-tickets' ), $recipe['event']['title'] );
		foreach ( array( 'start', 'end' ) as $field ) {
			$recipe['event'][ $field ] = self::shift_when( $recipe['event'][ $field ], $shift, $tz );
		}
		foreach ( array( 'ticket_types', 'addons' ) as $section ) {
			foreach ( isset( $recipe[ $section ] ) ? $recipe[ $section ] : array() as $i => $item ) {
				foreach ( array( 'sale_start', 'sale_end' ) as $field ) {
					if ( isset( $item[ $field ] ) ) {
						$recipe[ $section ][ $i ][ $field ] = self::shift_when( $item[ $field ], $shift, $tz );
					}
				}
				if ( ! empty( $item['price_tiers'] ) ) {
					foreach ( $item['price_tiers'] as $t => $tier ) {
						$recipe[ $section ][ $i ]['price_tiers'][ $t ]['until'] = self::shift_when( $tier['until'], $shift, $tz );
					}
				}
			}
		}
		$recipe['event']['key'] = 'copy-' . strtolower( wp_generate_password( 10, false ) );
		unset( $recipe['key'] );

		return self::apply(
			$recipe,
			array(
				'allow_publish' => false,
				'map_seed'      => array(
					'sets'    => $out['sets'],
					'waivers' => $out['waivers'],
				),
			)
		);
	}

	/**
	 * Move a recipe date or date-time, keeping its format.
	 *
	 * @param string       $value    Date or date-time.
	 * @param string       $modifier Relative modifier such as "+1 year".
	 * @param DateTimeZone $tz       Site timezone.
	 * @return string
	 */
	private static function shift_when( $value, $modifier, DateTimeZone $tz ) {
		$when = self::parse_when( $value, $tz );
		if ( ! $when ) {
			return (string) $value;
		}
		$moved = $when['dt']->modify( $modifier );
		if ( ! $moved ) {
			return (string) $value;
		}
		return $when['date_only'] ? $moved->format( 'Y-m-d' ) : $moved->format( 'Y-m-d\TH:i:s' );
	}
}
