<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VCS_Admin {
	public static function init() {
		add_action( 'add_meta_boxes_' . VCS_Blocks::CPT, array( __CLASS__, 'meta_boxes' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'admin_footer_text', array( __CLASS__, 'footer_text' ) );
		add_filter( 'enter_title_here', array( __CLASS__, 'title_placeholder' ), 10, 2 );
		add_filter( 'manage_' . VCS_Blocks::CPT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . VCS_Blocks::CPT . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_vcs_toggle', array( __CLASS__, 'do_toggle' ) );
		add_action( 'admin_post_vcs_duplicate', array( __CLASS__, 'do_duplicate' ) );
		add_action( 'admin_post_vcs_export', array( __CLASS__, 'do_export' ) );
		add_action( 'admin_post_vcs_log', array( __CLASS__, 'do_log' ) );
		add_action( 'admin_post_vcs_import', array( __CLASS__, 'do_import' ) );
	}

	private static function on_our_screen() {
		$s = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $s && ( VCS_Blocks::CPT === $s->post_type || false !== strpos( (string) $s->id, 'vcs-' ) );
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=' . VCS_Blocks::CPT, 'Herramientas', 'Herramientas', 'manage_options', 'vcs-tools', array( __CLASS__, 'tools_page' ) );
	}

	public static function title_placeholder( $text, $post ) {
		return ( $post && VCS_Blocks::CPT === $post->post_type ) ? 'Nombre del bloque (ej: Barra superior, Plantilla de la tienda)' : $text;
	}

	public static function footer_text( $text ) {
		return self::on_our_screen() ? 'Code Forge · Creado por <strong>Darkmicide</strong>' : $text;
	}

	public static function assets( $hook ) {
		if ( ! self::on_our_screen() ) {
			return;
		}
		wp_enqueue_style( 'vcs-admin', VCS_URL . 'assets/admin.css', array(), VCS_VERSION );

		$s = get_current_screen();
		if ( VCS_Blocks::CPT === $s->post_type && in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			$types    = array( 'application/x-httpd-php', 'text/css', 'text/javascript', 'application/x-httpd-php-open' );
			$settings = array();
			foreach ( $types as $t ) {
				$settings[ $t ] = wp_enqueue_code_editor( array( 'type' => $t ) );
			}
			wp_enqueue_script( 'vcs-editor', VCS_URL . 'assets/admin-editor.js', array( 'jquery', 'code-editor' ), VCS_VERSION, true );
			wp_add_inline_script( 'vcs-editor', 'window.vcsEditor=' . wp_json_encode( array( 'settings' => $settings ) ) . ';', 'before' );
		}
	}

	public static function meta_boxes() {
		add_meta_box( 'vcs_code', 'Código', array( __CLASS__, 'box_code' ), VCS_Blocks::CPT, 'normal', 'high' );
		add_meta_box( 'vcs_where', 'Dónde y cuándo se muestra', array( __CLASS__, 'box_where' ), VCS_Blocks::CPT, 'normal', 'default' );
		add_meta_box( 'vcs_options', 'Opciones', array( __CLASS__, 'box_options' ), VCS_Blocks::CPT, 'side', 'high' );
		add_meta_box( 'vcs_help', 'Ayuda rápida', array( __CLASS__, 'box_help' ), VCS_Blocks::CPT, 'side', 'default' );
	}

	public static function box_code( $post ) {
		wp_nonce_field( 'vcs_save', 'vcs_nonce' );
		$code = VCS_Blocks::code( $post->ID );
		$err  = (string) get_post_meta( $post->ID, '_vcs_error', true );

		if ( ! VCS_Blocks::can() ) {
			echo '<div class="notice notice-error inline"><p>Tu usuario no puede guardar código aquí (se necesita ser administrador con permiso <code>unfiltered_html</code>).</p></div>';
		}
		if ( VCS_Render::disabled() ) {
			echo '<div class="notice notice-warning inline"><p><strong>Modo seguro activo</strong> (<code>VCS_SAFE_MODE</code> en wp-config.php): ningún bloque se ejecuta.</p></div>';
		} elseif ( ! VCS_Render::php_enabled() ) {
			echo '<div class="notice notice-warning inline"><p>El PHP está desactivado en este sitio (<code>VCS_DISABLE_PHP</code>). La pestaña PHP y las etiquetas <code>&lt;?php</code> no se ejecutan.</p></div>';
		}
		if ( '' !== $err ) {
			echo '<div class="notice notice-error inline vcs-err"><p><strong>Este bloque se desactivó por un error:</strong><br><code>' . esc_html( $err ) . '</code><br>Corrige el código y vuelve a marcar «Activo» en Opciones.</p></div>';
		}

		$tabs = array(
			'html' => array( 'HTML', 'HTML de la página. Puedes mezclar <code>&lt;?php … ?&gt;</code> aquí: se ejecuta después de la pestaña PHP y comparte sus variables. Tokens: <code>{{content}}</code> <code>{{site_name}}</code> <code>{{site_url}}</code> <code>{{theme_url}}</code> <code>{{permalink}}</code> <code>{{title}}</code> <code>{{wp_head}}</code> <code>{{wp_footer}}</code> <code>{{get_header}}</code> <code>{{get_footer}}</code>' ),
			'css'  => array( 'CSS', 'Se imprime junto al bloque (una sola vez). Si el bloque va envuelto, usa <code>.vcs-b-' . (int) $post->ID . '</code> para limitar tus estilos.' ),
			'js'   => array( 'JS', 'Tu JavaScript. Cómo se carga (tal cual, al cargar el DOM o con jQuery) se elige en Opciones. No escribas las etiquetas <code>&lt;script&gt;</code>.' ),
			'php'  => array( 'PHP', 'Escribe sin <code>&lt;?php</code>. Variables disponibles: <code>$atts</code> (atributos del shortcode), <code>$args</code> (argumentos del hook), <code>$content</code>, <code>$block</code>. <code>return false;</code> oculta el bloque completo.' ),
		);

		echo '<div class="vcs-editor" id="vcs-editor">';
		echo '<div class="vcs-tabs" role="tablist">';
		foreach ( $tabs as $k => $t ) {
			echo '<button type="button" class="vcs-tab" role="tab" data-tab="' . esc_attr( $k ) . '">' . esc_html( $t[0] ) . '<i class="vcs-dot"></i></button>';
		}
		echo '<span class="vcs-spacer"></span>';
		echo '<select id="vcs-example" aria-label="Insertar ejemplo"><option value="">Cargar un ejemplo…</option><option value="banner">Banner con PHP dinámico</option><option value="layout">Plantilla completa con {{content}}</option><option value="woo">Aviso en el carrito (hook de WooCommerce)</option></select>';
		echo '<button type="button" class="button vcs-fs" title="Pantalla completa (Esc para salir)">Pantalla completa</button>';
		echo '</div>';

		foreach ( $tabs as $k => $t ) {
			echo '<div class="vcs-pane" data-pane="' . esc_attr( $k ) . '">';
			echo '<textarea name="vcs_' . esc_attr( $k ) . '" id="vcs_' . esc_attr( $k ) . '" class="vcs-ta" spellcheck="false" autocomplete="off" autocapitalize="off">' . esc_textarea( $code[ $k ] ) . '</textarea>';
			echo '<p class="vcs-hint">' . wp_kses( $t[1], array( 'code' => array() ) ) . '</p>';
			echo '</div>';
		}
		echo '</div>';
	}

	public static function box_where( $post ) {
		$c    = VCS_Blocks::cfg( $post->ID );
		$locs = VCS_Blocks::locations();

		echo '<div class="vcs-grid">';

		echo '<div class="vcs-field vcs-wide"><label for="vcs_location"><strong>Dónde aparece</strong></label>';
		echo '<select id="vcs_location" name="vcs_cfg[location]">';
		foreach ( $locs as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" data-desc="' . esc_attr( $l[1] ) . '"' . selected( $c['location'], $k, false ) . '>' . esc_html( $l[0] ) . '</option>';
		}
		echo '</select><p class="description" id="vcs-loc-desc"></p></div>';

		echo '<div class="vcs-field" data-for="custom"><label for="vcs_hook"><strong>Nombre del hook</strong></label>';
		echo '<input type="text" id="vcs_hook" name="vcs_cfg[hook]" value="' . esc_attr( $c['hook'] ) . '" class="regular-text" placeholder="woocommerce_before_cart" autocomplete="off">';
		echo '<p class="description">Una acción de WordPress, del tema o de un plugin. En la pestaña PHP recibes <code>$args</code>.</p></div>';

		echo '<div class="vcs-field" data-for="php_init"><label for="vcs_context"><strong>Cuándo ejecutarlo</strong></label>';
		echo '<select id="vcs_context" name="vcs_cfg[context]">';
		foreach ( array( 'all' => 'En el sitio y en el administrador', 'front' => 'Solo en el sitio público', 'admin' => 'Solo en el administrador' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $c['context'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="vcs-field"><label for="vcs_priority"><strong>Orden (prioridad)</strong></label>';
		echo '<input type="number" min="0" max="9999" id="vcs_priority" name="vcs_cfg[priority]" value="' . esc_attr( (int) $c['priority'] ) . '" class="small-text"> <span class="description">Menor número = antes.</span></div>';

		echo '<div class="vcs-field" data-for="rules"><label for="vcs_audience"><strong>Quién lo ve</strong></label>';
		echo '<select id="vcs_audience" name="vcs_cfg[audience]">';
		foreach ( array( 'all' => 'Todos', 'guests' => 'Solo visitantes (sin sesión)', 'users' => 'Solo usuarios con sesión' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $c['audience'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="vcs-field vcs-wide" data-for="rules"><label for="vcs_include"><strong>Mostrar en</strong> <span class="description">(una regla por línea)</span></label>';
		echo '<textarea id="vcs_include" name="vcs_cfg[include]" rows="4" class="large-text code" spellcheck="false">' . esc_textarea( $c['include'] ) . '</textarea>';
		echo '<div class="vcs-chips" data-target="vcs_include">';
		foreach ( array( '*', 'home', 'page', 'post', 'archive', 'search', '404', 'shop', 'cart', 'checkout', 'account', 'product', 'product_cat', '/ruta/*', 'id:123', 'slug:mi-pagina', 'type:product', 'contains:texto', 'role:administrator', 'mobile' ) as $chip ) {
			echo '<button type="button" class="vcs-chip">' . esc_html( $chip ) . '</button>';
		}
		echo '</div>';
		echo '<p class="description"><code>*</code> es todo el sitio. Las reglas por página (<code>home</code>, <code>id:</code>, <code>slug:</code>, <code>type:</code>, <code>cart</code>…) se evalúan cuando WordPress ya sabe qué página es; las de URL (<code>/ruta/*</code>, <code>contains:</code>) y de usuario (<code>role:</code>) funcionan siempre.</p></div>';

		echo '<div class="vcs-field vcs-wide" data-for="rules"><label for="vcs_exclude"><strong>No mostrar en</strong> <span class="description">(opcional, mismas reglas)</span></label>';
		echo '<textarea id="vcs_exclude" name="vcs_cfg[exclude]" rows="2" class="large-text code" spellcheck="false" placeholder="checkout">' . esc_textarea( $c['exclude'] ) . '</textarea></div>';

		echo '</div>';
	}

	public static function box_options( $post ) {
		$c = VCS_Blocks::cfg( $post->ID );

		echo '<p><label class="vcs-check"><input type="checkbox" name="vcs_cfg[active]" value="1"' . checked( $c['active'], '1', false ) . '> <strong>Activo</strong></label><br><span class="description">Si lo apagas, el bloque no se ejecuta ni se muestra, pero no se borra.</span></p>';
		echo '<p><label class="vcs-check"><input type="checkbox" name="vcs_cfg[wrap]" value="1"' . checked( $c['wrap'], '1', false ) . '> Envolver en un contenedor</label><br><span class="description"><code>&lt;div class="vcs-block vcs-b-' . (int) $post->ID . '"&gt;</code></span></p>';
		echo '<p><label class="vcs-check"><input type="checkbox" name="vcs_cfg[shortcodes]" value="1"' . checked( $c['shortcodes'], '1', false ) . '> Procesar shortcodes dentro del HTML</label></p>';

		echo '<p><label for="vcs_js_mode"><strong>Cómo carga el JS</strong></label><br><select id="vcs_js_mode" name="vcs_cfg[js_mode]">';
		foreach ( array( 'raw' => 'Tal cual', 'ready' => 'Al cargar el DOM', 'jquery' => 'Con jQuery (jQuery(function($){…}))' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $c['js_mode'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></p>';

		echo '<p><label for="vcs_js_pos"><strong>Dónde va el JS</strong></label><br><select id="vcs_js_pos" name="vcs_cfg[js_pos]">';
		foreach ( array( 'footer' => 'Al final de la página (recomendado)', 'inline' => 'Junto al bloque' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $c['js_pos'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></p>';
	}

	public static function box_help( $post ) {
		echo '<p><strong>Shortcode</strong> (funciona en cualquier constructor):</p>';
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p class="description">Guarda el bloque para obtener su shortcode.</p>';
		} else {
			echo '<input type="text" readonly class="widefat vcs-copy" value="[vcs id=&quot;' . (int) $post->ID . '&quot;]" onclick="this.select()">';
			if ( $post->post_name ) {
				echo '<input type="text" readonly class="widefat vcs-copy" value="[vcs slug=&quot;' . esc_attr( $post->post_name ) . '&quot;]" onclick="this.select()" style="margin-top:6px">';
			}
		}
		echo '<p class="description" style="margin-top:10px">En WPBakery, Elementor, Divi o el editor de bloques pégalo en un bloque de texto o de shortcode. Cualquier atributo extra (<code>[vcs id="1" color="rojo"]</code>) llega al PHP como <code>$atts</code>.</p>';
		echo '<p class="description">Atajo: <code>Ctrl/Cmd + S</code> guarda desde el editor.</p>';
		echo '<p class="description">Emergencia: si algo se rompe, agrega <code>define( \'VCS_SAFE_MODE\', true );</code> en wp-config.php y todos los bloques se apagan.</p>';
	}

	public static function columns( $cols ) {
		return array(
			'cb'         => isset( $cols['cb'] ) ? $cols['cb'] : '',
			'title'      => 'Bloque',
			'vcs_active' => 'Estado',
			'vcs_where'  => 'Dónde aparece',
			'vcs_langs'  => 'Código',
			'vcs_short'  => 'Shortcode',
			'date'       => 'Fecha',
		);
	}

	public static function column( $col, $id ) {
		$c = VCS_Blocks::cfg( $id );
		switch ( $col ) {
			case 'vcs_active':
				$on  = '1' === (string) $c['active'] && 'publish' === get_post_status( $id );
				$err = (string) get_post_meta( $id, '_vcs_error', true );
				$url = wp_nonce_url( admin_url( 'admin-post.php?action=vcs_toggle&id=' . (int) $id . '&to=' . ( $on ? '0' : '1' ) ), 'vcs_toggle_' . (int) $id );
				echo '<a class="vcs-switch ' . ( $on ? 'is-on' : 'is-off' ) . '" href="' . esc_url( $url ) . '" title="Clic para ' . ( $on ? 'desactivar' : 'activar' ) . '"><i></i><span>' . ( $on ? 'Activo' : 'Apagado' ) . '</span></a>';
				if ( '' !== $err ) {
					echo '<div class="vcs-badge-err" title="' . esc_attr( $err ) . '">⚠ con error</div>';
				}
				break;
			case 'vcs_where':
				$locs = VCS_Blocks::locations();
				$l    = isset( $locs[ $c['location'] ] ) ? $locs[ $c['location'] ][0] : $c['location'];
				echo '<strong>' . esc_html( $l ) . '</strong>';
				if ( 'custom' === $c['location'] && '' !== $c['hook'] ) {
					echo '<br><code>' . esc_html( $c['hook'] ) . '</code>';
				}
				if ( ! in_array( $c['location'], array( 'shortcode', 'php_init' ), true ) ) {
					$inc = trim( (string) $c['include'] );
					echo '<br><span class="description">' . esc_html( '' === $inc ? '*' : str_replace( "\n", ', ', $inc ) ) . '</span>';
				}
				break;
			case 'vcs_langs':
				$code = VCS_Blocks::code( $id );
				foreach ( array( 'html' => 'HTML', 'css' => 'CSS', 'js' => 'JS', 'php' => 'PHP' ) as $k => $l ) {
					if ( '' !== trim( $code[ $k ] ) ) {
						echo '<span class="vcs-lang vcs-lang-' . esc_attr( $k ) . '">' . esc_html( $l ) . '</span> ';
					}
				}
				break;
			case 'vcs_short':
				echo '<input type="text" readonly class="vcs-copy" size="14" value="[vcs id=&quot;' . (int) $id . '&quot;]" onclick="this.select()">';
				break;
		}
	}

	public static function row_actions( $actions, $post ) {
		if ( VCS_Blocks::CPT !== $post->post_type ) {
			return $actions;
		}
		unset( $actions['inline hide-if-no-js'] );
		$actions['vcs_log'] = '<a href="' . esc_url( self::log_url( 'html,css,js,php', (string) (int) $post->ID ) ) . '">Descargar registro</a>';
		$actions['vcs_dup'] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=vcs_duplicate&id=' . (int) $post->ID ), 'vcs_duplicate_' . (int) $post->ID ) ) . '">Duplicar</a>';
		return $actions;
	}

	private static function guard( $action ) {
		if ( ! VCS_Blocks::can() ) {
			wp_die( 'No tienes permiso para hacer esto.', 403 );
		}
		$id = isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0;
		check_admin_referer( $action . '_' . $id );
		return $id;
	}

	private static function back( $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php?post_type=' . VCS_Blocks::CPT ) ) );
		exit;
	}

	public static function do_toggle() {
		$id = self::guard( 'vcs_toggle' );
		if ( $id && VCS_Blocks::CPT === get_post_type( $id ) ) {
			VCS_Blocks::set_active( $id, isset( $_GET['to'] ) && '1' === $_GET['to'] );
		}
		self::back();
	}

	public static function do_duplicate() {
		$id  = self::guard( 'vcs_duplicate' );
		$new = $id ? VCS_Blocks::duplicate( $id ) : 0;
		if ( $new ) {
			wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $new ) );
			exit;
		}
		self::back();
	}

	public static function do_export() {
		if ( ! VCS_Blocks::can() ) {
			wp_die( 'No tienes permiso para hacer esto.', 403 );
		}
		check_admin_referer( 'vcs_export' );
		$json = wp_json_encode( VCS_Blocks::export_all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="code-forge-' . gmdate( 'Ymd-His' ) . '.json"' );
		echo $json;
		exit;
	}

	public static function do_log() {
		if ( ! VCS_Blocks::can() ) {
			wp_die( 'No tienes permiso para hacer esto.', 403 );
		}
		check_admin_referer( 'vcs_log' );
		$types = isset( $_REQUEST['types'] ) ? array_map( 'sanitize_key', explode( ',', (string) wp_unslash( $_REQUEST['types'] ) ) ) : array();
		$raw   = isset( $_REQUEST['ids'] ) ? (string) wp_unslash( $_REQUEST['ids'] ) : 'all';
		$ids   = 'all' === $raw ? 'all' : array_filter( array_map( 'intval', explode( ',', $raw ) ) );
		list( $txt, $n ) = VCS_Blocks::log_text( $ids, $types );
		$tag = $types && count( $types ) < 4 ? implode( '-', array_map( 'sanitize_key', $types ) ) : 'todo';
		if ( is_array( $ids ) && 1 === count( $ids ) ) {
			$tag = sanitize_title( get_the_title( reset( $ids ) ) ) . '-' . $tag;
		}
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="code-forge-registro-' . $tag . '-' . gmdate( 'Ymd-His' ) . '.txt"' );
		echo $txt;
		exit;
	}

	private static function log_url( $types, $ids = 'all' ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=vcs_log&types=' . rawurlencode( $types ) . '&ids=' . rawurlencode( $ids ) ), 'vcs_log' );
	}

	public static function do_import() {
		if ( ! VCS_Blocks::can() ) {
			wp_die( 'No tienes permiso para hacer esto.', 403 );
		}
		check_admin_referer( 'vcs_import' );
		$n = 0;
		if ( ! empty( $_FILES['vcs_file']['tmp_name'] ) && is_uploaded_file( $_FILES['vcs_file']['tmp_name'] ) && (int) $_FILES['vcs_file']['size'] < 5 * MB_IN_BYTES ) {
			$data = json_decode( (string) file_get_contents( $_FILES['vcs_file']['tmp_name'] ), true );
			if ( is_array( $data ) && isset( $data['plugin'] ) && in_array( $data['plugin'], array( 'code-forge', 'vanpururu-code-studio' ), true ) ) {
				$n = VCS_Blocks::import_blocks( $data );
			}
		}
		self::back( array( 'vcs_imported' => $n ) );
	}

	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( VCS_Render::disabled() ) {
			echo '<div class="notice notice-warning"><p><strong>Code Forge:</strong> el modo seguro está activo (<code>VCS_SAFE_MODE</code>), ningún bloque se ejecuta.</p></div>';
		}

		$key = 'vcs_notice_' . get_current_user_id();
		$n   = get_transient( $key );
		if ( $n ) {
			delete_transient( $key );
			if ( 0 === strpos( $n, 'syntax:' ) ) {
				echo '<div class="notice notice-error"><p><strong>Code Forge:</strong> hay un error de sintaxis en el PHP de este bloque. Se guardó tu código, pero el bloque quedó <em>desactivado</em> para no romper el sitio. El detalle está arriba en la pestaña Código.</p></div>';
			}
		}

		if ( isset( $_GET['vcs_imported'] ) ) {
			$k = (int) $_GET['vcs_imported'];
			echo '<div class="notice notice-' . ( $k ? 'success' : 'error' ) . ' is-dismissible"><p>' . ( $k ? 'Se importaron <strong>' . $k . '</strong> bloques. Entraron <strong>apagados</strong>: revísalos y actívalos uno por uno.' : 'No se pudo importar: el archivo no es un respaldo válido de Code Forge.' ) . '</p></div>';
		}

		$s = get_current_screen();
		$editing = $s && 'post' === $s->base && VCS_Blocks::CPT === $s->post_type; // en el editor el detalle ya se ve adentro
		if ( $s && ! $editing && ( self::on_our_screen() || 'dashboard' === $s->id ) ) {
			$bad = get_posts( array(
				'post_type'   => VCS_Blocks::CPT,
				'post_status' => 'publish',
				'numberposts' => 5,
				'meta_query'  => array( array( 'key' => '_vcs_error', 'compare' => 'EXISTS' ) ),
			) );
			foreach ( $bad as $p ) {
				if ( '1' === VCS_Blocks::cfg( $p->ID )['active'] ) {
					continue;
				}
				echo '<div class="notice notice-error"><p><strong>El bloque «' . esc_html( $p->post_title ) . '» se desactivó por un error:</strong> <code>' . esc_html( (string) get_post_meta( $p->ID, '_vcs_error', true ) ) . '</code> <a href="' . esc_url( get_edit_post_link( $p->ID ) ) . '">Abrir bloque</a></p></div>';
			}
		}
	}

	public static function tools_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap vcs-wrap"><h1>Herramientas · Code Forge</h1>';

		echo '<div class="vcs-card"><h2>Respaldo</h2><p>Descarga todos tus bloques en un archivo y vuélvelos a cargar en otro sitio (o después de reinstalar el plugin). <strong>Desinstalar el plugin no borra tus bloques</strong>, pero un respaldo siempre es buena idea.</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=vcs_export' ), 'vcs_export' ) ) . '">Exportar todos los bloques</a></p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'vcs_import' );
		echo '<input type="hidden" name="action" value="vcs_import"><input type="file" name="vcs_file" accept="application/json,.json" required> <button class="button">Importar</button>';
		echo '<p class="description">Los bloques importados entran apagados, para que revises el código antes de ejecutarlo.</p></form></div>';

		echo '<div class="vcs-card"><h2>Descargar registro (.txt)</h2><p>Un archivo de texto con cada bloque así: <code>------ Título ------</code> y su código debajo. Sirve para guardar, leer o pasarle tu código a alguien.</p>';
		echo '<p><strong>Todo junto o por tipo:</strong> ';
		echo '<a class="button button-primary" href="' . esc_url( self::log_url( 'html,css,js,php' ) ) . '">Todo (HTML + CSS + JS + PHP)</a> ';
		foreach ( array( 'html' => 'Solo HTML', 'css' => 'Solo CSS', 'js' => 'Solo JS', 'php' => 'Solo PHP' ) as $k => $v ) {
			echo '<a class="button" href="' . esc_url( self::log_url( $k ) ) . '">' . esc_html( $v ) . '</a> ';
		}
		echo '</p>';
		$blocks = get_posts( array( 'post_type' => VCS_Blocks::CPT, 'post_status' => array( 'publish', 'draft', 'pending', 'private' ), 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		echo '<form id="vcs-logform" method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="vcs_log">';
		wp_nonce_field( 'vcs_log' );
		echo '<p><strong>A tu medida:</strong> marca los tipos y los bloques.</p><p>';
		foreach ( array( 'html' => 'HTML', 'css' => 'CSS', 'js' => 'JS', 'php' => 'PHP' ) as $k => $v ) {
			echo '<label class="vcs-check" style="margin-right:14px"><input type="checkbox" class="vcs-lt" value="' . esc_attr( $k ) . '" checked> ' . esc_html( $v ) . '</label>';
		}
		echo '</p><p><select multiple size="8" class="vcs-lb" style="min-width:320px">';
		foreach ( $blocks as $b ) {
			echo '<option value="' . (int) $b->ID . '" selected>' . esc_html( '' !== $b->post_title ? $b->post_title : '#' . $b->ID ) . '</option>';
		}
		echo '</select></p><input type="hidden" name="types" class="vcs-types"><input type="hidden" name="ids" class="vcs-ids">';
		echo '<p><button class="button button-primary">Descargar selección</button> <span class="description">Ctrl/Cmd + clic para elegir varios bloques.</span></p></form>';
		echo "<script>(function(){var f=document.getElementById('vcs-logform');if(!f){return;}f.addEventListener('submit',function(){var t=[].map.call(f.querySelectorAll('.vcs-lt:checked'),function(x){return x.value;});f.querySelector('.vcs-types').value=t.join(',');var o=[].map.call(f.querySelectorAll('.vcs-lb option:checked'),function(x){return x.value;});f.querySelector('.vcs-ids').value=o.join(',')||'0';});})();</script>";
		echo '<p class="description">También puedes bajar un solo bloque con «Descargar registro» en la lista de bloques.</p></div>';

		echo '<div class="vcs-card"><h2>Reglas de «Mostrar en»</h2><table class="widefat striped vcs-rules"><tbody>';
		$rules = array(
			'*'                  => 'Todo el sitio',
			'home / blog'        => 'Portada (estática o de entradas) / página de entradas',
			'page / post'        => 'Cualquier página / cualquier entrada',
			'singular / archive' => 'Cualquier contenido individual / cualquier archivo',
			'search / 404'       => 'Resultados de búsqueda / página no encontrada',
			'shop cart checkout account product product_cat' => 'Páginas de WooCommerce',
			'id:12'              => 'La página o entrada con ese ID',
			'slug:contacto'      => 'La página o entrada con ese slug',
			'type:product'       => 'Un tipo de contenido (entrada individual o archivo)',
			'template:x.php'     => 'Páginas con esa plantilla',
			'/tienda/*'          => 'Por ruta de URL (admite *)',
			'contains:utm_'      => 'URLs que contengan ese texto',
			'role:administrator' => 'Usuarios con ese rol',
			'mobile'             => 'Dispositivos móviles (ojo con cachés de página)',
		);
		foreach ( $rules as $k => $v ) {
			echo '<tr><td><code>' . esc_html( $k ) . '</code></td><td>' . esc_html( $v ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<div class="vcs-card"><h2>Seguridad</h2><ul class="ul-disc">';
		echo '<li>Solo administradores (con <code>unfiltered_html</code>) pueden crear o editar bloques.</li>';
		echo '<li>El PHP se revisa antes de guardar. Si tiene un error de sintaxis, el bloque queda apagado.</li>';
		echo '<li>Si un bloque provoca un error en el sitio, se apaga solo (cuarentena) y verás el motivo aquí.</li>';
		echo '<li><code>define( \'VCS_SAFE_MODE\', true );</code> en wp-config.php apaga todos los bloques. <code>define( \'VCS_DISABLE_PHP\', true );</code> apaga solo el PHP.</li>';
		echo '<li><code>define( \'VCS_DISABLE_FILE_VIEWER\', true );</code> desactiva el visor de archivos del inspector.</li>';
		echo '</ul></div>';

		echo '</div>';
	}
}
