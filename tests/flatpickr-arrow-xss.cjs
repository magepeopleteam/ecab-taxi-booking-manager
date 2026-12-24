/**
 * Regression test for the Patchstack report "Taxi Booking Manager for WooCommerce
 * <= 2.2.16 Cross Site Scripting": mp_load_date_picker() handed every
 * .mpStyle .date_type / .date_type_without_year element to Flatpickr, which merges the
 * element's data-* attributes into its options and writes prevArrow / nextArrow into the
 * calendar's innerHTML. A contributor's entity-encoded data-prev-arrow="<img onerror=...>"
 * on a post-content div therefore ran as script when an administrator previewed the post.
 *
 * Runs the plugin's own mp_script.js against the bundled Flatpickr 4.6.13 in jsdom.
 *
 * npm install --prefix /tmp/ecab-xss-check jsdom jquery@3
 * NODE_PATH=/tmp/ecab-xss-check/node_modules node tests/flatpickr-arrow-xss.cjs
 * (ECAB_MP_SCRIPT=<path> runs the checks against another copy of mp_script.js.)
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const mpScript = process.env.ECAB_MP_SCRIPT || path.join(__dirname, '../mp_global/assets/mp_style/mp_script.js');
const flatpickrJs = path.join(__dirname, '../mp_global/assets/flatpickr/flatpickr.min.js');
const jqueryJs = require.resolve('jquery');

// Entity-encoded in the attribute exactly as kses stores it; the browser decodes it.
const PAYLOAD = '&lt;img src=x onerror=&quot;window.__xssFired=1&quot;&gt;';
const results = [];
function check(cond, msg) { results.push([!!cond, msg]); }

const html = `<!DOCTYPE html><html><body>
	<div class="mpStyle" id="contributor">
		<div class="date_type" data-prev-arrow="${PAYLOAD}" data-next-arrow="${PAYLOAD}">pick a date</div>
		<span class="date_type_without_year" data-prev-arrow="${PAYLOAD}">pick a day</span>
	</div>
	<div class="mpStyle" id="plugin">
		<label><input type="hidden" name="iso" value=""><input type="text" readonly class="formControl date_type" id="full" data-prev-arrow="${PAYLOAD}" value=""></label>
		<label><input type="hidden" name="iso_md" value=""><input type="text" readonly class="formControl date_type_without_year" id="short" data-next-arrow="${PAYLOAD}" value=""></label>
	</div>
</body></html>`;

const dom = new JSDOM(html, { runScripts: 'outside-only', pretendToBeVisual: true });
const w = dom.window;
w.mp_date_format = 'Y-m-d';
w.mp_date_format_without_year = 'm-d';
w.eval(fs.readFileSync(jqueryJs, 'utf8'));
w.eval(fs.readFileSync(flatpickrJs, 'utf8'));
w.eval(fs.readFileSync(mpScript, 'utf8'));

const doc = w.document;
const contributorDiv = doc.querySelector('#contributor .date_type');
const contributorSpan = doc.querySelector('#contributor .date_type_without_year');
const full = doc.getElementById('full');
const short = doc.getElementById('short');

w.jQuery(function () {
	// ---- The report's route: post-content markup never reaches Flatpickr's innerHTML. ----
	check(doc.querySelectorAll('img').length === 0, `no <img> element is created anywhere on the page (found ${doc.querySelectorAll('img').length})`);
	check(w.__xssFired === undefined, 'the payload never runs');
	check(!contributorDiv._flatpickr, 'a contributor <div class="date_type"> is not turned into a date picker');
	check(!contributorSpan._flatpickr, 'a contributor <span class="date_type_without_year"> is not turned into a date picker');

	// ---- The plugin's own fields still get their date pickers. ----
	check(!!full._flatpickr, 'the plugin\'s <input class="date_type"> still gets a date picker');
	check(!!short._flatpickr, 'the plugin\'s <input class="date_type_without_year"> still gets a date picker');
	for (const [input, name] of [[full, 'date_type'], [short, 'date_type_without_year']]) {
		const fp = input._flatpickr;
		if (!fp) { continue; }
		const prev = fp.calendarContainer.querySelector('.flatpickr-prev-month');
		const next = fp.calendarContainer.querySelector('.flatpickr-next-month');
		check(prev && prev.querySelector('svg') && !prev.querySelector('img'), `${name}: the previous-month arrow is Flatpickr's own SVG`);
		check(next && next.querySelector('svg') && !next.querySelector('img'), `${name}: the next-month arrow is Flatpickr's own SVG`);
		check(!input.hasAttribute('data-prev-arrow') && !input.hasAttribute('data-next-arrow'), `${name}: data-prev-arrow / data-next-arrow are removed from the field`);
	}

	// ---- Picking a date still fills the hidden ISO field. ----
	if (full._flatpickr) {
		full._flatpickr.setDate(new w.Date(2027, 0, 23), true);
		check(doc.querySelector('input[name="iso"]').value === '2027-01-23', `picking a date fills the hidden field (got "${doc.querySelector('input[name="iso"]').value}")`);
	}
	if (short._flatpickr) {
		short._flatpickr.setDate(new w.Date(2027, 0, 23), true);
		check(doc.querySelector('input[name="iso_md"]').value === '01-23', `picking a day fills the hidden month-day field (got "${doc.querySelector('input[name="iso_md"]').value}")`);
	}

	// ---- The shared helper used by date_picker_js() and the PRO driver panel. ----
	if (typeof w.mp_flatpickr_safe_options === 'function') {
		const el = doc.createElement('input');
		el.setAttribute('data-prev-arrow', 'x');
		el.setAttribute('data-next-arrow', 'y');
		const opts = w.mp_flatpickr_safe_options(el, { dateFormat: 'Y-m-d' });
		check(opts.dateFormat === 'Y-m-d' && opts.prevArrow.indexOf('<svg') === 0 && opts.nextArrow.indexOf('<svg') === 0, 'mp_flatpickr_safe_options() keeps the caller\'s options and pins both arrows');
		check(!el.hasAttribute('data-prev-arrow') && !el.hasAttribute('data-next-arrow'), 'mp_flatpickr_safe_options() strips both attributes');
	} else {
		check(false, 'mp_flatpickr_safe_options() exists');
	}

	let failed = 0;
	for (const [ok, msg] of results) {
		console.log((ok ? 'PASS  ' : 'FAIL  ') + msg);
		failed += ok ? 0 : 1;
	}
	console.log(failed ? `${failed} of ${results.length} checks failed.` : `All ${results.length} checks passed.`);
	assert.equal(failed, 0);
});
