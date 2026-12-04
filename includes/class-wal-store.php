<?php
/**
 * Privileged, transactional storage for the collaboration server.
 *
 * @package DmbcMultiUserEditor
 */

declare(strict_types=1);

namespace Dmbc\MultiUserEditor;

use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class Wal_Store {
	private const MAX_UPDATE_BYTES   = 1048576;
	private const MAX_SNAPSHOT_BYTES = 16777216;
	private const PAGE_SIZE          = 100;
	private const MAX_SEQUENCE       = 9007199254740991;

	public static function register(): void {
		$store = new self();
		\add_action( 'rest_api_init', array( $store, 'register_rest_routes' ) );
		\add_action( 'deleted_post', array( $store, 'delete_document' ) );
	}

	public function register_rest_routes(): void {
		$post_args = array(
			'post_id' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_SEQUENCE ),
		);
		\register_rest_route(
			'dmbc-editor/v1',
			'/documents/(?P<post_id>[1-9][0-9]*)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => array( $this, 'authorize' ),
				'callback'            => array( $this, 'load' ),
				'args'                => $post_args + array(
					'after'   => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_SEQUENCE ),
					'through' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_SEQUENCE ),
				),
			)
		);
		foreach ( array( 'updates' => 'append', 'snapshot' => 'checkpoint' ) as $path => $method ) {
			$args = $post_args + array(
				'seq'  => array( 'type' => 'integer', 'required' => true, 'minimum' => 1, 'maximum' => self::MAX_SEQUENCE ),
				'data' => array( 'type' => 'string', 'required' => true ),
			);
			if ( 'append' === $method ) {
				$args['userId'] = array( 'type' => 'integer', 'required' => true, 'minimum' => 1 );
			}
			\register_rest_route(
				'dmbc-editor/v1',
				'/documents/(?P<post_id>[1-9][0-9]*)/' . $path,
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => array( $this, 'authorize' ),
					'callback'            => array( $this, $method ),
					'args'                => $args,
				)
			);
		}
	}

	public function authorize( WP_REST_Request $request ) {
		$post_id = (int) $request['post_id'];
		if ( ! \current_user_can( 'manage_options' ) || ! \current_user_can( 'edit_post', $post_id ) ) {
			return self::error( 'forbidden', \__( 'Collaboration storage requires a privileged service account with permission to edit this post.', 'dmbc-multi-user-editor' ), 403 );
		}
		if ( ! \get_post( $post_id ) ) {
			return self::error( 'not_found', \__( 'The collaboration post was not found.', 'dmbc-multi-user-editor' ), 404 );
		}
		return true;
	}

	public function load( WP_REST_Request $request ) {
		$post_id = (int) $request['post_id'];
		return $this->transaction(
			$post_id,
			function ( array $snapshot, int $head ) use ( $request, $post_id ) {
				global $wpdb;
				$initial = null === $request->get_param( 'after' );
				$after   = $initial ? (int) $snapshot['seq'] : (int) $request['after'];
				$through = null === $request->get_param( 'through' ) ? $head : (int) $request['through'];
				if ( $after > $through || $through > $head ) {
					return self::error( 'invalid_cursor', \__( 'The requested log cursor is outside the document history.', 'dmbc-multi-user-editor' ), 409 );
				}
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT seq, update_data, user_id, created_at FROM {$wpdb->prefix}dmbc_doc_log
						WHERE post_id = %d AND seq > %d AND seq <= %d ORDER BY seq ASC LIMIT %d",
						$post_id,
						$after,
						$through,
						self::PAGE_SIZE
					),
					ARRAY_A
				);
				self::check_database( 'reading updates' );
				$updates = array();
				foreach ( $rows as $row ) {
					$updates[] = array(
						'seq'       => (int) $row['seq'],
						'data'      => \base64_encode( $row['update_data'] ),
						'userId'    => (int) $row['user_id'],
						'createdAt' => $row['created_at'],
					);
				}
				$next = $updates ? $updates[ \count( $updates ) - 1 ]['seq'] : $after;
				return new WP_REST_Response(
					array(
						'headSeq'   => $through,
						'snapshot'  => $initial ? array( 'seq' => (int) $snapshot['seq'], 'data' => \base64_encode( $snapshot['snapshot_data'] ) ) : null,
						'updates'   => $updates,
						'nextAfter' => $next,
						'hasMore'   => $next < $through,
					)
				);
			}
		);
	}

	public function append( WP_REST_Request $request ) {
		$data = self::decode( $request['data'], self::MAX_UPDATE_BYTES );
		if ( \is_wp_error( $data ) ) {
			return $data;
		}
		$post_id = (int) $request['post_id'];
		$user_id = (int) $request['userId'];
		if ( ! \user_can( $user_id, 'edit_post', $post_id ) ) {
			return self::error( 'actor_forbidden', \__( 'The attributed editor may not edit this post.', 'dmbc-multi-user-editor' ), 403 );
		}
		return $this->transaction(
			$post_id,
			function ( array $snapshot, int $head ) use ( $request, $post_id, $user_id, $data ) {
				global $wpdb;
				$seq = (int) $request['seq'];
				if ( $seq <= $head ) {
					$existing = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT update_data, user_id FROM {$wpdb->prefix}dmbc_doc_log WHERE post_id = %d AND seq = %d",
							$post_id,
							$seq
						),
						ARRAY_A
					);
					self::check_database( 'checking an append retry' );
					if ( $existing && (int) $existing['user_id'] === $user_id && \hash_equals( $existing['update_data'], $data ) ) {
						return new WP_REST_Response( array( 'seq' => $seq ) );
					}
					return self::error( 'sequence_conflict', \__( 'This log position already contains a different update.', 'dmbc-multi-user-editor' ), 409 );
				}
				if ( $seq !== $head + 1 ) {
					return self::error( 'sequence_conflict', \__( 'Updates must use the next consecutive log position.', 'dmbc-multi-user-editor' ), 409 );
				}
				self::execute(
					$wpdb->prepare(
						"INSERT INTO {$wpdb->prefix}dmbc_doc_log (post_id, seq, update_data, user_id, created_at)
						VALUES (%d, %d, %s, %d, %s)",
						$post_id,
						$seq,
						$data,
						$user_id,
						\current_time( 'mysql', true )
					),
					'appending an update'
				);
				return new WP_REST_Response( array( 'seq' => $seq ), 201 );
			}
		);
	}

	public function checkpoint( WP_REST_Request $request ) {
		$data = self::decode( $request['data'], self::MAX_SNAPSHOT_BYTES );
		if ( \is_wp_error( $data ) ) {
			return $data;
		}
		return $this->transaction(
			(int) $request['post_id'],
			function ( array $snapshot, int $head ) use ( $request, $data ) {
				global $wpdb;
				$seq = (int) $request['seq'];
				if ( $seq > $head || $seq < (int) $snapshot['seq'] ) {
					return self::error( 'snapshot_conflict', \__( 'A snapshot must cover an existing, non-regressing log position.', 'dmbc-multi-user-editor' ), 409 );
				}
				if ( $seq === (int) $snapshot['seq'] && ! \hash_equals( $snapshot['snapshot_data'], $data ) ) {
					return self::error( 'snapshot_conflict', \__( 'This checkpoint position already contains a different snapshot.', 'dmbc-multi-user-editor' ), 409 );
				}
				self::execute(
					$wpdb->prepare(
						"UPDATE {$wpdb->prefix}dmbc_doc_snapshots SET seq = %d, snapshot_data = %s, updated_at = %s WHERE post_id = %d",
						$seq,
						$data,
						\current_time( 'mysql', true ),
						(int) $request['post_id']
					),
					'writing a checkpoint'
				);
				return new WP_REST_Response( array( 'seq' => $seq ) );
			}
		);
	}

	public function delete_document( int $post_id ): void {
		$result = $this->transaction(
			$post_id,
			static function () use ( $post_id ) {
				global $wpdb;
				foreach ( array( 'dmbc_doc_log', 'dmbc_doc_snapshots' ) as $suffix ) {
					self::execute(
						$wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$suffix} WHERE post_id = %d", $post_id ),
						'deleting collaboration history for a deleted post'
					);
					if ( \is_wp_error( $result ) ) {
						\error_log( '[DMBC Editor WAL] Failed to purge history for post ' . $post_id . ': ' . $result->get_error_message() );
					}
				}
				return true;
			}
		);
	}

	private function transaction( int $post_id, callable $operation ) {
		global $wpdb;
		try {
			$flush_mode = $wpdb->get_var( 'SELECT @@innodb_flush_log_at_trx_commit' );
			self::check_database( 'checking durable commit configuration' );
			if ( '1' !== (string) $flush_mode ) {
				return self::error( 'storage_unavailable', \__( 'Collaboration storage requires innodb_flush_log_at_trx_commit=1 for durable commits.', 'dmbc-multi-user-editor' ), 503 );
			}
			foreach ( array( 'dmbc_doc_log', 'dmbc_doc_snapshots' ) as $suffix ) {
				$engine = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
						$wpdb->prefix . $suffix
					)
				);
				self::check_database( 'checking transactional tables' );
				if ( 'innodb' !== \strtolower( (string) $engine ) ) {
					return self::error( 'storage_unavailable', \__( 'Collaboration log and snapshot tables must exist and use InnoDB. Reactivate the plugin to create missing tables.', 'dmbc-multi-user-editor' ), 503 );
				}
			}
			self::execute( 'START TRANSACTION', 'starting a transaction' );
			// The snapshot row also serializes all readers and writers for this post.
			self::execute(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->prefix}dmbc_doc_snapshots (post_id, seq, snapshot_data, updated_at) VALUES (%d, 0, '', %s)",
					$post_id,
					\current_time( 'mysql', true )
				),
				'initializing the document lock'
			);
			$snapshot = $wpdb->get_row(
				$wpdb->prepare( "SELECT seq, snapshot_data FROM {$wpdb->prefix}dmbc_doc_snapshots WHERE post_id = %d FOR UPDATE", $post_id ),
				ARRAY_A
			);
			self::check_database( 'locking the document' );
			if ( ! $snapshot ) {
				throw new RuntimeException( 'The document lock row is missing.' );
			}
			$head = $wpdb->get_var(
				$wpdb->prepare( "SELECT COALESCE(MAX(seq), 0) FROM {$wpdb->prefix}dmbc_doc_log WHERE post_id = %d", $post_id )
			);
			self::check_database( 'reading the log position' );
			$result = $operation( $snapshot, \max( (int) $head, (int) $snapshot['seq'] ) );
			self::execute( \is_wp_error( $result ) ? 'ROLLBACK' : 'COMMIT', 'finishing a transaction' );
			return $result;
		} catch ( RuntimeException $error ) {
			$wpdb->query( 'ROLLBACK' );
			\error_log( '[DMBC Editor WAL] ' . $error->getMessage() );
			return self::error( 'storage_unavailable', \__( 'Collaboration storage failed. The update has not been acknowledged; retry the same log position.', 'dmbc-multi-user-editor' ), 503 );
		}
	}

	private static function decode( string $encoded, int $limit ) {
		if ( \strlen( $encoded ) > 4 * (int) \ceil( $limit / 3 ) ) {
			return self::error( 'payload_too_large', \__( 'The collaboration payload exceeds the storage limit.', 'dmbc-multi-user-editor' ), 413 );
		}
		$decoded = \base64_decode( $encoded, true );
		if ( false === $decoded || '' === $decoded || \base64_encode( $decoded ) !== $encoded ) {
			return self::error( 'invalid_payload', \__( 'A nonempty, canonical base64 payload is required.', 'dmbc-multi-user-editor' ), 400 );
		}
		if ( \strlen( $decoded ) > $limit ) {
			return self::error( 'payload_too_large', \__( 'The collaboration payload exceeds the storage limit.', 'dmbc-multi-user-editor' ), 413 );
		}
		return $decoded;
	}

	private static function execute( string $sql, string $operation ): void {
		global $wpdb;
		if ( false === $wpdb->query( $sql ) ) {
			throw new RuntimeException( 'Database failure while ' . $operation . '.' );
		}
	}

	private static function check_database( string $operation ): void {
		global $wpdb;
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Database failure while ' . $operation . '.' );
		}
	}

	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( 'dmbc_editor_wal_' . $code, $message, array( 'status' => $status ) );
	}
}
