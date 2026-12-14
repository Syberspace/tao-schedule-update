<?php
/**
 * TAO Schedule Update
 *
 * Plugin Name: TAO Schedule Update
 * Description: Allows you to plan changes on any post type
 * Author: TAO Digital
 * Author URI: http://tao-digital.at/
 * Version: 1.15
 * Requires at least: 6.8
 * Requires PHP: 8.3
 * License: MIT
 * Text Domain: tao-scheduleupdate-td
 *
 * @package tao
 */

defined( 'ABSPATH' ) || exit;

/**
 * TAO Schedule Update main class
 */
class TAO_ScheduleUpdate {

	private const PUBLISH_LOCK = '_tao_sc_publish_lock';

	/**
	 * Label to be displayed to the user
	 *
	 * @access public
	 * @var string
	 */
	public static $tao_publish_label = 'Scheduled Update';

	/**
	 * Title for the Publish Metabox
	 *
	 * @access protected
	 * @var string
	 */
	protected static $_tao_publish_metabox = 'Scheduled Update'; // phpcs:ignore PSR2.Classes.PropertyDeclaration.Underscore -- Preserve inherited property names.

	/**
	 * Status for WordPress posts
	 *
	 * @access protected
	 * @var string
	 */
	protected static $_tao_publish_status = 'tao_sc_publish'; // phpcs:ignore PSR2.Classes.PropertyDeclaration.Underscore -- Preserve inherited property names.


	/**
	 * Initializes tao_publish_label and _tao_publish_metabox with their localized strings.
	 *
	 * This method initializes tao_publish_label and _tao_publish_metabox with their localized
	 * strings and registers the tao_sc_publish post status.
	 *
	 * @return void
	 */
	public static function init() {
		require_once __DIR__ . '/options.php';

		self::load_plugin_textdomain();
		self::$tao_publish_label    = __( 'Scheduled Update', 'tao-scheduleupdate-td' );
		self::$_tao_publish_metabox = __( 'Scheduled Update', 'tao-scheduleupdate-td' );
		self::register_post_status();

		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'block_editor' ) );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'editor_response' ), 10, 3 );
		$pt = self::get_post_types();
		foreach ( $pt as $type ) {
			add_filter( 'rest_pre_insert_' . $type->name, array( __CLASS__, 'prepare_schedule' ), 10, 2 );
			add_filter( 'manage_edit-' . $type->name . '_columns', array( 'TAO_ScheduleUpdate', 'manage_pages_columns' ) );
			add_action( 'manage_' . $type->name . '_posts_custom_column', array( 'TAO_ScheduleUpdate', 'manage_pages_custom_column' ), 10, 2 );
			add_action( 'add_meta_boxes', array( 'TAO_ScheduleUpdate', 'add_meta_boxes_page' ), 10, 2 );
		}
	}

	/**
	 * Wrapper for wp's own load_plugin_textdomain.
	 *
	 * @access private
	 *
	 * @return void
	 */
	private static function load_plugin_textdomain() {
		load_plugin_textdomain( 'tao-scheduleupdate-td', false, dirname( plugin_basename( __FILE__ ) ) . '/language/' );
	}

	/**
	 * Retreives all currently registered posttypes.
	 *
	 * @access private
	 *
	 * @return array Array of all registered post type as objects
	 */
	private static function get_post_types() {
		return get_post_types(
			array(
				'public' => true,
			),
			'objects'
		);
	}


	/**
	 * Displays a post's publishing date.
	 *
	 * @see get_post_meta
	 *
	 * @return void
	 */
	public static function load_pubdate() {
		$id = self::request_id( 'postid' );
		if ( ! $id || ! is_string( $_REQUEST['_ajax_nonce'] ?? null )
			|| ! check_ajax_referer( 'load_pubdate', '_ajax_nonce', false )
			|| ! current_user_can( 'edit_post', $id ) ) {
			wp_die( '-1', '', array( 'response' => 403 ) );
		}
		$stamp = get_post_meta( $id, self::$_tao_publish_status . '_pubdate', true );
		if ( is_numeric( $stamp ) ) {
			echo '<div style="margin-left:20px">' . esc_html( self::get_pubdate( $stamp ) ) . '</div>';
		}
		wp_die();
	}

	/**
	 * Validate a positive request identifier.
	 *
	 * @param string $key Request field.
	 * @return int
	 */
	private static function request_id( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Callers validate the action nonce using this ID.
		$value = isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : '';
		return (int) filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	}

	/**
	 * Resolve a valid original of the same type.
	 *
	 * @param WP_Post $copy Scheduled copy.
	 * @return WP_Post|null
	 */
	private static function original( $copy ) {
		$id       = get_post_meta( $copy->ID, self::$_tao_publish_status . '_original', true );
		$id       = filter_var( $id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$original = $id ? get_post( $id ) : null;
		if ( ! $original || $original->ID === $copy->ID || $original->post_type !== $copy->post_type
			|| in_array( $original->post_status, array( 'trash', 'auto-draft', self::$_tao_publish_status ), true ) ) {
			return null;
		}
		return $original;
	}

	/**
	 * Prevent unauthorized edits to a pending publication.
	 *
	 * @param array  $caps Primitive capabilities.
	 * @param string $cap Requested capability.
	 * @param int    $user_id Acting user.
	 * @param array  $args Capability arguments.
	 * @return array
	 */
	public static function edit_caps( $caps, $cap, $user_id, $args ) {
		if ( 'edit_post' !== $cap || empty( $args[0] ) ) {
			return $caps;
		}
		$post = get_post( $args[0] );
		if ( $post && self::$_tao_publish_status === $post->post_status ) {
			$type     = get_post_type_object( $post->post_type );
			$caps[]   = $type ? $type->cap->publish_posts : 'do_not_allow';
			$original = self::original( $post );
			if ( $original && ! user_can( $user_id, 'edit_post', $original->ID ) ) {
				$caps[] = 'do_not_allow';
			}
		}
		return $caps;
	}

	/**
	 * Check authority over the source and destination.
	 *
	 * @param WP_Post|null $post Source post.
	 * @param bool         $creating Whether a new copy is requested.
	 * @param int          $user_id Actor or zero for the current user.
	 * @return bool
	 */
	private static function allowed( $post, $creating = false, $user_id = 0 ) {
		$user_id = $user_id ? $user_id : get_current_user_id();
		if ( ! $user_id || ! ( $post instanceof WP_Post ) || 'trash' === $post->post_status ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! $type->public || ! user_can( $user_id, 'edit_post', $post->ID )
			|| ! user_can( $user_id, $type->cap->publish_posts ) ) {
			return false;
		}
		$copy = self::$_tao_publish_status === $post->post_status;
		if ( $creating && ( ! user_can( $user_id, $type->cap->create_posts )
			|| ( $copy && ! TAO_ScheduleUpdate_Options::get( 'tsu_recursive' ) ) ) ) {
			return false;
		}
		if ( ! $copy ) {
			return $creating;
		}
		$original = self::original( $post );
		return $original && user_can( $user_id, 'edit_post', $original->ID );
	}

	/**
	 * Validate an admin action nonce before loading its post.
	 *
	 * @param string $action Admin action name.
	 * @return WP_Post|null
	 */
	private static function action_post( $action ) {
		$id    = self::request_id( 'post' );
		$nonce = isset( $_REQUEST['n'] ) && is_string( $_REQUEST['n'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['n'] ) ) : '';
		if ( ! $id || ! wp_verify_nonce( $nonce, $action . $id ) ) {
			wp_die( esc_html__( 'Invalid request.', 'tao-scheduleupdate-td' ), '', array( 'response' => 403 ) );
		}
		return get_post( $id );
	}

	/**
	 * Registers the post status tao_sc_publish.
	 *
	 * @see register_post_status
	 *
	 * @return void
	 */
	public static function register_post_status() {
		$public = false;
		if ( TAO_ScheduleUpdate_Options::get( 'tsu_visible' ) ) {
			// we only want to register as public if we're not on the search page.
			$public = true;
		}

		// compatibility with CMS Tree Page View.
		$exclude_from_search = ! is_admin();

		$args = array(
			'label'                     => _x( 'Scheduled Update', 'Status General Name', 'tao-scheduleupdate-td' ),
			'public'                    => $public,
			'internal'                  => true,
			'publicly_queryable'        => $public,
			'protected'                 => true,
			'exclude_from_search'       => $exclude_from_search,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			// translators: number of posts.
			'label_count'               => _n_noop( 'Scheduled Update <span class="count">(%s)</span>', 'Scheduled Update <span class="count">(%s)</span>', 'tao-scheduleupdate-td' ),
		);

		register_post_status( self::$_tao_publish_status, $args );
	}

	/**
	 * Adds the tao-schedule-update post status to the list of displayable stati in the parent dropdown
	 *
	 * @param array $args arguments passed by the filter.
	 *
	 * @return array Array of parameters
	 */
	public static function parent_dropdown_status( $args ) {
		if ( ! isset( $args['post_status'] ) || ! is_array( $args['post_status'] ) ) {
			$args['post_status'] = array( 'publish' );
		}

		$args['post_status'][] = 'tao_sc_publish';

		return $args;
	}

	/**
	 * Adds post's state to 'scheduled updates'-posts.
	 *
	 * @param array        $states Array of post states.
	 * @param WP_Post|null $post Post being listed.
	 *
	 * @return array
	 */
	public static function display_post_states( $states, $post = null ) {
		$post           = get_post( $post );
		$arg            = get_query_var( 'post_status' );
		$the_post_types = self::get_post_types();
		// default states for non public posts.
		if ( ! $post || ! isset( $the_post_types[ $post->post_type ] ) ) {
			return $states;
		}
		$type = $the_post_types[ $post->post_type ];

		if ( $arg !== self::$tao_publish_label && $post->post_status === self::$_tao_publish_status ) {
			$states = array( esc_html( self::$tao_publish_label ) );
			if ( ! $type->hierarchical ) {
				$orig = self::original( $post );
				if ( $orig && current_user_can( 'read_post', $orig->ID ) ) {
					$states[] = esc_html( __( 'Original', 'tao-scheduleupdate-td' ) . ': ' . $orig->post_title );
				}
			}
		}

		return $states;
	}


	/**
	 * Adds links for scheduled updates.
	 *
	 * Adds a link for immediate publishing to all sheduled posts. Adds a link to schedule a change
	 * to all non-scheduled posts.
	 *
	 * @param array   $actions Array of available actions added by previous hooks.
	 * @param WP_Post $post    the post for which to add actions.
	 *
	 * @return array Array of available actions for the given post
	 */
	public static function page_row_actions( $actions, $post ) {
		if ( ! self::allowed( $post, true ) && ! self::allowed( $post ) ) {
			return $actions;
		}
		$copy = '?action=workflow_copy_to_publish&post=' . $post->ID . '&n=' . wp_create_nonce( 'workflow_copy_to_publish' . $post->ID );
		if ( $post->post_status === self::$_tao_publish_status ) {
			$action                 = '?action=workflow_publish_now&post=' . $post->ID . '&n=' . wp_create_nonce( 'workflow_publish_now' . $post->ID );
			$actions['publish_now'] = '<a href="' . esc_url( admin_url( 'admin.php' . $action ) ) . '">' . esc_html__( 'Publish Now', 'tao-scheduleupdate-td' ) . '</a>';
			if ( self::allowed( $post, true ) ) {
				$actions['copy_to_publish'] = '<a href="' . esc_url( admin_url( 'admin.php' . $copy ) ) . '">' . esc_html__( 'Schedule recursive', 'tao-scheduleupdate-td' ) . '</a>';
			}
		} else {
			$actions['copy_to_publish'] = '<a href="' . esc_url( admin_url( 'admin.php' . $copy ) ) . '">' . esc_html( self::$tao_publish_label ) . '</a>';
		}

		return $actions;
	}


	/**
	 * Adds a column to the pages overview.
	 *
	 * @param array $columns Array of available columns added by previous hooks.
	 *
	 * @return array Array of available columns
	 */
	public static function manage_pages_columns( $columns ) {
		$new = array();
		foreach ( $columns as $key => $val ) {
			$new[ $key ] = $val;
			if ( 'title' === $key ) {
				$new['tao_publish'] = esc_html__( 'Releasedate', 'tao-scheduleupdate-td' );
			}
		}
		return $new;
	}


	/**
	 * Manages the content of previously added custom columns.
	 *
	 * @see TAO_ScheduleUpdate::manage_pages_columns()
	 *
	 * @param string $column  Name of the column.
	 * @param int    $post_id id of the current post.
	 *
	 * @return void
	 */
	public static function manage_pages_custom_column( $column, $post_id ) {
		if ( 'tao_publish' === $column ) {
			$stamp = get_post_meta( $post_id, self::$_tao_publish_status . '_pubdate', true );

			if ( $stamp ) {
				echo esc_html( self::get_pubdate( $stamp ) );
			}
		}
	}


	/**
	 * Handles the admin action workflow_copy_to_publish.
	 * redirects to post edit screen if successful
	 *
	 * @return void
	 */
	public static function admin_action_workflow_copy_to_publish() {
		$post = self::action_post( 'workflow_copy_to_publish' );
		$id   = self::create_publishing_post( $post );
		if ( ! $id ) {
			wp_die( esc_html__( 'Could not schedule update.', 'tao-scheduleupdate-td' ) );
		}
		wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $id ) );
		exit;
	}

	/**
	 * Handles the admin action workflow_publish_now
	 *
	 * @return void
	 */
	public static function admin_action_workflow_publish_now() {
		$post = self::action_post( 'workflow_publish_now' );
		if ( ! $post || ! self::publish_post( $post->ID ) ) {
			wp_die( esc_html__( 'Could not publish update.', 'tao-scheduleupdate-td' ) );
		}
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . $post->post_type ) );
		exit;
	}


	/**
	 * Load the editor integration only for authorized scheduled copies.
	 */
	public static function block_editor() {
		global $post;
		if ( ! self::allowed( $post ) ) {
			return;
		}
		wp_enqueue_script(
			'tao-block-editor',
			plugins_url( 'js/block-editor.js', __FILE__ ),
			array( 'wp-api-fetch', 'wp-editor', 'wp-element', 'wp-plugins' ),
			(string) filemtime( __DIR__ . '/js/block-editor.js' ),
			true
		);
		wp_localize_script(
			'tao-block-editor',
			'taoBlockEditor',
			array(
				'route'  => rest_get_route_for_post( $post ),
				'label'  => self::$tao_publish_label,
				'help'   => __( 'Choose a future date and select Schedule. Switch to Draft to cancel. For immediate publication, use Publish Now in the posts list.', 'tao-scheduleupdate-td' ),
				'policy' => 'publish' === TAO_ScheduleUpdate_Options::get( 'tsu_nodate' )
					? __( 'Your site schedules undated saves for five minutes from now.', 'tao-scheduleupdate-td' )
					: '',
			)
		);
	}

	/**
	 * Validated schedule changes keyed by their exact REST request.
	 *
	 * @var WeakMap|null
	 */
	private static $changes;

	/**
	 * Validate before saving. Never let a scheduled copy enter core's publish queue.
	 *
	 * @param object          $prepared Prepared post or error.
	 * @param WP_REST_Request $request Editor request.
	 * @return object
	 */
	public static function prepare_schedule( $prepared, $request ) {
		if ( is_wp_error( $prepared ) || empty( $prepared->ID ) || '1' !== $request->get_header( 'X-TAO-Editor' ) ) {
			return $prepared;
		}
		$post = get_post( $prepared->ID );
		if ( ! $post || $request->get_route() !== rest_get_route_for_post( $post ) ) {
			return $prepared;
		}
		if ( ! self::allowed( $post ) ) {
			return new WP_Error( 'tao_forbidden', __( 'Cannot schedule this update.', 'tao-scheduleupdate-td' ), array( 'status' => 403 ) );
		}
		$old    = (int) get_post_meta( $post->ID, self::$_tao_publish_status . '_pubdate', true );
		$status = $request['status'];
		$date   = $request['date'];
		$stamp  = $old;
		if ( ! in_array( $status, array( null, 'draft', 'future' ), true ) ) {
			return new WP_Error( 'tao_status', __( 'Select a future date to schedule this update, or use Publish Now in the posts list.', 'tao-scheduleupdate-td' ), array( 'status' => 400 ) );
		}

		// After Save draft, Schedule can send only the status. The copy's
		// proposed date is independent of the live post and the active event.
		if ( 'future' === $status && ! $request->has_param( 'date' ) ) {
			$date = $old ? wp_date( 'Y-m-d\TH:i:s', $old ) : str_replace( ' ', 'T', $post->post_date );
		}
		if ( 'draft' === $status && $old ) {
			$stamp = 0;
		} elseif ( 'future' === $status || null !== $date || ( $old && $request->has_param( 'date' ) ) ) {
			$valid = is_string( $date ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2})(?::[0-5]\d)?$/D', $date, $parts );
			$time  = $valid ? self::local_timestamp( "$parts[3].$parts[2].$parts[1] $parts[4]", $old ) : false;
			if ( ! $time || $time <= time() ) {
				return new WP_Error( 'tao_date', __( 'Choose a valid future date in the site time zone.', 'tao-scheduleupdate-td' ), array( 'status' => 400 ) );
			}
			if ( $old || 'future' === $status ) {
				$stamp = $time;
			}
		} elseif ( ! $old && 'publish' === TAO_ScheduleUpdate_Options::get( 'tsu_nodate' ) && $post->post_date_gmt <= gmdate( 'Y-m-d H:i:s' ) ) {
			$stamp = time() + 300;
		}
		if ( $old !== $stamp ) {
			self::$changes           ??= new WeakMap();
			self::$changes[ $request ] = $stamp;
		}
		$prepared->post_status = self::$_tao_publish_status;
		if ( $old || $stamp ) {
			// Remove tentative draft dates on confirmation or cancellation.
			unset( $prepared->post_date, $prepared->post_date_gmt, $prepared->edit_date );
			if ( $post->post_date_gmt > gmdate( 'Y-m-d H:i:s' ) ) {
				$prepared->post_date     = current_time( 'mysql' );
				$prepared->post_date_gmt = gmdate( 'Y-m-d H:i:s' );
			}
		}
		return $prepared;
	}

	/**
	 * Commit only after a successful REST save. Present native status and time
	 * to this editor and its initial preload, never to ordinary REST consumers.
	 *
	 * @param mixed           $response REST result.
	 * @param array           $handler Route handler.
	 * @param WP_REST_Request $request Editor request.
	 * @return mixed
	 */
	public static function editor_response( $response, $handler, $request ) {
		if ( ! ( $response instanceof WP_REST_Response ) || $response->is_error()
			|| empty( $request['id'] ) || 'edit' !== $request['context'] ) {
			return $response;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( '1' !== $request->get_header( 'X-TAO-Editor' ) && ! ( $screen && $screen->is_block_editor() ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ( $data['status'] ?? null ) !== self::$_tao_publish_status || empty( $data['id'] ) ) {
			return $response;
		}
		$post = get_post( $data['id'] );
		if ( ! self::allowed( $post ) || $request->get_route() !== rest_get_route_for_post( $post ) ) {
			return $response;
		}
		if ( isset( self::$changes[ $request ] ) && ! self::set_schedule( $post->ID, self::$changes[ $request ] ) ) {
			return new WP_Error( 'tao_schedule_failed', __( 'Copy saved, but the schedule could not be changed.', 'tao-scheduleupdate-td' ), array( 'status' => 500 ) );
		}
		$stamp          = (int) get_post_meta( $post->ID, self::$_tao_publish_status . '_pubdate', true );
		$data['status'] = $stamp > time() ? 'future' : 'draft';
		if ( $stamp || $post->post_date_gmt <= gmdate( 'Y-m-d H:i:s' ) ) {
			$data['date']     = $stamp ? wp_date( 'Y-m-d\TH:i:s', $stamp ) : null;
			$data['date_gmt'] = $stamp ? gmdate( 'Y-m-d\TH:i:s', $stamp ) : null;
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Adds the 'scheduled update'-metabox to the edit-page screen.
	 *
	 * @see add_meta_box
	 *
	 * @param string  $post_type The post type of the post being edited.
	 * @param WP_Post $post      The post being currently edited.
	 *
	 * @return void
	 */
	public static function add_meta_boxes_page( $post_type, $post ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && $screen->is_block_editor() ) {
			return;
		}
		if ( ! self::allowed( $post ) ) {
			return;
		}

		wp_enqueue_script( 'jquery-ui-datepicker' );
		$url = 'https://ajax.googleapis.com/ajax/libs/jqueryui/1.10.3/themes/blitzer/jquery-ui.min.css';
		wp_enqueue_style( 'jquery-ui-blitzer', $url, array(), '1.10.3' );
		// Keep preview controls and third-party submit-box actions available.
		wp_add_inline_style(
			'jquery-ui-blitzer',
			'#submitpost #delete-action, #submitpost #duplicate-action, #submitpost #save-action,
			#submitpost .misc-pub-post-status, #submitpost .misc-pub-visibility, #submitpost .misc-pub-curtime { display: none; }'
		);
		wp_enqueue_script( self::$_tao_publish_status . '-datepicker.js', plugins_url( 'js/publish-datepicker.js', __FILE__ ), array( 'jquery-ui-datepicker' ), (string) filemtime( __DIR__ . '/js/publish-datepicker.js' ), true );

		global $wp_locale;
		$months = array_values( $wp_locale->month );
		$days   = array_values( $wp_locale->weekday_abbrev );
		$df     = get_option( 'date_format' );
		$df     = str_replace(
			array( 'd', 'j', 'S', 'l', 'D', 'm', 'n', 'F', 'M', 'Y', 'y', 'c', 'r', 'U' ),
			array( 'dd', 'd', '', 'DD', 'D', 'mm', 'm', 'MM', 'M', 'yy', 'y', 'yy-mm-dd', 'D, d M yy', '@' ),
			$df
		);

		$js_data = array(
			'nonce'      => wp_create_nonce( 'load_pubdate' ),
			'datepicker' => array(
				'today'      => wp_date( 'd.m.Y' ),
				'daynames'   => $days,
				'monthnames' => $months,
				'elementid'  => self::$_tao_publish_status . '_pubdate',
				'displayid'  => self::$_tao_publish_status . '_pubdate_display',
				'dateformat' => $df,
			),
			'text'       => array(
				'save' => __( 'Save', 'tao-scheduleupdate-td' ),
			),
		);

		wp_localize_script( self::$_tao_publish_status . '-datepicker.js', 'TAOScheduleUpdate', $js_data );

		add_meta_box( 'meta_' . self::$_tao_publish_status, self::$_tao_publish_metabox, array( 'TAO_ScheduleUpdate', 'create_meta_box' ), $post_type, 'side' );
	}

	/**
	 * Creates the HTML-Code for the 'scheduled update'-metabox
	 *
	 * @param WP_Post $post The post being currently edited.
	 *
	 * @return void
	 */
	public static function create_meta_box( $post ) {
		wp_nonce_field( 'tao_schedule_' . $post->ID, self::$_tao_publish_status . '_nonce' );
		$metaname = self::$_tao_publish_status . '_pubdate';
		$stamp    = get_post_meta( $post->ID, $metaname, true );
		$dateo    = current_datetime();
		if ( is_numeric( $stamp ) ) {
			$dateo = $dateo->setTimestamp( (int) $stamp );
		}
		$blank = ! $stamp && 'publish' !== TAO_ScheduleUpdate_Options::get( 'tsu_nodate' );
		$date  = $blank ? '' : wp_date( get_option( 'date_format' ), $dateo->getTimestamp() );
		$date2 = $blank ? '' : $dateo->format( 'd.m.Y' );
		?>
			<p>
				<strong><?php esc_html_e( 'Releasedate', 'tao-scheduleupdate-td' ); ?></strong>
			</p>
			<label class="screen-reader-text" for="<?php echo esc_attr( $metaname ); ?>"><?php esc_html_e( 'Releasedate', 'tao-scheduleupdate-td' ); ?></label>
			<input type="hidden" name="<?php echo esc_attr( $metaname ); ?>" id="<?php echo esc_attr( $metaname ); ?>" value="<?php echo esc_attr( $date2 ); ?>"/>
			<input type="text" class="widefat" name="<?php echo esc_attr( $metaname ); ?>_display" id="<?php echo esc_attr( $metaname ); ?>_display" value="<?php echo esc_attr( $date ); ?>"/>
			<?php if ( 'publish' !== TAO_ScheduleUpdate_Options::get( 'tsu_nodate' ) ) : ?>
				<button type="button" class="button-link" id="tao-clear-date"><?php esc_html_e( 'Clear date', 'tao-scheduleupdate-td' ); ?></button>
			<?php endif; ?>
			<p>
				<strong><?php esc_html_e( 'Time', 'tao-scheduleupdate-td' ); ?></strong>
			</p>
			<label class="screen-reader-text" for="<?php echo esc_attr( $metaname ); ?>_time"><?php esc_html_e( 'Time', 'tao-scheduleupdate-td' ); ?></label>
			<select name="<?php echo esc_attr( $metaname ); ?>_time_hrs" id="<?php echo esc_attr( $metaname ); ?>_time">
				<?php for ( $i = 0; $i < 24; $i++ ) : ?>
				<option value="<?php echo esc_attr( sprintf( '%02d', $i ) ); ?>" <?php echo intval( $dateo->format( 'H' ) ) === $i ? 'selected' : ''; ?>><?php echo esc_html( sprintf( '%02d', $i ) ); ?></option>
				<?php endfor; ?>
			</select>:
			<select name="<?php echo esc_attr( $metaname ); ?>_time_mins">
				<?php for ( $i = 0; $i < 60; $i++ ) : ?>
				<option value="<?php echo esc_attr( sprintf( '%02d', $i ) ); ?>" <?php echo (int) $dateo->format( 'i' ) === $i ? 'selected' : ''; ?>><?php echo esc_html( sprintf( '%02d', $i ) ); ?></option>
				<?php endfor; ?>
			</select>
			<input type="hidden" name="tao_added_minutes" id="tao_used_gmt" value="<?php echo esc_attr( current_datetime()->format( 'P' ) ); ?>">
			<p>
				<?php
				// translators: %s is the site timezone.
				echo wp_kses( sprintf( __( 'Please enter <i>Time</i> as %s', 'tao-scheduleupdate-td' ), esc_html( wp_timezone_string() ) ), array( 'i' => array() ) );
				?>
			</p>
			<p>
				<div id="pastmsg" style="color:red; display:none;">
					<?php
					echo esc_html__( 'The releasedate is in the past.', 'tao-scheduleupdate-td' );
					if ( 'publish' !== TAO_ScheduleUpdate_Options::get( 'tsu_nodate' ) ) {
						echo esc_html__( 'This post will not be published.', 'tao-scheduleupdate-td' );
					} else {
						echo esc_html__( 'This post will be published 5 minutes from now.', 'tao-scheduleupdate-td' );
					}
					?>
				</div>
			</p>
		<?php
	}


	/**
	 * Reject invalid dates and times skipped by timezone changes.
	 *
	 * @param string $input Local date and time.
	 * @param int    $previous Existing timestamp.
	 * @return int|false
	 */
	private static function local_timestamp( $input, $previous ) {
		if ( ! preg_match( '/^[0-9]{2}[.][0-9]{2}[.][1-9][0-9]{3} [0-9]{2}:[0-9]{2}$/D', $input ) ) {
			return false;
		}
		$format = 'd.m.Y H:i';
		$date   = DateTimeImmutable::createFromFormat( '!' . $format, $input, wp_timezone() );
		if ( ! $date || $date->format( $format ) !== $input ) {
			return false;
		}
		// Preserve an existing occurrence during a repeated hour, otherwise choose the first.
		if ( $previous && $date->setTimestamp( $previous )->format( $format ) === $input ) {
			return $previous;
		}
		$prior = $date->setTimestamp( $date->getTimestamp() - DAY_IN_SECONDS );
		$shift = $prior->getOffset() - $date->getOffset();
		$first = $date->setTimestamp( $date->getTimestamp() - $shift );
		return $shift > 0 && $first->format( $format ) === $input ? $first->getTimestamp() : $date->getTimestamp();
	}

	/**
	 * Clear or restore the existing event when a scheduled copy moves through trash.
	 *
	 * @param string  $new_status the post's new status.
	 * @param string  $old_status the post's old status.
	 * @param WP_Post $post       the post changing status.
	 *
	 * @return void
	 */
	public static function prevent_status_change( $new_status, $old_status, $post ) {
		if ( self::$_tao_publish_status === $old_status && 'trash' === $new_status ) {
			wp_clear_scheduled_hook(
				'tao_publish_post',
				array(
					'ID' => $post->ID,
				)
			);
		} elseif ( 'trash' === $old_status && $new_status === self::$_tao_publish_status ) {
			$stamp = get_post_meta( $post->ID, self::$_tao_publish_status . '_pubdate', true );
			if ( is_numeric( $stamp ) && $stamp > 0 && self::allowed( $post ) ) {
				wp_schedule_single_event( (int) $stamp, 'tao_publish_post', array( 'ID' => $post->ID ) );
			}
		}
	}

	/**
	 * Copies an entire post and sets it's status to 'scheduled update'
	 *
	 * @param WP_Post $post the post to be copied.
	 *
	 * @return int|false ID of the newly created post
	 */
	public static function create_publishing_post( $post ) {

		if ( ! self::allowed( $post, true ) ) {
			return false;
		}
		$new_author = wp_get_current_user();

		$original = $post->ID;
		if ( $post->post_status === self::$_tao_publish_status ) {
			$original = get_post_meta( $post->ID, self::$_tao_publish_status . '_original', true );
		}

		// create the new post.
		$new_post = array(
			'menu_order'     => $post->menu_order,
			'comment_status' => $post->comment_status,
			'ping_status'    => $post->ping_status,
			'post_author'    => $new_author->ID,
			'post_content'   => $post->post_content,
			'post_excerpt'   => $post->post_excerpt,
			'post_mime_type' => $post->post_mime_type,
			'post_parent'    => $post->ID,
			'post_password'  => $post->post_password,
			'post_status'    => self::$_tao_publish_status,
			'post_title'     => $post->post_title,
			'post_type'      => $post->post_type,
		);

		// insert the new post.
		$new_post_id = wp_insert_post( wp_slash( $new_post ), true );
		if ( ! $new_post_id || is_wp_error( $new_post_id ) ) {
			return false;
		}

		$undo = array();
		if ( ! add_post_meta( $new_post_id, self::$_tao_publish_status . '_original', $original, true )
			|| ! self::sync( $post->ID, $new_post_id, $undo, true ) ) {
			wp_delete_post( $new_post_id, true );
			return false;
		}

		/**
		 * Fires when a post has been duplicated.
		 *
		 * @param int     $new_post_id ID of the newly created post.
		 * @param int     $original    ID of the original post.
		 */
		do_action( 'TAO_ScheduleUpdate\\create_publishing_post', $new_post_id, $original ); // phpcs:ignore WordPress.NamingConventions.ValidHookName -- Existing public hook.

		return $new_post_id;
	}

	/**
	 * Collect all values except workflow and editing state.
	 *
	 * @param int $id Post ID.
	 * @return array
	 */
	private static function metadata( $id ) {
		$skip   = array(
			'tao_sc_publish_original',
			'tao_sc_publish_pubdate',
			'_tao_sc_meta_keys',
			self::PUBLISH_LOCK,
			'_edit_lock',
			'_edit_last',
			'_wp_old_slug',
			'_wp_old_date',
			'_wp_desired_post_slug',
			'_wp_trash_meta_status',
			'_wp_trash_meta_time',
			'_wp_trash_meta_comments_status',
		);
		$fields = array();
		foreach ( (array) get_post_custom_keys( $id ) as $key ) {
			if ( ! in_array( strtolower( $key ), $skip, true ) ) {
				$fields[ $key ] = get_post_meta( $id, $key, false );
			}
		}
		return $fields;
	}

	/**
	 * Replace all values of one field.
	 *
	 * @param int    $id Post ID.
	 * @param string $key Field name.
	 * @param array  $values New values.
	 * @return bool
	 */
	private static function replace_field( $id, $key, $values ) {
		if ( metadata_exists( 'post', $id, $key ) && ! delete_post_meta( $id, wp_slash( $key ) ) ) {
			return false;
		}
		foreach ( $values as $value ) {
			if ( ! add_post_meta( $id, wp_slash( $key ), wp_slash( $value ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Read fields and selected taxonomies before writing.
	 *
	 * @param int   $id Post ID.
	 * @param array $taxonomies Taxonomy names.
	 * @return array|false
	 */
	private static function snapshot( $id, $taxonomies ) {
		$terms = array();
		foreach ( $taxonomies as $taxonomy ) {
			$ids = wp_get_object_terms(
				$id,
				$taxonomy,
				array(
					'orderby' => 'term_order',
					'fields'  => 'ids',
				)
			);
			if ( is_wp_error( $ids ) ) {
				return false;
			}
			$terms[ $taxonomy ] = array_map( 'intval', $ids );
		}
		return array(
			'terms'  => $terms,
			'fields' => self::metadata( $id ),
		);
	}

	/**
	 * Attempt to restore fields and terms after a failed write.
	 *
	 * @param int   $id Destination ID.
	 * @param array $undo Saved values.
	 * @return void
	 */
	private static function restore( $id, $undo ) {
		foreach ( $undo['fields'] as $key => $values ) {
			self::replace_field( $id, (string) $key, $values );
		}
		foreach ( $undo['terms'] as $taxonomy => $ids ) {
			wp_set_object_terms( $id, $ids, $taxonomy );
		}
	}

	/**
	 * Synchronize editable fields and taxonomy assignments.
	 *
	 * @param int $source_post_id Source ID.
	 * @param int $destination_post_id Destination ID.
	 * @return bool
	 */
	public static function copy_meta_and_terms( $source_post_id, $destination_post_id ) {
		$undo = array();
		return self::sync( $source_post_id, $destination_post_id, $undo );
	}

	/**
	 * Apply changes while tracking fields and terms for rollback.
	 *
	 * @param int   $from Source ID.
	 * @param int   $to Destination ID.
	 * @param array $undo Previous values, passed by reference.
	 * @param bool  $creating Record the deletion baseline for a new copy.
	 * @return bool
	 */
	private static function sync( $from, $to, &$undo, $creating = false ) {
		if ( (int) $from <= 0 || (int) $to <= 0 || (int) $from === (int) $to || ! get_post_type( $from )
			|| get_post_type( $from ) !== get_post_type( $to ) ) {
			return false;
		}
		$taxonomies = array();
		foreach ( get_object_taxonomies( get_post_type( $from ) ) as $taxonomy ) {
			/** Filter whether to synchronize this taxonomy from the source ID to the destination ID. */
			if ( apply_filters( 'TAO_ScheduleUpdate\\can_copy_taxonomy', true, $taxonomy, (int) $from, (int) $to ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName -- Upstream filter name.
				$taxonomies[] = $taxonomy;
			}
		}
		$source = self::snapshot( $from, $taxonomies );
		$dest   = self::snapshot( $to, $taxonomies );
		if ( ! $source || ! $dest ) {
			return false;
		}
		// Legacy copies have no baseline. Never infer deletions for them.
		if ( get_post_status( $to ) !== self::$_tao_publish_status ) {
			foreach ( (array) get_post_meta( $from, '_tao_sc_meta_keys', true ) as $key ) {
				if ( is_scalar( $key ) && isset( $dest['fields'][ $key ] ) ) {
					$source['fields'][ $key ] ??= array();
				}
			}
		}
		foreach ( array_keys( $source['fields'] ) as $key ) {
			/** Filter whether this key may be copied or deleted on the destination. */
			if ( ! apply_filters( 'TAO_ScheduleUpdate\\can_copy_metadata', true, (string) $key, (int) $from, (int) $to ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName -- Upstream filter name.
				unset( $source['fields'][ $key ] );
			}
		}
		// Only keys eligible at creation can later imply a deletion.
		if ( $creating && ! add_post_meta( $to, '_tao_sc_meta_keys', wp_slash( array_keys( $source['fields'] ) ), true ) ) {
			return false;
		}
		$undo = array(
			'terms'  => array(),
			'fields' => array(),
		);
		foreach ( $source['terms'] as $taxonomy => $ids ) {
			if ( $ids === $dest['terms'][ $taxonomy ] ) {
				continue;
			}
			$undo['terms'][ $taxonomy ] = $dest['terms'][ $taxonomy ];
			$result                     = wp_set_object_terms( $to, $ids, $taxonomy );
			if ( is_wp_error( $result ) || count( $result ) !== count( $ids ) ) {
				self::restore( $to, $undo );
				return false;
			}
		}
		foreach ( $source['fields'] as $key => $values ) {
			$previous = $dest['fields'][ $key ] ?? array();
			if ( $values === $previous ) {
				continue;
			}
			$undo['fields'][ $key ] = $previous;
			if ( ! self::replace_field( $to, (string) $key, $values ) ) {
				self::restore( $to, $undo );
				return false;
			}
		}
		return true;
	}

	/**
	 * Saves a post's publishing date.
	 *
	 * @param int     $post_id the post's id.
	 * @param WP_Post $post    the post being saved.
	 *
	 * @return void
	 */
	public static function save_meta( $post_id, $post ) {
		$nonce = isset( $_POST[ self::$_tao_publish_status . '_nonce' ] ) && is_string( $_POST[ self::$_tao_publish_status . '_nonce' ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::$_tao_publish_status . '_nonce' ] ) ) : '';
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| ! wp_verify_nonce( $nonce, 'tao_schedule_' . $post_id )
			|| ! self::allowed( $post ) ) {
			return;
		}
		$pub    = self::$_tao_publish_status . '_pubdate';
		$fields = array();
		foreach ( array( $pub, $pub . '_time_hrs', $pub . '_time_mins' ) as $key ) {
			if ( ! is_string( $_POST[ $key ] ?? null ) ) {
				return;
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reject modified input below to avoid converting invalid dates into blank dates.
			$value = wp_unslash( $_POST[ $key ] );
			if ( sanitize_text_field( $value ) !== $value ) {
				return;
			}
			$fields[] = $value;
		}
		list( $day, $hour, $minute ) = $fields;
		$old                         = (int) get_post_meta( $post_id, $pub, true );
		$stamp                       = '' === $day ? 0 : self::local_timestamp( "$day $hour:$minute", $old );
		if ( false === $stamp ) {
			wp_die( esc_html__( 'Invalid or nonexistent local time. The previous schedule was kept.', 'tao-scheduleupdate-td' ) );
		}
		if ( $stamp <= time() ) {
			$stamp = 'publish' === TAO_ScheduleUpdate_Options::get( 'tsu_nodate' ) ? time() + 300 : 0;
		}
		if ( ! self::set_schedule( $post_id, $stamp ) ) {
			wp_die( esc_html__( 'Could not save schedule.', 'tao-scheduleupdate-td' ) );
		}
	}

	/**
	 * Replace the single event and restore the old one if a write fails.
	 *
	 * @param int $post_id Copy ID.
	 * @param int $stamp UTC timestamp or zero to cancel.
	 * @return bool
	 */
	private static function set_schedule( $post_id, $stamp ) {
		$pub   = self::$_tao_publish_status . '_pubdate';
		$old   = (int) get_post_meta( $post_id, $pub, true );
		$args  = array( 'ID' => $post_id );
		$prior = wp_next_scheduled( 'tao_publish_post', $args );
		if ( $prior === $stamp && $old === $stamp ) {
			return true;
		}
		if ( false === wp_clear_scheduled_hook( 'tao_publish_post', $args ) ) {
			return false;
		}
		if ( ! $stamp ) {
			if ( ! $old || delete_post_meta( $post_id, $pub ) ) {
				return true;
			}
		} elseif ( wp_schedule_single_event( $stamp, 'tao_publish_post', $args ) ) {
			if ( $old === $stamp || update_post_meta( $post_id, $pub, $stamp ) ) {
				return true;
			}
			wp_unschedule_event( $stamp, 'tao_publish_post', $args );
		}
		if ( $prior ) {
			wp_schedule_single_event( $prior, 'tao_publish_post', $args );
		}
		return false;
	}

	/**
	 * Serialize copies targeting the same original across PHP workers.
	 *
	 * @param int $post_id Scheduled copy ID.
	 * @return int|false
	 */
	public static function publish_post( $post_id ) {
		$copy     = $post_id ? get_post( $post_id ) : null;
		$original = $copy ? self::original( $copy ) : null;
		if ( ! $original || self::$_tao_publish_status !== $copy->post_status ) {
			return false;
		}

		$id  = $original->ID;
		$now = time();
		foreach ( get_post_meta( $id, self::PUBLISH_LOCK, false ) as $claim ) {
			if ( ! is_string( $claim ) || ! preg_match( '/^([0-9]+):[a-f0-9-]+$/D', $claim, $matches )
				|| (int) $matches[1] > $now ) {
				return false;
			}
			// Remove only the expired claim we observed.
			delete_post_meta( $id, self::PUBLISH_LOCK, $claim );
		}

		$token = ( $now + HOUR_IN_SECONDS ) . ':' . wp_generate_uuid4();
		if ( ! add_post_meta( $id, self::PUBLISH_LOCK, $token, true ) ) {
			return false;
		}
		try {
			// The unique flag checks before inserting. Concurrent inserts can
			// both succeed, so proceed only with a single matching claim.
			wp_cache_delete( $id, 'post_meta' );
			if ( array( $token ) !== get_post_meta( $id, self::PUBLISH_LOCK, false ) ) {
				return false;
			}
			clean_post_cache( $copy );
			clean_post_cache( $original );
			$post = get_post( $post_id );
			$orig = $post ? self::original( $post ) : null;
			if ( ! $orig || $orig->ID !== $original->ID ) {
				return false;
			}
			$actor = get_current_user_id();
			if ( wp_doing_cron() ) {
				$due = get_post_meta( $post_id, self::$_tao_publish_status . '_pubdate', true );
				if ( ! is_numeric( $due ) || $due <= 0 || $due > time() ) {
					return false;
				}
				$actor  = (int) $post->post_author;
				$editor = (int) get_post_meta( $post_id, '_edit_last', true );
				if ( $editor && ! self::allowed( $post, false, $editor ) ) {
					return false;
				}
			}
			if ( ! $actor || ! self::allowed( $post, false, $actor ) ) {
				return false;
			}
			return self::apply_update( $post, $orig );
		} finally {
			delete_post_meta( $id, self::PUBLISH_LOCK, $token );
		}
	}

	/**
	 * Apply a validated copy and remove it only after successful publication.
	 *
	 * @param WP_Post $post Scheduled copy.
	 * @param WP_Post $orig Original post.
	 * @return int|false
	 */
	private static function apply_update( $post, $orig ) {
		$post_id = $post->ID;
		/**
		 * Fires before a scheduled post is being updated
		 *
		 * @param WP_Post $post the scheduled update post.
		 * @param WP_Post $orig the original post.
		 */
		do_action( 'TAO_ScheduleUpdate\\before_publish_post', $post, $orig ); // phpcs:ignore WordPress.NamingConventions.ValidHookName -- Existing public hook.

		$post = clone $post;

		$post->ID          = $orig->ID;
		$post->post_name   = $orig->post_name;
		$post->guid        = $orig->guid;
		$post->post_parent = $orig->post_parent;
		$post->post_status = $orig->post_status;
		$now               = current_datetime();
		$preserve_date     = 'on' === TAO_ScheduleUpdate_Options::get( 'tsu_preserve_date' );
		$post_date         = $preserve_date ? $orig->post_date : $now->format( 'Y-m-d H:i:s' );
		if ( 'on' === TAO_ScheduleUpdate_Options::get( 'tsu_preserve_author' ) ) {
			$post->post_author = $orig->post_author;
		}

		/**
		 * Filter the new posts' post date
		 *
		 * @param string  $post_date the date to be used, must be in the form of `Y-m-d H:i:s`.
		 * @param WP_Post $post      the scheduled update post.
		 * @param WP_Post $orig      the original post.
		 */
		$post_date = apply_filters( 'TAO_ScheduleUpdate\\publish_post_date', $post_date, $post, $orig ); // phpcs:ignore WordPress.NamingConventions.ValidHookName -- Existing public hook.

		if ( $preserve_date && $post_date === $orig->post_date ) {
			// Local time alone cannot identify the original instant during a DST overlap.
			$post->post_date     = $orig->post_date;
			$post->post_date_gmt = $orig->post_date_gmt;
		} else {
			if ( ! is_string( $post_date ) || str_contains( $post_date, chr( 0 ) ) ) {
				return false;
			}
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $post_date, wp_timezone() );
			if ( ! $date || $date->format( 'Y-m-d H:i:s' ) !== $post_date ) {
				return false;
			}
			$post->post_date = $post_date;
			// Preserve the actual instant even during the second occurrence of a local hour.
			$post->post_date_gmt = $post_date === $now->format( 'Y-m-d H:i:s' )
				? gmdate( 'Y-m-d H:i:s', $now->getTimestamp() )
				: get_gmt_from_date( $post_date );
		}

		$undo = array();
		if ( ! self::sync( $post_id, $orig->ID, $undo ) ) {
			return false;
		}
		$result = wp_update_post( $post, true );
		if ( is_wp_error( $result ) || $result !== $orig->ID ) {
			self::restore( $orig->ID, $undo );
			return false;
		}
		$deleted = wp_delete_post( $post_id, true );
		if ( ! $deleted || is_wp_error( $deleted ) || get_post( $post_id ) ) {
			return false;
		}
		wp_clear_scheduled_hook( 'tao_publish_post', array( 'ID' => $post_id ) );

		return $orig->ID;
	}

	/**
	 * Publish the copy using the existing named cron argument.
	 *
	 * @param int $ID Scheduled copy ID.
	 * @return void
	 */
	public static function cron_publish_post( $ID ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PHP 8 named cron argument.
		self::publish_post( $ID ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing cron argument.
	}


	/**
	 * Reformats a timestamp into human readable publishing date and time
	 *
	 * @see wp_date
	 *
	 * @param mixed $stamp unix timestamp to be formatted.
	 *
	 * @return string the formatted timestamp
	 */
	public static function get_pubdate( $stamp ) {
		return is_numeric( $stamp ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' \U\T\CO', (int) $stamp ) : '';
	}
}

add_filter( 'map_meta_cap', array( 'TAO_ScheduleUpdate', 'edit_caps' ), 10, 4 );

// Preserve status before WordPress fires publication hooks, without a second save.
add_filter(
	'wp_insert_post_data',
	static function ( $data, $postarr ) {
		if ( ! empty( $postarr['ID'] ) && 'trash' !== $data['post_status']
		&& 'tao_sc_publish' === get_post_status( $postarr['ID'] ) ) {
			$data['post_status'] = 'tao_sc_publish';
		}
		return $data;
	},
	10,
	2
);

add_filter(
	'wp_untrash_post_status',
	static function ( $status, $id, $previous ) {
		return 'tao_sc_publish' === $previous ? $previous : $status;
	},
	10,
	3
);

// Keep workflow keys out of the generic custom fields editor.
add_filter(
	'is_protected_meta',
	static function ( $is_protected, $key, $type ) {
		return $is_protected || ( 'post' === $type && in_array(
			strtolower( $key ),
			array(
				'tao_sc_publish_original',
				'tao_sc_publish_pubdate',
			),
			true
		) );
	},
	10,
	3
);

add_action( 'save_post', array( 'TAO_ScheduleUpdate', 'save_meta' ), 10, 2 );
add_action( 'tao_publish_post', array( 'TAO_ScheduleUpdate', 'cron_publish_post' ) );

add_action( 'wp_ajax_load_pubdate', array( 'TAO_ScheduleUpdate', 'load_pubdate' ) );
add_action( 'init', array( 'TAO_ScheduleUpdate', 'init' ), PHP_INT_MAX );
add_action( 'admin_action_workflow_copy_to_publish', array( 'TAO_ScheduleUpdate', 'admin_action_workflow_copy_to_publish' ) );
add_action( 'admin_action_workflow_publish_now', array( 'TAO_ScheduleUpdate', 'admin_action_workflow_publish_now' ) );
add_action( 'transition_post_status', array( 'TAO_ScheduleUpdate', 'prevent_status_change' ), 10, 3 );

add_filter( 'display_post_states', array( 'TAO_ScheduleUpdate', 'display_post_states' ), 10, 2 );
add_filter( 'page_row_actions', array( 'TAO_ScheduleUpdate', 'page_row_actions' ), 10, 2 );
add_filter( 'post_row_actions', array( 'TAO_ScheduleUpdate', 'page_row_actions' ), 10, 2 );
add_filter( 'manage_pages_columns', array( 'TAO_ScheduleUpdate', 'manage_pages_columns' ) );
add_filter( 'page_attributes_dropdown_pages_args', array( 'TAO_ScheduleUpdate', 'parent_dropdown_status' ) );
