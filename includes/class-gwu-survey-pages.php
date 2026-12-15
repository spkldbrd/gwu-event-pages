<?php
/**
 * Duplicate a Divi Feedback survey page for one class.
 *
 * POST /wp-json/gwu/v1/survey-pages
 * Auth: the same application password Hostlinks already uses for page sync
 * (a user who can edit pages). The route copies the newest published survey
 * of the requested type, including Divi post meta and a private copy of the
 * embedded Fluent Form, then publishes the copy under the Feedback parent.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GWU_Survey_Pages {

	const EN = "\u{2013}";

	public static function register_routes(): void {
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'authenticate' ), PHP_INT_MAX );
		register_rest_route(
			'gwu/v1',
			'/survey-pages',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create' ),
				'permission_callback' => array( __CLASS__, 'can_create' ),
				'args'                => array(
					'type'       => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'title'      => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'slug'       => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_title',
					),
					'class_line' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'eve_id'     => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Wordfence Login Security turns off application passwords. This route
	 * still accepts the same Basic credentials Hostlinks already uses, and
	 * only for this POST.
	 *
	 * @param mixed $result
	 * @return mixed
	 */
	public static function authenticate( $result ) {
		if ( ! self::is_survey_post() ) {
			return $result;
		}
		if ( current_user_can( 'edit_pages' ) ) {
			return true;
		}

		$creds = self::basic_credentials();
		if ( $creds === null ) {
			return $result;
		}

		$allow = static function () {
			return true;
		};
		add_filter( 'wp_is_application_passwords_available', $allow, PHP_INT_MAX );
		add_filter( 'wp_is_application_passwords_available_for_user', $allow, PHP_INT_MAX );
		add_filter( 'application_password_is_api_request', $allow, PHP_INT_MAX );
		$user = wp_authenticate_application_password( null, $creds['user'], $creds['pass'] );
		remove_filter( 'wp_is_application_passwords_available', $allow, PHP_INT_MAX );
		remove_filter( 'wp_is_application_passwords_available_for_user', $allow, PHP_INT_MAX );
		remove_filter( 'application_password_is_api_request', $allow, PHP_INT_MAX );

		if ( $user instanceof WP_User && user_can( $user, 'edit_pages' ) ) {
			wp_set_current_user( $user->ID );
			return true;
		}
		return $result;
	}

	public static function can_create(): bool {
		return current_user_can( 'edit_pages' );
	}

	/**
	 * @return array{user:string,pass:string}|null
	 */
	private static function basic_credentials(): ?array {
		$header = '';
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$header = (string) $_SERVER['HTTP_AUTHORIZATION'];
		} elseif ( ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$header = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
		}
		if ( preg_match( '/^Basic\s+(\S+)/i', trim( $header ), $match ) ) {
			$decoded = base64_decode( $match[1], true );
			if ( is_string( $decoded ) && str_contains( $decoded, ':' ) ) {
				$parts = explode( ':', $decoded, 2 );
				return array(
					'user' => $parts[0],
					'pass' => $parts[1],
				);
			}
		}
		if ( ! empty( $_SERVER['PHP_AUTH_USER'] ) ) {
			return array(
				'user' => (string) $_SERVER['PHP_AUTH_USER'],
				'pass' => (string) ( $_SERVER['PHP_AUTH_PW'] ?? '' ),
			);
		}
		return null;
	}

	private static function is_survey_post(): bool {
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		$uri    = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		return $method === 'POST' && str_contains( $uri, '/gwu/v1/survey-pages' );
	}

	/**
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create( WP_REST_Request $request ) {
		$type  = (string) $request->get_param( 'type' );
		$title = trim( (string) $request->get_param( 'title' ) );
		$slug  = trim( (string) $request->get_param( 'slug' ) );
		$line  = trim( (string) $request->get_param( 'class_line' ) );
		$eve   = absint( $request->get_param( 'eve_id' ) );

		$label = self::label_for_type( $type );
		if ( $label === '' ) {
			return new WP_Error( 'gwu_survey_type', 'Survey type must be writing, management, or subaward.', array( 'status' => 400 ) );
		}
		if ( $title === '' || $slug === '' ) {
			return new WP_Error( 'gwu_survey_title', 'A title and slug are required.', array( 'status' => 400 ) );
		}
		if ( $line === '' ) {
			$line = str_replace( ' ' . self::EN . ' ', ' - ', $title );
		}

		$parent = self::feedback_parent_id();
		if ( $parent <= 0 ) {
			return new WP_Error( 'gwu_survey_parent', 'The Feedback page was not found.', array( 'status' => 404 ) );
		}

		$existing = self::page_id_by_slug( $parent, $slug );
		if ( $existing > 0 ) {
			if ( get_post_status( $existing ) !== 'publish' ) {
				wp_update_post(
					array(
						'ID'          => $existing,
						'post_status' => 'publish',
					)
				);
			}
			return self::response( $existing, false, 0 );
		}

		$source_id = self::newest_source_id( $parent, $label, $slug );
		if ( $source_id <= 0 ) {
			return new WP_Error(
				'gwu_survey_source',
				'No published ' . $label . ' survey was found under Feedback.',
				array( 'status' => 404 )
			);
		}

		$source = get_post( $source_id );
		if ( ! $source instanceof WP_Post ) {
			return new WP_Error( 'gwu_survey_source', 'The survey to clone could not be read.', array( 'status' => 404 ) );
		}

		$content  = (string) $source->post_content;
		$form_id  = self::fluentform_id_from_post( $source_id, $content );
		$new_form = 0;
		if ( $form_id > 0 ) {
			$new_form = self::duplicate_form( $form_id, $title, $label, $line );
			if ( is_wp_error( $new_form ) ) {
				return $new_form;
			}
			$content = self::retarget_form( $content, $form_id, (int) $new_form );
		}

		$content = self::rewrite_form_class( $content, $label, $line );

		$new_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => 'page',
					'post_status'    => 'publish',
					'post_title'     => $title,
					'post_name'      => $slug,
					'post_content'   => $content,
					'post_excerpt'   => self::rewrite_form_class( (string) $source->post_excerpt, $label, $line ),
					'post_parent'    => $parent,
					'post_author'    => get_current_user_id(),
					'comment_status' => 'closed',
					'ping_status'    => 'closed',
				)
			),
			true
		);
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}
		$new_id = (int) $new_id;
		if ( $new_id <= 0 ) {
			return new WP_Error( 'gwu_survey_insert', 'The survey page could not be created.', array( 'status' => 500 ) );
		}

		self::copy_divi_meta( $source_id, $new_id, $label, $line, $form_id, (int) $new_form );
		if ( $eve > 0 ) {
			update_post_meta( $new_id, '_gwu_survey_eve_id', $eve );
		}
		update_post_meta( $new_id, '_gwu_survey_source_id', $source_id );

		return self::response( $new_id, true, $source_id, (int) $new_form );
	}

	/**
	 * @return WP_REST_Response
	 */
	private static function response( int $page_id, bool $created, int $source_id, int $form_id = 0 ) {
		return new WP_REST_Response(
			array(
				'url'       => (string) get_permalink( $page_id ),
				'page_id'   => $page_id,
				'created'   => $created,
				'source_id' => $source_id,
				'form_id'   => $form_id,
			),
			$created ? 201 : 200
		);
	}

	private static function label_for_type( string $type ): string {
		switch ( $type ) {
			case 'writing':
				return 'Grant Writing Workshop';
			case 'management':
				return 'Grant Management Workshop';
			case 'subaward':
				return 'Managing Subawards Training';
			default:
				return '';
		}
	}

	private static function feedback_parent_id(): int {
		$page = get_page_by_path( 'feedback' );
		if ( $page instanceof WP_Post && $page->post_status === 'publish' ) {
			return (int) $page->ID;
		}
		global $wpdb;
		$id = $wpdb->get_var(
			"SELECT ID FROM {$wpdb->posts}
			 WHERE post_type = 'page' AND post_status = 'publish' AND post_name = 'feedback'
			 ORDER BY post_parent ASC, ID ASC
			 LIMIT 1"
		);
		return (int) $id;
	}

	private static function page_id_by_slug( int $parent, string $slug ): int {
		global $wpdb;
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = 'page' AND post_parent = %d AND post_name = %s
				   AND post_status IN ('publish','draft','pending','private')
				 LIMIT 1",
				$parent,
				$slug
			)
		);
		return (int) $id;
	}

	private static function newest_source_id( int $parent, string $label, string $slug ): int {
		global $wpdb;
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = 'page' AND post_status = 'publish' AND post_parent = %d
				   AND post_title LIKE %s AND post_name <> %s
				 ORDER BY post_date DESC, ID DESC
				 LIMIT 1",
				$parent,
				$wpdb->esc_like( $label ) . '%',
				$slug
			)
		);
		return (int) $id;
	}

	/**
	 * Copy Divi meta as stored in the database. Reading it through
	 * get_post_meta() during this REST request unserializes Divi's
	 * ET_Core_PageResource before that class is loaded, and saving the
	 * result makes the new page fatal on view.
	 */
	private static function copy_divi_meta( int $source_id, int $new_id, string $label, string $class_line, int $old_form, int $new_form ): void {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d",
				$source_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return;
		}
		foreach ( $rows as $row ) {
			$key = (string) ( $row['meta_key'] ?? '' );
			if ( $key === '' || ! self::is_divi_meta( $key ) ) {
				continue;
			}
			$value = (string) ( $row['meta_value'] ?? '' );
			if ( self::is_divi_runtime_object( $value ) ) {
				continue;
			}
			if ( ! is_serialized( $value ) ) {
				$value = self::rewrite_form_class( $value, $label, $class_line );
				if ( $old_form > 0 && $new_form > 0 ) {
					$value = self::retarget_form( $value, $old_form, $new_form );
				}
			}
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $new_id,
					'meta_key'   => $key,
					'meta_value' => $value,
				),
				array( '%d', '%s', '%s' )
			);
		}
	}

	private static function is_divi_runtime_object( string $value ): bool {
		return str_contains( $value, 'ET_Core_PageResource' ) || str_contains( $value, '__PHP_Incomplete_Class' );
	}

	/**
	 * Remove Divi cache objects that were saved before their class was loaded.
	 * One pass is enough; Divi rebuilds a real cache the next time the page renders.
	 */
	public static function cleanup_incomplete_meta(): void {
		if ( get_option( 'gwu_ep_incomplete_meta_cleaned' ) === GWU_EP_VERSION ) {
			return;
		}
		global $wpdb;
		$like = '%' . $wpdb->esc_like( '__PHP_Incomplete_Class' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_value LIKE %s", $like ) );
		update_option( 'gwu_ep_incomplete_meta_cleaned', GWU_EP_VERSION, false );
	}

	private static function is_divi_meta( string $key ): bool {
		if ( $key === '_wp_page_template' || $key === '_global_colors_info' ) {
			return true;
		}
		return str_starts_with( $key, '_et_' )
			|| str_starts_with( $key, 'et_' )
			|| str_starts_with( $key, '_divi' );
	}

	private static function fluentform_id_from_post( int $post_id, string $content ): int {
		$id = self::fluentform_id( $content );
		if ( $id > 0 ) {
			return $id;
		}
		$all = get_post_meta( $post_id );
		if ( ! is_array( $all ) ) {
			return 0;
		}
		foreach ( $all as $key => $values ) {
			if ( ! is_string( $key ) || ! self::is_divi_meta( $key ) || ! is_array( $values ) ) {
				continue;
			}
			foreach ( $values as $value ) {
				if ( ! is_string( $value ) ) {
					continue;
				}
				$id = self::fluentform_id( $value );
				if ( $id > 0 ) {
					return $id;
				}
			}
		}
		return 0;
	}

	private static function fluentform_id( string $content ): int {
		if ( preg_match( '/\[fluentform\b[^\]]*?\bid\s*=\s*["\']?(\d+)/i', $content, $m ) ) {
			return (int) $m[1];
		}
		if ( preg_match( '/\bdata-form_id=["\'](\d+)/i', $content, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	private static function retarget_form( string $content, int $old_id, int $new_id ): string {
		$content = preg_replace(
			'/(\[fluentform\b[^\]]*?\bid\s*=\s*["\']?)' . $old_id . '(?!\d)/i',
			'${1}' . $new_id,
			$content
		);
		$tokens = array(
			'data-form_id="' . $old_id . '"' => 'data-form_id="' . $new_id . '"',
			"data-form_id='" . $old_id . "'" => "data-form_id='" . $new_id . "'",
			'id="fluentform_' . $old_id . '"' => 'id="fluentform_' . $new_id . '"',
		);
		$content = str_replace( array_keys( $tokens ), array_values( $tokens ), (string) $content );
		$content = preg_replace( '/fluentform_' . $old_id . '(?!\d)/', 'fluentform_' . $new_id, $content );
		return (string) $content;
	}

	/**
	 * @return int|WP_Error
	 */
	private static function duplicate_form( int $form_id, string $title, string $label, string $class_line ) {
		global $wpdb;
		$forms = $wpdb->prefix . 'fluentform_forms';
		$meta  = $wpdb->prefix . 'fluentform_form_meta';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $forms ) ) );
		if ( $found !== $forms ) {
			return new WP_Error( 'gwu_survey_form', 'Fluent Forms is not available, so the survey form could not be copied.', array( 'status' => 500 ) );
		}

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$forms}` WHERE id = %d", $form_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return new WP_Error( 'gwu_survey_form', 'The survey form on the source page was not found.', array( 'status' => 404 ) );
		}

		$inserted = $wpdb->insert(
			$forms,
			array(
				'title'               => $title,
				'status'              => (string) ( $row['status'] ?? 'published' ),
				'appearance_settings' => self::rewrite_form_class( (string) ( $row['appearance_settings'] ?? '' ), $label, $class_line ),
				'form_fields'         => self::rewrite_form_class( (string) ( $row['form_fields'] ?? '' ), $label, $class_line ),
				'has_payment'         => (int) ( $row['has_payment'] ?? 0 ),
				'type'                => (string) ( $row['type'] ?? 'form' ),
				'conditions'          => self::rewrite_form_class( (string) ( $row['conditions'] ?? '' ), $label, $class_line ),
				'created_by'          => get_current_user_id(),
				'created_at'          => current_time( 'mysql' ),
				'updated_at'          => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' )
		);
		if ( ! $inserted ) {
			return new WP_Error( 'gwu_survey_form', 'The survey form could not be copied.', array( 'status' => 500 ) );
		}
		$new_id = (int) $wpdb->insert_id;

		$meta_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $meta ) ) );
		if ( $meta_found === $meta ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT meta_key, value FROM `{$meta}` WHERE form_id = %d", $form_id ),
				ARRAY_A
			);
			foreach ( (array) $rows as $item ) {
				$key = (string) ( $item['meta_key'] ?? '' );
				if ( $key === '' || $key === '_total_views' ) {
					continue;
				}
				$value = self::rewrite_form_class( (string) ( $item['value'] ?? '' ), $label, $class_line );
				$value = preg_replace(
					array(
						'/ff_conv_app_' . $form_id . '(?!\d)/',
						'/fluentform_' . $form_id . '(?!\d)/',
					),
					array(
						'ff_conv_app_' . $new_id,
						'fluentform_' . $new_id,
					),
					$value
				);
				if ( ! is_string( $value ) ) {
					$value = (string) ( $item['value'] ?? '' );
				}
				$wpdb->insert(
					$meta,
					array(
						'form_id'  => $new_id,
						'meta_key' => $key,
						'value'    => $value,
					),
					array( '%d', '%s', '%s' )
				);
			}
		}

		if ( function_exists( 'do_action' ) ) {
			do_action( 'fluentform/form_duplicated', $new_id );
		}
		return $new_id;
	}

	/**
	 * Replace a cloned survey's class line. The workshop label alone is left
	 * alone, so questions that mention the course type stay intact.
	 */
	public static function rewrite_form_class( string $text, string $label, string $class_line ): string {
		if ( $text === '' || $label === '' || $class_line === '' ) {
			return $text;
		}
		$text = str_replace(
			array( '&#8211;', '&ndash;', '&#8212;', '&mdash;' ),
			array( self::EN, self::EN, self::EN, self::EN ),
			$text
		);
		$quoted = preg_quote( $label, '/' );
		$date   = '(?:January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{1,2}(?:-\d{1,2}|-(?:January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{1,2})?,\s+\d{4}';
		$dash   = '(?:\s*-\s*|\s*' . self::EN . '\s*)';
		$patterns = array(
			'/' . $quoted . $dash . '(?:EST|PST|CST|MST)\s+Live Zoom Webinar,\s+' . $date . '/u',
			'/' . $quoted . $dash . '.{2,80}?' . $dash . $date . '/u',
		);
		foreach ( $patterns as $pattern ) {
			$replaced = preg_replace_callback(
				$pattern,
				static function () use ( $class_line ) {
					return $class_line;
				},
				$text
			);
			if ( is_string( $replaced ) ) {
				$text = $replaced;
			}
		}
		return $text;
	}
}
