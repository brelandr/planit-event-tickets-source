<?php
/**
 * WP-CLI: wp planit-tickets recipe validate|apply|export|duplicate|templates (R-103).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recipe commands.
 */
class TWTK_CLI {

	/**
	 * Register the commands. Called only when WP-CLI is running.
	 *
	 * @return void
	 */
	public static function register() {
		if ( class_exists( 'WP_CLI', false ) ) {
			WP_CLI::add_command( 'planit-tickets recipe', array( new self(), 'recipe' ) );
		}
	}

	/**
	 * Work with event recipes.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : validate, apply, export, duplicate or templates.
	 *
	 * [<target>]
	 * : A recipe file (validate, apply), an event ID (export, duplicate) or a template slug (templates).
	 *
	 * [--event=<id>]
	 * : apply: update this event instead of finding it by the recipe key.
	 *
	 * [--publish]
	 * : apply: allow "publish":"publish" in the recipe to publish the event. Without it the event stays a draft.
	 *
	 * [--file=<path>]
	 * : export: write the recipe to this file instead of printing it.
	 *
	 * [--shift=<modifier>]
	 * : duplicate: move dates by this much, for example "+1 year". Default +1 year.
	 *
	 * [--title=<title>]
	 * : duplicate: title for the copy.
	 *
	 * ## EXAMPLES
	 *
	 *     wp planit-tickets recipe validate car-show.json
	 *     wp planit-tickets recipe apply car-show.json
	 *     wp planit-tickets recipe export 123 --file=car-show.json
	 *     wp planit-tickets recipe duplicate 123 --shift="+1 year"
	 *
	 * @param string[]            $args       Positional arguments.
	 * @param array<string,mixed> $assoc_args Flags.
	 * @return void
	 */
	public function recipe( $args, $assoc_args ) {
		$action = isset( $args[0] ) ? (string) $args[0] : '';
		$target = isset( $args[1] ) ? (string) $args[1] : '';

		switch ( $action ) {
			case 'validate':
				$recipe = $this->read_recipe( $target );
				$errors = TWTK_Builder::validate( $recipe );
				if ( empty( $errors ) ) {
					WP_CLI::success( __( 'The recipe is valid.', 'planit-event-tickets' ) );
					return;
				}
				foreach ( $errors as $error ) {
					WP_CLI::line( $error );
				}
				WP_CLI::error( sprintf( /* translators: %d: number of problems */ _n( '%d problem found.', '%d problems found.', count( $errors ), 'planit-event-tickets' ), count( $errors ) ) );
				break;

			case 'apply':
				$recipe = $this->read_recipe( $target );
				$result = TWTK_Builder::apply(
					$recipe,
					array(
						'event_id'      => isset( $assoc_args['event'] ) ? absint( $assoc_args['event'] ) : 0,
						'allow_publish' => ! empty( $assoc_args['publish'] ),
					)
				);
				$this->report( $result );
				break;

			case 'export':
				$recipe = TWTK_Builder::export( absint( $target ) );
				if ( is_wp_error( $recipe ) ) {
					WP_CLI::error( $recipe->get_error_message() );
				}
				$json = wp_json_encode( $recipe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				if ( isset( $assoc_args['file'] ) && '' !== (string) $assoc_args['file'] ) {
					if ( ! $this->write_file( (string) $assoc_args['file'], (string) $json ) ) {
						WP_CLI::error( __( 'The file could not be written.', 'planit-event-tickets' ) );
					}
					WP_CLI::success( __( 'Recipe written.', 'planit-event-tickets' ) );
					return;
				}
				WP_CLI::line( (string) $json );
				break;

			case 'duplicate':
				$result = TWTK_Builder::duplicate(
					absint( $target ),
					array(
						'shift' => isset( $assoc_args['shift'] ) ? (string) $assoc_args['shift'] : '+1 year',
						'title' => isset( $assoc_args['title'] ) ? (string) $assoc_args['title'] : '',
					)
				);
				$this->report( $result );
				break;

			case 'templates':
				foreach ( TWTK_Builder::templates() as $slug => $template ) {
					WP_CLI::line( $slug . "\t" . $template['label'] );
				}
				break;

			default:
				WP_CLI::error( __( 'Use validate, apply, export, duplicate or templates.', 'planit-event-tickets' ) );
		}
	}

	/**
	 * Print the outcome of apply() or duplicate().
	 *
	 * @param array<string,mixed>|WP_Error $result Result.
	 * @return void
	 */
	private function report( $result ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && ! empty( $data['errors'] ) ) {
				foreach ( $data['errors'] as $error ) {
					WP_CLI::line( $error );
				}
			}
			WP_CLI::error( $result->get_error_message() );
		}
		foreach ( $result['warnings'] as $warning ) {
			WP_CLI::warning( $warning );
		}
		WP_CLI::success(
			sprintf(
				/* translators: 1: created or updated, 2: event ID, 3: post status */
				__( 'Event %1$d %2$s (%3$s).', 'planit-event-tickets' ),
				(int) $result['event_id'],
				$result['created'] ? __( 'created', 'planit-event-tickets' ) : __( 'updated', 'planit-event-tickets' ),
				$result['status']
			)
		);
	}

	/**
	 * Read and decode a recipe file.
	 *
	 * @param string $path File path.
	 * @return mixed Decoded JSON (errors out when the file is missing or not JSON).
	 */
	private function read_recipe( $path ) {
		$fs = $this->filesystem();
		if ( '' === $path || ! $fs || ! $fs->is_readable( $path ) ) {
			WP_CLI::error( __( 'Give the path of a readable recipe file.', 'planit-event-tickets' ) );
		}
		$decoded = json_decode( (string) $fs->get_contents( $path ), true );
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			WP_CLI::error( sprintf( /* translators: %s: JSON error */ __( 'The file is not valid JSON: %s', 'planit-event-tickets' ), json_last_error_msg() ) );
		}
		return $decoded;
	}

	/**
	 * Write a file.
	 *
	 * @param string $path    Path.
	 * @param string $content Contents.
	 * @return bool
	 */
	private function write_file( $path, $content ) {
		$fs = $this->filesystem();
		return $fs ? (bool) $fs->put_contents( $path, $content, FS_CHMOD_FILE ) : false;
	}

	/**
	 * WordPress filesystem handle.
	 *
	 * @return WP_Filesystem_Base|null
	 */
	private function filesystem() {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		return $wp_filesystem instanceof WP_Filesystem_Base ? $wp_filesystem : null;
	}
}
