<?php
/**
 * Question definitions and server-side answer validation (acceptance test 9, answers half).
 */
class QuestionsTest extends \PHPUnit\Framework\TestCase {

	/**
	 * Normalised questions from a plain array.
	 *
	 * @param array<int,array<string,mixed>> $raw Definition.
	 * @return array<int,array<string,mixed>>
	 */
	private function questions( array $raw ): array {
		$def = TWTK_Questions::normalize_definition( $raw );
		$this->assertSame( array(), $def['errors'], implode( ' ', $def['errors'] ) );
		return $def['questions'];
	}

	public function test_missing_required_answer_is_an_error() {
		$qs     = $this->questions(
			array(
				array( 'id' => 'shirt', 'type' => 'select', 'label' => 'Shirt', 'options' => array( 'S', 'M' ), 'required' => true ),
			)
		);
		$errors = new WP_Error();
		TWTK_Questions::validate_answers( $qs, array(), $errors, 'twtk_q_1_0', 'Pat, ticket 1' );
		$this->assertNotEmpty( $errors->get_error_messages() );
		$this->assertStringContainsString( 'Shirt', $errors->get_error_message() );
	}

	public function test_unknown_keys_are_dropped_and_empty_optional_omitted() {
		$qs     = $this->questions(
			array(
				array( 'id' => 'nickname', 'type' => 'text', 'label' => 'Nickname' ),
				array( 'id' => 'notes', 'type' => 'textarea', 'label' => 'Notes' ),
			)
		);
		$errors = new WP_Error();
		$clean  = TWTK_Questions::validate_answers( $qs, array( 'nickname' => 'Pat', 'notes' => '', 'is_admin' => '1', 'role' => 'administrator' ), $errors, 'c' );
		$this->assertSame( array(), $errors->get_error_messages() );
		$this->assertSame( array( 'nickname' => 'Pat' ), $clean );
	}

	public function test_select_value_must_be_a_listed_option() {
		$qs     = $this->questions(
			array(
				array( 'id' => 'shirt', 'type' => 'select', 'label' => 'Shirt', 'options' => array( 'S', 'M' ) ),
			)
		);
		$errors = new WP_Error();
		TWTK_Questions::validate_answers( $qs, array( 'shirt' => 'XXL' ), $errors, 'c' );
		$this->assertNotEmpty( $errors->get_error_messages() );

		$errors = new WP_Error();
		$clean  = TWTK_Questions::validate_answers( $qs, array( 'shirt' => 'M' ), $errors, 'c' );
		$this->assertSame( array(), $errors->get_error_messages() );
		$this->assertSame( array( 'shirt' => 'M' ), $clean );
	}

	public function test_hidden_follow_up_is_not_required_and_not_stored() {
		$qs = $this->questions(
			array(
				array( 'id' => 'driver', 'type' => 'select', 'label' => 'Driving?', 'options' => array( 'yes', 'no' ), 'required' => true ),
				array( 'id' => 'vehicle', 'type' => 'text', 'label' => 'Vehicle', 'required' => true, 'show_if' => array( 'field' => 'driver', 'equals' => 'yes' ) ),
			)
		);

		$errors = new WP_Error();
		$clean  = TWTK_Questions::validate_answers( $qs, array( 'driver' => 'no', 'vehicle' => 'Wrangler' ), $errors, 'c' );
		$this->assertSame( array(), $errors->get_error_messages(), 'A question hidden by show-if must not block the order.' );
		$this->assertSame( array( 'driver' => 'no' ), $clean, 'A hidden question\'s answer must not be stored.' );

		$errors = new WP_Error();
		TWTK_Questions::validate_answers( $qs, array( 'driver' => 'yes' ), $errors, 'c' );
		$this->assertNotEmpty( $errors->get_error_messages(), 'Once shown, the follow-up is required.' );
	}

	public function test_bad_definitions_are_rejected() {
		$def = TWTK_Questions::normalize_definition( '[{"id":"Bad Id","type":"text","label":"X"}]' );
		$this->assertNotEmpty( $def['errors'] );

		$def = TWTK_Questions::normalize_definition( '[{"id":"a","type":"text","label":"A"},{"id":"a","type":"text","label":"B"}]' );
		$this->assertNotEmpty( $def['errors'], 'Duplicate ids are refused.' );

		$def = TWTK_Questions::normalize_definition( '[{"id":"a","type":"select","label":"A"}]' );
		$this->assertNotEmpty( $def['errors'], 'A dropdown needs options.' );

		$def = TWTK_Questions::normalize_definition( '[{"id":"a","type":"text","label":"A","show_if":{"field":"later","equals":"x"}}]' );
		$this->assertNotEmpty( $def['errors'], 'show-if may only point at an earlier question.' );

		$def = TWTK_Questions::normalize_definition( 'not json' );
		$this->assertNotEmpty( $def['errors'] );
	}

	public function test_every_preset_is_a_valid_definition() {
		foreach ( TWTK_Questions::presets() as $key => $preset ) {
			$def = TWTK_Questions::normalize_definition( $preset['questions'] );
			$this->assertSame( array(), $def['errors'], 'Preset ' . $key . ': ' . implode( ' ', $def['errors'] ) );
		}
	}
}
