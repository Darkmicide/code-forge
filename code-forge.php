<?php
/**
 * Plugin Name: Code Forge
 * Description: Bloques de HTML, CSS, JS y PHP con reglas de dónde mostrarlos, y un inspector para ver cómo está armada cualquier página. Funciona con cualquier constructor. Creado por Darkmicide.
 * Version: 0.3.1
 * Author: Darkmicide
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'VCS_VERSION' ) ) {
	add_action( 'admin_notices', function () {
		echo '<div class="notice notice-error"><p>Hay dos copias de Code Forge instaladas. Desactiva y borra la antigua; esta quedó sin cargar.</p></div>';
	} );
	return;
}

define( 'VCS_VERSION', '0.3.1' );
define( 'VCS_FILE', __FILE__ );
define( 'VCS_DIR', plugin_dir_path( __FILE__ ) );
define( 'VCS_URL', plugin_dir_url( __FILE__ ) );

require_once VCS_DIR . 'includes/class-vcs-blocks.php';
require_once VCS_DIR . 'includes/class-vcs-render.php';
require_once VCS_DIR . 'includes/class-vcs-inspector.php';
require_once VCS_DIR . 'includes/class-vcs-admin.php';

VCS_Blocks::init();
VCS_Render::init();
VCS_Collector::init();

if ( is_admin() ) {
	VCS_Admin::init();
	VCS_Inspector::init();
}

register_activation_hook( __FILE__, array( 'VCS_Blocks', 'on_activate' ) );
