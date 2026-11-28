(function ($) {
	'use strict';

	var cfg = window.vcsEditor || {};
	var editors = {};
	var TYPES = {
		html: 'application/x-httpd-php',
		css: 'text/css',
		js: 'text/javascript',
		php: 'application/x-httpd-php-open'
	};

	var EXAMPLES = {
		banner: {
			location: 'before_content',
			html: '<div class="aviso">\n  <strong><?php echo esc_html( $saludo ); ?>.</strong>\n  Hoy es <?php echo esc_html( date_i18n( \'l j \\d\\e F\' ) ); ?> en {{site_name}}.\n  <button type="button" class="aviso-cerrar">Cerrar</button>\n</div>',
			css: '.aviso{display:flex;gap:10px;align-items:center;justify-content:center;padding:12px 16px;margin:0 0 20px;background:#e6fbf5;border:1px solid #1fc8ae;border-radius:12px;color:#0b3d37}\n.aviso button{border:0;background:#0d9f86;color:#fff;border-radius:999px;padding:4px 12px;cursor:pointer}',
			js: "document.querySelectorAll('.aviso-cerrar').forEach(function (b) {\n  b.addEventListener('click', function () {\n    b.closest('.aviso').remove();\n  });\n});",
			php: "// Esta pestaña corre primero; sus variables quedan disponibles en el HTML.\n$hora = (int) current_time( 'G' );\n$saludo = $hora < 12 ? 'Buenos días' : ( $hora < 20 ? 'Buenas tardes' : 'Buenas noches' );"
		},
		layout: {
			location: 'full_page',
			html: '<header class="mi-header">\n  <a href="{{site_url}}">{{site_name}}</a>\n</header>\n<main class="mi-main">\n  {{content}}\n</main>\n<footer class="mi-footer">© <?php echo esc_html( gmdate( \'Y\' ) ); ?> {{site_name}}</footer>',
			css: 'body{margin:0;font-family:system-ui,sans-serif;color:#10302b}\n.mi-header{padding:18px 28px;background:#0d9f86}\n.mi-header a{color:#fff;font-weight:700;font-size:20px;text-decoration:none}\n.mi-main{max-width:1000px;margin:0 auto;padding:32px 20px}\n.mi-footer{padding:20px;text-align:center;background:#e6fbf5}',
			js: '',
			php: ''
		},
		woo: {
			location: 'custom',
			hook: 'woocommerce_before_cart',
			html: '<div class="aviso-carrito">\n  <?php if ( function_exists( \'WC\' ) && WC()->cart ) : ?>\n    Llevas <strong><?php echo (int) WC()->cart->get_cart_contents_count(); ?></strong> productos en el carrito.\n  <?php endif; ?>\n</div>',
			css: '.aviso-carrito{padding:12px 16px;margin-bottom:18px;background:#e6fbf5;border-radius:10px;border:1px solid #1fc8ae}',
			js: '',
			php: ''
		}
	};

	function val(k) {
		return editors[k] ? editors[k].getValue() : ($('#vcs_' + k).val() || '');
	}

	function setVal(k, v) {
		if (editors[k]) { editors[k].setValue(v); } else { $('#vcs_' + k).val(v); }
	}

	function updateDots() {
		$('.vcs-tab').each(function () {
			var k = $(this).data('tab');
			$(this).toggleClass('has-code', $.trim(val(k)) !== '');
		});
	}

	function showTab(k) {
		$('.vcs-tab').removeClass('is-active').filter('[data-tab="' + k + '"]').addClass('is-active');
		$('.vcs-pane').removeClass('is-active').filter('[data-pane="' + k + '"]').addClass('is-active');
		if (editors[k]) { editors[k].refresh(); editors[k].focus(); }
		try { sessionStorage.setItem('vcs_tab', k); } catch (e) {}
	}

	function save() {
		var $btn = $('#publish');
		if ($btn.length) { $btn.trigger('click'); }
	}

	function initEditors() {
		$.each(TYPES, function (k, type) {
			var ta = document.getElementById('vcs_' + k);
			var s = cfg.settings && cfg.settings[type];
			if (!ta || !s || !window.wp || !wp.codeEditor) { return; }
			var o = $.extend(true, {}, s);
			o.codemirror = $.extend({}, o.codemirror, {
				lineNumbers: true,
				indentUnit: 2,
				tabSize: 2,
				indentWithTabs: true,
				lint: false,
				gutters: ['CodeMirror-linenumbers'],
				extraKeys: { 'Ctrl-S': save, 'Cmd-S': save, 'Esc': exitFs }
			});
			o.csslint = false; o.jshint = false; o.htmlhint = false;
			var inst = wp.codeEditor.initialize(ta, o);
			editors[k] = inst.codemirror;
			editors[k].on('change', updateDots);
		});
	}

	function exitFs() {
		$('#vcs-editor').removeClass('vcs-fullscreen');
		$('body').removeClass('vcs-fs-on');
		refreshAll();
	}
	function refreshAll() {
		$.each(editors, function (k, ed) { ed.refresh(); });
	}

	function syncLocation() {
		var loc = $('#vcs_location').val();
		$('#vcs-loc-desc').text($('#vcs_location option:selected').data('desc') || '');
		$('[data-for="custom"]').toggle(loc === 'custom');
		$('[data-for="php_init"]').toggle(loc === 'php_init');
		$('[data-for="rules"]').toggle(loc !== 'shortcode');
	}

	$(function () {
		var $ed = $('#vcs-editor');
		if (!$ed.length) { return; }

		initEditors();

		var start = 'html';
		try { start = sessionStorage.getItem('vcs_tab') || ''; } catch (e) {}
		if (!TYPES[start]) { start = ''; }
		if (!start) {
			$.each(['html', 'php', 'css', 'js'], function (i, k) {
				if (!start && $.trim(val(k)) !== '') { start = k; }
			});
		}
		showTab(start || 'html');
		updateDots();

		$('.vcs-tab').on('click', function () { showTab($(this).data('tab')); });

		$('.vcs-fs').on('click', function () {
			var on = !$ed.hasClass('vcs-fullscreen');
			$ed.toggleClass('vcs-fullscreen', on);
			$('body').toggleClass('vcs-fs-on', on);
			refreshAll();
		});
		$(document).on('keydown', function (e) { if (e.key === 'Escape' && $ed.hasClass('vcs-fullscreen')) { exitFs(); } });

		$('#vcs-example').on('change', function () {
			var ex = EXAMPLES[$(this).val()];
			$(this).val('');
			if (!ex) { return; }
			var has = false;
			$.each(TYPES, function (k) { if ($.trim(val(k)) !== '') { has = true; } });
			if (has && !window.confirm('Esto reemplaza el código actual de las 4 pestañas con el ejemplo. ¿Continuar?')) { return; }
			$.each(['html', 'css', 'js', 'php'], function (i, k) { setVal(k, ex[k] || ''); });
			$('#vcs_location').val(ex.location || 'shortcode');
			if (ex.hook) { $('#vcs_hook').val(ex.hook); }
			syncLocation();
			updateDots();
			if (!$('#title').val()) { $('#title').val('Ejemplo').trigger('input'); }
		});

		$('#vcs_location').on('change', syncLocation);
		syncLocation();

		$('.vcs-chip').on('click', function () {
			var $t = $('#' + $(this).parent().data('target'));
			var v = $.trim($t.val());
			var add = $(this).text();
			if (add === '*' || v === '*' || v === '') { $t.val(add); return; }
			if (('\n' + v + '\n').indexOf('\n' + add + '\n') === -1) { $t.val(v + '\n' + add); }
		});
	});
})(jQuery);
