<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VCS_Blocks {
	const CPT = 'vcs_block';
	const OPT = 'vcs_registry';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_cpt' ) );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'save_from_request' ), 10 );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'rebuild_registry' ), 99 );
		add_action( 'trashed_post', array( __CLASS__, 'maybe_rebuild' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'maybe_rebuild' ) );
		add_action( 'deleted_post', array( __CLASS__, 'maybe_rebuild_deleted' ), 10, 2 );
	}

	public static function on_activate() {
		self::register_cpt();
		self::rebuild_registry();
	}

	// solo admins: este código corre en el sitio
	public static function can() {
		return current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
	}

	public static function register_cpt() {
		$cap = 'manage_options';
		register_post_type( self::CPT, array(
			'labels'              => array(
				'name'               => 'Code Forge',
				'singular_name'      => 'Bloque de código',
				'menu_name'          => 'Code Forge',
				'all_items'          => 'Todos los bloques',
				'add_new'            => 'Añadir bloque',
				'add_new_item'       => 'Añadir bloque de código',
				'edit_item'          => 'Editar bloque',
				'new_item'           => 'Nuevo bloque',
				'search_items'       => 'Buscar bloques',
				'not_found'          => 'Todavía no hay bloques',
				'not_found_in_trash' => 'No hay bloques en la papelera',
			),
			'public'              => false,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_rest'        => false,
			'show_in_nav_menus'   => false,
			'exclude_from_search' => true,
			'has_archive'         => false,
			'rewrite'             => false,
			'query_var'           => false,
			'menu_icon'           => 'dashicons-editor-code',
			'menu_position'       => 58,
			'supports'            => array( 'title' ),
			'capability_type'     => 'vcs_block',
			'map_meta_cap'        => true,
			'delete_with_user'    => false,
			'capabilities'        => array(
				'edit_posts'             => $cap,
				'edit_others_posts'      => $cap,
				'publish_posts'          => $cap,
				'read_private_posts'     => $cap,
				'delete_posts'           => $cap,
				'delete_private_posts'   => $cap,
				'delete_published_posts' => $cap,
				'delete_others_posts'    => $cap,
				'edit_private_posts'     => $cap,
				'edit_published_posts'   => $cap,
				'create_posts'           => $cap,
			),
		) );
	}

	public static function locations() {
		return array(
			'shortcode'      => array( 'Solo con shortcode', 'Aparece donde pegues [vcs id="…"]. No cambia nada del sitio por sí solo.' ),
			'wp_head'        => array( 'En el <head> de la página', 'Ideal para CSS global, meta etiquetas o scripts de seguimiento.' ),
			'body_open'      => array( 'Al abrir <body>', 'Justo después de <body> (hook wp_body_open). Sirve para barras superiores.' ),
			'before_content' => array( 'Antes del contenido de la página', 'Sobre el contenido de páginas y entradas, sin importar con qué constructor se hicieron.' ),
			'after_content'  => array( 'Después del contenido de la página', 'Bajo el contenido de páginas y entradas.' ),
			'replace_content'=> array( 'Reemplaza el contenido de la página', 'Muestra tu bloque en vez del contenido. Usa {{content}} para meter dentro el contenido original.' ),
			'wp_footer'      => array( 'Al final de la página', 'Antes de </body> (hook wp_footer).' ),
			'full_page'      => array( 'Reemplaza TODA la plantilla del tema', 'Tú controlas la página completa. Usa {{content}}, {{get_header}}, {{get_footer}}, etc.' ),
			'custom'         => array( 'En un hook concreto', 'WooCommerce, tu tema u otro plugin: por ejemplo woocommerce_before_cart.' ),
			'php_init'       => array( 'Solo PHP al iniciar WordPress', 'Ejecuta la pestaña PHP temprano: sirve para registrar hooks, filtros, shortcodes o tipos de contenido.' ),
		);
	}

	public static function defaults() {
		return array(
			'active'     => '1',
			'location'   => 'shortcode',
			'hook'       => '',
			'priority'   => 10,
			'include'    => '*',
			'exclude'    => '',
			'audience'   => 'all',
			'wrap'       => '1',
			'shortcodes' => '1',
			'js_mode'    => 'raw',
			'js_pos'     => 'footer',
			'context'    => 'all',
		);
	}

	public static function cfg( $id ) {
		$c = get_post_meta( (int) $id, '_vcs_cfg', true );
		return wp_parse_args( is_array( $c ) ? $c : array(), self::defaults() );
	}

	public static function code( $id ) {
		$id = (int) $id;
		return array(
			'html' => (string) get_post_meta( $id, '_vcs_html', true ),
			'css'  => (string) get_post_meta( $id, '_vcs_css', true ),
			'js'   => (string) get_post_meta( $id, '_vcs_js', true ),
			'php'  => (string) get_post_meta( $id, '_vcs_php', true ),
		);
	}

	// null si el bloque no existe o está apagado
	public static function entry( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || self::CPT !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}
		$c = self::cfg( $post->ID );
		if ( '1' !== (string) $c['active'] ) {
			return null;
		}
		return array_merge( array( 'id' => (int) $post->ID, 'title' => $post->post_title, 'slug' => $post->post_name ), $c );
	}

	public static function entry_by_slug( $slug ) {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return null;
		}
		$post = get_page_by_path( $slug, OBJECT, self::CPT );
		return $post ? self::entry( $post->ID ) : null;
	}

	// lista en caché de bloques activos, se rehace al guardar
	public static function registry() {
		$r = get_option( self::OPT );
		if ( ! is_array( $r ) ) {
			$r = self::rebuild_registry();
		}
		return $r;
	}

	public static function rebuild_registry() {
		$posts = get_posts( array(
			'post_type'        => self::CPT,
			'post_status'      => 'publish',
			'numberposts'      => -1,
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		) );
		$reg = array();
		foreach ( $posts as $p ) {
			$c = self::cfg( $p->ID );
			if ( '1' !== (string) $c['active'] ) {
				continue;
			}
			$reg[] = array_merge( array( 'id' => (int) $p->ID, 'title' => $p->post_title, 'slug' => $p->post_name ), $c );
		}
		usort( $reg, function ( $a, $b ) {
			$d = (int) $a['priority'] - (int) $b['priority'];
			return $d ? $d : ( $a['id'] - $b['id'] );
		} );
		update_option( self::OPT, $reg, true );
		return $reg;
	}

	public static function maybe_rebuild( $post_id ) {
		if ( self::CPT === get_post_type( $post_id ) ) {
			self::rebuild_registry();
		}
	}

	public static function maybe_rebuild_deleted( $post_id, $post = null ) {
		if ( $post && self::CPT === $post->post_type ) {
			self::rebuild_registry();
		}
	}

	public static function clean_lines( $s, $max = 100 ) {
		$lines = preg_split( '/\R/', wp_strip_all_tags( (string) $s ) );
		$out   = array();
		foreach ( $lines as $l ) {
			$l = trim( $l );
			if ( '' !== $l ) {
				$out[] = substr( $l, 0, 200 );
			}
			if ( count( $out ) >= $max ) {
				break;
			}
		}
		return implode( "\n", $out );
	}

	public static function sanitize_cfg( array $in ) {
		$loc = isset( $in['location'] ) ? (string) $in['location'] : 'shortcode';
		$c   = array();

		$c['active']     = ! empty( $in['active'] ) ? '1' : '0';
		$c['location']   = isset( self::locations()[ $loc ] ) ? $loc : 'shortcode';
		$c['hook']       = preg_replace( '/[^A-Za-z0-9_\-\/:\.]/', '', isset( $in['hook'] ) ? (string) $in['hook'] : '' );
		$c['priority']   = max( 0, min( 9999, (int) ( isset( $in['priority'] ) ? $in['priority'] : 10 ) ) );
		$c['include']    = self::clean_lines( isset( $in['include'] ) ? $in['include'] : '*' );
		$c['exclude']    = self::clean_lines( isset( $in['exclude'] ) ? $in['exclude'] : '' );
		$c['audience']   = in_array( isset( $in['audience'] ) ? $in['audience'] : '', array( 'all', 'guests', 'users' ), true ) ? $in['audience'] : 'all';
		$c['wrap']       = ! empty( $in['wrap'] ) ? '1' : '0';
		$c['shortcodes'] = ! empty( $in['shortcodes'] ) ? '1' : '0';
		$c['js_mode']    = in_array( isset( $in['js_mode'] ) ? $in['js_mode'] : '', array( 'raw', 'ready', 'jquery' ), true ) ? $in['js_mode'] : 'raw';
		$c['js_pos']     = in_array( isset( $in['js_pos'] ) ? $in['js_pos'] : '', array( 'footer', 'inline' ), true ) ? $in['js_pos'] : 'footer';
		$c['context']    = in_array( isset( $in['context'] ) ? $in['context'] : '', array( 'all', 'front', 'admin' ), true ) ? $in['context'] : 'all';

		return $c;
	}

	// la pestaña PHP se guarda sin las etiquetas de apertura y cierre
	public static function clean_php( $php ) {
		$php = preg_replace( '/^\s*<\?(?:php)?\s*/i', '', (string) $php );
		$php = preg_replace( '/\s*\?>\s*$/', '', $php );
		return $php;
	}

	public static function compose( $php, $html ) {
		return self::clean_php( $php ) . "\n?>" . $html;
	}

	public static function needs_php( $php, $html ) {
		return '' !== trim( (string) $php ) || false !== strpos( (string) $html, '<?' );
	}

	// revisa la sintaxis sin ejecutar nada ('' = ok)
	public static function lint( $php, $html ) {
		if ( ! self::needs_php( $php, $html ) || ! function_exists( 'token_get_all' ) ) {
			return '';
		}
		try {
			token_get_all( '<?php ' . self::compose( $php, $html ), TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			return $e->getMessage() . ' (línea ' . $e->getLine() . ' del código combinado: primero la pestaña PHP, luego el HTML)';
		}
		return '';
	}

	public static function save_from_request( $post_id ) {
		if ( ! isset( $_POST['vcs_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['vcs_nonce'] ) ), 'vcs_save' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ! self::can() ) {
			return;
		}

		$p    = wp_unslash( $_POST );
		$code = array();
		foreach ( array( 'html', 'css', 'js', 'php' ) as $k ) {
			$code[ $k ] = isset( $p[ 'vcs_' . $k ] ) ? (string) $p[ 'vcs_' . $k ] : '';
			update_post_meta( $post_id, '_vcs_' . $k, wp_slash( $code[ $k ] ) );
		}

		$cfg = self::sanitize_cfg( isset( $p['vcs_cfg'] ) && is_array( $p['vcs_cfg'] ) ? $p['vcs_cfg'] : array() );
		$err = VCS_Render::php_enabled() ? self::lint( $code['php'], $code['html'] ) : '';

		if ( '' !== $err ) {
			$cfg['active'] = '0';
			update_post_meta( $post_id, '_vcs_error', wp_slash( 'Error de sintaxis en PHP: ' . $err . '. El bloque se guardó, pero quedó desactivado.' ) );
			set_transient( 'vcs_notice_' . get_current_user_id(), 'syntax:' . $post_id, 120 );
		} else {
			delete_post_meta( $post_id, '_vcs_error' );
		}
		update_post_meta( $post_id, '_vcs_cfg', wp_slash( $cfg ) );
	}

	public static function set_active( $id, $on ) {
		$c           = self::cfg( $id );
		$c['active'] = $on ? '1' : '0';
		update_post_meta( $id, '_vcs_cfg', wp_slash( $c ) );
		if ( $on ) {
			delete_post_meta( $id, '_vcs_error' );
		}
		self::rebuild_registry();
	}

	public static function duplicate( $id ) {
		$src = get_post( $id );
		if ( ! $src || self::CPT !== $src->post_type ) {
			return 0;
		}
		$new = wp_insert_post( array(
			'post_type'   => self::CPT,
			'post_status' => 'publish',
			'post_title'  => $src->post_title . ' (copia)',
		) );
		if ( ! $new || is_wp_error( $new ) ) {
			return 0;
		}
		foreach ( self::code( $id ) as $k => $v ) {
			update_post_meta( $new, '_vcs_' . $k, wp_slash( $v ) );
		}
		$c           = self::cfg( $id );
		$c['active'] = '0';
		update_post_meta( $new, '_vcs_cfg', wp_slash( $c ) );
		self::rebuild_registry();
		return (int) $new;
	}

	public static function export_all() {
		$posts = get_posts( array(
			'post_type'   => self::CPT,
			'post_status' => array( 'publish', 'draft', 'pending', 'private' ),
			'numberposts' => -1,
			'orderby'     => 'ID',
			'order'       => 'ASC',
		) );
		$out = array();
		foreach ( $posts as $p ) {
			$out[] = array(
				'title' => $p->post_title,
				'slug'  => $p->post_name,
				'cfg'   => self::cfg( $p->ID ),
				'code'  => self::code( $p->ID ),
			);
		}
		return array(
			'plugin'   => 'code-forge',
			'version'  => VCS_VERSION,
			'exported' => gmdate( 'c' ),
			'blocks'   => $out,
		);
	}

	// ------ Título ------ y debajo el código de cada bloque, filtrado por tipo
	public static function log_text( $ids, array $types ) {
		$all   = array( 'html' => 'HTML', 'css' => 'CSS', 'js' => 'JS', 'php' => 'PHP' );
		$types = array_values( array_intersect( array_keys( $all ), $types ) );
		if ( ! $types ) {
			$types = array_keys( $all );
		}
		$args = array(
			'post_type'   => self::CPT,
			'post_status' => array( 'publish', 'draft', 'pending', 'private' ),
			'numberposts' => -1,
			'orderby'     => 'title',
			'order'       => 'ASC',
		);
		if ( is_array( $ids ) ) {
			$args['post__in'] = $ids ? array_map( 'intval', $ids ) : array( 0 );
		}
		$posts = get_posts( $args );

		$many = count( $types ) > 1;
		$body = '';
		$n    = 0;
		foreach ( $posts as $p ) {
			$code  = self::code( $p->ID );
			$parts = '';
			foreach ( $types as $t ) {
				if ( '' === trim( $code[ $t ] ) ) {
					continue;
				}
				if ( $many ) {
					$parts .= '# ' . $all[ $t ] . "\n";
				}
				$parts .= rtrim( $code[ $t ] ) . "\n\n";
			}
			if ( '' === $parts ) {
				continue;
			}
			$n++;
			$title = '' !== trim( $p->post_title ) ? trim( $p->post_title ) : '(sin título) #' . $p->ID;
			$body .= '------ ' . $title . " ------\n" . $parts . "\n";
		}

		$head  = "==============================================================\n";
		$head .= " CODE FORGE · REGISTRO DE CÓDIGO · Creado por Darkmicide\n";
		$head .= ' Sitio: ' . home_url() . "\n";
		$head .= ' Fecha: ' . gmdate( 'Y-m-d H:i' ) . " UTC\n";
		$head .= ' Incluye: ' . implode( ', ', array_map( function ( $t ) use ( $all ) {
			return $all[ $t ];
		}, $types ) ) . "\n";
		$head .= ' Bloques: ' . $n . "\n";
		$head .= "==============================================================\n\n";
		if ( 0 === $n ) {
			$body = "(No hay código de ese tipo en los bloques elegidos.)\n";
		}
		return array( $head . $body, $n );
	}

	// todo entra apagado, lo activas tú después de revisarlo
	public static function import_blocks( array $data ) {
		if ( empty( $data['blocks'] ) || ! is_array( $data['blocks'] ) ) {
			return 0;
		}
		$n = 0;
		foreach ( $data['blocks'] as $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			$id = wp_insert_post( array(
				'post_type'   => self::CPT,
				'post_status' => 'publish',
				'post_title'  => isset( $b['title'] ) ? sanitize_text_field( $b['title'] ) : 'Bloque importado',
			) );
			if ( ! $id || is_wp_error( $id ) ) {
				continue;
			}
			$code = isset( $b['code'] ) && is_array( $b['code'] ) ? $b['code'] : array();
			foreach ( array( 'html', 'css', 'js', 'php' ) as $k ) {
				update_post_meta( $id, '_vcs_' . $k, wp_slash( isset( $code[ $k ] ) ? (string) $code[ $k ] : '' ) );
			}
			$cfg           = self::sanitize_cfg( isset( $b['cfg'] ) && is_array( $b['cfg'] ) ? $b['cfg'] : array() );
			$cfg['active'] = '0';
			update_post_meta( $id, '_vcs_cfg', wp_slash( $cfg ) );
			$n++;
		}
		self::rebuild_registry();
		return $n;
	}
}
