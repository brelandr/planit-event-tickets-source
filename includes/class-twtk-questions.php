<?php
/**
 * Question sets: definitions, presets and server-side answer validation (SPEC §8).
 *
 * The validators are pure (no database, no request access) so they are unit-tested directly.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom table; table name from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reusable question sets with versioned definitions.
 */
class TWTK_Questions {

	/**
	 * Largest JSON answer payload stored per ticket or order, in bytes.
	 */
	const MAX_ANSWER_BYTES = 8000;

	/**
	 * Supported question types (slug => label).
	 *
	 * @return array<string,string>
	 */
	public static function types() {
		return array(
			'text'           => __( 'Short text', 'planit-event-tickets' ),
			'textarea'       => __( 'Long text', 'planit-event-tickets' ),
			'email'          => __( 'Email', 'planit-event-tickets' ),
			'phone'          => __( 'Phone', 'planit-event-tickets' ),
			'number'         => __( 'Number', 'planit-event-tickets' ),
			'select'         => __( 'Dropdown', 'planit-event-tickets' ),
			'radio'          => __( 'Choose one', 'planit-event-tickets' ),
			'checkbox'       => __( 'Single checkbox', 'planit-event-tickets' ),
			'checkbox_group' => __( 'Choose several', 'planit-event-tickets' ),
			'date'           => __( 'Date', 'planit-event-tickets' ),
			'url'            => __( 'Web address', 'planit-event-tickets' ),
			'heading'        => __( 'Heading (no answer)', 'planit-event-tickets' ),
			'paragraph'      => __( 'Paragraph (no answer)', 'planit-event-tickets' ),
		);
	}

	/**
	 * Question types that take no answer.
	 *
	 * @return string[]
	 */
	private static function display_only_types() {
		return array( 'heading', 'paragraph' );
	}

	/**
	 * Question types that need an options list.
	 *
	 * @return string[]
	 */
	private static function option_types() {
		return array( 'select', 'radio', 'checkbox_group' );
	}

	/**
	 * Shipped presets (SPEC §8), filterable.
	 *
	 * @return array<string,array{label:string,questions:array<int,array<string,mixed>>}>
	 */
	public static function presets() {
		$presets = array(
			'contact'           => array(
				'label'     => __( 'Contact details', 'planit-event-tickets' ),
				'questions' => array(
					array(
						'id'       => 'phone',
						'type'     => 'phone',
						'label'    => __( 'Phone', 'planit-event-tickets' ),
						'required' => true,
					),
					array(
						'id'    => 'address',
						'type'  => 'text',
						'label' => __( 'Street address', 'planit-event-tickets' ),
					),
					array(
						'id'    => 'city',
						'type'  => 'text',
						'label' => __( 'City', 'planit-event-tickets' ),
					),
					array(
						'id'    => 'state',
						'type'  => 'text',
						'label' => __( 'State', 'planit-event-tickets' ),
					),
					array(
						'id'    => 'zip',
						'type'  => 'text',
						'label' => __( 'ZIP code', 'planit-event-tickets' ),
					),
				),
			),
			'vehicle'           => array(
				'label'     => __( 'Vehicle', 'planit-event-tickets' ),
				'questions' => array(
					array(
						'id'       => 'vehicle_year',
						'type'     => 'number',
						'label'    => __( 'Year', 'planit-event-tickets' ),
						'required' => true,
						'min'      => 1900,
						'max'      => 2100,
						'door'     => true,
					),
					array(
						'id'       => 'vehicle_make',
						'type'     => 'text',
						'label'    => __( 'Make', 'planit-event-tickets' ),
						'required' => true,
						'door'     => true,
					),
					array(
						'id'       => 'vehicle_model',
						'type'     => 'text',
						'label'    => __( 'Model', 'planit-event-tickets' ),
						'required' => true,
						'door'     => true,
					),
					array(
						'id'    => 'vehicle_color',
						'type'  => 'text',
						'label' => __( 'Color', 'planit-event-tickets' ),
					),
					array(
						'id'      => 'vehicle_category',
						'type'    => 'select',
						'label'   => __( 'Category', 'planit-event-tickets' ),
						'options' => array( 'Stock', 'Modified', 'Custom' ),
						'door'    => true,
					),
					array(
						'id'    => 'vehicle_club',
						'type'  => 'text',
						'label' => __( 'Club affiliation', 'planit-event-tickets' ),
					),
				),
			),
			'emergency_contact' => array(
				'label'     => __( 'Emergency contact', 'planit-event-tickets' ),
				'questions' => array(
					array(
						'id'       => 'emergency_name',
						'type'     => 'text',
						'label'    => __( 'Emergency contact name', 'planit-event-tickets' ),
						'required' => true,
					),
					array(
						'id'       => 'emergency_phone',
						'type'     => 'phone',
						'label'    => __( 'Emergency contact phone', 'planit-event-tickets' ),
						'required' => true,
					),
				),
			),
			'shirt_size'        => array(
				'label'     => __( 'T-shirt size', 'planit-event-tickets' ),
				'questions' => array(
					array(
						'id'       => 'shirt_size',
						'type'     => 'select',
						'label'    => __( 'T-shirt size', 'planit-event-tickets' ),
						'required' => true,
						'options'  => array( 'S', 'M', 'L', 'XL', '2XL', '3XL' ),
					),
				),
			),
			'dietary'           => array(
				'label'     => __( 'Dietary needs', 'planit-event-tickets' ),
				'questions' => array(
					array(
						'id'    => 'dietary',
						'type'  => 'textarea',
						'label' => __( 'Dietary needs or allergies', 'planit-event-tickets' ),
					),
				),
			),
			'team'              => array(
				'label'     => __( 'Group or team name', 'planit-event-tickets' ),
				'questions' => array(
					array(
						'id'    => 'team_name',
						'type'  => 'text',
						'label' => __( 'Group or team name', 'planit-event-tickets' ),
						'door'  => true,
					),
				),
			),
			'accessibility'     => array(
				'label'     => __( 'Accessibility needs', 'planit-event-tickets' ),
				'questions' => array(
					array(
						'id'    => 'accessibility',
						'type'  => 'textarea',
						'label' => __( 'Anything we should know to make your visit comfortable?', 'planit-event-tickets' ),
					),
				),
			),
			'veteran'           => array(
				'label'     => __( 'Veteran status', 'planit-event-tickets' ),
				'questions' => array(
					array(
						'id'      => 'veteran',
						'type'    => 'radio',
						'label'   => __( 'Are you a veteran?', 'planit-event-tickets' ),
						'options' => array( 'Yes', 'No' ),
					),
				),
			),
		);

		/**
		 * Filter the shipped question presets.
		 *
		 * @param array<string,array> $presets Preset key => label + questions.
		 */
		return (array) apply_filters( 'twtk_question_presets', $presets );
	}

	/**
	 * Validate and normalise an admin-supplied definition (JSON text or array).
	 *
	 * @param string|array<mixed> $raw Definition.
	 * @return array{questions:array<int,array<string,mixed>>,errors:string[]}
	 */
	public static function normalize_definition( $raw ) {
		$errors = array();
		if ( is_string( $raw ) ) {
			$raw = trim( $raw );
			if ( '' === $raw ) {
				return array(
					'questions' => array(),
					'errors'    => array(),
				);
			}
			$decoded = json_decode( $raw, true );
			if ( ! is_array( $decoded ) ) {
				return array(
					'questions' => array(),
					'errors'    => array( __( 'The questions are not valid JSON.', 'planit-event-tickets' ) ),
				);
			}
			$raw = $decoded;
		}
		if ( ! is_array( $raw ) || ( array() !== $raw && array_keys( $raw ) !== range( 0, count( $raw ) - 1 ) ) ) {
			return array(
				'questions' => array(),
				'errors'    => array( __( 'The questions must be a list.', 'planit-event-tickets' ) ),
			);
		}
		if ( count( $raw ) > 60 ) {
			return array(
				'questions' => array(),
				'errors'    => array( __( 'A question set can have at most 60 questions.', 'planit-event-tickets' ) ),
			);
		}

		$types     = self::types();
		$out       = array();
		$seen      = array();
		$position  = 0;
		$text_only = self::display_only_types();

		foreach ( $raw as $item ) {
			++$position;
			if ( ! is_array( $item ) ) {
				/* translators: %d: question position */
				$errors[] = sprintf( __( 'Question %d is not an object.', 'planit-event-tickets' ), $position );
				continue;
			}
			$id   = isset( $item['id'] ) ? strtolower( (string) $item['id'] ) : '';
			$type = isset( $item['type'] ) ? (string) $item['type'] : '';

			if ( ! preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $id ) ) {
				/* translators: %d: question position */
				$errors[] = sprintf( __( 'Question %d needs an id of lowercase letters, numbers and underscores (starting with a letter).', 'planit-event-tickets' ), $position );
				continue;
			}
			if ( isset( $seen[ $id ] ) ) {
				/* translators: %s: question id */
				$errors[] = sprintf( __( 'The question id "%s" is used twice.', 'planit-event-tickets' ), $id );
				continue;
			}
			if ( ! isset( $types[ $type ] ) ) {
				/* translators: %s: question id */
				$errors[] = sprintf( __( 'Question "%s" has an unknown type.', 'planit-event-tickets' ), $id );
				continue;
			}
			$label = isset( $item['label'] ) ? sanitize_text_field( (string) $item['label'] ) : '';
			if ( '' === $label ) {
				/* translators: %s: question id */
				$errors[] = sprintf( __( 'Question "%s" needs a label.', 'planit-event-tickets' ), $id );
				continue;
			}

			$q = array(
				'id'    => $id,
				'type'  => $type,
				'label' => $label,
			);

			if ( in_array( $type, $text_only, true ) ) {
				$q['scope']  = 'order' === ( $item['scope'] ?? '' ) ? 'order' : 'ticket';
				$seen[ $id ] = true;
				$out[]       = $q;
				continue;
			}

			$q['required'] = ! empty( $item['required'] );
			$q['scope']    = 'order' === ( $item['scope'] ?? '' ) ? 'order' : 'ticket';
			if ( ! empty( $item['door'] ) ) {
				$q['door'] = true;
			}
			foreach ( array( 'help', 'placeholder' ) as $text_key ) {
				if ( isset( $item[ $text_key ] ) && '' !== trim( (string) $item[ $text_key ] ) ) {
					$q[ $text_key ] = sanitize_text_field( (string) $item[ $text_key ] );
				}
			}

			if ( in_array( $type, self::option_types(), true ) ) {
				$options = array();
				foreach ( isset( $item['options'] ) && is_array( $item['options'] ) ? $item['options'] : array() as $option ) {
					$option = sanitize_text_field( (string) $option );
					if ( '' !== $option && ! in_array( $option, $options, true ) ) {
						$options[] = function_exists( 'mb_substr' ) ? mb_substr( $option, 0, 190 ) : substr( $option, 0, 190 );
					}
				}
				if ( empty( $options ) || count( $options ) > 100 ) {
					/* translators: %s: question id */
					$errors[] = sprintf( __( 'Question "%s" needs between 1 and 100 options.', 'planit-event-tickets' ), $id );
					continue;
				}
				$q['options'] = $options;
			}

			if ( 'number' === $type ) {
				foreach ( array( 'min', 'max' ) as $bound ) {
					if ( isset( $item[ $bound ] ) && '' !== $item[ $bound ] ) {
						if ( ! is_numeric( $item[ $bound ] ) ) {
							/* translators: %s: question id */
							$errors[] = sprintf( __( 'Question "%s" has a min or max that is not a number.', 'planit-event-tickets' ), $id );
							continue 2;
						}
						$q[ $bound ] = $item[ $bound ] + 0;
					}
				}
				if ( isset( $q['min'], $q['max'] ) && $q['min'] > $q['max'] ) {
					/* translators: %s: question id */
					$errors[] = sprintf( __( 'Question "%s" has a minimum above its maximum.', 'planit-event-tickets' ), $id );
					continue;
				}
			}

			if ( in_array( $type, array( 'text', 'textarea', 'email', 'phone', 'url' ), true ) ) {
				if ( isset( $item['maxlength'] ) && '' !== $item['maxlength'] ) {
					$max = (int) $item['maxlength'];
					if ( $max < 1 || $max > 5000 ) {
						/* translators: %s: question id */
						$errors[] = sprintf( __( 'Question "%s" has a max length outside 1 to 5000.', 'planit-event-tickets' ), $id );
						continue;
					}
					$q['maxlength'] = $max;
				}
			}

			if ( 'text' === $type && isset( $item['pattern'] ) && '' !== (string) $item['pattern'] ) {
				$pattern = (string) $item['pattern'];
				if ( strlen( $pattern ) > 200 || false === @preg_match( self::compile_pattern( $pattern ), '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Validating an admin-supplied regular expression; a failure is reported to the admin.
					/* translators: %s: question id */
					$errors[] = sprintf( __( 'Question "%s" has an invalid pattern.', 'planit-event-tickets' ), $id );
					continue;
				}
				$q['pattern'] = $pattern;
			}

			if ( isset( $item['show_if'] ) && is_array( $item['show_if'] ) ) {
				$field  = isset( $item['show_if']['field'] ) ? strtolower( (string) $item['show_if']['field'] ) : '';
				$equals = isset( $item['show_if']['equals'] ) ? sanitize_text_field( (string) $item['show_if']['equals'] ) : '';
				if ( ! isset( $seen[ $field ] ) ) {
					/* translators: %s: question id */
					$errors[] = sprintf( __( 'Question "%s" can only depend on a question listed before it.', 'planit-event-tickets' ), $id );
					continue;
				}
				$q['show_if'] = array(
					'field'  => $field,
					'equals' => $equals,
				);
			}

			$seen[ $id ] = true;
			$out[]       = $q;
		}

		return array(
			'questions' => $out,
			'errors'    => $errors,
		);
	}

	/**
	 * Delimited, unicode pattern for an admin-supplied expression.
	 *
	 * @param string $pattern Raw expression.
	 * @return string
	 */
	private static function compile_pattern( $pattern ) {
		return '~' . str_replace( '~', '\~', $pattern ) . '~u';
	}

	/**
	 * Questions of one scope, display-only items included.
	 *
	 * @param array<int,array<string,mixed>> $questions Definition.
	 * @param string                         $scope     `ticket` or `order`.
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_scope( array $questions, $scope ) {
		$out = array();
		foreach ( $questions as $q ) {
			$q_scope = isset( $q['scope'] ) && 'order' === $q['scope'] ? 'order' : 'ticket';
			if ( $q_scope === $scope ) {
				$out[] = $q;
			}
		}
		return $out;
	}

	/**
	 * Should this question be shown, given answers so far (show-if)?
	 *
	 * @param array<string,mixed> $q       Question.
	 * @param array<string,mixed> $answers Clean answers so far.
	 * @return bool
	 */
	public static function is_visible( array $q, array $answers ) {
		if ( empty( $q['show_if']['field'] ) ) {
			return true;
		}
		$field  = (string) $q['show_if']['field'];
		$equals = (string) ( $q['show_if']['equals'] ?? '' );
		if ( ! isset( $answers[ $field ] ) ) {
			return false;
		}
		$value = $answers[ $field ];
		return is_array( $value ) ? in_array( $equals, $value, true ) : (string) $value === $equals;
	}

	/**
	 * Validate and clean one set of posted answers against a definition.
	 *
	 * Unknown keys are dropped, hidden (show-if) answers are dropped, optional empty answers are omitted.
	 *
	 * @param array<int,array<string,mixed>> $questions Definition (already scope-filtered).
	 * @param mixed                          $posted    Raw posted answers: id => value.
	 * @param WP_Error                       $errors    Collects validation messages.
	 * @param string                         $code      Error code prefix.
	 * @param string                         $context   Human context, e.g. "Ticket 2".
	 * @return array<string,mixed> Clean answers.
	 */
	public static function validate_answers( array $questions, $posted, WP_Error $errors, $code, $context = '' ) {
		$posted = is_array( $posted ) ? $posted : array();
		$clean  = array();

		foreach ( $questions as $q ) {
			if ( in_array( $q['type'], self::display_only_types(), true ) ) {
				continue;
			}
			if ( ! self::is_visible( $q, $clean ) ) {
				continue;
			}
			$id    = (string) $q['id'];
			$value = array_key_exists( $id, $posted ) ? $posted[ $id ] : null;
			$res   = self::clean_value( $q, $value );

			if ( is_wp_error( $res ) ) {
				$errors->add( $code . '_' . $id, self::message( $context, $res->get_error_message() ) );
				continue;
			}
			if ( null === $res ) {
				if ( ! empty( $q['required'] ) ) {
					$errors->add(
						$code . '_' . $id,
						self::message(
							$context,
							sprintf(
								/* translators: %s: question label */
								__( 'please answer "%s".', 'planit-event-tickets' ),
								$q['label']
							)
						)
					);
				}
				continue;
			}
			$clean[ $id ] = $res;
		}

		$encoded = wp_json_encode( $clean );
		if ( is_string( $encoded ) && strlen( $encoded ) > self::MAX_ANSWER_BYTES ) {
			$errors->add( $code . '_size', self::message( $context, __( 'your answers are too long.', 'planit-event-tickets' ) ) );
			return array();
		}
		return $clean;
	}

	/**
	 * Prefix a validation message with its context.
	 *
	 * @param string $context Context such as "Ticket 2".
	 * @param string $message Message starting lower-case.
	 * @return string
	 */
	private static function message( $context, $message ) {
		if ( '' === $context ) {
			return ucfirst( $message );
		}
		/* translators: 1: where the problem is (for example "Ticket 2"), 2: what is wrong */
		return sprintf( __( '%1$s: %2$s', 'planit-event-tickets' ), $context, $message );
	}

	/**
	 * Clean one answer.
	 *
	 * @param array<string,mixed> $q     Question.
	 * @param mixed               $value Raw value.
	 * @return string|string[]|WP_Error|null Clean value, null when empty, WP_Error when invalid.
	 */
	private static function clean_value( array $q, $value ) {
		$type  = (string) $q['type'];
		$label = (string) $q['label'];

		if ( 'checkbox_group' === $type ) {
			$picked = is_array( $value ) ? $value : ( null === $value || '' === $value ? array() : array( $value ) );
			$out    = array();
			foreach ( $picked as $item ) {
				$item = is_scalar( $item ) ? (string) $item : '';
				if ( ! in_array( $item, $q['options'], true ) ) {
					/* translators: %s: question label */
					return new WP_Error( 'invalid', sprintf( __( '"%s" has a choice that is not allowed.', 'planit-event-tickets' ), $label ) );
				}
				if ( ! in_array( $item, $out, true ) ) {
					$out[] = $item;
				}
			}
			return empty( $out ) ? null : $out;
		}

		if ( is_array( $value ) || ( null !== $value && ! is_scalar( $value ) ) ) {
			/* translators: %s: question label */
			return new WP_Error( 'invalid', sprintf( __( '"%s" is not valid.', 'planit-event-tickets' ), $label ) );
		}
		$raw = null === $value ? '' : (string) $value;

		if ( 'checkbox' === $type ) {
			return in_array( strtolower( trim( $raw ) ), array( '1', 'yes', 'on', 'true' ), true ) ? '1' : null;
		}

		if ( 'textarea' === $type ) {
			$raw = trim( sanitize_textarea_field( $raw ) );
		} else {
			$raw = trim( sanitize_text_field( $raw ) );
		}
		if ( '' === $raw ) {
			return null;
		}

		$maxlength = isset( $q['maxlength'] ) ? (int) $q['maxlength'] : ( 'textarea' === $type ? 1000 : 190 );
		$length    = function_exists( 'mb_strlen' ) ? mb_strlen( $raw ) : strlen( $raw );
		if ( $length > $maxlength ) {
			return new WP_Error(
				'invalid',
				sprintf(
					/* translators: 1: question label, 2: character limit */
					__( '"%1$s" can be up to %2$d characters.', 'planit-event-tickets' ),
					$label,
					$maxlength
				)
			);
		}

		switch ( $type ) {
			case 'email':
				$email = sanitize_email( $raw );
				if ( '' === $email || ! is_email( $email ) ) {
					/* translators: %s: question label */
					return new WP_Error( 'invalid', sprintf( __( '"%s" needs a valid email address.', 'planit-event-tickets' ), $label ) );
				}
				return $email;

			case 'phone':
				$phone  = trim( (string) preg_replace( '/[^0-9+()\-.\s]/', '', $raw ) );
				$digits = (int) preg_match_all( '/\d/', $phone );
				if ( $digits < 7 || $digits > 15 ) {
					/* translators: %s: question label */
					return new WP_Error( 'invalid', sprintf( __( '"%s" needs a valid phone number.', 'planit-event-tickets' ), $label ) );
				}
				return $phone;

			case 'number':
				if ( ! is_numeric( $raw ) ) {
					/* translators: %s: question label */
					return new WP_Error( 'invalid', sprintf( __( '"%s" must be a number.', 'planit-event-tickets' ), $label ) );
				}
				$number = $raw + 0;
				if ( ( isset( $q['min'] ) && $number < $q['min'] ) || ( isset( $q['max'] ) && $number > $q['max'] ) ) {
					return new WP_Error(
						'invalid',
						sprintf(
							/* translators: 1: question label, 2: minimum, 3: maximum */
							__( '"%1$s" must be between %2$s and %3$s.', 'planit-event-tickets' ),
							$label,
							isset( $q['min'] ) ? (string) $q['min'] : '-',
							isset( $q['max'] ) ? (string) $q['max'] : '-'
						)
					);
				}
				return (string) $number;

			case 'select':
			case 'radio':
				if ( ! in_array( $raw, $q['options'], true ) ) {
					/* translators: %s: question label */
					return new WP_Error( 'invalid', sprintf( __( '"%s" has a choice that is not allowed.', 'planit-event-tickets' ), $label ) );
				}
				return $raw;

			case 'date':
				if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
					/* translators: %s: question label */
					return new WP_Error( 'invalid', sprintf( __( '"%s" needs a valid date.', 'planit-event-tickets' ), $label ) );
				}
				return $raw;

			case 'url':
				$url = esc_url_raw( $raw, array( 'http', 'https' ) );
				if ( '' === $url ) {
					/* translators: %s: question label */
					return new WP_Error( 'invalid', sprintf( __( '"%s" needs a web address starting with http:// or https://.', 'planit-event-tickets' ), $label ) );
				}
				return $url;

			case 'text':
				if ( isset( $q['pattern'] ) && 1 !== @preg_match( self::compile_pattern( (string) $q['pattern'] ), $raw ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Pattern was validated when the set was saved; a failure here simply rejects the answer.
					/* translators: %s: question label */
					return new WP_Error( 'invalid', sprintf( __( '"%s" is not in the expected format.', 'planit-event-tickets' ), $label ) );
				}
				return $raw;

			default:
				return $raw;
		}
	}

	/**
	 * Stored answers as label => readable value, using the set's current labels (unknown keys show their id).
	 *
	 * @param int                 $set_id  Question set ID.
	 * @param array<string,mixed> $answers Stored answers keyed by question id.
	 * @return array<string,string>
	 */
	public static function describe_answers( $set_id, array $answers ) {
		$set   = self::get_set( (int) $set_id );
		$by_id = array();
		if ( $set ) {
			foreach ( $set['questions'] as $q ) {
				$by_id[ (string) $q['id'] ] = $q;
			}
		}
		$out = array();
		foreach ( $answers as $key => $value ) {
			$key = (string) $key;
			if ( isset( $by_id[ $key ] ) ) {
				$out[ (string) $by_id[ $key ]['label'] ] = self::display_value( $by_id[ $key ], $value );
			} else {
				$out[ $key ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
			}
		}
		return $out;
	}

	/**
	 * Human text for a stored answer.
	 *
	 * @param array<string,mixed> $q     Question.
	 * @param mixed               $value Stored value.
	 * @return string
	 */
	public static function display_value( array $q, $value ) {
		if ( is_array( $value ) ) {
			return implode( ', ', array_map( 'strval', $value ) );
		}
		if ( 'checkbox' === $q['type'] ) {
			return '1' === (string) $value ? __( 'Yes', 'planit-event-tickets' ) : __( 'No', 'planit-event-tickets' );
		}
		return (string) $value;
	}

	// ---------------------------------------------------------------- Storage.

	/**
	 * One set.
	 *
	 * @param int $id Set ID.
	 * @return array<string,mixed>|null Row with `questions` decoded.
	 */
	public static function get_set( $id ) {
		global $wpdb;
		$id = (int) $id;
		if ( $id < 1 ) {
			return null;
		}
		$table = esc_sql( TWTK_DB::table( 'question_sets' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$decoded          = json_decode( (string) $row['questions_json'], true );
		$row['questions'] = is_array( $decoded ) ? $decoded : array();
		return $row;
	}

	/**
	 * All sets (name order).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function all_sets() {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'question_sets' ) );
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY name ASC LIMIT 500", ARRAY_A );
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$decoded          = json_decode( (string) $row['questions_json'], true );
			$row['questions'] = is_array( $decoded ) ? $decoded : array();
			$out[]            = $row;
		}
		return $out;
	}

	/**
	 * Create or update a set. A content change bumps the version; old tickets keep the version they were sold under.
	 *
	 * @param int                            $id        Set ID (0 to create).
	 * @param string                         $name      Name.
	 * @param array<int,array<string,mixed>> $questions Normalised questions.
	 * @return int|WP_Error Set ID.
	 */
	public static function save_set( $id, $name, array $questions ) {
		global $wpdb;
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return new WP_Error( 'twtk_name', __( 'Please name the question set.', 'planit-event-tickets' ) );
		}
		$table = esc_sql( TWTK_DB::table( 'question_sets' ) );
		$now   = TWTK_DB::now_gmt();
		$json  = wp_json_encode( array_values( $questions ) );

		$id = (int) $id;
		if ( $id < 1 ) {
			$ok = $wpdb->insert(
				$table,
				array(
					'name'           => substr( $name, 0, 190 ),
					'version'        => 1,
					'questions_json' => $json,
					'created_gmt'    => $now,
					'updated_gmt'    => $now,
				)
			);
			return false === $ok ? new WP_Error( 'twtk_db', __( 'Could not save the question set.', 'planit-event-tickets' ) ) : (int) $wpdb->insert_id;
		}

		$existing = self::get_set( $id );
		if ( ! $existing ) {
			return new WP_Error( 'twtk_missing', __( 'That question set no longer exists.', 'planit-event-tickets' ) );
		}
		$version = (int) $existing['version'];
		if ( (string) $existing['questions_json'] !== (string) $json ) {
			++$version;
		}
		$wpdb->update(
			$table,
			array(
				'name'           => substr( $name, 0, 190 ),
				'version'        => $version,
				'questions_json' => $json,
				'updated_gmt'    => $now,
			),
			array( 'id' => $id )
		);
		return $id;
	}

	/**
	 * Delete a set that no ticket type uses.
	 *
	 * @param int $id Set ID.
	 * @return bool
	 */
	public static function delete_set( $id ) {
		global $wpdb;
		$id    = (int) $id;
		$types = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$used  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$types} WHERE question_set_id = %d", $id ) );
		if ( $used > 0 ) {
			return false;
		}
		return false !== $wpdb->delete( TWTK_DB::table( 'question_sets' ), array( 'id' => $id ) );
	}

	/**
	 * How many ticket types use each set (set ID => count).
	 *
	 * @return array<int,int>
	 */
	public static function usage_counts() {
		global $wpdb;
		$types = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$rows  = $wpdb->get_results( "SELECT question_set_id, COUNT(*) AS n FROM {$types} WHERE question_set_id > 0 GROUP BY question_set_id", ARRAY_A );
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['question_set_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	// ---------------------------------------------------------------- Checkout helpers.

	/**
	 * Order-level (scope = order) questions for a cart, grouped by set.
	 *
	 * @param array<int,array<string,mixed>> $lines Cart lines (each with `type`).
	 * @return array<int,array{set:array<string,mixed>,questions:array<int,array<string,mixed>>}> Keyed by set ID.
	 */
	public static function order_questions_for_lines( array $lines ) {
		$out = array();
		foreach ( $lines as $line ) {
			$set_id = isset( $line['type']['question_set_id'] ) ? (int) $line['type']['question_set_id'] : 0;
			if ( $set_id < 1 || isset( $out[ $set_id ] ) ) {
				continue;
			}
			$set = self::get_set( $set_id );
			if ( ! $set ) {
				continue;
			}
			$order_qs = self::for_scope( $set['questions'], 'order' );
			if ( ! empty( $order_qs ) ) {
				$out[ $set_id ] = array(
					'set'       => $set,
					'questions' => $order_qs,
				);
			}
		}
		return $out;
	}

	/**
	 * Questions that take an answer.
	 *
	 * @param array<int,array<string,mixed>> $questions Questions.
	 * @return array<int,array<string,mixed>>
	 */
	public static function answerable( array $questions ) {
		return array_values(
			array_filter(
				$questions,
				static function ( $q ) {
					return ! in_array( $q['type'], array( 'heading', 'paragraph' ), true );
				}
			)
		);
	}
}
