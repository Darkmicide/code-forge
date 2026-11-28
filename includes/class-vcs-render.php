<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VCS_Render {
	public static $trace = array();

	private static $css_done = array();
	private static $js_queue = array();
	private static $busy     = array();

	public static function init() {
		add_shortcode( 'vcs', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register' ), 1 );
		add_action( 'wp_footer', array( __CLASS__, 'print_js' ), 9999 );
		add_action( 'admin_footer', array( __CLASS__, 'print_js' ), 9999 );
	}

	// VCS_SAFE_MODE en wp-config.php apaga todos los bloques
	public static function disabled() {
		return defined( 'VCS_SAFE_MODE' ) && VCS_SAFE_MODE;
	}

	public static function php_enabled() {
		return ! self::disabled() && ! ( defined( 'VCS_DISABLE_PHP' ) && VCS_DISABLE_PHP );
	}

	public static function register() {
		if ( self::disabled() ) {
			return;
		}

		$full = array();

		foreach ( VCS_Blocks::registry() as $b ) {
			$loc  = $b['location'];
			$prio = max( 0, (int) $b['priority'] );

			switch ( $loc ) {
				case 'php_init':
					self::run_init( $b );
					break;

				case 'wp_head':
					add_action( 'wp_head', function () use ( $b ) {
						self::out( $b );
					}, $prio );
					break;

				case 'body_open':
					add_action( 'wp_body_open', function () use ( $b ) {
						self::out( $b );
					}, $prio );
					break;

				case 'wp_footer':
					add_action( 'wp_footer', function () use ( $b ) {
						self::out( $b );
					}, $prio );
					break;

				case 'custom':
					$hook = trim( (string) $b['hook'] );
					if ( '' !== $hook ) {
						add_action( $hook, function () use ( $b ) {
							self::out( $b, array( 'args' => func_get_args() ) );
						}, $prio, 10 );
					}
					break;

				case 'before_content':
				case 'after_content':
				case 'replace_content':
					add_filter( 'the_content', function ( $content ) use ( $b, $loc ) {
						if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
							return $content;
						}
						if ( ! self::matches( $b ) ) {
							return $content;
						}
						$out = self::render( $b, array( 'content' => $content ) );
						if ( 'before_content' === $loc ) {
							return $out . $content;
						}
						if ( 'after_content' === $loc ) {
							return $content . $out;
						}
						return $out;
					}, 100 + $prio );
					break;

				case 'full_page':
					$full[] = $b;
					break;
			}
		}

		if ( $full ) {
			add_filter( 'template_include', function ( $tpl ) use ( $full ) {
				if ( is_feed() || is_embed() || is_robots() || is_trackback() ) {
					return $tpl;
				}
				foreach ( $full as $b ) {
					if ( self::matches( $b ) ) {
						$GLOBALS['vcs_full_block'] = $b;
						return VCS_DIR . 'includes/template-full.php';
					}
				}
				return $tpl;
			}, 99999 );
		}
	}

	private static function out( array $b, array $ctx = array() ) {
		if ( ! self::matches( $b ) ) {
			return;
		}
		echo self::render( $b, $ctx );
	}

	private static function run_init( array $b ) {
		$c = isset( $b['context'] ) ? $b['context'] : 'all';
		if ( 'front' === $c && is_admin() ) {
			return;
		}
		if ( 'admin' === $c && ! is_admin() ) {
			return;
		}
		if ( ! self::php_enabled() || ! self::matches( $b ) ) {
			return;
		}
		$code = VCS_Blocks::code( $b['id'] );
		if ( '' === trim( $code['php'] ) ) {
			return;
		}
		$r = self::exec( $b, $code['php'], '', array() );
		if ( ! empty( $r['err'] ) ) {
			self::fail( $b['id'], $r['err'] );
		}
	}

	public static function matches( array $b ) {
		if ( self::disabled() ) {
			return false;
		}
		$aud = isset( $b['audience'] ) ? $b['audience'] : 'all';
		if ( 'guests' === $aud && is_user_logged_in() ) {
			return false;
		}
		if ( 'users' === $aud && ! is_user_logged_in() ) {
			return false;
		}

		$inc = self::lines( isset( $b['include'] ) ? $b['include'] : '*' );
		$exc = self::lines( isset( $b['exclude'] ) ? $b['exclude'] : '' );
		if ( ! $inc ) {
			$inc = array( '*' );
		}
		foreach ( $exc as $r ) {
			if ( self::test( $r ) ) {
				return false;
			}
		}
		foreach ( $inc as $r ) {
			if ( self::test( $r ) ) {
				return true;
			}
		}
		return false;
	}

	private static function lines( $s ) {
		$out = array();
		foreach ( preg_split( '/\R/', (string) $s ) as $l ) {
			$l = trim( $l );
			if ( '' !== $l && '#' !== $l[0] ) {
				$out[] = $l;
			}
		}
		return $out;
	}

	private static function current_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( '/' !== $home && 0 === strpos( $path, rtrim( $home, '/' ) . '/' ) ) {
			$path = substr( $path, strlen( rtrim( $home, '/' ) ) );
		}
		return '/' . trim( rawurldecode( $path ), '/' );
	}

	private static function test( $rule ) {
		if ( '*' === $rule ) {
			return true;
		}

		if ( '/' === $rule[0] || 0 === strpos( $rule, 'path:' ) ) {
			$pat = 0 === strpos( $rule, 'path:' ) ? substr( $rule, 5 ) : $rule;
			$pat = '/' . trim( $pat, '/' );
			$re  = '#^' . str_replace( '\*', '.*', preg_quote( $pat, '#' ) ) . '/?$#i';
			return (bool) preg_match( $re, self::current_path() );
		}
		if ( 0 === strpos( $rule, 'contains:' ) ) {
			$needle = substr( $rule, 9 );
			$uri    = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
			return '' !== $needle && false !== stripos( $uri, $needle );
		}
		if ( 0 === strpos( $rule, 'role:' ) ) {
			$user = wp_get_current_user();
			return $user && $user->exists() && in_array( substr( $rule, 5 ), (array) $user->roles, true );
		}
		if ( 'mobile' === $rule ) {
			return wp_is_mobile();
		}

		if ( ! did_action( 'wp' ) ) {
			return false;
		}

		if ( ctype_digit( $rule ) || 0 === strpos( $rule, 'id:' ) ) {
			return (int) get_queried_object_id() === (int) preg_replace( '/^id:/', '', $rule );
		}
		if ( 0 === strpos( $rule, 'slug:' ) ) {
			$o = get_queried_object();
			return $o && isset( $o->post_name ) && $o->post_name === substr( $rule, 5 );
		}
		if ( 0 === strpos( $rule, 'type:' ) ) {
			$t = substr( $rule, 5 );
			return is_singular( $t ) || is_post_type_archive( $t );
		}
		if ( 0 === strpos( $rule, 'template:' ) ) {
			return is_page_template( substr( $rule, 9 ) );
		}

		$wc = function_exists( 'is_woocommerce' );
		switch ( $rule ) {
			case 'home':
			case 'front':
				return is_front_page();
			case 'blog':
				return is_home();
			case 'singular':
				return is_singular();
			case 'page':
				return is_page();
			case 'post':
				return is_singular( 'post' );
			case 'archive':
				return is_archive();
			case 'search':
				return is_search();
			case '404':
				return is_404();
			case 'shop':
				return $wc && is_shop();
			case 'cart':
				return $wc && is_cart();
			case 'checkout':
				return $wc && is_checkout();
			case 'account':
				return $wc && is_account_page();
			case 'product':
				return $wc && is_product();
			case 'product_cat':
				return $wc && is_product_category();
			case 'woocommerce':
				return $wc && ( is_woocommerce() || is_cart() || is_checkout() || is_account_page() );
		}
		return false;
	}

	public static function shortcode( $atts, $content = null ) {
		if ( self::disabled() ) {
			return '';
		}
		$a = shortcode_atts( array( 'id' => 0, 'slug' => '' ), $atts, 'vcs' );
		$b = $a['id'] ? VCS_Blocks::entry( (int) $a['id'] ) : VCS_Blocks::entry_by_slug( $a['slug'] );
		if ( ! $b ) {
			return '';
		}
		return self::render( $b, array( 'atts' => (array) $atts, 'content' => (string) $content ) );
	}

	public static function render( array $b, array $ctx = array() ) {
		$t = microtime( true );
		$p = self::render_parts( $b, $ctx );
		if ( null === $p ) {
			return '';
		}
		self::$trace[] = array(
			'id'       => (int) $b['id'],
			'title'    => $b['title'],
			'location' => $b['location'],
			'ms'       => round( ( microtime( true ) - $t ) * 1000, 2 ),
		);
		return $p['css'] . $p['html'] . $p['js_inline'];
	}

	public static function render_parts( array $b, array $ctx = array() ) {
		$id = (int) $b['id'];
		if ( isset( self::$busy[ $id ] ) ) {
			return null; // evita que un bloque se llame a sí mismo
		}
		self::$busy[ $id ] = true;

		try {
			$code   = VCS_Blocks::code( $id );
			$php_on = self::php_enabled();
			$html   = $code['html'];

			if ( $php_on && VCS_Blocks::needs_php( $code['php'], $html ) ) {
				$r = self::exec( $b, $code['php'], $html, $ctx );
				if ( ! empty( $r['err'] ) ) {
					self::fail( $id, $r['err'] );
					return null;
				}
				if ( false === $r['ret'] ) {
					return null; // "return false;" oculta el bloque
				}
				$html = $r['out'];
			} elseif ( ! $php_on ) {
				$html = str_replace( '<?', '&lt;?', $html );
			}

			$css = '';
			if ( '' !== trim( $code['css'] ) && empty( self::$css_done[ $id ] ) ) {
				self::$css_done[ $id ] = true;
				$css                   = '<style id="vcs-css-' . $id . '">' . str_ireplace( '</style', '<\/style', self::tokens( $code['css'], $ctx, false ) ) . "</style>\n";
			}

			// el JS se encola antes de expandir tokens, por si el bloque llama wp_footer
			$js_inline = '';
			if ( '' !== trim( $code['js'] ) ) {
				$js = self::wrap_js( self::tokens( $code['js'], $ctx, false ), $b['js_mode'], $id );
				$js = str_ireplace( '</script', '<\/script', $js );
				if ( 'jquery' === $b['js_mode'] && function_exists( 'wp_enqueue_script' ) ) {
					wp_enqueue_script( 'jquery' );
				}
				if ( 'inline' === $b['js_pos'] ) {
					$js_inline = '<script id="vcs-js-' . $id . "\">\n" . $js . "\n</script>\n";
				} elseif ( did_action( 'wp_footer' ) && ! doing_action( 'wp_footer' ) ) {
					$js_inline = '<script id="vcs-js-' . $id . "\">\n" . $js . "\n</script>\n";
				} else {
					self::$js_queue[ $id ] = $js;
				}
			}

			if ( '1' === (string) $b['shortcodes'] ) {
				$html = do_shortcode( $html );
			}
			$html = self::tokens( $html, $ctx, true );
			if ( '1' === (string) $b['wrap'] && 'wp_head' !== $b['location'] && ! ( isset( $ctx['full'] ) && $ctx['full'] ) && '' !== trim( $html ) ) {
				$html = '<div class="vcs-block vcs-b-' . $id . '">' . $html . '</div>';
			}

			return array( 'css' => $css, 'html' => $html, 'js_inline' => $js_inline );
		} finally {
			unset( self::$busy[ $id ] );
		}
	}

	private static function wrap_js( $js, $mode, $id ) {
		$head = '/* Code Forge · bloque ' . (int) $id . ' */';
		switch ( $mode ) {
			case 'ready':
				return $head . "\n(function(){function __vcs(){\n" . $js . "\n}if(document.readyState!=='loading'){__vcs();}else{document.addEventListener('DOMContentLoaded',__vcs);}})();";
			case 'jquery':
				return $head . "\njQuery(function($){\n" . $js . "\n});";
		}
		return $head . "\n" . $js;
	}

	public static function print_js() {
		if ( ! self::$js_queue ) {
			return;
		}
		foreach ( self::$js_queue as $id => $js ) {
			echo '<script id="vcs-js-' . (int) $id . "\">\n" . $js . "\n</script>\n";
		}
		self::$js_queue = array();
	}

	private static function exec( array $b, $php, $html, array $ctx ) {
		$id   = (int) $b['id'];
		$code = VCS_Blocks::compose( $php, $html );
		$hash = md5( $code );

		// la primera vez que corre un código nuevo se arma un guardia: si PHP muere con un fatal, el bloque se apaga solo

		$guard = ( get_post_meta( $id, '_vcs_php_ok', true ) !== $hash );
		if ( $guard ) {
			update_option( 'vcs_guard', $id . '|' . $hash . '|' . time(), false );
			self::arm_shutdown( $id );
		}

		$vars = array(
			'atts'    => isset( $ctx['atts'] ) ? $ctx['atts'] : array(),
			'args'    => isset( $ctx['args'] ) ? $ctx['args'] : array(),
			'content' => isset( $ctx['content'] ) ? $ctx['content'] : '',
			'block'   => array( 'id' => $id, 'title' => $b['title'], 'slug' => $b['slug'] ),
		);
		$res = self::sandbox( $code, $vars );

		if ( $guard ) {
			if ( empty( $res['err'] ) ) {
				update_post_meta( $id, '_vcs_php_ok', $hash );
			}
			delete_option( 'vcs_guard' );
		}
		return $res + array( 'out' => '', 'ret' => null, 'err' => '' );
	}

	private static function sandbox( $__vcs_code, $__vcs_vars ) {
		extract( $__vcs_vars, EXTR_SKIP );
		$lvl = ob_get_level();
		ob_start();
		try {
			$__vcs_ret = eval( $__vcs_code );
		} catch ( \Throwable $e ) {
			while ( ob_get_level() > $lvl ) {
				ob_end_clean();
			}
			return array( 'err' => $e->getMessage() . ' (línea ' . $e->getLine() . ')' );
		}
		while ( ob_get_level() > $lvl + 1 ) {
			ob_end_flush();
		}
		return array( 'out' => ob_get_clean(), 'ret' => $__vcs_ret );
	}

	private static function arm_shutdown( $id ) {
		register_shutdown_function( function () use ( $id ) {
			$g = get_option( 'vcs_guard' );
			if ( ! $g || 0 !== strpos( $g, $id . '|' ) ) {
				return;
			}
			$e     = error_get_last();
			$fatal = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );
			if ( $e && in_array( $e['type'], $fatal, true ) ) {
				self::fail( $id, 'Error fatal: ' . $e['message'] );
			}
			delete_option( 'vcs_guard' );
		} );
	}

	// cuarentena: guarda el error y apaga el bloque
	public static function fail( $id, $msg ) {
		$id = (int) $id;
		update_post_meta( $id, '_vcs_error', wp_slash( sprintf( '[%s] %s', gmdate( 'Y-m-d H:i' ) . ' UTC', $msg ) ) );
		delete_post_meta( $id, '_vcs_php_ok' );
		$c           = VCS_Blocks::cfg( $id );
		$c['active'] = '0';
		update_post_meta( $id, '_vcs_cfg', wp_slash( $c ) );
		VCS_Blocks::rebuild_registry();
		error_log( 'Code Forge: bloque ' . $id . ' desactivado por error: ' . $msg );
	}

	public static function tokens( $s, array $ctx, $is_html ) {
		if ( false === strpos( $s, '{{' ) ) {
			return $s;
		}
		return preg_replace_callback( '/\{\{\s*([a-z_]+)\s*\}\}/', function ( $m ) use ( $ctx, $is_html ) {
			switch ( $m[1] ) {
				case 'site_name':
					return esc_html( get_bloginfo( 'name' ) );
				case 'site_url':
					return esc_url( home_url( '/' ) );
				case 'theme_url':
					return esc_url( get_stylesheet_directory_uri() );
				case 'charset':
					return esc_attr( get_bloginfo( 'charset' ) );
				case 'permalink':
					return esc_url( (string) get_permalink() );
				case 'title':
					return esc_html( wp_get_document_title() );
				case 'body_class':
					return esc_attr( implode( ' ', get_body_class() ) );
			}
			if ( ! $is_html ) {
				return $m[0];
			}
			switch ( $m[1] ) {
				case 'content':
					return isset( $ctx['content'] ) ? $ctx['content'] : '';
				case 'wp_head':
					return self::buffer( 'wp_head' );
				case 'wp_footer':
					return self::buffer( 'wp_footer' );
				case 'wp_body_open':
					return self::buffer( 'wp_body_open' );
				case 'get_header':
					return self::buffer( 'get_header' );
				case 'get_footer':
					return self::buffer( 'get_footer' );
				case 'language_attributes':
					return self::buffer( 'language_attributes' );
			}
			return $m[0];
		}, $s );
	}

	private static function buffer( $fn ) {
		ob_start();
		$fn();
		return ob_get_clean();
	}

	public static function render_full( array $b ) {
		$content = '';
		if ( is_singular() && have_posts() ) {
			the_post();
			ob_start();
			the_content();
			$content = ob_get_clean();
			rewind_posts();
		}

		$t = microtime( true );
		$p = self::render_parts( $b, array( 'content' => $content, 'full' => true ) );
		if ( null === $p ) {
			wp_die( 'El bloque de plantilla completa no pudo mostrarse. Revisa Code Forge para ver el error.', 'Code Forge', array( 'response' => 500 ) );
		}
		self::$trace[] = array( 'id' => (int) $b['id'], 'title' => $b['title'], 'location' => 'full_page', 'ms' => round( ( microtime( true ) - $t ) * 1000, 2 ) );

		$html = $p['html'];
		$css  = $p['css'];

		if ( ! preg_match( '~<html[\s>]~i', $html ) ) {
			$head  = "<meta charset=\"" . esc_attr( get_bloginfo( 'charset' ) ) . "\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n";
			$title = current_theme_supports( 'title-tag' ) ? '' : '<title>' . esc_html( wp_get_document_title() ) . "</title>\n";
			$html  = "<!doctype html>\n<html " . self::buffer( 'language_attributes' ) . ">\n<head>\n" . $head . $title . '</head><body class="' . esc_attr( implode( ' ', get_body_class() ) ) . "\">\n" . $html . "\n</body>\n</html>";
		}

		if ( '' !== $css ) {
			$html = self::inject( $html, '</head>', $css, true );
		}
		// si el bloque no llama wp_head/wp_footer, se agregan
		if ( ! did_action( 'wp_head' ) ) {
			$html = self::inject( $html, '</head>', self::buffer( 'wp_head' ), true );
		}
		if ( ! did_action( 'wp_footer' ) ) {
			$html = self::inject( $html, '</body>', self::buffer( 'wp_footer' ), true );
		}

		echo $p['js_inline'] ? self::inject( $html, '</body>', $p['js_inline'], true ) : $html;
	}

	private static function inject( $html, $tag, $insert, $before ) {
		$pos = strripos( $html, $tag );
		if ( false === $pos ) {
			return $before ? $html . $insert : $insert . $html;
		}
		return substr( $html, 0, $pos ) . $insert . substr( $html, $pos );
	}
}
