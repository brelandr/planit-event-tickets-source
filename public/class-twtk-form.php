<?php
/**
 * Renders attendee questions and waivers inside the checkout form. Everything is escaped at the point of output.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Field renderers shared by the per-ticket and per-order question blocks.
 */
class TWTK_Form {

	/**
	 * Print a list of questions.
	 *
	 * @param array<int,array<string,mixed>> $questions Questions to print.
	 * @param string                         $name_base Field name prefix, e.g. `twtk_attendees[12][0][answers]`.
	 * @param string                         $id_base   Unique DOM id prefix.
	 * @param array<string,mixed>            $posted    Previously posted answers (after a failed submit).
	 * @return void
	 */
	public static function questions( array $questions, $name_base, $id_base, array $posted = array() ) {
		foreach ( $questions as $q ) {
			self::question( $q, $name_base, $id_base, $posted );
		}
	}

	/**
	 * Print one question.
	 *
	 * @param array<string,mixed> $q         Question.
	 * @param string              $name_base Field name prefix.
	 * @param string              $id_base   DOM id prefix.
	 * @param array<string,mixed> $posted    Posted answers.
	 * @return void
	 */
	public static function question( array $q, $name_base, $id_base, array $posted ) {
		echo wp_kses( self::question_html( $q, $name_base, $id_base, $posted ), self::allowed_html() );
	}

	/**
	 * Markup for one question. Every dynamic value is escaped here; the caller passes the result through wp_kses().
	 *
	 * @param array<string,mixed> $q         Question.
	 * @param string              $name_base Field name prefix.
	 * @param string              $id_base   DOM id prefix.
	 * @param array<string,mixed> $posted    Posted answers.
	 * @return string
	 */
	public static function question_html( array $q, $name_base, $id_base, array $posted ) {
		$html     = '';
		$id       = (string) $q['id'];
		$type     = (string) $q['type'];
		$field_id = $id_base . '-' . $id;
		$name     = $name_base . '[' . $id . ']';
		$value    = isset( $posted[ $id ] ) ? $posted[ $id ] : '';
		$required = ! empty( $q['required'] );
		$help_id  = $field_id . '-help';
		$describe = ! empty( $q['help'] ) ? ' aria-describedby="' . esc_attr( $help_id ) . '"' : '';
		$req_attr = $required ? ' required aria-required="true"' : '';

		$wrapper_attrs = ' class="twtk-question twtk-q-' . esc_attr( $type ) . '"';
		if ( ! empty( $q['show_if']['field'] ) ) {
			$wrapper_attrs .= ' data-twtk-show-field="' . esc_attr( (string) $q['show_if']['field'] ) . '" data-twtk-show-equals="' . esc_attr( (string) $q['show_if']['equals'] ) . '"';
		}

		if ( 'heading' === $type ) {
			$html .= '<h4 class="twtk-question-heading"' . ( ! empty( $q['show_if']['field'] ) ? $wrapper_attrs : '' ) . '>' . esc_html( (string) $q['label'] ) . '</h4>';
			return $html;
		}
		if ( 'paragraph' === $type ) {
			$html .= '<p class="twtk-question-text"' . ( ! empty( $q['show_if']['field'] ) ? $wrapper_attrs : '' ) . '>' . esc_html( (string) $q['label'] ) . '</p>';
			return $html;
		}

		$html .= '<div' . $wrapper_attrs . '>';

		if ( in_array( $type, array( 'radio', 'checkbox_group' ), true ) ) {
			$picked = is_array( $value ) ? $value : array( (string) $value );
			$html  .= '<fieldset' . $describe . '><legend>' . esc_html( (string) $q['label'] ) . ( $required ? ' <span class="twtk-req" aria-hidden="true">*</span>' : '' ) . '</legend>';
			foreach ( (array) $q['options'] as $index => $option ) {
				$option_id = $field_id . '-' . (int) $index;
				$is_radio  = 'radio' === $type;
				$html     .= '<label class="twtk-choice" for="' . esc_attr( $option_id ) . '"><input type="' . ( $is_radio ? 'radio' : 'checkbox' ) . '" id="' . esc_attr( $option_id ) . '" name="' . esc_attr( $name . ( $is_radio ? '' : '[]' ) ) . '" value="' . esc_attr( (string) $option ) . '"' . checked( in_array( (string) $option, $picked, true ), true, false ) . ( $is_radio ? $req_attr : '' ) . '> ' . esc_html( (string) $option ) . '</label>';
			}
			$html .= '</fieldset>';
		} elseif ( 'checkbox' === $type ) {
			$html .= '<label class="twtk-choice" for="' . esc_attr( $field_id ) . '"><input type="checkbox" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( '1' === (string) $value, true, false ) . $req_attr . $describe . '> ' . esc_html( (string) $q['label'] ) . ( $required ? ' <span class="twtk-req" aria-hidden="true">*</span>' : '' ) . '</label>';
		} else {
			$html       .= '<label for="' . esc_attr( $field_id ) . '">' . esc_html( (string) $q['label'] ) . ( $required ? ' <span class="twtk-req" aria-hidden="true">*</span>' : '' ) . '</label>';
			$placeholder = ! empty( $q['placeholder'] ) ? ' placeholder="' . esc_attr( (string) $q['placeholder'] ) . '"' : '';
			$value_text  = is_array( $value ) ? '' : (string) $value;

			if ( 'textarea' === $type ) {
				$max   = isset( $q['maxlength'] ) ? ' maxlength="' . (int) $q['maxlength'] . '"' : ' maxlength="1000"';
				$html .= '<textarea id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" rows="3"' . $max . $placeholder . $req_attr . $describe . '>' . esc_textarea( $value_text ) . '</textarea>';
			} elseif ( 'select' === $type ) {
				$html .= '<select id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '"' . $req_attr . $describe . '><option value="">' . esc_html__( 'Choose…', 'planit-event-tickets' ) . '</option>';
				foreach ( (array) $q['options'] as $option ) {
					$html .= '<option value="' . esc_attr( (string) $option ) . '"' . selected( $value_text, (string) $option, false ) . '>' . esc_html( (string) $option ) . '</option>';
				}
				$html .= '</select>';
			} else {
				$input_type = array(
					'email'  => 'email',
					'phone'  => 'tel',
					'number' => 'number',
					'date'   => 'date',
					'url'    => 'url',
				);
				$html_type  = isset( $input_type[ $type ] ) ? $input_type[ $type ] : 'text';
				$extra      = '';
				if ( 'number' === $type ) {
					$extra .= isset( $q['min'] ) ? ' min="' . esc_attr( (string) $q['min'] ) . '"' : '';
					$extra .= isset( $q['max'] ) ? ' max="' . esc_attr( (string) $q['max'] ) . '"' : '';
					$extra .= ' step="any"';
				} elseif ( 'phone' === $type ) {
					$extra .= ' autocomplete="tel"';
				} else {
					$extra .= isset( $q['maxlength'] ) ? ' maxlength="' . (int) $q['maxlength'] . '"' : ' maxlength="190"';
				}
				$html .= '<input type="' . esc_attr( $html_type ) . '" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value_text ) . '"' . $extra . $placeholder . $req_attr . $describe . '>';
			}
		}

		if ( ! empty( $q['help'] ) ) {
			$html .= '<span class="twtk-help" id="' . esc_attr( $help_id ) . '">' . esc_html( (string) $q['help'] ) . '</span>';
		}
		$html .= '</div>';
	}

	/**
	 * Print a waiver block: scrollable text, optional PDF link, acceptance checkbox and typed name.
	 *
	 * @param array<string,mixed> $waiver        Waiver row.
	 * @param string              $accept_name   Checkbox field name.
	 * @param string              $typed_name    Typed-name field name.
	 * @param string              $dom_id        DOM id prefix.
	 * @param bool                $checked       Previously accepted.
	 * @param string              $typed_value   Previously typed name.
	 * @return void
	 */
	public static function waiver( array $waiver, $accept_name, $typed_name, $dom_id, $checked = false, $typed_value = '' ) {
		$label = '' !== (string) $waiver['checkbox_label'] ? (string) $waiver['checkbox_label'] : __( 'I have read and accept this waiver.', 'planit-event-tickets' );
		$url   = TWTK_Waivers::attachment_url( $waiver );
		$need  = ! empty( $waiver['require_name'] );
		?>
		<fieldset class="twtk-waiver">
			<legend><?php echo esc_html( (string) $waiver['title'] ); ?></legend>
			<?php if ( '' !== trim( wp_strip_all_tags( (string) $waiver['body_html'] ) ) ) : ?>
				<div class="twtk-waiver-text" tabindex="0" role="region" aria-label="<?php echo esc_attr( (string) $waiver['title'] ); ?>">
					<?php echo wp_kses( (string) $waiver['body_html'], TWTK_Waivers::allowed_html() ); ?>
				</div>
			<?php endif; ?>
			<?php if ( '' !== $url ) : ?>
				<p class="twtk-waiver-pdf"><a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the full document (PDF)', 'planit-event-tickets' ); ?></a></p>
			<?php endif; ?>
			<p>
				<label class="twtk-choice" for="<?php echo esc_attr( $dom_id ); ?>">
					<input type="checkbox" id="<?php echo esc_attr( $dom_id ); ?>" name="<?php echo esc_attr( $accept_name ); ?>" value="1" required aria-required="true"<?php checked( $checked ); ?>>
					<?php echo esc_html( $label ); ?>
				</label>
			</p>
			<p>
				<label for="<?php echo esc_attr( $dom_id . '-name' ); ?>">
					<?php echo $need ? esc_html__( 'Type your full name to sign', 'planit-event-tickets' ) : esc_html__( 'Type your full name to sign (optional)', 'planit-event-tickets' ); ?>
				</label>
				<input type="text" id="<?php echo esc_attr( $dom_id . '-name' ); ?>" name="<?php echo esc_attr( $typed_name ); ?>" value="<?php echo esc_attr( $typed_value ); ?>" maxlength="190" autocomplete="name"<?php echo $need ? ' required aria-required="true"' : ''; ?>>
			</p>
		</fieldset>
		<?php
	}
}
