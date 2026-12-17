/**
 * E-cab Taxi Booking Manager: front-end data-* attribute values stay plain text.
 *
 * Post content from any author who can write posts may contain elements with the plugin's
 * class names and data-* attributes, and WordPress keeps entity-encoded markup inside attribute
 * values. The front-end scripts must treat every such value as text: never pass it to .html(),
 * .append() or jQuery(), and only initialise Select2 on real <select> elements.
 *
 * The real front-end scripts are loaded into jsdom. Each probe stores markup in an attribute
 * and fails if that markup becomes an element on the page or reaches jQuery() as HTML.
 * The legitimate-markup checks make sure labels, names and fields still work.
 *
 * npm install --prefix /tmp/ecab-attr-check jsdom jquery@3
 * NODE_PATH=/tmp/ecab-attr-check/node_modules node tests/front-end-data-attribute-xss.cjs
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const ROOT = path.join(__dirname, '..');
const SCRIPTS = ["assets/frontend/mptbm_stoppages.js","assets/frontend/mptbm_registration.js"];
// Values WordPress normally prints on the page for these scripts.
const PAGE_SETUP = "var mptbm_ajax = { ajax_url: '/wp-admin/admin-ajax.php' }, mp_ajax_url = '/wp-admin/admin-ajax.php';\nvar mptbm_stoppages_i18n = { add: 'Add this stop', remove: 'Remove this stop', free: 'Free', badges: {} };\nvar mptbmStoppagesList = {};\n// Normally defined by the shared mp_global script.\nfunction mp_all_content_change() {}\nfunction dLoader() {}\nfunction dLoaderRemove() {}\nfunction mp_price_format(price) { return '$' + Number(price || 0).toFixed(2); }";
// Inert marker element, stored the way WordPress keeps markup inside an attribute value.
const STORED = '&lt;img data-xss-probe src=&quot;data:,&quot;&gt;';

async function render(body) {
	const dom = new JSDOM('<!doctype html><html><body>' + body + '</body></html>', {
		runScripts: 'outside-only',
		pretendToBeVisual: true,
		url: 'https://example.test/?p=1',
	});
	const win = dom.window;
	const $ = require('jquery')(win);
	const markupPassedToJquery = [];
	const init = $.fn.init;
	$.fn.init = function (selector, context, root) {
		if (typeof selector === 'string' && selector.indexOf('data-xss-probe') !== -1) {
			markupPassedToJquery.push(selector);
		}
		return new init(selector, context, root);
	};
	$.fn.init.prototype = init.prototype;
	$.ajax = function () { return $.Deferred(); };
	// jQuery UI widgets WordPress loads for these pages; not part of what is tested here.
	$.fn.datepicker = function () { return this; };
	win.jQuery = win.$ = $;
	win.alert = win.confirm = function () { return true; };
	win.scrollTo = function () {};
	win.eval(PAGE_SETUP);
	for (const file of SCRIPTS) {
		try {
			win.eval(fs.readFileSync(path.join(ROOT, file), 'utf8'));
		} catch (e) {
			throw new Error(file + ' failed to load: ' + e.message);
		}
	}
	await new Promise((resolve) => $(resolve));
	await wait(100);
	return { win, $, markupPassedToJquery };
}

function wait(ms) { return new Promise((resolve) => setTimeout(resolve, ms)); }

const probes = [
	{ name: "stoppage description", html: `<div class="mptbm_stoppage_panel"><div class="mptbm_stoppage_item" data-name="n" data-description="${STORED}"><div data-stoppage-details-trigger>open</div></div><div data-stoppage-detail-popup><div data-stoppage-detail-media></div><div data-stoppage-detail-thumbs></div><p data-stoppage-detail-name></p><p data-stoppage-detail-desc></p><div data-stoppage-detail-badge></div><button data-stoppage-detail-add><span data-stoppage-detail-add-text></span></button></div></div>`, click: "[data-stoppage-details-trigger]" },
	{ name: "transport-name", html: `<div class="mptbm_transport_search_area"><div class="mptbm_transport_summary"><span class="mptbm_product_name"></span></div><div class="mptbm_booking_item"><button class="mptbm_transport_select" data-transport-name="${STORED}" data-transport-price="1" data-post-id="1">x</button></div></div>`, click: ".mptbm_transport_select" },
];

const checks = [
	{
		name: "stoppage rich description",
		html: `<div class="mptbm_stoppage_panel"><div class="mptbm_stoppage_item" data-id="1" data-name="Old Town &amp; Port" data-price="0" data-description="&lt;p&gt;See the &lt;strong&gt;harbour&lt;/strong&gt;&lt;/p&gt;"><template data-stoppage-description><p>See the <strong>harbour</strong></p></template><button data-stoppage-details-trigger id="k_st1">open</button></div><div data-stoppage-detail-popup><div data-stoppage-detail-media></div><div data-stoppage-detail-thumbs></div><p data-stoppage-detail-name></p><span data-stoppage-detail-price></span><div data-stoppage-detail-desc></div><div data-stoppage-detail-badge></div><button data-stoppage-detail-add><span data-stoppage-detail-add-text></span></button></div></div>`,
		act: "jQuery('#k_st1').trigger('click');",
		read: "[jQuery('[data-stoppage-detail-name]').text(), jQuery('[data-stoppage-detail-desc]').html()]",
		expect: ["Old Town & Port","<p>See the <strong>harbour</strong></p>"],
	},
	{
		name: "stoppage description, old override",
		html: `<div class="mptbm_stoppage_panel"><div class="mptbm_stoppage_item" data-id="2" data-name="Beach" data-price="0" data-description="&lt;p&gt;Sand &amp;amp; sea&lt;/p&gt;"><button data-stoppage-details-trigger id="k_st2">open</button></div><div data-stoppage-detail-popup><div data-stoppage-detail-media></div><div data-stoppage-detail-thumbs></div><p data-stoppage-detail-name></p><span data-stoppage-detail-price></span><div data-stoppage-detail-desc></div><div data-stoppage-detail-badge></div><button data-stoppage-detail-add><span data-stoppage-detail-add-text></span></button></div></div>`,
		act: "jQuery('#k_st2').trigger('click');",
		read: "jQuery('#k_st2').closest('.mptbm_stoppage_panel').find('[data-stoppage-detail-desc]').text()",
		expect: "Sand & sea",
	},
	{
		name: "vehicle name in summary",
		html: `<div class="mptbm_transport_search_area"><div class="mptbm_transport_summary"><span class="mptbm_product_name"></span><span class="mptbm_product_price"></span></div><div class="mptbm_booking_item"><button class="mptbm_transport_select" id="k_ts" data-transport-name="Sedan &amp; Co &#8211; XL" data-transport-price="10" data-post-id="1">x</button></div></div>`,
		act: "jQuery.ajax=function(){return jQuery.Deferred()};jQuery('#k_ts').trigger('click');",
		read: "jQuery('.mptbm_product_name').first().text()",
		expect: "Sedan & Co – XL",
	},
];

(async () => {
	let passed = 0;
	const failures = [];
	for (const probe of probes) {
		const { win, $, markupPassedToJquery } = await render(probe.html);
		try {
			for (let i = 0; i < (probe.click ? probe.clicks || 1 : 0); i++) {
				try { $(probe.click).first().trigger('click'); } catch (e) { /* a handler may need page data the probe lacks */ }
				await wait(150);
			}
			await wait(200);
			assert.equal(win.document.querySelectorAll('[data-xss-probe]').length, 0, 'stored attribute markup became an element');
			assert.deepEqual(markupPassedToJquery, [], 'stored attribute markup was passed to jQuery()');
			passed++;
		} catch (e) {
			failures.push(probe.name + ': ' + e.message.split('\n')[0]);
		}
		win.close();
	}
	for (const check of checks) {
		const { win } = await render(check.html);
		try {
			if (check.act) { win.eval(check.act); }
			await wait(900);
			const value = win.eval(check.read);
			assert.deepEqual(value === undefined ? undefined : JSON.parse(JSON.stringify(value)), check.expect);
			passed++;
		} catch (e) {
			failures.push(check.name + ': got ' + JSON.stringify(e.actual) + ' expected ' + JSON.stringify(e.expected) + (e.actual === undefined ? ' ' + e.message.split('\n')[0] : ''));
		}
		win.close();
	}
	if (failures.length) {
		console.error(failures.map((f) => 'FAIL ' + f).join('\n'));
		console.error(passed + ' passed, ' + failures.length + ' failed');
		process.exit(1);
	}
	console.log('front-end-data-attribute-xss.cjs: ' + passed + ' checks passed');
	process.exit(0);
})();
