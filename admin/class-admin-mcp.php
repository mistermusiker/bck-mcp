<?php
/**
 * Admin page "MCP Server": main switch, address, named access tokens with optional expiry, the
 * last calls, how to set an access token up, and the tools.
 *
 * A new access token is shown once, in the answer to the form that created it. The site keeps
 * only its hash; the token is never stored, not even for a moment.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MCP Server page.
 */
class Admin_Mcp {

	const SLUG  = 'bck-mcp-mcp-server';
	const NONCE = 'bck_mcp_mcp_action';

	/**
	 * Page hook.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Notice after an action.
	 *
	 * @var string
	 */
	private static $message = '';

	/**
	 * Error after an action.
	 *
	 * @var string
	 */
	private static $error = '';

	/**
	 * Access token created in this request: token, name.
	 *
	 * @var array|null
	 */
	private static $new = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Submenu; form actions run before the page is drawn.
	 */
	public static function menu() {
		self::$hook = (string) add_submenu_page( Admin_Backup::SLUG, __( 'bck-mcp MCP Server', 'bck-mcp' ), __( 'MCP Server', 'bck-mcp' ), Admin::CAP, self::SLUG, array( __CLASS__, 'render' ) );
		if ( '' !== self::$hook ) {
			add_action( 'load-' . self::$hook, array( __CLASS__, 'handle' ) );
		}
	}

	/**
	 * Address of the page.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Scripts and styles.
	 *
	 * @param string $hook Page hook.
	 */
	public static function assets( $hook ) {
		if ( '' === self::$hook || self::$hook !== $hook ) {
			return;
		}
		wp_enqueue_style( 'bck-admin', BCK_MCP_URL . 'assets/admin.css', array( 'dashicons' ), VERSION );
		wp_enqueue_script( 'bck-modal', BCK_MCP_URL . 'assets/modal.js', array( 'wp-i18n' ), VERSION, true );
		wp_enqueue_script( 'bck-mcp', BCK_MCP_URL . 'assets/mcp.js', array( 'bck-modal', 'wp-i18n' ), VERSION, true );
		foreach ( array( 'bck-modal', 'bck-mcp' ) as $handle ) {
			wp_set_script_translations( $handle, 'bck-mcp', BCK_MCP_DIR . 'languages' );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Actions                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Create, delete, switch.
	 */
	public static function handle() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'post' !== $method || ! isset( $_POST['bck_mcp_mcp_action'] ) ) {
			return;
		}
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'Permission denied.', 'bck-mcp' ), '', array( 'response' => 403 ) );
		}
		$action = sanitize_key( wp_unslash( $_POST['bck_mcp_mcp_action'] ) );
		switch ( $action ) {
			case 'create':
				$name = isset( $_POST['token_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['token_name'] ) ) ) : '';
				$name = '' !== $name ? mb_substr( $name, 0, 60 ) : sprintf(
					/* translators: %s: date and time the access token was created */
					__( 'Access token from %s', 'bck-mcp' ),
					wp_date( _x( 'Y-m-d H:i', 'date and time format', 'bck-mcp' ) )
				);
				$date = isset( $_POST['token_expires'] ) ? sanitize_text_field( wp_unslash( $_POST['token_expires'] ) ) : '';
				$exp  = self::parse_date( $date );
				if ( '' !== $date && ! $exp ) {
					self::$error = __( 'The expiry date is not valid. No access token was created.', 'bck-mcp' );
					break;
				}
				if ( $exp && $exp < time() ) {
					self::$error = __( 'The expiry date is in the past. No access token was created.', 'bck-mcp' );
					break;
				}
				self::$new = array(
					'token' => Mcp::create_token( $name, $exp ),
					'name'  => $name,
				);
				break;
			case 'delete':
				$hash   = isset( $_POST['token_hash'] ) ? sanitize_key( wp_unslash( $_POST['token_hash'] ) ) : '';
				$tokens = Mcp::tokens();
				$name   = isset( $tokens[ $hash ]['name'] ) ? (string) $tokens[ $hash ]['name'] : '';
				if ( Mcp::delete_token( $hash ) ) {
					self::$message = sprintf(
						/* translators: %s: name of the access token */
						__( 'Access token “%s” deleted. Programs that use it get no answer from now on.', 'bck-mcp' ),
						$name
					);
				} else {
					self::$error = __( 'This access token no longer exists.', 'bck-mcp' );
				}
				break;
			case 'toggle':
				$on = isset( $_POST['enabled'] ) && '1' === sanitize_key( wp_unslash( $_POST['enabled'] ) );
				Mcp::set_enabled( $on );
				self::$message = $on ? __( 'The MCP server is on.', 'bck-mcp' ) : __( 'The MCP server is off. It refuses every request until you turn it on again. The access tokens are kept.', 'bck-mcp' );
				break;
		}
	}

	/**
	 * "YYYY-MM-DD" in the site time zone to the end of that day; 0 if empty or invalid.
	 *
	 * @param string $date Date.
	 * @return int
	 */
	private static function parse_date( $date ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) {
			return 0;
		}
		$dt = \DateTime::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $date ) {
			return 0;
		}
		$dt->setTime( 23, 59, 59 );
		return $dt->getTimestamp();
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Date and time.
	 *
	 * @param int $t Timestamp.
	 * @return string
	 */
	private static function when( $t ) {
		return $t ? wp_date( _x( 'Y-m-d H:i', 'date and time format', 'bck-mcp' ), (int) $t ) : '';
	}

	/**
	 * Single quotes for the shell.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function sh( $s ) {
		return "'" . str_replace( "'", "'\\''", (string) $s ) . "'";
	}

	/**
	 * Copy button for the text of an element.
	 *
	 * @param string $target Element id.
	 * @param string $label  Label, '' for "Copy".
	 * @param string $class  Extra class.
	 * @return string HTML.
	 */
	private static function copy_button( $target, $label = '', $class = '' ) {
		$label = '' !== $label ? $label : __( 'Copy', 'bck-mcp' );
		return '<button type="button" class="button ' . esc_attr( $class ) . '" data-copy="#' . esc_attr( $target ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Hidden fields of every form.
	 *
	 * @param string $action Action.
	 */
	private static function form_fields( $action ) {
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="bck_mcp_mcp_action" value="' . esc_attr( $action ) . '">';
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( Admin::CAP ) ) {
			return;
		}
		$on     = Mcp::enabled();
		$tokens = Mcp::tokens();
		uasort(
			$tokens,
			function ( $a, $b ) {
				return (int) $b['created'] - (int) $a['created'];
			}
		);
		$valid = 0;
		foreach ( $tokens as $t ) {
			$valid += Mcp::expired( $t ) ? 0 : 1;
		}
		$expired_count = count( $tokens ) - $valid;
		$log           = array_reverse( Mcp::log() );
		$catalog       = Mcp::catalog();
		$last          = $log ? (int) $log[0]['time'] : 0;
		$last_by       = $log && ! empty( $log[0]['tool'] ) ? (string) $log[0]['tool'] . ( ! empty( $log[0]['access'] ) ? ', ' . (string) $log[0]['access'] : '' ) : '';
		$endpoint      = Mcp::url();
		$server        = Mcp::server_name();
		$site          = Google::site_label();
		$stats         = array(
			array(
				'state' => $on ? 'ok' : 'bad',
				'icon'  => $on ? 'yes' : 'no',
				'label' => __( 'Server', 'bck-mcp' ),
				'value' => $on ? __( 'Switched on', 'bck-mcp' ) : __( 'Switched off', 'bck-mcp' ),
				'text'  => $on ? __( 'Answers requests', 'bck-mcp' ) : __( 'Refuses every request', 'bck-mcp' ),
			),
			array(
				'icon'  => 'admin-network',
				'label' => __( 'Access tokens', 'bck-mcp' ),
				/* translators: %s: number of valid access tokens */
				'value' => sprintf( _n( '%s valid', '%s valid', $valid, 'bck-mcp' ), number_format_i18n( $valid ) ),
				/* translators: %s: number of expired access tokens */
				'text'  => $expired_count > 0 ? sprintf( _n( '%s more expired', '%s more expired', $expired_count, 'bck-mcp' ), number_format_i18n( $expired_count ) ) : '',
			),
			array(
				'icon'  => 'admin-tools',
				'label' => __( 'Tools', 'bck-mcp' ),
				'value' => __( 'Read-only', 'bck-mcp' ),
				/* translators: %s: number of tools */
				'text'  => sprintf( _n( '%s tool', '%s tools', count( $catalog ), 'bck-mcp' ), number_format_i18n( count( $catalog ) ) ),
			),
			array(
				'icon'  => 'clock',
				'label' => __( 'Last request', 'bck-mcp' ),
				'value' => $last ? wp_date( _x( 'm/d', 'short date format', 'bck-mcp' ), $last ) . ' ' . wp_date( 'H:i', $last ) : __( 'Never', 'bck-mcp' ),
				'text'  => $last_by,
			),
		);
		?>
		<div class="wrap bck-wrap">
			<?php
			echo Ui::title( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				__( 'MCP Server', 'bck-mcp' ),
				sprintf(
					/* translators: %s: site name */
					__( 'Claude asks for the state of the backups of %s here. The server only reads: it cannot start, change or delete anything.', 'bck-mcp' ),
					$site
				)
			);
			?>
			<?php echo Admin::notices(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts. ?>

			<?php if ( '' !== self::$message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( self::$message ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== self::$error ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( self::$error ); ?></p></div>
			<?php endif; ?>

			<?php
			if ( self::$new ) {
				self::new_token_block( self::$new, $endpoint, $server );
			}
			echo Ui::stats( $stats ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

			echo Ui::open( '', __( 'Server', 'bck-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
			<form method="post" class="bck-toggle-form">
				<?php self::form_fields( 'toggle' ); ?>
				<input type="hidden" name="enabled" value="<?php echo $on ? '0' : '1'; ?>">
				<label class="bck-toggle">
					<input type="checkbox" id="bck-mcp-toggle" <?php checked( $on ); ?>>
					<span class="bck-toggle-slider" aria-hidden="true"></span>
					<span class="bck-toggle-label"><?php esc_html_e( 'MCP server switched on', 'bck-mcp' ); ?></span>
				</label>
			</form>
			<p class="bck-toggle-desc"><?php esc_html_e( 'Main switch. When it is off, the server refuses every request, even with a valid access token. The access tokens are kept.', 'bck-mcp' ); ?></p>
			<div class="bck-endpoint">
				<strong><?php esc_html_e( 'Server address', 'bck-mcp' ); ?></strong>
				<div class="bck-copyline">
					<code id="bck-mcp-endpoint"><?php echo esc_html( $endpoint ); ?></code>
					<?php echo self::copy_button( 'bck-mcp-endpoint', '', 'button-small' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
			</div>
			<?php
			echo Ui::close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

			echo Ui::open( '', __( 'Access tokens', 'bck-mcp' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				. Ui::lead( __( 'Every program gets its own access token, for example Claude Code on the Mac or the connector in claude.ai. If you delete an access token, only that program loses access. All access tokens may do the same: read only. An access token is shown only once after it is created; the server keeps only a checksum.', 'bck-mcp' ) );
			?>
			<form method="post" class="bck-mcp-token-form bck-form">
				<?php self::form_fields( 'create' ); ?>
				<div class="bck-form-row">
					<label for="bck-token-name"><?php esc_html_e( 'Name', 'bck-mcp' ); ?></label>
					<input type="text" name="token_name" id="bck-token-name" maxlength="60" placeholder="<?php esc_attr_e( 'e.g. Claude Code Mac', 'bck-mcp' ); ?>">
					<label for="bck-token-expires"><?php esc_html_e( 'Expires on', 'bck-mcp' ); ?></label>
					<input type="date" name="token_expires" id="bck-token-expires" min="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>">
					<span class="bck-hint"><?php esc_html_e( 'optional, empty = never expires', 'bck-mcp' ); ?></span>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Create access token', 'bck-mcp' ); ?></button>
				</div>
			</form>

			<?php if ( $tokens ) : ?>
				<div class="bck-table-wrap">
					<table class="bck-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Name', 'bck-mcp' ); ?></th>
								<th><?php esc_html_e( 'Token', 'bck-mcp' ); ?></th>
								<th><?php echo esc_html_x( 'Created', 'access token column', 'bck-mcp' ); ?></th>
								<th><?php esc_html_e( 'Expires', 'bck-mcp' ); ?></th>
								<th><?php esc_html_e( 'Last used', 'bck-mcp' ); ?></th>
								<th><span class="screen-reader-text"><?php esc_html_e( 'Action', 'bck-mcp' ); ?></span></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $tokens as $hash => $t ) : ?>
								<?php $expired = Mcp::expired( $t ); ?>
								<tr>
									<td><strong><?php echo esc_html( $t['name'] ); ?></strong></td>
									<td><code><?php echo esc_html( $t['prefix'] ); ?>…</code></td>
									<td class="bck-nowrap"><?php echo esc_html( self::when( (int) $t['created'] ) ); ?></td>
									<td class="bck-nowrap">
										<?php if ( ! empty( $t['expires'] ) ) : ?>
											<?php echo esc_html( wp_date( _x( 'Y-m-d', 'date format', 'bck-mcp' ), (int) $t['expires'] ) ); ?>
											<?php if ( $expired ) : ?>
												<?php echo Ui::chip( 'bad', __( 'expired', 'bck-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											<?php endif; ?>
										<?php else : ?>
											<?php echo Ui::chip( 'info', __( 'never', 'bck-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										<?php endif; ?>
									</td>
									<td class="bck-nowrap">
										<?php if ( ! empty( $t['last_used'] ) ) : ?>
											<?php echo esc_html( self::when( (int) $t['last_used'] ) ); ?>
										<?php else : ?>
											<?php echo Ui::chip( 'info', __( 'not yet', 'bck-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										<?php endif; ?>
									</td>
									<td class="bck-row-actions">
										<form method="post" class="bck-mcp-delete" data-name="<?php echo esc_attr( $t['name'] ); ?>">
											<?php self::form_fields( 'delete' ); ?>
											<input type="hidden" name="token_hash" value="<?php echo esc_attr( $hash ); ?>">
											<button type="submit" class="button button-small button-danger"><?php esc_html_e( 'Delete', 'bck-mcp' ); ?></button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p class="bck-hint"><?php esc_html_e( '“Last used” is updated at most every five minutes. Every single request is listed below under “Recent requests”.', 'bck-mcp' ); ?></p>
			<?php else : ?>
				<div class="bck-info"><span class="dashicons dashicons-info" aria-hidden="true"></span><p><?php esc_html_e( 'No access token yet. Create one above to let Claude ask for the state of the backups.', 'bck-mcp' ); ?></p></div>
			<?php endif; ?>
			<?php
			echo Ui::close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

			echo Ui::open( '', __( 'Recent requests', 'bck-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
			<?php if ( $log ) : ?>
				<div class="bck-table-wrap">
					<table class="bck-table bck-mcp-log">
						<thead>
							<tr><th><?php echo esc_html_x( 'Time', 'log column', 'bck-mcp' ); ?></th><th><?php esc_html_e( 'Token', 'bck-mcp' ); ?></th><th><?php esc_html_e( 'Tool', 'bck-mcp' ); ?></th><th><?php esc_html_e( 'Result', 'bck-mcp' ); ?></th></tr>
						</thead>
						<tbody>
							<?php foreach ( array_slice( $log, 0, 20 ) as $e ) : ?>
								<?php $tool = (string) $e['tool']; ?>
								<tr>
									<td class="bck-nowrap"><?php echo esc_html( self::when( (int) $e['time'] ) ); ?></td>
									<td><?php echo esc_html( '' !== (string) $e['access'] ? $e['access'] : '-' ); ?></td>
									<td><?php echo '' !== $tool ? '<code>' . esc_html( $tool ) . '</code>' : '-'; ?></td>
									<td>
										<?php if ( $e['ok'] ) : ?>
											<?php echo Ui::chip( 'ok', __( 'OK', 'bck-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										<?php else : ?>
											<?php echo Ui::chip( 'bad', ! empty( $e['refused'] ) ? __( 'refused', 'bck-mcp' ) : __( 'Error', 'bck-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											<span class="bck-hint"><?php echo esc_html( (string) $e['text'] ); ?></span>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p class="bck-hint">
					<?php
					printf(
						/* translators: 1: number of requests shown, 2: number of requests kept at most */
						esc_html__( 'The newest %1$s of at most %2$s stored requests. Requests without a valid access token are not logged.', 'bck-mcp' ),
						esc_html( number_format_i18n( 20 ) ),
						esc_html( number_format_i18n( Mcp::LOG_MAX ) )
					);
					?>
				</p>
			<?php else : ?>
				<p class="bck-empty"><?php esc_html_e( 'No requests yet.', 'bck-mcp' ); ?></p>
			<?php endif; ?>
			<?php
			echo Ui::close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

			if ( ! self::$new ) {
				echo Ui::open( '', __( 'Set up', 'bck-mcp' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					. Ui::lead( __( 'After you create an access token, the ready-made settings with the new token appear here, to copy:', 'bck-mcp' ) );
				$ways = array(
					array( 'Claude Code', __( 'A ready-made command. Copy it and give it to Claude in the chat; Claude sets up the access token with it by itself.', 'bck-mcp' ) ),
					array( __( 'claude.ai (connector)', 'bck-mcp' ), __( 'Address and request header for a custom connector, step by step.', 'bck-mcp' ) ),
					array( 'Cursor', __( 'A button that adds the server to Cursor with one click.', 'bck-mcp' ) ),
					array( __( 'Other programs', 'bck-mcp' ), __( 'The settings as JSON, for example for a .mcp.json file.', 'bck-mcp' ) ),
				);
				foreach ( $ways as $w ) {
					echo '<div class="bck-setup"><h3>' . esc_html( $w[0] ) . '</h3><p>' . esc_html( $w[1] ) . '</p></div>';
				}
				echo Ui::close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}

			echo Ui::open( '', __( 'Tools', 'bck-mcp' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				. Ui::lead( __( 'With an access token, these tools are available. They hand out dates, sizes, checksums and error messages.', 'bck-mcp' ) );
			?>
			<div class="bck-tools">
				<?php foreach ( $catalog as $name => $tool_info ) : ?>
					<div class="bck-tool">
						<h4><?php echo esc_html( $tool_info[0] ); ?></h4>
						<p><?php echo esc_html( $tool_info[1] ); ?></p>
						<p class="bck-tool-meta">
							<code><?php echo esc_html( $name ); ?></code>
							<span class="bck-tag bck-chip-ok"><?php esc_html_e( 'read-only', 'bck-mcp' ); ?></span>
							<?php if ( $tool_info[2] ) : ?>
								<span class="bck-tag bck-chip-info"><?php esc_html_e( 'asks Google', 'bck-mcp' ); ?></span>
							<?php endif; ?>
						</p>
					</div>
				<?php endforeach; ?>
			</div>
			<div class="bck-info">
				<span class="dashicons dashicons-lock" aria-hidden="true"></span>
				<div>
					<strong><?php esc_html_e( 'Never handed out', 'bck-mcp' ); ?></strong>
					<p><?php esc_html_e( 'Content and file names from the backups, the key line, the access to Google and the settings. No tool can start, change or delete a backup.', 'bck-mcp' ); ?></p>
				</div>
			</div>
			<div class="bck-info">
				<span class="dashicons dashicons-format-chat" aria-hidden="true"></span>
				<div>
					<strong><?php esc_html_e( 'Example questions for Claude', 'bck-mcp' ); ?></strong>
					<p><?php esc_html_e( '“Did the backup run last night?”', 'bck-mcp' ); ?><br><?php esc_html_e( '“Are all backups of the last 14 days complete in Google Drive?”', 'bck-mcp' ); ?><br><?php esc_html_e( '“Show me the last five runs with duration and size.”', 'bck-mcp' ); ?></p>
				</div>
			</div>
			<?php echo Ui::close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

			<details class="bck-tech">
				<summary><?php esc_html_e( 'Technical details', 'bck-mcp' ); ?></summary>
				<table class="bck-fields">
					<tr>
						<th><?php esc_html_e( 'Protocol', 'bck-mcp' ); ?></th>
						<td>
							<?php
							printf(
								/* translators: %s: list of supported MCP protocol versions */
								esc_html__( 'MCP over HTTP, JSON-RPC 2.0, POST only. Versions %s.', 'bck-mcp' ),
								esc_html( implode( ', ', array_merge( Mcp::MODERN_VERSIONS, Mcp::LEGACY_VERSIONS ) ) )
							);
							?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Authentication', 'bck-mcp' ); ?></th>
						<td>
							<?php
							printf(
								/* translators: %s: the header line, e.g. "Authorization: Bearer bck_mcp_…" */
								esc_html__( 'Header %s', 'bck-mcp' ),
								'<code>Authorization: Bearer bck_mcp_…</code>'
							);
							?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Limit', 'bck-mcp' ); ?></th>
						<td>
							<?php
							printf(
								/* translators: %s: number of requests */
								esc_html( _n( '%s request per minute and access token', '%s requests per minute and access token', Mcp::RATE_PER_MINUTE, 'bck-mcp' ) ),
								esc_html( number_format_i18n( Mcp::RATE_PER_MINUTE ) )
							);
							?>
						</td>
					</tr>
					<tr><th><?php esc_html_e( 'Name in programs', 'bck-mcp' ); ?></th><td><code><?php echo esc_html( $server ); ?></code></td></tr>
				</table>
			</details>
		</div>
		<?php
	}

	/**
	 * Block with the new access token and the ready-made settings, shown once.
	 *
	 * @param array  $new      token, name.
	 * @param string $endpoint Address.
	 * @param string $server   Server name.
	 */
	private static function new_token_block( $new, $endpoint, $server ) {
		$token   = $new['token'];
		$bearer  = 'Bearer ' . $token;
		$command = 'claude mcp add --transport http --scope user ' . self::sh( $server ) . ' ' . self::sh( $endpoint ) . ' --header "Authorization: ' . $bearer . '"';
		$json    = (string) wp_json_encode(
			array(
				'mcpServers' => array(
					$server => array(
						'type'    => 'http',
						'url'     => $endpoint,
						'headers' => array( 'Authorization' => $bearer ),
					),
				),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);
		$cursor  = 'cursor://anysphere.cursor-deeplink/mcp/install?name=' . rawurlencode( $server ) . '&config=' . rawurlencode(
			base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Format of the Cursor link.
				(string) wp_json_encode(
					array(
						'url'     => $endpoint,
						'headers' => array( 'Authorization' => $bearer ),
					),
					JSON_UNESCAPED_SLASHES
				)
			)
		);
		?>
		<div class="bck-secret">
			<h2>
				<?php
				/* translators: %s: name of the access token */
				echo esc_html( sprintf( __( 'New access token “%s”', 'bck-mcp' ), $new['name'] ) );
				?>
			</h2>
			<p class="bck-secret-warn"><?php esc_html_e( 'Copy the access token now. It is shown only this once. After you reload the page, it is no longer visible here.', 'bck-mcp' ); ?></p>
			<div class="bck-token" id="bck-mcp-token"><?php echo esc_html( $token ); ?></div>
			<p><?php echo self::copy_button( 'bck-mcp-token', __( 'Copy access token', 'bck-mcp' ), 'button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>

			<h3 class="bck-secret-sub"><?php esc_html_e( 'Set up', 'bck-mcp' ); ?></h3>

			<div class="bck-setup">
				<h3>Claude Code</h3>
				<p><?php esc_html_e( 'Copy the command and give it to Claude in the chat. Claude sets up the access token with it by itself, for all projects on this computer.', 'bck-mcp' ); ?></p>
				<pre class="bck-code"><code id="bck-mcp-cmd"><?php echo esc_html( $command ); ?></code></pre>
				<p><?php echo self::copy_button( 'bck-mcp-cmd', __( 'Copy command', 'bck-mcp' ), 'button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
			</div>

			<div class="bck-setup">
				<h3><?php esc_html_e( 'claude.ai (connector)', 'bck-mcp' ); ?></h3>
				<ol class="bck-steps">
					<li><?php esc_html_e( 'In claude.ai, go to Customize › Connectors and click “Add custom connector”.', 'bck-mcp' ); ?></li>
					<li>
						<?php
						printf(
							/* translators: %s: server name */
							esc_html__( 'Name: %s, URL:', 'bck-mcp' ),
							'<code>' . esc_html( $server ) . '</code>'
						);
						?>
						<span class="bck-copyline"><code id="bck-mcp-url2"><?php echo esc_html( $endpoint ); ?></code><?php echo self::copy_button( 'bck-mcp-url2', '', 'button-small' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span></li>
					<li><?php esc_html_e( 'For authentication, choose “No authentication”.', 'bck-mcp' ); ?></li>
					<li>
						<?php
						printf(
							/* translators: %s: the header name "Authorization" */
							esc_html__( 'Under “Request headers”, enter %s as the name and this as the value:', 'bck-mcp' ),
							'<code>Authorization</code>'
						);
						?>
						<span class="bck-copyline"><code id="bck-mcp-bearer"><?php echo esc_html( $bearer ); ?></code><?php echo self::copy_button( 'bck-mcp-bearer', '', 'button-small' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span></li>
				</ol>
				<p class="bck-hint"><?php esc_html_e( 'Anthropic still lists request headers as beta.', 'bck-mcp' ); ?></p>
			</div>

			<div class="bck-setup">
				<h3>Cursor</h3>
				<p><?php esc_html_e( 'Adds the server to Cursor with one click.', 'bck-mcp' ); ?></p>
				<p class="bck-actions">
					<button type="button" class="button button-primary" data-cursor="<?php echo esc_attr( $cursor ); ?>"><?php esc_html_e( 'Set up in Cursor', 'bck-mcp' ); ?></button>
					<span class="bck-hidden" id="bck-mcp-cursor"><?php echo esc_html( $cursor ); ?></span>
					<?php echo self::copy_button( 'bck-mcp-cursor', __( 'Copy link', 'bck-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</p>
			</div>

			<div class="bck-setup">
				<h3><?php esc_html_e( 'Other programs', 'bck-mcp' ); ?></h3>
				<p><?php esc_html_e( 'The settings as JSON, for example for a .mcp.json file:', 'bck-mcp' ); ?></p>
				<pre class="bck-code"><code id="bck-mcp-json"><?php echo esc_html( $json ); ?></code></pre>
				<p><?php echo self::copy_button( 'bck-mcp-json', __( 'Copy JSON', 'bck-mcp' ), 'button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
			</div>
		</div>
		<?php
	}
}
