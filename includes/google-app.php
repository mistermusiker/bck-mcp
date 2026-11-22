<?php
/**
 * Public details of the Google app "bck-mcp" (Google Cloud project bck-mcp, OAuth client
 * "bck-mcp Websites"). Not secret: the client ID is part of every sign-in address anyway.
 *
 * Only the bck-mcp Gateway (folder bck-gateway on grp.solutions and grpservice.de) holds the
 * secret of the app. The plugin asks a gateway whenever Google needs that secret: on the first
 * connection and when the access is renewed. If the first gateway does not answer, it asks the
 * second one.
 *
 * bck-mcp only sees in Google Drive what this app created, so every site and the hub must use
 * the same app.
 *
 * @package BCK_MCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'client_id' => '1065650770332-93bgf5h6snu09tbf1b4qoubjsenr0rlm.apps.googleusercontent.com',
	'project'   => 'bck-mcp',
	'gateways'  => array(
		'https://grp.solutions/bck-gateway',
		'https://grpservice.de/bck-gateway',
	),
);
