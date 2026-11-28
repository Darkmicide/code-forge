<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VCS_Collector {
	private static $tpl_hier  = '';
	private static $tpl_final = '';

	public static function init() {
		if ( empty( $_GET['vcs_inspect'] ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['vcs_inspect'] ) );
		$key   = 'vcs_insp_' . md5( $token );
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key ); // token de un solo uso

		add_filter( 'show_admin_bar', '__return_false' );
		add_filter( 'template_include', function ( $t ) {
			self::$tpl_hier = $t;
			return $t;
		}, 1 );
		add_filter( 'template_include', function ( $t ) {
			self::$tpl_final = $t;
			return $t;
		}, PHP_INT_MAX );
		add_action( 'wp_footer', array( __CLASS__, 'emit' ), PHP_INT_MAX );
	}

	public static function emit() {
		$data = self::collect();
		$json = wp_json_encode( $data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		echo "\n<!--VCS_INSPECT:" . base64_encode( (string) $json ) . "-->\n";
	}

	public static function rel( $p ) {
		$p   = wp_normalize_path( (string) $p );
		$abs = wp_normalize_path( ABSPATH );
		return 0 === strpos( $p, $abs ) ? substr( $p, strlen( $abs ) ) : $p;
	}

	// dueño del archivo: core, plugin o tema
	public static function src( $file ) {
		$f = wp_normalize_path( (string) $file );
		if ( '' === $f ) {
			return 'desconocido';
		}
		$abs = wp_normalize_path( ABSPATH );
		if ( 0 === strpos( $f, $abs . 'wp-includes/' ) || 0 === strpos( $f, $abs . 'wp-admin/' ) ) {
			return 'core';
		}
		$dirs = array(
			'plugin:'    => WP_PLUGIN_DIR,
			'mu-plugin:' => WPMU_PLUGIN_DIR,
			'theme:'     => get_theme_root(),
		);
		foreach ( $dirs as $label => $dir ) {
			$d = rtrim( wp_normalize_path( $dir ), '/' ) . '/';
			if ( 0 === strpos( $f, $d ) ) {
				$rest = substr( $f, strlen( $d ) );
				return $label . strtok( $rest, '/' );
			}
		}
		return 'otro';
	}

	private static function describe_cb( $cb ) {
		try {
			if ( is_string( $cb ) && false !== strpos( $cb, '::' ) ) {
				$parts = explode( '::', $cb, 2 );
				$r     = new ReflectionMethod( $parts[0], $parts[1] );
				$name  = $cb;
			} elseif ( is_string( $cb ) ) {
				$r    = new ReflectionFunction( $cb );
				$name = $cb;
			} elseif ( is_array( $cb ) && isset( $cb[0], $cb[1] ) ) {
				$cls  = is_object( $cb[0] ) ? get_class( $cb[0] ) : $cb[0];
				$r    = new ReflectionMethod( $cls, $cb[1] );
				$name = $cls . ( is_object( $cb[0] ) ? '->' : '::' ) . $cb[1];
			} elseif ( $cb instanceof Closure ) {
				$r    = new ReflectionFunction( $cb );
				$name = 'Closure';
			} elseif ( is_object( $cb ) && method_exists( $cb, '__invoke' ) ) {
				$r    = new ReflectionMethod( $cb, '__invoke' );
				$name = get_class( $cb ) . '::__invoke';
			} else {
				return array( '?', '', 0 );
			}
			return array( $name, (string) $r->getFileName(), (int) $r->getStartLine() );
		} catch ( \Throwable $e ) {
			return array( is_string( $cb ) ? $cb : '?', '', 0 );
		}
	}

	private static function atts_str( $atts ) {
		if ( ! is_array( $atts ) ) {
			return '';
		}
		$out = array();
		foreach ( $atts as $k => $v ) {
			$v     = is_scalar( $v ) ? (string) $v : wp_json_encode( $v );
			$out[] = ( is_int( $k ) ? '' : $k . '=' ) . '"' . $v . '"';
		}
		return mb_substr( implode( ' ', $out ), 0, 160 );
	}

	private static function sc_tree( $content, $depth = 0, &$count = 0 ) {
		$out = array();
		if ( $depth > 14 || $count > 800 || false === strpos( $content, '[' ) ) {
			return $out;
		}
		if ( ! preg_match_all( '/' . get_shortcode_regex() . '/s', $content, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $s ) {
			if ( '[' === $s[1] && ']' === $s[6] ) {
				continue;
			}
			$count++;
			$node = array( 't' => $s[2], 'a' => self::atts_str( shortcode_parse_atts( $s[3] ) ), 'c' => array() );
			if ( '' !== $s[5] ) {
				$node['c'] = self::sc_tree( $s[5], $depth + 1, $count );
				if ( ! $node['c'] ) {
					$txt = trim( wp_strip_all_tags( $s[5] ) );
					if ( '' !== $txt ) {
						$node['txt'] = mb_substr( $txt, 0, 120 );
					}
				}
			}
			$out[] = $node;
		}
		return $out;
	}

	private static function blocks_tree( $blocks, &$count = 0 ) {
		$out = array();
		foreach ( (array) $blocks as $b ) {
			if ( empty( $b['blockName'] ) || $count > 800 ) {
				continue;
			}
			$count++;
			$out[] = array( 't' => $b['blockName'], 'a' => self::atts_str( isset( $b['attrs'] ) ? $b['attrs'] : array() ), 'c' => self::blocks_tree( isset( $b['innerBlocks'] ) ? $b['innerBlocks'] : array(), $count ) );
		}
		return $out;
	}

	private static function elementor_tree( $els, &$count = 0 ) {
		$out = array();
		foreach ( (array) $els as $e ) {
			if ( ! is_array( $e ) || $count > 800 ) {
				continue;
			}
			$count++;
			$t     = isset( $e['elType'] ) ? $e['elType'] : '?';
			$label = ( 'widget' === $t && ! empty( $e['widgetType'] ) ) ? 'widget:' . $e['widgetType'] : $t;
			$out[] = array( 't' => $label, 'a' => isset( $e['id'] ) ? 'id=' . $e['id'] : '', 'c' => self::elementor_tree( isset( $e['elements'] ) ? $e['elements'] : array(), $count ) );
		}
		return $out;
	}

	private static function tag_counts( $tree, &$acc ) {
		foreach ( $tree as $n ) {
			$acc[ $n['t'] ] = isset( $acc[ $n['t'] ] ) ? $acc[ $n['t'] ] + 1 : 1;
			if ( ! empty( $n['c'] ) ) {
				self::tag_counts( $n['c'], $acc );
			}
		}
	}

	private static function extra( $o, $key ) {
		if ( empty( $o->extra[ $key ] ) ) {
			return '';
		}
		$v = $o->extra[ $key ];
		$v = is_array( $v ) ? implode( "\n", array_map( 'strval', $v ) ) : (string) $v;
		return mb_substr( $v, 0, 4000 );
	}

	private static function abs_src( $src, $deps ) {
		if ( ! $src ) {
			return '';
		}
		if ( 0 === strpos( $src, '//' ) ) {
			return ( is_ssl() ? 'https:' : 'http:' ) . $src;
		}
		if ( preg_match( '#^https?://#', $src ) ) {
			return $src;
		}
		return rtrim( (string) $deps->base_url, '/' ) . '/' . ltrim( $src, '/' );
	}

	private static function assets_of( $deps ) {
		$out = array();
		foreach ( (array) $deps->done as $h ) {
			if ( empty( $deps->registered[ $h ] ) ) {
				continue;
			}
			$o     = $deps->registered[ $h ];
			$row   = array(
				'h'     => $h,
				'src'   => self::abs_src( $o->src, $deps ),
				'ver'   => $o->ver ? (string) $o->ver : '',
				'deps'  => array_values( (array) $o->deps ),
				'after' => self::extra( $o, 'after' ),
			);
			$row['before'] = self::extra( $o, 'before' );
			$row['data']   = self::extra( $o, 'data' );
			$row['foot']   = ! empty( $o->extra['group'] );
			$row['media']  = is_string( $o->args ) ? $o->args : '';
			$out[]         = $row;
		}
		return $out;
	}

	private static function conditions() {
		$tags = array( 'is_front_page', 'is_home', 'is_singular', 'is_single', 'is_page', 'is_archive', 'is_category', 'is_tag', 'is_tax', 'is_search', 'is_404', 'is_paged', 'is_attachment', 'is_user_logged_in', 'is_woocommerce', 'is_shop', 'is_product', 'is_product_category', 'is_cart', 'is_checkout', 'is_account_page' );
		$out  = array();
		foreach ( $tags as $t ) {
			if ( function_exists( $t ) ) {
				$out[ $t ] = (bool) call_user_func( $t );
			}
		}
		return $out;
	}

	private static function collect() {
		global $wp_filter, $shortcode_tags;

		$d     = array();
		$theme = wp_get_theme();

		$d['wp']    = get_bloginfo( 'version' );
		$d['php']   = PHP_VERSION;
		$d['theme'] = array(
			'name'    => $theme->get( 'Name' ),
			'version' => $theme->get( 'Version' ),
			'slug'    => get_stylesheet(),
			'parent'  => get_template() !== get_stylesheet() ? get_template() : null,
			'dir'     => self::rel( get_stylesheet_directory() ),
		);
		$d['template'] = array(
			'hierarchy' => self::rel( self::$tpl_hier ),
			'final'     => self::rel( self::$tpl_final ),
			'vcs_block' => isset( $GLOBALS['vcs_full_block'] ) ? (int) $GLOBALS['vcs_full_block']['id'] : null,
		);
		$d['request']  = array(
			'uri'        => isset( $_SERVER['REQUEST_URI'] ) ? preg_replace( '/([?&])vcs_inspect=[^&]*&?/', '$1', wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
			'conditions' => self::conditions(),
		);

		$o = get_queried_object();
		$d['queried'] = array(
			'id'   => (int) get_queried_object_id(),
			'type' => $o ? get_class( $o ) : null,
			'name' => $o ? ( isset( $o->post_name ) ? $o->post_name : ( isset( $o->name ) ? $o->name : null ) ) : null,
			'pt'   => $o && isset( $o->post_type ) ? $o->post_type : null,
		);

		$d['post']      = null;
		$d['builder']   = array();
		$d['structure'] = array( 'type' => 'none', 'tree' => array() );
		$d['meta']      = array();
		$tree           = array();

		if ( $o instanceof WP_Post ) {
			$id      = (int) $o->ID;
			$content = (string) $o->post_content;

			$d['post'] = array(
				'id'        => $id,
				'title'     => $o->post_title,
				'type'      => $o->post_type,
				'status'    => $o->post_status,
				'modified'  => $o->post_modified,
				'permalink' => get_permalink( $id ),
				'template'  => (string) get_page_template_slug( $id ),
				'length'    => strlen( $content ),
				'excerpt'   => mb_substr( $content, 0, 6000 ),
			);

			$b = array();
			if ( false !== strpos( $content, '[vc_row' ) || '' !== (string) get_post_meta( $id, '_wpb_vc_js_status', true ) ) {
				$b[] = 'WPBakery';
			}
			if ( 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) ) {
				$b[] = 'Elementor';
			}
			if ( 'on' === get_post_meta( $id, '_et_pb_use_builder', true ) || false !== strpos( $content, '[et_pb_section' ) ) {
				$b[] = 'Divi';
			}
			if ( get_post_meta( $id, '_fl_builder_enabled', true ) ) {
				$b[] = 'Beaver Builder';
			}
			if ( false !== strpos( $content, '[fusion_builder_container' ) ) {
				$b[] = 'Avada';
			}
			if ( get_post_meta( $id, '_bricks_page_content_2', true ) ) {
				$b[] = 'Bricks';
			}
			if ( get_post_meta( $id, 'ct_builder_json', true ) ) {
				$b[] = 'Oxygen';
			}
			if ( has_blocks( $content ) ) {
				$b[] = 'Editor de bloques';
			}
			$d['builder'] = $b ? $b : array( 'Editor clásico / ninguno' );

			$count = 0;
			$elem  = get_post_meta( $id, '_elementor_data', true );
			if ( $elem ) {
				$dec = is_array( $elem ) ? $elem : json_decode( (string) $elem, true );
				if ( is_array( $dec ) ) {
					$tree = self::elementor_tree( $dec, $count );
					$d['structure'] = array( 'type' => 'Elementor (elementos)', 'tree' => $tree );
				}
			}
			if ( ! $tree && has_blocks( $content ) ) {
				$tree = self::blocks_tree( parse_blocks( $content ), $count );
				$d['structure'] = array( 'type' => 'Bloques de Gutenberg', 'tree' => $tree );
			}
			if ( ! $tree ) {
				$tree = self::sc_tree( $content, 0, $count );
				if ( $tree ) {
					$d['structure'] = array( 'type' => 'Shortcodes (WPBakery, Divi, Avada…)', 'tree' => $tree );
				}
			}

			$all = get_post_meta( $id );
			$i   = 0;
			foreach ( (array) $all as $k => $vals ) {
				if ( in_array( $k, array( '_edit_lock', '_edit_last' ), true ) || ++$i > 150 ) {
					continue;
				}
				$v               = isset( $vals[0] ) ? (string) $vals[0] : '';
				$d['meta'][] = array(
					'k'    => $k,
					'size' => strlen( $v ),
					'v'    => mb_substr( preg_replace( '/\s+/', ' ', $v ), 0, 220 ),
				);
			}
		}

		$hooks = array();
		foreach ( (array) $wp_filter as $tag => $hook ) {
			if ( ! ( $hook instanceof WP_Hook ) ) {
				continue;
			}
			foreach ( $hook->callbacks as $prio => $cbs ) {
				foreach ( $cbs as $cb ) {
					list( $name, $file, $line ) = self::describe_cb( $cb['function'] );
					$src = self::src( $file );
					if ( 'core' === $src || '' === $file ) {
						continue; // saltar funciones del core o internas de PHP
					}
					$hooks[] = array( $tag, (int) $prio, $name, self::rel( $file ), $line, $src );
					if ( count( $hooks ) >= 4000 ) {
						break 3;
					}
				}
			}
		}
		$d['hooks'] = $hooks;

		$used = array();
		self::tag_counts( $tree, $used );
		$reg = array();
		foreach ( (array) $shortcode_tags as $tag => $cb ) {
			list( $name, $file, $line ) = self::describe_cb( $cb );
			$src = self::src( $file );
			if ( 'core' === $src && ! isset( $used[ $tag ] ) ) {
				continue;
			}
			$reg[] = array( $tag, $name, self::rel( $file ), $line, $src, isset( $used[ $tag ] ) ? $used[ $tag ] : 0 );
		}
		$d['shortcodes'] = $reg;

		$d['assets'] = array(
			'styles'  => self::assets_of( wp_styles() ),
			'scripts' => self::assets_of( wp_scripts() ),
		);

		$d['blocks'] = VCS_Render::$trace;

		$theme_dirs = array( wp_normalize_path( get_stylesheet_directory() ) . '/', wp_normalize_path( get_template_directory() ) . '/' );
		$files      = array( 'theme' => array(), 'mu' => array(), 'plugins' => array() );
		$mu         = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/';
		$pl         = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		foreach ( get_included_files() as $f ) {
			$f = wp_normalize_path( $f );
			$is_theme = false;
			foreach ( $theme_dirs as $td ) {
				if ( 0 === strpos( $f, $td ) ) {
					$files['theme'][] = self::rel( $f );
					$is_theme         = true;
					break;
				}
			}
			if ( $is_theme ) {
				continue;
			}
			if ( 0 === strpos( $f, $mu ) ) {
				$files['mu'][] = self::rel( $f );
			} elseif ( 0 === strpos( $f, $pl ) ) {
				$slug                      = strtok( substr( $f, strlen( $pl ) ), '/' );
				$files['plugins'][ $slug ] = isset( $files['plugins'][ $slug ] ) ? $files['plugins'][ $slug ] + 1 : 1;
			}
		}
		$d['files'] = $files;

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$act     = (array) get_option( 'active_plugins', array() );
		$all     = get_plugins();
		$plugins = array();
		foreach ( $act as $f ) {
			$plugins[] = array( 'file' => $f, 'name' => isset( $all[ $f ] ) ? $all[ $f ]['Name'] : $f, 'version' => isset( $all[ $f ] ) ? $all[ $f ]['Version'] : '' );
		}
		$d['plugins'] = $plugins;

		$d['stats'] = array(
			'memory_mb' => round( memory_get_peak_usage( true ) / 1048576, 1 ),
			'time'      => timer_stop( 0, 3 ),
			'queries'   => get_num_queries(),
		);

		return $d;
	}
}

class VCS_Files {
	private static $ext = array(
		'php' => 'application/x-httpd-php', 'css' => 'text/css', 'scss' => 'text/x-scss', 'less' => 'text/x-less',
		'js'  => 'text/javascript', 'json' => 'application/json', 'html' => 'text/html', 'htm' => 'text/html',
		'xml' => 'application/xml', 'svg' => 'application/xml', 'txt' => 'text/plain', 'md' => 'text/plain', 'twig' => 'text/html',
	);

	public static function from_url( $url ) {
		$u = preg_replace( '/[?#].*$/', '', (string) $url );
		$n = function ( $s ) {
			return preg_replace( '#^https?:#', '', (string) $s );
		};
		$maps = array(
			$n( trailingslashit( content_url() ) )  => trailingslashit( WP_CONTENT_DIR ),
			$n( trailingslashit( includes_url() ) ) => trailingslashit( ABSPATH . WPINC ),
			$n( trailingslashit( site_url( '/wp-admin/' ) ) ) => trailingslashit( ABSPATH . 'wp-admin' ),
		);
		$nu = $n( $u );
		foreach ( $maps as $prefix => $dir ) {
			if ( 0 === strpos( $nu, $prefix ) ) {
				return $dir . rawurldecode( substr( $nu, strlen( $prefix ) ) );
			}
		}
		return null;
	}

	public static function read( $path ) {
		if ( defined( 'VCS_DISABLE_FILE_VIEWER' ) && VCS_DISABLE_FILE_VIEWER ) {
			return array( 'ok' => false, 'error' => 'El visor de archivos está desactivado (VCS_DISABLE_FILE_VIEWER).' );
		}
		$p    = wp_normalize_path( (string) $path );
		$full = preg_match( '~^(/|[A-Za-z]:/)~', $p ) ? $p : wp_normalize_path( ABSPATH ) . ltrim( $p, '/' );
		$real = realpath( $full );
		if ( ! $real || ! is_file( $real ) ) {
			return array( 'ok' => false, 'error' => 'No se encontró el archivo.' );
		}
		$real  = wp_normalize_path( $real );
		$roots = array( WP_CONTENT_DIR, ABSPATH . WPINC, ABSPATH . 'wp-admin' );
		$ok    = false;
		foreach ( $roots as $r ) {
			$rr = realpath( $r );
			if ( $rr && 0 === strpos( $real, rtrim( wp_normalize_path( $rr ), '/' ) . '/' ) ) {
				$ok = true;
				break;
			}
		}
		if ( ! $ok || preg_match( '~/(uploads|cache|upgrade|backups?|backwpup[^/]*)/~i', $real ) ) {
			return array( 'ok' => false, 'error' => 'Ese archivo está fuera de las carpetas que el visor puede mostrar (temas, plugins y núcleo).' );
		}
		$name = strtolower( basename( $real ) );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! isset( self::$ext[ $ext ] ) || 0 === strpos( $name, 'wp-config' ) || '.env' === $name ) {
			return array( 'ok' => false, 'error' => 'Tipo de archivo no permitido en el visor.' );
		}
		$size = (int) filesize( $real );
		if ( $size > 1572864 ) {
			return array( 'ok' => false, 'error' => 'El archivo pesa más de 1,5 MB.' );
		}
		return array(
			'ok'      => true,
			'path'    => VCS_Collector::rel( $real ),
			'mode'    => self::$ext[ $ext ],
			'size'    => $size,
			'mtime'   => gmdate( 'Y-m-d H:i', (int) filemtime( $real ) ) . ' UTC',
			'owner'   => VCS_Collector::src( $real ),
			'content' => (string) file_get_contents( $real ),
		);
	}
}

class VCS_Inspector {
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_vcs_inspect', array( __CLASS__, 'ajax_inspect' ) );
		add_action( 'wp_ajax_vcs_file', array( __CLASS__, 'ajax_file' ) );
		add_action( 'admin_post_vcs_new_from', array( __CLASS__, 'new_from' ) );
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=' . VCS_Blocks::CPT, 'Inspector de páginas', 'Inspector', 'manage_options', 'vcs-inspector', array( __CLASS__, 'page' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'vcs-inspector' ) ) {
			return;
		}
		wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
		wp_enqueue_style( 'vcs-inspector', VCS_URL . 'assets/inspector.css', array( 'wp-codemirror' ), VCS_VERSION );
		wp_enqueue_script( 'vcs-inspector', VCS_URL . 'assets/inspector.js', array( 'jquery', 'code-editor', 'wp-codemirror' ), VCS_VERSION, true );
		wp_localize_script( 'vcs-inspector', 'vcsInsp', array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'post'      => admin_url( 'admin-post.php' ),
			'nonce'     => wp_create_nonce( 'vcs_inspect' ),
			'nonceNew'  => wp_create_nonce( 'vcs_new_from' ),
			'home'      => home_url( '/' ),
			'viewer'    => ! ( defined( 'VCS_DISABLE_FILE_VIEWER' ) && VCS_DISABLE_FILE_VIEWER ),
		) );
	}

	public static function page() {
		if ( ! VCS_Blocks::can() ) {
			wp_die( 'No tienes permiso para ver esta página.' );
		}
		$types = array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) );
		$posts = get_posts( array(
			'post_type'   => array_values( $types ),
			'post_status' => 'publish',
			'numberposts' => 200,
			'orderby'     => 'modified',
			'order'       => 'DESC',
		) );
		$by = array();
		foreach ( $posts as $p ) {
			$by[ $p->post_type ][] = $p;
		}

		echo '<div class="wrap vcs-wrap vcs-insp-wrap"><h1>Inspector de páginas</h1>';
		echo '<p class="description vcs-lead">Elige una página y mira, ordenado, el HTML que llega al navegador, el CSS y JS que carga, y lo que PHP hizo para armarla: plantilla, hooks, shortcodes, constructor y archivos involucrados. Solo lectura: no cambia nada del sitio.</p>';

		echo '<div class="vcs-insp-bar">';
		echo '<select id="vcs-pick"><option value="' . esc_url( home_url( '/' ) ) . '">Portada</option>';
		foreach ( $by as $pt => $list ) {
			$o = get_post_type_object( $pt );
			echo '<optgroup label="' . esc_attr( $o ? $o->labels->name : $pt ) . '">';
			foreach ( $list as $p ) {
				echo '<option value="' . esc_url( get_permalink( $p ) ) . '">' . esc_html( '' !== $p->post_title ? $p->post_title : '(sin título) #' . $p->ID ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select>';
		echo '<input type="text" id="vcs-url" placeholder="o escribe una URL de tu sitio (ej: /tienda/ o https://…)" autocomplete="off">';
		echo '<label class="vcs-check"><input type="checkbox" id="vcs-asme" checked> Verla como yo (con mi sesión)</label>';
		echo '<button type="button" class="button button-primary" id="vcs-go">Inspeccionar</button>';
		echo '</div>';

		echo '<div id="vcs-status" class="vcs-status" hidden></div>';
		echo '<div id="vcs-result" hidden>';
		echo '<div id="vcs-logbar" class="vcs-toolbar" hidden></div>';
		echo '<div class="vcs-tabs vcs-itabs" role="tablist" id="vcs-itabs"></div>';
		echo '<div id="vcs-panes"></div>';
		echo '</div>';
		echo '</div>';
	}

	private static function normalize_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			$url = home_url( '/' );
		}
		if ( '/' === $url[0] && 0 !== strpos( $url, '//' ) ) {
			$url = home_url( $url );
		}
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );
		if ( empty( $parts['host'] ) || empty( $home['host'] ) || strtolower( $parts['host'] ) !== strtolower( $home['host'] ) ) {
			return false;
		}
		if ( ! in_array( isset( $parts['scheme'] ) ? $parts['scheme'] : '', array( 'http', 'https' ), true ) ) {
			return false;
		}
		return esc_url_raw( remove_query_arg( 'vcs_inspect', $url ) );
	}

	public static function ajax_inspect() {
		check_ajax_referer( 'vcs_inspect', 'nonce' );
		if ( ! VCS_Blocks::can() ) {
			wp_send_json_error( array( 'message' => 'Sin permisos.' ), 403 );
		}

		$url = self::normalize_url( isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : '' );
		if ( ! $url ) {
			wp_send_json_error( array( 'message' => 'Solo se pueden inspeccionar páginas de este mismo sitio.' ) );
		}

		$token = wp_generate_password( 32, false, false );
		set_transient( 'vcs_insp_' . md5( $token ), get_current_user_id(), 120 );

		$args = array(
			'timeout'     => 30,
			'redirection' => 5,
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			'user-agent'  => 'VCS-Inspector/' . VCS_VERSION,
			'headers'     => array( 'Cache-Control' => 'no-cache', 'Pragma' => 'no-cache' ),
		);
		if ( ! empty( $_POST['as_me'] ) && ! empty( $_COOKIE ) ) {
			$cookies = array();
			foreach ( $_COOKIE as $name => $value ) {
				if ( is_string( $value ) ) {
					$cookies[] = new WP_Http_Cookie( array( 'name' => $name, 'value' => $value ) );
				}
			}
			$args['cookies'] = $cookies;
		}

		$t    = microtime( true );
		$resp = wp_remote_get( add_query_arg( 'vcs_inspect', $token, $url ), $args );
		$ms   = (int) round( ( microtime( true ) - $t ) * 1000 );

		if ( is_wp_error( $resp ) ) {
			wp_send_json_error( array( 'message' => 'No se pudo pedir la página a tu propio sitio: ' . $resp->get_error_message() . '. Algunos hostings bloquean las peticiones del sitio hacia sí mismo (loopback).' ) );
		}

		$body = (string) wp_remote_retrieve_body( $resp );
		$data = null;
		if ( preg_match( '/<!--VCS_INSPECT:([A-Za-z0-9+\/=]+)-->/', $body, $m ) ) {
			$dec  = json_decode( (string) base64_decode( $m[1] ), true );
			$data = is_array( $dec ) ? $dec : null;
			$body = str_replace( $m[0], '', $body );
		}
		$truncated = false;
		if ( strlen( $body ) > 3145728 ) {
			$body      = substr( $body, 0, 3145728 );
			$truncated = true;
		}

		$h       = wp_remote_retrieve_headers( $resp );
		$headers = array();
		foreach ( array( 'content-type', 'server', 'x-powered-by', 'cache-control', 'x-cache', 'x-litespeed-cache', 'cf-cache-status', 'x-wp-cf-super-cache', 'link' ) as $k ) {
			if ( isset( $h[ $k ] ) ) {
				$headers[ $k ] = is_array( $h[ $k ] ) ? implode( ', ', $h[ $k ] ) : (string) $h[ $k ];
			}
		}
		$final = $url;
		if ( isset( $resp['http_response'] ) && is_object( $resp['http_response'] ) && method_exists( $resp['http_response'], 'get_response_object' ) ) {
			$ro = $resp['http_response']->get_response_object();
			if ( isset( $ro->url ) ) {
				$final = remove_query_arg( 'vcs_inspect', $ro->url );
			}
		}

		wp_send_json( array(
			'success' => true,
			'data'    => array(
				'status'    => (int) wp_remote_retrieve_response_code( $resp ),
				'ms'        => $ms,
				'bytes'     => strlen( $body ),
				'url'       => $final,
				'html'      => $body,
				'truncated' => $truncated,
				'headers'   => $headers,
				'php'       => $data,
			),
		), 200, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	public static function ajax_file() {
		check_ajax_referer( 'vcs_inspect', 'nonce' );
		if ( ! VCS_Blocks::can() ) {
			wp_send_json_error( array( 'message' => 'Sin permisos.' ), 403 );
		}
		$path = '';
		if ( ! empty( $_POST['path'] ) ) {
			$path = wp_unslash( $_POST['path'] );
		} elseif ( ! empty( $_POST['url'] ) ) {
			$path = (string) VCS_Files::from_url( wp_unslash( $_POST['url'] ) );
			if ( '' === $path ) {
				wp_send_json_error( array( 'message' => 'Ese archivo no está en tu sitio (es externo), así que no se puede mostrar.' ) );
			}
		}
		$r = VCS_Files::read( $path );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => $r['error'] ) );
		}
		wp_send_json( array( 'success' => true, 'data' => $r ), 200, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	public static function new_from() {
		if ( ! VCS_Blocks::can() ) {
			wp_die( 'No tienes permiso para hacer esto.', 403 );
		}
		check_admin_referer( 'vcs_new_from', 'nonce' );
		$p  = wp_unslash( $_POST );
		$id = wp_insert_post( array(
			'post_type'   => VCS_Blocks::CPT,
			'post_status' => 'publish',
			'post_title'  => isset( $p['title'] ) && '' !== trim( $p['title'] ) ? sanitize_text_field( $p['title'] ) : 'Bloque desde el inspector',
		) );
		if ( ! $id || is_wp_error( $id ) ) {
			wp_die( 'No se pudo crear el bloque.' );
		}
		foreach ( array( 'html', 'css', 'js' ) as $k ) {
			update_post_meta( $id, '_vcs_' . $k, wp_slash( isset( $p[ $k ] ) ? substr( (string) $p[ $k ], 0, 2000000 ) : '' ) );
		}
		update_post_meta( $id, '_vcs_php', '' );
		$c           = VCS_Blocks::defaults();
		$c['active'] = '0'; // entra apagado, tú decides cuándo y dónde
		update_post_meta( $id, '_vcs_cfg', wp_slash( $c ) );
		VCS_Blocks::rebuild_registry();
		wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . (int) $id ) );
		exit;
	}
}
