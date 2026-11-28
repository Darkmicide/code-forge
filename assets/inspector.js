(function ($) {
	'use strict';

	var C = window.vcsInsp || {};
	var R = null;              // resultado de la última inspección
	var cms = {};              // editores de solo lectura por pestaña
	var parsedDoc = null;
	var current = 'html';
	var viewer = null;

	function el(tag, p, kids) {
		var n = document.createElement(tag), k;
		if (p) {
			for (k in p) {
				if (!Object.prototype.hasOwnProperty.call(p, k) || p[k] == null) { continue; }
				if (k === 'class') { n.className = p[k]; }
				else if (k === 'text') { n.textContent = p[k]; }
				else if (k.slice(0, 2) === 'on') { n.addEventListener(k.slice(2), p[k]); }
				else { n.setAttribute(k, p[k]); }
			}
		}
		(kids || []).forEach(function (c) {
			if (c == null) { return; }
			n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return n;
	}

	function fmtBytes(b) {
		if (b > 1048576) { return (b / 1048576).toFixed(1) + ' MB'; }
		if (b > 1024) { return Math.round(b / 1024) + ' KB'; }
		return b + ' B';
	}

	function post(action, data) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', C.nonce);
		Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
		return fetch(C.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
	}

	function cm(container, value, mode) {
		var ed = wp.CodeMirror(container, {
			value: value || '',
			mode: mode || 'text/plain',
			lineNumbers: true,
			readOnly: true,
			lineWrapping: false,
			viewportMargin: 30
		});
		return ed;
	}

	function fileLink(path, line, label) {
		return el('a', { href: '#', class: 'vcs-file', 'data-file': path, 'data-line': line || '', text: label || path + (line ? ':' + line : '') });
	}

	function table(head, rows, cls) {
		var t = el('table', { class: 'widefat striped vcs-t ' + (cls || '') });
		t.appendChild(el('thead', null, [el('tr', null, head.map(function (h) { return el('th', { text: h }); }))]));
		var tb = el('tbody');
		rows.forEach(function (r) {
			tb.appendChild(el('tr', null, r.map(function (c) { return el('td', null, [c == null ? '' : (c.nodeType ? c : String(c))]); })));
		});
		t.appendChild(tb);
		return t;
	}

	function card(title, body, note) {
		return el('section', { class: 'vcs-card' }, [el('h3', { text: title }), note ? el('p', { class: 'description', text: note }) : null].concat(body));
	}

	function badge(text, cls) { return el('span', { class: 'vcs-bdg ' + (cls || ''), text: text }); }

	function parsed() {
		if (!parsedDoc) { parsedDoc = new DOMParser().parseFromString(R.html, 'text/html'); }
		return parsedDoc;
	}

	function newBlock(title, parts) {
		var f = el('form', { method: 'post', action: C.post, style: 'display:none' });
		var add = function (k, v) { f.appendChild(el('input', { type: 'hidden', name: k, value: v })); };
		add('action', 'vcs_new_from'); add('nonce', C.nonceNew); add('title', title);
		['html', 'css', 'js'].forEach(function (k) { add(k, parts[k] || ''); });
		document.body.appendChild(f);
		f.submit();
	}

	var VOID = /^(area|base|br|col|embed|hr|img|input|link|meta|param|source|track|wbr)$/i;

	function prettyHtml(src) {
		var keep = [];
		var stash = function (m) { keep.push(m); return '\u0001' + (keep.length - 1) + '\u0002'; };
		src = src.replace(/<(script|style|pre|textarea)\b[\s\S]*?<\/\1\s*>/gi, stash).replace(/<!--[\s\S]*?-->/g, stash);
		var toks = src.match(/<(?:"[^"]*"|'[^']*'|[^'">])*>|[^<]+/g) || [];
		var out = [], ind = 0, i, t, pad = function (n) { return new Array(Math.max(n, 0) + 1).join('  '); };

		for (i = 0; i < toks.length; i++) {
			t = toks[i];
			if (t.charAt(0) !== '<') {
				t = t.replace(/\s+/g, ' ').trim();
				if (t) { out.push(pad(ind) + t); }
				continue;
			}
			if (/^<\//.test(t)) { ind--; out.push(pad(ind) + t); continue; }
			var name = (t.match(/^<\s*([a-zA-Z][^\s\/>]*)/) || [])[1];
			if (!name || /^<!/.test(t) || /\/>$/.test(t) || VOID.test(name)) { out.push(pad(ind) + t); continue; }
			// <a>texto</a> en una sola línea
			var nx = toks[i + 1], nn = toks[i + 2];
			if (nx && nx.charAt(0) !== '<' && nn && new RegExp('^</' + name + '\\s*>$', 'i').test(nn) && nx.length < 140) {
				out.push(pad(ind) + t + nx.replace(/\s+/g, ' ').trim() + nn);
				i += 2;
				continue;
			}
			out.push(pad(ind) + t);
			ind++;
		}
		return out.join('\n').replace(/\u0001(\d+)\u0002/g, function (m, n) { return keep[+n]; });
	}

	var TABS = [['html', 'HTML'], ['css', 'CSS'], ['js', 'JS'], ['php', 'PHP y servidor'], ['tree', 'Estructura'], ['meta', 'Metadatos'], ['file', 'Visor de archivos']];

	var builders = {}, built = {};

	function activate(k) {
		current = k;
		if (!built[k] && builders[k]) { built[k] = true; builders[k](); }
		$('#vcs-itabs .vcs-tab').removeClass('is-active').filter('[data-tab="' + k + '"]').addClass('is-active');
		$('#vcs-panes .vcs-ipane').removeClass('is-active').filter('[data-pane="' + k + '"]').addClass('is-active');
		Object.keys(cms).forEach(function (n) { if (cms[n] && cms[n].refresh) { cms[n].refresh(); } });
		if (viewer) { viewer.refresh(); }
	}

	function status(msg, kind) {
		var $s = $('#vcs-status');
		if (!msg) { $s.attr('hidden', true); return; }
		$s.removeAttr('hidden').attr('class', 'vcs-status ' + (kind || '')).empty().append(msg.nodeType ? msg : document.createTextNode(msg));
	}

	function buildHtml(pane) {
		var pretty = true;
		var box = el('div', { class: 'vcs-cmbox' });
		var count = el('span', { class: 'description' });
		var q = el('input', { type: 'search', placeholder: 'Buscar en el HTML…', class: 'vcs-q' });
		var pos = 0, ed;

		function load() {
			var v = pretty ? prettyHtml(R.html) : R.html;
			ed.setValue(v);
			count.textContent = v.split('\n').length.toLocaleString('es') + ' líneas · ' + fmtBytes(R.bytes);
		}
		function find(dir) {
			var s = q.value.toLowerCase();
			if (!s) { return; }
			var text = ed.getValue().toLowerCase();
			var idx = dir > 0 ? text.indexOf(s, pos) : text.lastIndexOf(s, Math.max(pos - s.length - 1, 0));
			if (idx < 0) { idx = dir > 0 ? text.indexOf(s) : text.lastIndexOf(s); }
			if (idx < 0) { count.textContent = 'Sin resultados'; return; }
			var a = ed.posFromIndex(idx), b = ed.posFromIndex(idx + s.length);
			ed.setSelection(a, b);
			ed.scrollIntoView({ from: a, to: b }, 140);
			pos = dir > 0 ? idx + s.length : idx;
		}

		var bar = el('div', { class: 'vcs-toolbar' }, [
			el('label', { class: 'vcs-check' }, [el('input', { type: 'checkbox', checked: 'checked', onchange: function (e) { pretty = e.target.checked; load(); } }), ' Ordenar con sangrías']),
			q,
			el('button', { type: 'button', class: 'button', text: '▲', title: 'Anterior', onclick: function () { find(-1); } }),
			el('button', { type: 'button', class: 'button', text: '▼', title: 'Siguiente', onclick: function () { find(1); } }),
			el('button', { type: 'button', class: 'button', text: 'Copiar todo', onclick: function () { navigator.clipboard && navigator.clipboard.writeText(ed.getValue()); } }),
			el('button', { type: 'button', class: 'button', text: 'Crear bloque con la selección', title: 'Selecciona un trozo de HTML y lo convierte en un bloque nuevo (apagado)', onclick: function () {
				var sel = ed.getSelection();
				if (!sel) { window.alert('Primero selecciona en el código el trozo de HTML que quieres convertir en bloque.'); return; }
				newBlock('Bloque desde ' + (R.url || 'inspector'), { html: sel });
			} }),
			count
		]);
		q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); find(e.shiftKey ? -1 : 1); } });

		pane.appendChild(bar);
		pane.appendChild(box);
		ed = cm(box, '', 'htmlmixed');
		cms.html = ed;
		load();
		if (R.truncated) { pane.insertBefore(el('p', { class: 'notice notice-warning inline', text: 'La página es muy grande: se muestran solo los primeros 3 MB.' }), bar); }
	}

	function norm(u) { return String(u || '').replace(/^https?:/, '').split('?')[0].split('#')[0]; }

	function collect(kind) {
		var doc = parsed(), items = [], assets = (R.php && R.php.assets && R.php.assets[kind === 'css' ? 'styles' : 'scripts']) || [];
		var find = function (url) {
			var n = norm(url), i;
			for (i = 0; i < assets.length; i++) { if (norm(assets[i].src) === n) { return assets[i]; } }
			return null;
		};
		var sel = kind === 'css' ? 'link[rel~="stylesheet"],style' : 'script';
		doc.querySelectorAll(sel).forEach(function (n) {
			var tag = n.tagName.toLowerCase(), where = n.closest('head') ? 'head' : 'body';
			if (tag === 'style' || (tag === 'script' && !n.getAttribute('src'))) {
				var t = n.textContent || '';
				if (kind === 'js' && /^\s*$/.test(t)) { return; }
				items.push({ inline: true, text: t, where: where, label: (n.id ? '#' + n.id : (kind === 'css' ? 'style en línea' : 'script en línea')) + (n.getAttribute('type') && kind === 'js' ? ' (' + n.getAttribute('type') + ')' : ''), size: t.length });
				return;
			}
			var raw = n.getAttribute(tag === 'link' ? 'href' : 'src');
			if (!raw) { return; }
			var abs;
			try { abs = new URL(raw, R.url).href; } catch (e) { abs = raw; }
			var a = find(abs);
			items.push({ url: abs, where: where, label: abs.split('/').pop().split('?')[0] || abs, asset: a, media: n.getAttribute('media') });
		});
		return items;
	}

	function buildAssets(pane, kind) {
		var items = collect(kind);
		var list = el('div', { class: 'vcs-list' });
		var right = el('div', { class: 'vcs-detail' });
		var title = kind === 'css' ? 'hojas de estilo' : 'scripts';
		pane.appendChild(el('p', { class: 'description', text: items.length + ' ' + title + ' en esta página. Haz clic en una para ver su código.' }));
		var wrap = el('div', { class: 'vcs-split' }, [list, right]);
		pane.appendChild(wrap);

		function show(it, node) {
			$(list).find('.vcs-li').removeClass('is-active');
			$(node).addClass('is-active');
			right.innerHTML = '';
			delete cms[kind];
			var info = [];
			if (it.inline) {
				info.push(badge('en línea', 'b-blue'), badge(it.where, ''), badge(fmtBytes(it.size), ''));
			} else {
				info.push(badge(it.asset ? it.asset.h : 'sin handle', 'b-green'));
				if (it.asset && it.asset.ver) { info.push(badge('v' + it.asset.ver, '')); }
				if (it.asset && it.asset.foot) { info.push(badge('footer', '')); }
				if (it.media && it.media !== 'all') { info.push(badge('media: ' + it.media, '')); }
				info.push(badge(it.where, ''));
			}
			right.appendChild(el('div', { class: 'vcs-dhead' }, [el('strong', { text: it.inline ? it.label : it.url })].concat([el('div', { class: 'vcs-bdgs' }, info)])));
			if (it.asset && it.asset.deps && it.asset.deps.length) { right.appendChild(el('p', { class: 'description', text: 'Depende de: ' + it.asset.deps.join(', ') })); }

			var box = el('div', { class: 'vcs-cmbox' });
			var mode = kind === 'css' ? 'css' : 'javascript';

			if (it.inline) {
				var parts = {}; parts[kind] = it.text;
				right.appendChild(el('div', { class: 'vcs-toolbar' }, [el('button', { type: 'button', class: 'button', text: 'Crear bloque con esto', onclick: function () { newBlock((kind === 'css' ? 'CSS' : 'JS') + ' desde ' + (R.url || 'inspector'), parts); } })]));
				right.appendChild(box);
				cms[kind] = cm(box, it.text, mode);
				cms[kind].refresh();
			} else {
				right.appendChild(box);
				box.appendChild(el('p', { class: 'description', text: 'Cargando…' }));
				post('vcs_file', { url: it.url }).then(function (j) {
					box.innerHTML = '';
					if (!j.success) {
						box.appendChild(el('p', { class: 'notice notice-warning inline', text: j.data && j.data.message ? j.data.message : 'No se pudo leer el archivo.' }));
						box.appendChild(el('p', null, [el('a', { href: it.url, target: '_blank', rel: 'noopener', text: 'Abrir la URL en otra pestaña' })]));
						return;
					}
					var d = j.data;
					right.insertBefore(el('p', { class: 'description' }, [fileLink(d.path, '', d.path), ' · ' + fmtBytes(d.size) + ' · ' + d.owner]), box);
					cms[kind] = cm(box, d.content, d.mode);
					cms[kind].refresh();
				}).catch(function () { box.textContent = 'Error de red.'; });
			}
			['before', 'data', 'after'].forEach(function (k) {
				if (it.asset && it.asset[k]) {
					right.appendChild(el('details', { class: 'vcs-extra' }, [el('summary', { text: 'Código que WordPress agrega (' + { before: 'antes', data: 'datos / wp_localize_script', after: 'después' }[k] + ')' }), el('pre', { text: it.asset[k] })]));
				}
			});
		}

		items.forEach(function (it) {
			var li = el('div', { class: 'vcs-li', onclick: function () { show(it, li); } }, [
				el('span', { class: 'vcs-ico', text: it.inline ? '✎' : '🔗' }),
				el('span', { class: 'vcs-lbl' }, [el('strong', { text: it.label }), el('small', { text: it.inline ? fmtBytes(it.size) + ' · ' + it.where : (it.asset ? it.asset.h : (function () { try { return new URL(it.url).host; } catch (e) { return ''; } })()) })])
			]);
			list.appendChild(li);
		});
		if (items.length) { show(items[0], list.firstChild); } else { right.appendChild(el('p', { text: 'No hay ' + title + ' en esta página.' })); }
	}

	function filterable(placeholder, rowsFn, headers, per) {
		var input = el('input', { type: 'search', class: 'vcs-q', placeholder: placeholder });
		var holder = el('div');
		var more = el('button', { type: 'button', class: 'button', hidden: 'hidden' });
		var limit = per || 200, shown = limit;
		function draw() {
			var rows = rowsFn(input.value.toLowerCase());
			holder.innerHTML = '';
			holder.appendChild(table(headers, rows.slice(0, shown)));
			more.hidden = rows.length <= shown;
			more.textContent = 'Mostrar más (' + (rows.length - shown) + ' restantes)';
			cnt.textContent = rows.length + ' resultados';
		}
		var cnt = el('span', { class: 'description' });
		input.addEventListener('input', function () { shown = limit; draw(); });
		more.addEventListener('click', function () { shown += limit; draw(); });
		draw();
		return el('div', null, [el('div', { class: 'vcs-toolbar' }, [input, cnt]), holder, more]);
	}

	function buildPhp(pane) {
		var P = R.php;
		if (!P) {
			pane.appendChild(el('div', { class: 'notice notice-warning inline' }, [el('p', { text: 'No se pudieron recoger los datos de PHP de esta página. Suele pasar si la plantilla no llama a wp_footer(), si hay un plugin de caché que devolvió una copia guardada, o si la página redirigió a otra dirección. El HTML, CSS y JS sí se muestran.' })]));
			return;
		}

		var tpl = [];
		tpl.push(el('p', null, ['Plantilla que se usó: ', fileLink(P.template.final, '', P.template.final || '(desconocida)')]));
		if (P.template.hierarchy && P.template.hierarchy !== P.template.final) {
			tpl.push(el('p', { class: 'description' }, ['WordPress había elegido ', fileLink(P.template.hierarchy, '', P.template.hierarchy), ' y otro código la cambió.']));
		}
		if (P.template.vcs_block) { tpl.push(el('p', null, [badge('Code Forge', 'b-green'), ' La plantilla fue reemplazada por el bloque #' + P.template.vcs_block + '.'])); }
		tpl.push(el('p', null, ['Tema: ', el('strong', { text: P.theme.name + ' ' + P.theme.version }), P.theme.parent ? ' (tema hijo de «' + P.theme.parent + '»)' : '']));
		tpl.push(el('p', null, ['Constructor: '].concat(P.builder.map(function (b) { return badge(b, 'b-blue'); }))));
		tpl.push(el('p', { class: 'description', text: 'WordPress ' + P.wp + ' · PHP ' + P.php + ' · ' + P.stats.queries + ' consultas · ' + P.stats.memory_mb + ' MB · ' + P.stats.time + ' s' }));
		pane.appendChild(card('Resumen', tpl));

		var ctx = [];
		var on = Object.keys(P.request.conditions).filter(function (k) { return P.request.conditions[k]; });
		ctx.push(el('p', null, ['Se cumple: '].concat(on.length ? on.map(function (k) { return badge(k + '()', 'b-green'); }) : ['nada especial'])));
		if (P.post) {
			ctx.push(el('p', null, [el('strong', { text: P.post.title }), ' · ' + P.post.type + ' #' + P.post.id + ' · ' + P.post.status + (P.post.template ? ' · plantilla de página: ' + P.post.template : '') + ' · modificado ' + P.post.modified]));
		} else if (P.queried && P.queried.type) {
			ctx.push(el('p', { text: 'Objeto consultado: ' + P.queried.type + (P.queried.name ? ' (' + P.queried.name + ')' : '') }));
		}
		pane.appendChild(card('Qué es esta página para WordPress', ctx));

		pane.appendChild(card('Bloques de Code Forge que se ejecutaron aquí', [P.blocks && P.blocks.length ? table(['Bloque', 'Dónde', 'Tiempo'], P.blocks.map(function (b) {
			return [el('a', { href: 'post.php?post=' + b.id + '&action=edit', text: b.title + ' (#' + b.id + ')' }), b.location, b.ms + ' ms'];
		})) : el('p', { class: 'description', text: 'Ninguno en esta página.' })]));

		var tf = P.files.theme || [];
		pane.appendChild(card('Archivos del tema que se cargaron (' + tf.length + ')', [tf.length ? el('ul', { class: 'vcs-files' }, tf.map(function (f) { return el('li', null, [fileLink(f)]); })) : el('p', { text: 'Ninguno.' })], 'Haz clic en uno para leerlo en el visor.'));

		var pf = P.files.plugins || {};
		pane.appendChild(card('Plugins activos (' + P.plugins.length + ')', [table(['Plugin', 'Versión', 'Archivos PHP cargados en esta página'], P.plugins.map(function (p) {
			var slug = p.file.split('/')[0];
			return [p.name, p.version, pf[slug] || 0];
		}))]));

		pane.appendChild(card('Shortcodes', [filterable('Filtrar shortcodes…', function (q) {
			return P.shortcodes.filter(function (s) { return !q || (s[0] + s[1] + s[4]).toLowerCase().indexOf(q) > -1; }).sort(function (a, b) { return b[5] - a[5]; }).map(function (s) {
				return [s[5] ? badge('usado ×' + s[5], 'b-green') : '', el('code', { text: s[0] }), s[1], s[2] ? fileLink(s[2], s[3]) : '', s[4]];
			});
		}, ['Uso', 'Shortcode', 'Función', 'Archivo', 'Origen'], 100)], 'Los marcados «usado» aparecen en el contenido de esta página. No se listan los shortcodes del núcleo que no se usan.'));

		pane.appendChild(card('Hooks conectados por el tema y los plugins (' + P.hooks.length + ')', [filterable('Filtrar por hook, función, archivo u origen… (ej: wp_head, woocommerce_, theme:)', function (q) {
			return P.hooks.filter(function (h) { return !q || (h[0] + ' ' + h[2] + ' ' + h[3] + ' ' + h[5]).toLowerCase().indexOf(q) > -1; }).map(function (h) {
				return [el('code', { text: h[0] }), h[1], h[2], h[3] ? fileLink(h[3], h[4]) : '', h[5]];
			});
		}, ['Hook', 'Prioridad', 'Función', 'Archivo', 'Origen'], 150)], 'Aquí ves quién se mete en cada parte de la página. No se muestran los hooks del núcleo de WordPress.'));

		var arows = [];
		P.assets.styles.forEach(function (a) { arows.push(['CSS', a.h, a.src, a.deps.join(', '), a.ver]); });
		P.assets.scripts.forEach(function (a) { arows.push([a.foot ? 'JS (footer)' : 'JS', a.h, a.src, a.deps.join(', '), a.ver]); });
		pane.appendChild(card('Recursos registrados con wp_enqueue (' + arows.length + ')', [filterable('Filtrar por handle o URL…', function (q) {
			return arows.filter(function (r) { return !q || (r[1] + r[2]).toLowerCase().indexOf(q) > -1; });
		}, ['Tipo', 'Handle', 'URL', 'Depende de', 'Versión'], 150)]));
	}

	function treeNode(n) {
		var label = el('span', { class: 'vcs-tn' }, [el('code', { text: n.t }), n.a ? el('small', { text: ' ' + n.a }) : null, n.txt ? el('em', { text: ' “' + n.txt + '”' }) : null]);
		if (n.c && n.c.length) {
			var d = el('details', { open: 'open' }, [el('summary', null, [label])]);
			var ul = el('ul');
			n.c.forEach(function (c) { ul.appendChild(el('li', null, [treeNode(c)])); });
			d.appendChild(ul);
			return d;
		}
		return label;
	}

	function buildTree(pane) {
		var P = R.php;
		if (!P || !P.structure || !P.structure.tree.length) {
			pane.appendChild(el('p', { class: 'description', text: 'Esta página no tiene una estructura de shortcodes, bloques o elementos que mostrar (o no es una página individual).' }));
			if (P && P.post && P.post.excerpt) { pane.appendChild(card('Contenido guardado (primeros caracteres)', [el('pre', { class: 'vcs-pre', text: P.post.excerpt })])); }
			return;
		}
		pane.appendChild(el('p', null, ['Tipo de estructura: ', badge(P.structure.type, 'b-blue'), ' · Constructor: ', badge(P.builder.join(', '), 'b-green')]));
		var ul = el('ul', { class: 'vcs-tree' });
		P.structure.tree.forEach(function (n) { ul.appendChild(el('li', null, [treeNode(n)])); });
		pane.appendChild(ul);
		if (P.post && P.post.excerpt) { pane.appendChild(el('details', { class: 'vcs-extra' }, [el('summary', { text: 'Ver el contenido guardado sin procesar (primeros caracteres)' }), el('pre', { class: 'vcs-pre', text: P.post.excerpt })])); }
	}

	function buildMeta(pane) {
		var P = R.php;
		if (!P || !P.meta || !P.meta.length) {
			pane.appendChild(el('p', { class: 'description', text: 'No hay metadatos que mostrar (la página no es una entrada individual).' }));
			return;
		}
		pane.appendChild(el('p', { class: 'description', text: 'Datos guardados junto a esta página. Aquí los constructores guardan su configuración (por ejemplo _wpb_vc_js_status o _elementor_data).' }));
		pane.appendChild(filterable('Filtrar metadatos…', function (q) {
			return P.meta.filter(function (m) { return !q || (m.k + m.v).toLowerCase().indexOf(q) > -1; }).map(function (m) { return [el('code', { text: m.k }), fmtBytes(m.size), m.v]; });
		}, ['Clave', 'Tamaño', 'Valor (inicio)'], 150));
	}

	var fileBox, fileHead, filePath;

	function buildFile(pane) {
		if (!C.viewer) {
			pane.appendChild(el('p', { class: 'notice notice-warning inline', text: 'El visor de archivos está desactivado en este sitio.' }));
			return;
		}
		filePath = el('input', { type: 'text', class: 'vcs-q vcs-pathin', placeholder: 'Ruta de un archivo, ej: wp-content/themes/mi-tema/header.php', onkeydown: function (e) { if (e.key === 'Enter') { openFile(filePath.value); } } });
		fileHead = el('div', { class: 'vcs-dhead' }, [el('span', { class: 'description', text: 'Elige un archivo desde «PHP y servidor» o escribe su ruta. Es solo lectura.' })]);
		fileBox = el('div', { class: 'vcs-cmbox' });
		pane.appendChild(el('div', { class: 'vcs-toolbar' }, [filePath, el('button', { type: 'button', class: 'button button-primary', text: 'Abrir', onclick: function () { openFile(filePath.value); } })]));
		pane.appendChild(fileHead);
		pane.appendChild(fileBox);
		viewer = cm(fileBox, '', 'text/plain');
	}

	function openFile(path, line) {
		if (!C.viewer || !path) { return; }
		activate('file');
		fileHead.innerHTML = '';
		fileHead.appendChild(el('span', { class: 'description', text: 'Cargando…' }));
		post('vcs_file', { path: path }).then(function (j) {
			fileHead.innerHTML = '';
			if (!j.success) {
				fileHead.appendChild(el('span', { class: 'vcs-bad', text: j.data && j.data.message ? j.data.message : 'No se pudo abrir.' }));
				return;
			}
			var d = j.data;
			filePath.value = d.path;
			fileHead.appendChild(el('strong', { text: d.path }));
			fileHead.appendChild(el('div', { class: 'vcs-bdgs' }, [badge(d.owner, 'b-green'), badge(fmtBytes(d.size), ''), badge(d.mtime, '')]));
			viewer.setOption('mode', d.mode);
			viewer.setValue(d.content);
			viewer.refresh();
			if (line) {
				var ln = Math.max(0, parseInt(line, 10) - 1);
				viewer.setCursor({ line: ln, ch: 0 });
				viewer.scrollIntoView({ line: ln, ch: 0 }, 200);
				viewer.addLineClass(ln, 'background', 'vcs-hl');
			}
			window.scrollTo({ top: $('#vcs-result').offset().top - 40, behavior: 'smooth' });
		}).catch(function () { fileHead.textContent = 'Error de red.'; });
	}

	function saveText(name, text) {
		var a = document.createElement('a');
		a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }));
		a.download = name;
		document.body.appendChild(a); a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); document.body.removeChild(a); }, 500);
	}

	function sec(title, body) { return '------ ' + title + ' ------\n' + String(body).replace(/\s+$/, '') + '\n\n'; }

	function readInto(label, req, fallback) {
		return post('vcs_file', req).then(function (j) {
			return sec(label, j.success ? j.data.content : '(' + fallback + ')');
		}).catch(function () { return sec(label, '(' + fallback + ')'); });
	}

	function isLocal(u) {
		try { return new URL(u, location.href).host === location.host; } catch (e) { return false; }
	}

	function buildLog(kind, progress) {
		var kinds = kind === 'all' ? ['html', 'css', 'js', 'php'] : [kind];
		var tag = function (k) { return kinds.length > 1 ? '[' + k.toUpperCase() + '] ' : ''; };
		var jobs = [];

		if (kinds.indexOf('html') > -1) {
			jobs.push(function () { return Promise.resolve(sec(tag('html') + 'HTML de la página', R.html || '')); });
		}
		['css', 'js'].forEach(function (k) {
			if (kinds.indexOf(k) < 0) { return; }
			collect(k).forEach(function (it) {
				if (it.inline) {
					jobs.push(function () { return Promise.resolve(sec(tag(k) + it.label + ' (en línea, ' + it.where + ')', it.text)); });
				} else {
					jobs.push(isLocal(it.url)
						? function () { return readInto(tag(k) + it.url, { url: it.url }, 'no legible: ' + it.url); }
						: function () { return Promise.resolve(sec(tag(k) + it.url, '(archivo externo: ' + it.url + ')')); });
				}
			});
		});
		if (kinds.indexOf('php') > -1 && R.php) {
			var files = (R.php.files && R.php.files.theme) || [];
			jobs.push(function () { return Promise.resolve(sec(tag('php') + 'Plantilla usada', R.php.template.final || '(desconocida)')); });
			files.slice(0, 80).forEach(function (f) {
				jobs.push(function () { return readInto(tag('php') + f, { path: f }, 'no se pudo leer'); });
			});
		}

		var out = '==============================================================\n' +
			' CODE FORGE · REGISTRO DE PÁGINA · Creado por Darkmicide\n' +
			' URL: ' + R.url + '\n Fecha: ' + new Date().toISOString() + '\n Incluye: ' + kinds.join(', ').toUpperCase() + '\n' +
			'==============================================================\n\n';
		var results = new Array(jobs.length), next = 0, done = 0, running = 0, LIMIT = 6;
		return new Promise(function (resolve) {
			if (!jobs.length) { resolve(out); return; }
			(function pump() {
				while (running < LIMIT && next < jobs.length) {
					(function (n) {
						running++;
						jobs[n]().then(function (t) { results[n] = t; }, function () { results[n] = ''; }).then(function () {
							running--; done++;
							progress(done, jobs.length);
							if (done === jobs.length) { resolve(out + results.join('')); } else { pump(); }
						});
					})(next++);
				}
			})();
		});
	}

	function buildLogBar() {
		var bar = $('#vcs-logbar').empty().removeAttr('hidden');
		bar.append(el('strong', { text: 'Descargar registro de esta página (.txt): ' }));
		[['all', 'Todo'], ['html', 'Solo HTML'], ['css', 'Solo CSS'], ['js', 'Solo JS'], ['php', 'Solo PHP del tema']].forEach(function (b) {
			var btn = el('button', { type: 'button', class: 'button', text: b[1] });
			btn.addEventListener('click', function () {
				var old = btn.textContent;
				$(bar).find('button').prop('disabled', true);
				buildLog(b[0], function (n, t) { btn.textContent = n + '/' + t + '…'; }).then(function (txt) {
					var host = 'pagina';
					try { host = new URL(R.url).pathname.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'portada'; } catch (e) {}
					saveText('code-forge-pagina-' + host + '-' + b[0] + '.txt', txt);
					btn.textContent = old;
					$(bar).find('button').prop('disabled', false);
				});
			});
			bar.append(btn);
		});
	}

	function render() {
		cms = {}; viewer = null; parsedDoc = null;
		var tabs = $('#vcs-itabs').empty();
		var panes = $('#vcs-panes').empty();

		TABS.forEach(function (t) {
			tabs.append(el('button', { type: 'button', class: 'vcs-tab', 'data-tab': t[0], text: t[1], onclick: function () { activate(t[0]); } }));
			panes.append(el('div', { class: 'vcs-ipane', 'data-pane': t[0] }));
		});

		var p = function (k) { return panes.find('[data-pane="' + k + '"]')[0]; };
		built = {};
		builders = {
			html: function () { buildHtml(p('html')); },
			css: function () { buildAssets(p('css'), 'css'); },
			js: function () { buildAssets(p('js'), 'js'); },
			php: function () { buildPhp(p('php')); },
			tree: function () { buildTree(p('tree')); },
			meta: function () { buildMeta(p('meta')); },
			file: function () { buildFile(p('file')); }
		};

		var st = R.status >= 400 ? 'is-error' : (R.php ? 'is-ok' : 'is-warn');
		var sum = el('span', null, [
			badge('HTTP ' + R.status, R.status >= 400 ? 'b-red' : 'b-green'), ' ',
			el('strong', { text: R.url }), ' · ' + fmtBytes(R.bytes) + ' · ' + R.ms + ' ms',
			R.php ? ' · ' + R.php.template.final : ''
		]);
		status(sum, st);
		buildLogBar();
		$('#vcs-result').removeAttr('hidden');
		activate(current === 'file' && !C.viewer ? 'html' : current);
	}

	function go() {
		var url = $.trim($('#vcs-url').val()) || $('#vcs-pick').val();
		var $b = $('#vcs-go').prop('disabled', true).text('Inspeccionando…');
		status('Pidiendo la página a tu sitio y leyendo cómo está armada…', '');
		post('vcs_inspect', { url: url, as_me: $('#vcs-asme').is(':checked') ? 1 : 0 }).then(function (j) {
			$b.prop('disabled', false).text('Inspeccionar');
			if (!j.success) { status(j.data && j.data.message ? j.data.message : 'No se pudo inspeccionar.', 'is-error'); return; }
			R = j.data;
			current = 'html';
			render();
		}).catch(function () {
			$b.prop('disabled', false).text('Inspeccionar');
			status('Error de red o respuesta inválida. Revisa el registro de errores de PHP.', 'is-error');
		});
	}

	$(function () {
		$('#vcs-go').on('click', go);
		$('#vcs-url').on('keydown', function (e) { if (e.key === 'Enter') { go(); } });
		$('#vcs-pick').on('change', function () { $('#vcs-url').val(''); });
		$(document).on('click', 'a.vcs-file', function (e) {
			e.preventDefault();
			openFile($(this).data('file'), $(this).data('line'));
		});
	});
})(jQuery);
