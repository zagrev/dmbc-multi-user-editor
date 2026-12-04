<?php
/**
 * Gutenberg sync provider integration.
 *
 * @package DmbcMultiUserEditor
 */

declare(strict_types=1);

namespace Dmbc\MultiUserEditor;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class Plugin {
	private const OPTION_WEBSOCKET_URL = 'dmbc_editor_websocket_url';
	private const REST_NAMESPACE       = 'dmbc-editor/v1';
	private const TOKEN_TTL            = 300;

	public static function register(): void {
		$plugin = new self();

		\add_action( 'admin_menu', array( $plugin, 'add_settings_page' ) );
		\add_action( 'admin_init', array( $plugin, 'register_settings' ) );
		\add_action( 'rest_api_init', array( $plugin, 'register_rest_routes' ) );
		\add_action( 'enqueue_block_editor_assets', array( $plugin, 'enqueue_editor_assets' ) );
	}

	public static function activate(): void {
		global $wpdb;

		$experiments = \get_option( 'gutenberg-experiments', array() );
		if ( ! \is_array( $experiments ) ) {
			$experiments = array();
		}
		$experiments['gutenberg-real-time-collaboration'] = true;
		\update_option( 'gutenberg-experiments', $experiments );

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$log_table       = $wpdb->prefix . 'dmbc_doc_log';
		$snapshot_table  = $wpdb->prefix . 'dmbc_doc_snapshots';

		\dbDelta(
			"CREATE TABLE {$log_table} (
				post_id bigint(20) unsigned NOT NULL,
				seq bigint(20) unsigned NOT NULL,
				update_data longblob NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				UNIQUE KEY post_seq (post_id, seq),
				KEY created_at (created_at)
			) ENGINE=InnoDB {$charset_collate};"
		);

		\dbDelta(
			"CREATE TABLE {$snapshot_table} (
				post_id bigint(20) unsigned NOT NULL,
				seq bigint(20) unsigned NOT NULL,
				snapshot_data longblob NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (post_id)
			) ENGINE=InnoDB {$charset_collate};"
		);
	}

	public function add_settings_page(): void {
		\add_options_page(
			\__( 'DMBC Editor', 'dmbc-multi-user-editor' ),
			\__( 'DMBC Editor', 'dmbc-multi-user-editor' ),
			'manage_options',
			'dmbc-editor',
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings(): void {
		\register_setting(
			'dmbc_editor',
			self::OPTION_WEBSOCKET_URL,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_websocket_url' ),
				'default'           => '',
			)
		);

		\add_settings_section(
			'dmbc_editor_connection',
			\__( 'Collaboration server', 'dmbc-multi-user-editor' ),
			static function (): void {
				echo '<p>' . \esc_html__(
					'Configure the Hocuspocus WebSocket endpoint used by Gutenberg collaboration.',
					'dmbc-multi-user-editor'
				) . '</p>';
			},
			'dmbc-editor'
		);

		\add_settings_field(
			self::OPTION_WEBSOCKET_URL,
			\__( 'WebSocket URL', 'dmbc-multi-user-editor' ),
			array( $this, 'render_websocket_url_field' ),
			'dmbc-editor',
			'dmbc_editor_connection'
		);
	}

	public function sanitize_websocket_url( $value ): string {
		$value = \trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}

		$parts  = \wp_parse_url( $value );
		$scheme = \is_array( $parts ) && isset( $parts['scheme'] ) ? \strtolower( $parts['scheme'] ) : '';
		$host   = \is_array( $parts ) && isset( $parts['host'] ) ? \strtolower( $parts['host'] ) : '';

		$is_local_host = \in_array( $host, array( 'localhost', '127.0.0.1', '::1', '[::1]' ), true );
		if (
			! \is_array( $parts )
			|| '' === $host
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| ! \in_array( $scheme, array( 'ws', 'wss' ), true )
			|| ( 'ws' === $scheme && ! $is_local_host )
		) {
			\add_settings_error(
				self::OPTION_WEBSOCKET_URL,
				'invalid_websocket_url',
				\__( 'Use a valid wss:// URL. Plain ws:// is allowed only for a local development server.', 'dmbc-multi-user-editor' )
			);
			return (string) \get_option( self::OPTION_WEBSOCKET_URL, '' );
		}

		return \esc_url_raw( $value, array( 'ws', 'wss' ) );
	}

	public function render_websocket_url_field(): void {
		$value = (string) \get_option( self::OPTION_WEBSOCKET_URL, '' );
		printf(
			'<input class="regular-text" type="url" id="%1$s" name="%1$s" value="%2$s" placeholder="wss://collaboration.example.com">',
			\esc_attr( self::OPTION_WEBSOCKET_URL ),
			\esc_attr( $value )
		);
		echo '<p class="description">' . \esc_html__(
			'Use wss:// in production. ws://localhost is supported for local development.',
			'dmbc-multi-user-editor'
		) . '</p>';
	}

	public function render_settings_page(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo \esc_html__( 'DMBC Editor', 'dmbc-multi-user-editor' ); ?></h1>
			<form action="options.php" method="post">
				<?php
				\settings_fields( 'dmbc_editor' );
				\do_settings_sections( 'dmbc-editor' );
				\submit_button();
				?>
			</form>
		</div>
		<?php
	}

	public function register_rest_routes(): void {
		\register_rest_route(
			self::REST_NAMESPACE,
			'/auth',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => array( $this, 'authorize_sync_request' ),
				'callback'            => array( $this, 'issue_sync_token' ),
				'args'                => array(
					'objectType' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'objectId'   => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	public function authorize_sync_request( WP_REST_Request $request ) {
		if ( ! \is_user_logged_in() ) {
			return new WP_Error(
				'dmbc_editor_auth_required',
				\__( 'You must be logged in to collaborate on this post.', 'dmbc-multi-user-editor' ),
				array( 'status' => 401 )
			);
		}

		$object_type = (string) $request->get_param( 'objectType' );
		$object_id   = \absint( $request->get_param( 'objectId' ) );
		if ( ! \preg_match( '#^postType/([a-z0-9_-]+)$#', $object_type, $matches ) || $object_id < 1 ) {
			return new WP_Error(
				'dmbc_editor_invalid_document',
				\__( 'The requested collaboration document is invalid.', 'dmbc-multi-user-editor' ),
				array( 'status' => 400 )
			);
		}

		$post = \get_post( $object_id );
		if ( ! $post || $post->post_type !== $matches[1] ) {
			return new WP_Error(
				'dmbc_editor_document_not_found',
				\__( 'The requested collaboration document was not found.', 'dmbc-multi-user-editor' ),
				array( 'status' => 404 )
			);
		}

		if ( ! \current_user_can( 'edit_post', $object_id ) ) {
			return new WP_Error(
				'dmbc_editor_forbidden',
				\__( 'You are not allowed to edit this post.', 'dmbc-multi-user-editor' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	public function issue_sync_token( WP_REST_Request $request ) {
		$websocket_url = (string) \get_option( self::OPTION_WEBSOCKET_URL, '' );
		if ( '' === $websocket_url ) {
			return new WP_Error(
				'dmbc_editor_server_not_configured',
				\__( 'Set the collaboration server URL in Settings → DMBC Editor.', 'dmbc-multi-user-editor' ),
				array( 'status' => 503 )
			);
		}

		$secret = \defined( 'DMBC_EDITOR_JWT_SECRET' ) ? (string) \constant( 'DMBC_EDITOR_JWT_SECRET' ) : '';
		if ( \strlen( $secret ) < 32 ) {
			return new WP_Error(
				'dmbc_editor_secret_not_configured',
				\__( 'Configure a DMBC_EDITOR_JWT_SECRET of at least 32 characters in wp-config.php.', 'dmbc-multi-user-editor' ),
				array( 'status' => 503 )
			);
		}

		$now         = \time();
		$object_type = (string) $request->get_param( 'objectType' );
		$object_id   = \absint( $request->get_param( 'objectId' ) );
		$user_id     = \get_current_user_id();
		$expires_at  = $now + self::TOKEN_TTL;
		$claims      = array(
			'iss'        => \home_url( '/' ),
			'aud'        => 'dmbc-editor-server',
			'sub'        => (string) $user_id,
			'objectType' => $object_type,
			'objectId'   => $object_id,
			'room'       => (string) $object_id,
			'capability' => 'edit_post',
			'iat'        => $now,
			'exp'        => $expires_at,
		);
		$header_json  = \wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'HS256' ) );
		$claims_json  = \wp_json_encode( $claims );
		if ( false === $header_json || false === $claims_json ) {
			return new WP_Error(
				'dmbc_editor_token_encoding_failed',
				\__( 'Could not create the collaboration authorization token.', 'dmbc-multi-user-editor' ),
				array( 'status' => 500 )
			);
		}

		$header    = self::base64url_encode( $header_json );
		$payload   = self::base64url_encode( $claims_json );
		$signing   = $header . '.' . $payload;
		$signature = self::base64url_encode( \hash_hmac( 'sha256', $signing, $secret, true ) );

		return new WP_REST_Response(
			array(
				'token'     => $signing . '.' . $signature,
				'url'       => $websocket_url,
				'room'      => (string) $object_id,
				'expiresAt' => $expires_at,
			)
		);
	}

	public function enqueue_editor_assets(): void {
		$plugin_dir  = \dirname( __DIR__ );
		$plugin_file = $plugin_dir . '/dmbc-multi-user-editor.php';
		$script_path = $plugin_dir . '/assets/editor-bundle.min.js';
		if ( ! \is_readable( $script_path ) ) {
			return;
		}

		$version = (string) \filemtime( $script_path );
		\wp_enqueue_script(
			'dmbc-editor-sync',
			\plugin_dir_url( $plugin_file ) . 'assets/editor-bundle.min.js',
			array( 'wp-hooks', 'wp-api-fetch', 'wp-data' ),
			$version,
			true
		);
		\wp_localize_script(
			'dmbc-editor-sync',
			'dmbcEditorConfig',
			array(
				'authPath' => '/' . self::REST_NAMESPACE . '/auth',
			)
		);
	}

	private static function base64url_encode( string $value ): string {
		return \rtrim( \strtr( \base64_encode( $value ), '+/', '-_' ), '=' );
	}
}
