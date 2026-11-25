<?php
/**
 * Emergency: the rescue page and the emergency sheet.
 *
 * The rescue page (rescue/bck-mcp-rescue.html, German copy rescue/bck-mcp-rettung.html) opens
 * the backups on the user's own computer, without internet and without any website. It is one
 * HTML file with libsodium inside; tools/build-rescue.js builds it and it writes the same TAR as
 * the download here (class-download.php). The site only hands the file out as a download;
 * rescue/.htaccess keeps it from being opened on the site itself.
 *
 * The emergency sheet is a printable page that says where the three things for an emergency
 * are: the Google account with the backups, the key line and the rescue page. On the hub there
 * is one sheet for every linked site.
 *
 * @package BCK_MCP
 */

namespace BCK_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rescue page download, emergency sheet and the section on the page Backups.
 */
class Admin_Rescue {

	const FILES    = array(
		'en' => 'bck-mcp-rescue.html',
		'de' => 'bck-mcp-rettung.html',
	);
	const RELEASES = 'github.com/mistermusiker/bck-mcp/releases';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_bck_mcp_rescue_page', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_bck_mcp_emergency_sheet', array( __CLASS__, 'sheet' ) );
	}

	/**
	 * Language of the rescue page for the current user: German for a German WordPress.
	 *
	 * @return string de | en.
	 */
	public static function lang() {
		return 0 === strpos( determine_locale(), 'de' ) ? 'de' : 'en';
	}

	/**
	 * Address that downloads the rescue page.
	 *
	 * @param string $lang de | en; '' for the language of the user.
	 * @return string
	 */
	public static function page_url( $lang = '' ) {
		$lang = array_key_exists( $lang, self::FILES ) ? $lang : self::lang();
		return wp_nonce_url( admin_url( 'admin-post.php?action=bck_mcp_rescue_page&lang=' . $lang ), 'bck_mcp_rescue_page' );
	}

	/**
	 * Address of the emergency sheet.
	 *
	 * @param string $site Id of a linked site on the hub; '' for this site.
	 * @return string
	 */
	public static function sheet_url( $site = '' ) {
		$url = admin_url( 'admin-post.php?action=bck_mcp_emergency_sheet' );
		if ( '' !== $site ) {
			$url = add_query_arg( 'site', rawurlencode( $site ), $url );
		}
		return wp_nonce_url( $url, 'bck_mcp_emergency_sheet' );
	}

	/**
	 * Hand out the rescue page as a file.
	 */
	public static function download() {
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bck-mcp' ), 'bck-mcp', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bck_mcp_rescue_page' );
		$lang = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked above.
		$lang = array_key_exists( $lang, self::FILES ) ? $lang : self::lang();
		$file = BCK_MCP_DIR . 'rescue/' . self::FILES[ $lang ];
		if ( ! is_readable( $file ) ) {
			/* translators: %s: address of the releases on GitHub */
			wp_die( esc_html( sprintf( __( 'The rescue page is missing in this installation. It is also attached to every release on %s.', 'bck-mcp' ), self::RELEASES ) ), 'bck-mcp', array( 'response' => 404 ) );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::FILES[ $lang ] . '"' );
		header( 'Content-Length: ' . (int) filesize( $file ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * Name of the folder of a site in Google Drive (as Google::site_label() on that site).
	 *
	 * @param string $home Home address of the site.
	 * @return string
	 */
	private static function folder_of( $home ) {
		$p     = wp_parse_url( (string) $home );
		$label = isset( $p['host'] ) ? (string) $p['host'] : 'website';
		if ( ! empty( $p['path'] ) && '/' !== $p['path'] ) {
			$label .= '-' . str_replace( '/', '-', trim( (string) $p['path'], '/' ) );
		}
		return $label;
	}

	/**
	 * What an emergency needs for this site or a linked site of the hub.
	 *
	 * @param string $id Id of a linked site on the hub; '' for this site.
	 * @return array name, address, folder, email, fp, keeper (who keeps the key line, '' = this site).
	 */
	private static function info( $id ) {
		$g      = Google::settings();
		$key    = Keys::active();
		$link   = Hub_Link::get();
		$folder = '' !== (string) $g['folder_name'] ? (string) $g['folder_name'] : Google::default_folder_name();
		$out    = array(
			'name'    => Hub_Link::site_name(),
			'address' => Hub_Link::label(),
			'folder'  => $folder,
			'email'   => (string) $g['email'],
			'fp'      => $key ? (string) $key['fp'] : '',
			'keeper'  => $link ? (string) $link['hub_label'] : '',
		);
		if ( '' !== $id && Hub::SELF !== $id && Hub::enabled() ) {
			$s = Hub::site( $id );
			if ( $s ) {
				$out['name']    = (string) $s['name'];
				$out['address'] = Hub_Link::plain( (string) $s['home'] );
				$out['folder']  = self::folder_of( (string) $s['home'] );
				$out['keeper']  = Hub_Link::label();
			}
		}
		return $out;
	}

	/**
	 * Section "In an emergency" on the page Backups.
	 *
	 * @return string HTML.
	 */
	public static function section() {
		$lang    = self::lang();
		$other   = 'de' === $lang ? 'en' : 'de';
		$i       = self::info( '' );
		$actions = '<a class="button" href="' . esc_url( self::sheet_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Emergency sheet', 'bck-mcp' ) . '</a>'
			. '<a class="button button-primary" href="' . esc_url( self::page_url( $lang ) ) . '">' . esc_html__( 'Save rescue page', 'bck-mcp' ) . '</a>';
		$h       = Ui::open( 'bck-rescue-card', __( 'In an emergency', 'bck-mcp' ), $actions )
			. Ui::lead( __( 'If this website stops working, you get its data back with three things: the Google account with the backups, the key line and the rescue page. The rescue page is one file that opens the backups on your own computer, without internet and without this website. Save it now, while everything works, and keep it with the key line.', 'bck-mcp' ) );

		$key = '' !== $i['fp']
			/* translators: %s: key ID, e.g. MRM2-QBWM */
			? sprintf( esc_html__( 'Key %s. Only the key line of this key opens the backups.', 'bck-mcp' ), '<strong>' . esc_html( $i['fp'] ) . '</strong>' )
			: esc_html__( 'No key yet.', 'bck-mcp' );
		if ( '' !== $i['keeper'] ) {
			/* translators: %s: address of the hub */
			$key .= ' ' . esc_html( sprintf( __( 'The key line is kept by whoever runs the hub %s.', 'bck-mcp' ), $i['keeper'] ) );
		}
		$page = sprintf(
			/* translators: 1: file name of the rescue page, 2: link to the rescue page in the other language */
			esc_html__( '%1$s works on any computer with a current Chrome, Edge, Firefox or Safari. Other language: %2$s', 'bck-mcp' ),
			'<code>' . esc_html( self::FILES[ $lang ] ) . '</code>',
			'<a href="' . esc_url( self::page_url( $other ) ) . '">' . esc_html( self::FILES[ $other ] ) . '</a>'
		);
		$rows = '<tr><th scope="row">' . esc_html__( 'Google account', 'bck-mcp' ) . '</th><td>' . ( '' !== $i['email'] ? esc_html( $i['email'] ) : esc_html__( 'not connected', 'bck-mcp' ) ) . '</td></tr>'
			. '<tr><th scope="row">' . esc_html__( 'Folder in Google Drive', 'bck-mcp' ) . '</th><td><code>bck-mcp/' . esc_html( $i['folder'] ) . '</code></td></tr>'
			. '<tr><th scope="row">' . esc_html__( 'Key line', 'bck-mcp' ) . '</th><td>' . $key . '</td></tr>'
			. '<tr><th scope="row">' . esc_html__( 'Rescue page', 'bck-mcp' ) . '</th><td>' . $page . '</td></tr>';

		if ( Hub::enabled() ) {
			$links = array();
			foreach ( Hub::ids() as $id ) {
				if ( Hub::SELF === $id ) {
					continue;
				}
				$s = Hub::site( $id );
				if ( $s ) {
					$links[] = '<a href="' . esc_url( self::sheet_url( $id ) ) . '" target="_blank" rel="noopener">' . esc_html( Hub_Link::plain( (string) $s['home'] ) ) . '</a>';
				}
			}
			if ( $links ) {
				$rows .= '<tr><th scope="row">' . esc_html__( 'Linked sites', 'bck-mcp' ) . '</th><td>' . esc_html__( 'Emergency sheet for each site:', 'bck-mcp' ) . ' ' . implode( ', ', $links ) . '</td></tr>';
			}
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		return $h . Ui::table( '<tbody>' . $rows . '</tbody>', 'bck-rescue-facts' ) . Ui::close();
	}

	/**
	 * Line for the key step of the setup: keep the rescue page with the key line.
	 *
	 * @return string HTML of a status line.
	 */
	public static function setup_line() {
		return Ui::status_item(
			Ui::chip( 'info', __( 'emergency', 'bck-mcp' ) ),
			esc_html__( 'Keep the rescue page with the key line. It opens the backups on your own computer if the website no longer works.', 'bck-mcp' )
				. ' <a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Save rescue page', 'bck-mcp' ) . '</a>'
				. ' · <a href="' . esc_url( self::sheet_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Emergency sheet', 'bck-mcp' ) . '</a>'
		);
	}

	/**
	 * The emergency sheet as a page of its own, for printing.
	 */
	public static function sheet() {
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bck-mcp' ), 'bck-mcp', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bck_mcp_emergency_sheet' );
		$id = isset( $_GET['site'] ) ? sanitize_key( wp_unslash( $_GET['site'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked above.
		$i  = self::info( $id );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		$title = '' !== $i['name'] ? $i['name'] : $i['address'];
		$line  = '<span class="fill" aria-hidden="true"></span>';
		?>
<!doctype html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', determine_locale() ) ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php /* translators: %s: name or address of the website */ echo esc_html( sprintf( __( 'Emergency sheet: %s', 'bck-mcp' ), $title ) ); ?></title>
<style>
:root { --paper: #ffffff; --ink: #1e293b; --ink-soft: #475569; --hairline: #e2e8f0; --sunken: #f1f5f9; --blue: #1e40af; }
* { box-sizing: border-box; }
body { margin: 0; background: var(--paper); color: var(--ink); font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
main { max-width: 720px; margin: 0 auto; padding: 32px 16px 48px; }
.eyebrow { margin: 0; font-size: 12px; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--ink-soft); }
h1 { font-size: 28px; line-height: 1.25; margin: 4px 0 2px; }
.address { margin: 0 0 12px; color: var(--ink-soft); }
.lead { font-size: 15px; margin: 0 0 8px; }
h2 { font-size: 17px; margin: 24px 0 8px; padding-top: 14px; border-top: 1px solid var(--hairline); }
p { margin: 6px 0; }
code { font: 13px Monaco, Menlo, Consolas, monospace; background: var(--sunken); padding: 1px 5px; border-radius: 4px; }
.fill { display: inline-block; min-width: 60%; border-bottom: 1px solid var(--ink-soft); height: 1.4em; vertical-align: bottom; }
.field { margin: 14px 0 0; }
ol { padding-left: 1.3em; margin: 6px 0; } li + li { margin-top: 4px; }
.small { font-size: 12px; color: var(--ink-soft); margin-top: 28px; }
.print { font-family: inherit; font-size: 14px; font-weight: 500; padding: 8px 16px; border-radius: 6px; border: 1px solid var(--blue); background: var(--blue); color: var(--paper); cursor: pointer; }
@media print { .print { display: none; } main { padding-top: 0; } h2 { break-after: avoid; } }
</style>
</head>
<body>
<main>
<p class="eyebrow"><?php esc_html_e( 'bck-mcp emergency sheet', 'bck-mcp' ); ?></p>
<h1><?php echo esc_html( $title ); ?></h1>
<p class="address"><?php echo esc_html( $i['address'] ); ?></p>
<p class="lead"><?php esc_html_e( 'If this website stops working, you get its data back with the three things on this sheet. Keep the sheet where you will find it, not only on the computer.', 'bck-mcp' ); ?></p>
<p><button type="button" class="print" onclick="window.print()"><?php esc_html_e( 'Print', 'bck-mcp' ); ?></button></p>

<h2><?php esc_html_e( '1. The Google account', 'bck-mcp' ); ?></h2>
<p><?php echo '' !== $i['email'] ? sprintf( /* translators: %s: e-mail address of the Google account */ esc_html__( 'The backups are in Google Drive of %s.', 'bck-mcp' ), '<strong>' . esc_html( $i['email'] ) . '</strong>' ) : esc_html__( 'Google Drive is not connected yet.', 'bck-mcp' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped parts. ?></p>
<p><?php printf( /* translators: %s: folder path in Google Drive */ esc_html__( 'Folder: %s, in it one folder per week.', 'bck-mcp' ), '<code>' . esc_html( 'bck-mcp/' . $i['folder'] ) . '</code>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped parts. ?></p>

<h2><?php esc_html_e( '2. The key line', 'bck-mcp' ); ?></h2>
<p><?php echo '' !== $i['fp'] ? sprintf( /* translators: %s: key ID, e.g. MRM2-QBWM */ esc_html__( 'The backups are locked with key %s. They open only with its key line, a line of text that starts with bck_priv_.', 'bck-mcp' ), '<strong>' . esc_html( $i['fp'] ) . '</strong>' ) : esc_html__( 'There is no key yet.', 'bck-mcp' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped parts. ?></p>
<?php if ( '' !== $i['keeper'] ) : ?>
<p><?php /* translators: %s: address of the hub */ echo esc_html( sprintf( __( 'The key line is kept by whoever runs the hub %s.', 'bck-mcp' ), $i['keeper'] ) ); ?></p>
<?php endif; ?>
<p class="field"><?php esc_html_e( 'The key line is kept here:', 'bck-mcp' ); ?> <?php echo $line; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup. ?></p>

<h2><?php esc_html_e( '3. The rescue page', 'bck-mcp' ); ?></h2>
<p><?php printf( /* translators: 1: German file name, 2: English file name */ esc_html__( 'The file %1$s (English: %2$s). It opens the backups on any computer with a current browser, without internet and without the website.', 'bck-mcp' ), '<code>' . esc_html( self::FILES['de'] ) . '</code>', '<code>' . esc_html( self::FILES['en'] ) . '</code>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped parts. ?></p>
<p><?php /* translators: %s: address of the releases on GitHub */ echo esc_html( sprintf( __( 'Every version is also on %s.', 'bck-mcp' ), self::RELEASES ) ); ?></p>
<p class="field"><?php esc_html_e( 'The rescue page is saved here:', 'bck-mcp' ); ?> <?php echo $line; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup. ?></p>

<h2><?php esc_html_e( 'Who helps', 'bck-mcp' ); ?></h2>
<p class="field"><?php esc_html_e( 'Name:', 'bck-mcp' ); ?> <?php echo $line; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup. ?></p>
<p class="field"><?php esc_html_e( 'Phone:', 'bck-mcp' ); ?> <?php echo $line; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup. ?></p>

<h2><?php esc_html_e( 'In an emergency', 'bck-mcp' ); ?></h2>
<ol>
<li><?php esc_html_e( 'In Google Drive, open the folder above and download the week folder with the day you need.', 'bck-mcp' ); ?></li>
<li><?php esc_html_e( 'Open the rescue page with a double click and drag the downloaded files into it.', 'bck-mcp' ); ?></li>
<li><?php esc_html_e( 'Enter the key line.', 'bck-mcp' ); ?></li>
<li><?php esc_html_e( 'Choose the day and save. You get one file with the database and all files of the website.', 'bck-mcp' ); ?></li>
</ol>

<p class="small"><?php /* translators: 1: date, 2: plugin version */ echo esc_html( sprintf( __( 'Made on %1$s with bck-mcp %2$s.', 'bck-mcp' ), wp_date( get_option( 'date_format' ) ), VERSION ) ); ?></p>
</main>
</body>
</html>
		<?php
		exit;
	}
}
