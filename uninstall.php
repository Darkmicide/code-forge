<?php
// solo se limpian datos temporales; los bloques del usuario se conservan
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'vcs_registry' );
delete_option( 'vcs_guard' );
