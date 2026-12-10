/**
 * Regression tests for the DOM-XSS sinks reported by Patchstack against the
 * shared mp_global library and the booking form:
 *   1. content_text_change() wrote data-open-text / data-close-text with .html()
 *      so a contributor's entity-encoded "<img onerror=...>" ran on tab load.
 *   2. Select2 4.0.13 merged a data-dropdown-parent attribute into its options
 *      and passed it to jQuery() as an HTML string.
 *   3. The booking form's step indicator used the same .html() attribute sink,
 *      and the manual-route map rendered location labels as HTML.
 *
 * npm install --prefix /tmp/ecab-xss-check jsdom jquery@3
 * NODE_PATH=/tmp/ecab-xss-check/node_modules node tests/mp-global-dom-xss.cjs
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { JSDOM } = require('jsdom');

const mpGlobal = process.env.ECAB_MP_SCRIPT || path.join(__dirname, '../mp_global/assets/mp_style/mp_script.js');
const select2 = path.join(__dirname, '../mp_global/assets/select_2/select2.min.js');
const registration = path.join(__dirname, '../assets/frontend/mptbm_registration.js');

const PAYLOAD = '<img src=x onerror="window.__xssFired=true">';
let passed = 0;
function ok(cond, msg) { assert.ok(cond, msg); passed++; }

/* Extract a single top-level `function name(...) { ... }` by brace matching. */
function extractFunction(source, name) {
	const marker = 'function ' + name + '(';
	const start = source.indexOf(marker);
	assert.ok(start >= 0, 'function not found: ' + name);
	let i = source.indexOf('{', start);
	let depth = 0;
	for (; i < source.length; i++) {
		if (source[i] === '{') depth++;
		else if (source[i] === '}') { depth--; if (depth === 0) return source.slice(start, i + 1); }
	}
	throw new Error('unbalanced braces for ' + name);
}

/* ---- 1. content_text_change() inserts plain text, never markup ---- */
(function () {
	const dom = new JSDOM('<div class="box" data-open-text=\'' + PAYLOAD + '\' data-close-text="Close"><span data-text>Open</span></div>');
	const $ = require('jquery')(dom.window);
	const ctx = vm.createContext({ jQuery: $, window: dom.window, document: dom.window.document });
	vm.runInContext(extractFunction(fs.readFileSync(mpGlobal, 'utf8'), 'content_text_change'), ctx);

	ctx.content_text_change($('.box'));
	const $text = $('.box [data-text]');
	ok($text.children('img').length === 0, 'content_text_change must not create an <img> element');
	ok($text.text() === PAYLOAD, 'content_text_change must store the payload as literal text');
	ok(dom.window.__xssFired === undefined, 'content_text_change must not run attribute markup');
	// Toggle back and forth still works for a normal label.
	ctx.content_text_change($('.box'));
	ok($text.text() === 'Close', 'content_text_change toggles to the close label');
})();

/* ---- 2. Select2 ignores a data-dropdown-parent attribute ---- */
(function () {
	const source = fs.readFileSync(select2, 'utf8');
	ok(/fromElement=function\(e\)\{var t=\["select2","dropdownParent"\]/.test(source),
		'select2 fromElement must exclude dropdownParent from data-* merging');

	const dom = new JSDOM(
		'<!doctype html><html><body>' +
		'<select class="mp_select2" data-dropdown-parent=\'' + PAYLOAD + '\'><option value="a">a</option></select>' +
		'</body></html>',
		{ runScripts: 'outside-only', pretendToBeVisual: true }
	);
	const $ = require('jquery')(dom.window);
	// Minimal globals Select2's UMD build touches under jsdom.
	dom.window.jQuery = dom.window.$ = $;
	vm.runInContext(source, vm.createContext(dom.window));

	$('.mp_select2').select2();
	$('.mp_select2').select2('open');

	ok(dom.window.document.querySelectorAll('img').length === 0,
		'a data-dropdown-parent value must never be parsed into an element');
	ok(dom.window.__xssFired === undefined, 'Select2 must not run the attribute markup');
	const $dropdown = $('.select2-dropdown');
	ok($dropdown.length === 1 && $dropdown.closest('body').length === 1,
		'the dropdown must attach under <body>, not an attacker-supplied parent');
})();

/* ---- 3a. Booking-form step indicator inserts text, not markup ---- */
(function () {
	const source = fs.readFileSync(registration, 'utf8');
	ok(source.indexOf(".find('[data-text]').html(isDone ? closeText : openText)") === -1,
		'step indicator must not write the step label with .html()');
	ok(source.indexOf(".find('[data-text]').text(isDone ? closeText : openText)") !== -1,
		'step indicator must write the step label with .text()');
})();

/* ---- 3b. mptbm_escape_html neutralises markup, and the map lookups are scoped ---- */
(function () {
	const source = fs.readFileSync(registration, 'utf8');
	const dom = new JSDOM('<div></div>');
	const $ = require('jquery')(dom.window);
	const ctx = vm.createContext({ jQuery: $, window: dom.window, document: dom.window.document });
	vm.runInContext(extractFunction(source, 'mptbm_escape_html'), ctx);
	ok(ctx.mptbm_escape_html(PAYLOAD) === '&lt;img src=x onerror="window.__xssFired=true"&gt;',
		'mptbm_escape_html must entity-encode angle brackets');
	ok(ctx.mptbm_escape_html(null) === '', 'mptbm_escape_html must treat null as empty');

	ok(source.indexOf('marker.bindTooltip(mptbm_escape_html(location.label)') !== -1,
		'the permanent Leaflet tooltip must escape the label');

	// The wrapper lookup prefers the plugin's own form over a bare look-alike.
	const page = new JSDOM(
		'<div class="mptbm_map_area" data-manual-map="yes" id="attacker"></div>' +
		'<div class="mptbm_transport_search_area"><div class="mptbm_map_area" id="real"></div></div>'
	);
	const ctx2 = vm.createContext({ document: page.window.document, window: page.window, jQuery: require('jquery')(page.window) });
	vm.runInContext(extractFunction(source, 'mptbm_get_current_map_wrap'), ctx2);
	ok(ctx2.mptbm_get_current_map_wrap().id === 'real',
		'map wrapper lookup must prefer the plugin form over a look-alike in post content');
})();

/* ---- 4. data-href click handler only navigates to safe http/https URLs ---- */
(function () {
	const source = fs.readFileSync(mpGlobal, 'utf8');
	const dom = new JSDOM(
		'<!doctype html><html><body>' +
		'<div class="mpStyle">' +
			'<a id="xss-link" data-href="javascript:alert(document.domain)">click me</a>' +
			'<a id="safe-link" data-href="https://example.com/taxi/sedan/">safe</a>' +
			'<a id="rel-link" data-href="/taxi/suv/">rel</a>' +
		'</div>' +
		'</body></html>',
		{ url: 'https://example.com/post/', runScripts: 'outside-only' }
	);
	const $ = require('jquery')(dom.window);
	let navigatedTo = null;
	const fakeLocation = {
		protocol: 'https:',
		origin: 'https://example.com',
		pathname: '/post/',
		search: '',
		get href() { return 'https://example.com/post/'; },
		set href(v) { navigatedTo = v; }
	};
	const windowProxy = new Proxy(dom.window, {
		get(target, prop) {
			return prop === 'location' ? fakeLocation : Reflect.get(target, prop);
		}
	});
	const ctx = vm.createContext({
		$: $,
		jQuery: $,
		window: windowProxy,
		document: dom.window.document,
		URL: dom.window.URL
	});

	vm.runInContext(extractFunction(source, 'mp_safe_href'), ctx);

	const blocked = [
		'',
		null,
		undefined,
		'javascript:alert(document.domain)',
		'JaVaScRiPt:alert(1)',
		'javascript://%0aalert(1)',
		'   javascript:alert(1)',
		'https://example.com/ ',
		'\tjavascript:alert(1)',
		'\x01javascript:alert(1)',
		'java\tscript:alert(1)',
		'data:text/html,<script>alert(1)</script>',
		'vbscript:msgbox(1)',
		'//evil.com/phish',
		'\\\\evil.com/phish',
		'/\\evil.com/phish'
	];
	for (const bad of blocked) {
		ok(ctx.mp_safe_href(bad) === '', 'mp_safe_href must reject unsafe/malformed href: ' + JSON.stringify(bad));
	}

	ok(ctx.mp_safe_href('https://example.com/taxi/sedan/') === 'https://example.com/taxi/sedan/',
		'mp_safe_href must allow https: URLs');
	ok(ctx.mp_safe_href('http://example.com/taxi/sedan/') === 'http://example.com/taxi/sedan/',
		'mp_safe_href must allow http: URLs');
	ok(ctx.mp_safe_href('/taxi/suv/') === 'https://example.com/taxi/suv/',
		'mp_safe_href must resolve same-origin relative paths to http/https');

	// Verify the actual delegated click handler in mp_script.js rejects attacker payloads
	// and allows legitimate navigation.
	const clickMatch = source.match(/\$\(document\)\.on\(['"]click['"],\s*['"]\.mpStyle \[data-href\]['"][\s\S]*?\}\);/);
	ok(Boolean(clickMatch), 'mp_script.js must register the .mpStyle [data-href] click handler');
	vm.runInContext(clickMatch[0], ctx);

	navigatedTo = null;
	$('#xss-link').trigger('click');
	ok(navigatedTo === null, 'clicking a javascript: data-href element must not navigate');

	navigatedTo = null;
	$('#safe-link').trigger('click');
	ok(navigatedTo === 'https://example.com/taxi/sedan/', 'clicking a valid https: data-href element must navigate');

	navigatedTo = null;
	$('#rel-link').trigger('click');
	ok(navigatedTo === 'https://example.com/taxi/suv/', 'clicking a relative data-href element must resolve and navigate');
})();

/* ---- 5. Same-class sinks: input mirror (.html) and collapse-close-inside ($()) ---- */
(function () {
	const source = fs.readFileSync(mpGlobal, 'utf8');
	const ENC = PAYLOAD.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
	const dom = new JSDOM(
		'<!doctype html><html><body><div class="mpStyle">' +
			// data-value is copied into the field by content_input_value_change(),
			// which the tab auto-click runs on page load, then "change" fires.
			'<div id="tab"><span id="src" data-value="' + ENC + '" data-input-text="m1"></span></div>' +
			'<div id="mirror" data-input-change="m1">old</div>' +
			'<input id="name-in" data-input-text="nm"><b id="name-out" data-input-change="nm"></b>' +
			'<input id="quote-in" data-input-text="a\'b"><i id="quote-out" data-input-change="a\'b"></i>' +
			'<span id="evil" data-collapse-target="x" data-collapse-close-inside="' + ENC + '"></span>' +
			'<span id="bad-sel" data-collapse-target="x" data-collapse-close-inside="[[["></span>' +
			'<div id="cci"><div data-collapse="p1" class="mActive">p1</div><div data-collapse="p2">p2</div>' +
				'<span id="btn-p2" data-collapse-target="p2" data-collapse-close-inside="#cci"></span>' +
				'<span data-collapse-target="p1" data-add-class="mActive" class="mActive"></span></div>' +
		'</div></body></html>',
		{ url: 'https://example.com/post/', runScripts: 'outside-only' }
	);
	const win = dom.window;
	// jQuery turns an HTML string into elements through innerHTML, so count
	// every innerHTML write that carries the payload's <img>.
	let htmlWrites = 0;
	const proto = Object.getOwnPropertyDescriptor(win.Element.prototype, 'innerHTML') ? win.Element.prototype : win.HTMLElement.prototype;
	const desc = Object.getOwnPropertyDescriptor(proto, 'innerHTML');
	Object.defineProperty(proto, 'innerHTML', {
		configurable: true,
		get: desc.get,
		set: function (v) { if (/<img/i.test(String(v))) { htmlWrites++; } return desc.set.call(this, v); }
	});
	const $ = require('jquery')(win);
	$.fx.off = true;
	const ctx = vm.createContext({ $: $, jQuery: $, window: win, document: win.document });
	['content_text_change', 'content_icon_change', 'content_input_value_change'].forEach(function (name) {
		vm.runInContext(extractFunction(source, name), ctx);
	});
	const mirrorHandler = source.match(/\$\(document\)\.on\('keyup change', '\.mpStyle \[data-input-text\]'[\s\S]*?\n\t\}\);/);
	ok(Boolean(mirrorHandler), 'mp_script.js must register the [data-input-text] mirror handler');
	vm.runInContext(mirrorHandler[0], ctx);
	vm.runInContext('var collapse_close_inside = ' + extractFunction(source, 'collapse_close_inside') + ';', ctx);

	// 0-click chain: data-value -> field -> change -> mirror.
	ctx.content_input_value_change($('#tab'));
	ok($('#mirror img').length === 0, 'input mirror must not create an <img> from a data-value attribute');
	ok(htmlWrites === 0, 'input mirror must not write the value through innerHTML');
	ok($('#mirror').text() === PAYLOAD, 'input mirror must show the value as literal text');

	// Legitimate typing still mirrors, as text.
	$('#name-in').val('Jane <Doe> & Co').trigger('keyup');
	ok($('#name-out').text() === 'Jane <Doe> & Co' && $('#name-out').children().length === 0,
		'input mirror copies typed text verbatim without creating elements');
	// An id containing a quote no longer breaks the selector.
	$('#quote-in').val('ok').trigger('change');
	ok($('#quote-out').text() === 'ok', 'input mirror matches an id containing a quote');

	// collapse-close-inside: HTML in the attribute is never built into elements.
	htmlWrites = 0;
	ok(ctx.collapse_close_inside($('#evil')) === true, 'collapse_close_inside returns true for an HTML value');
	ok(htmlWrites === 0, 'collapse_close_inside must not build elements from its attribute');
	ok(ctx.collapse_close_inside($('#bad-sel')) === true, 'collapse_close_inside tolerates an invalid selector');

	// A real selector still closes the other open panel in that scope.
	ctx.collapse_close_inside($('#btn-p2'));
	ok(!$('#cci [data-collapse="p1"]').hasClass('mActive'), 'collapse_close_inside still closes sibling panels');
	ok(!$('#cci [data-collapse-target="p1"]').hasClass('mActive'), 'collapse_close_inside still clears the trigger class');
})();

console.log('mp-global-dom-xss.cjs: ' + passed + ' assertions passed');
