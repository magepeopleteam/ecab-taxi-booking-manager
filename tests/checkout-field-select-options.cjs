/**
 * E-cab Taxi Booking Manager: editing a Select checkout field keeps its options.
 *
 * Options whose values are 0, 1, 2 ... in order are stored by PHP as a list, so the edit
 * modal receives them as a JSON array. The modal only drew rows for a plain object, so it
 * opened with no option rows, and saving the field (to change its label or position) posted
 * no options and wiped them. The field then showed an empty dropdown on the admin New Booking
 * screen and disappeared from the website checkout.
 *
 * The real admin script is loaded into jsdom, the edit modal is opened for each stored shape,
 * and the option rows the form would post are read back.
 *
 * npm install --prefix /tmp/ecab-field-check jsdom jquery@3
 * NODE_PATH=/tmp/ecab-field-check/node_modules node tests/checkout-field-select-options.cjs
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const SCRIPT = fs.readFileSync(path.join(__dirname, '..', 'assets/checkout/js/mptbm-pro-checkout.js'), 'utf8');

function modal(field) {
	const dom = new JSDOM(
		'<!doctype html><html><body><div class="mpStyles"><div class="checkout">' +
			'<div id="field-modal"><form method="post">' +
			'<input type="hidden" name="action"><input type="hidden" name="key">' +
			'<input type="hidden" name="old_name"><input type="hidden" name="new_name"><input type="hidden" name="new_type">' +
			'<select name="type" id="type"></select><input type="text" name="name"><input type="text" name="label">' +
			'<input type="text" name="priority"><input type="text" name="class"><input type="text" name="validate">' +
			'<div class="custom-var-attr-section"></div>' +
			'<input type="checkbox" name="required"><input type="checkbox" name="disabled">' +
			'<p class="add-nonce"><input name="a"></p><p class="edit-nonce"><input name="e"></p>' +
			'</form></div>' +
			'<input type="hidden" name="billing_probe" id="field_json">' +
			'<button class="open-modal" data-action="edit" data-key="billing" data-name="billing_probe">Edit</button>' +
			'</div></div></body></html>',
		{ runScripts: 'outside-only', pretendToBeVisual: true, url: 'https://example.test/wp-admin/' }
	);
	const win = dom.window;
	const $ = require('jquery')(win);
	$.fn.sortable = function () { return this; }; // jQuery UI is not under test.
	win.jQuery = win.$ = $;
	win.document.getElementById('field_json').value = JSON.stringify(field);
	win.eval(SCRIPT);
	return new Promise((resolve) => $(function () {
		$('.open-modal').trigger('click');
		const rows = $('.custom-var-attr-section tr').map(function () {
			return [[ $(this).find('[name="option_value[]"]').val(), $(this).find('[name="option_text[]"]').val() ]];
		}).get();
		resolve({ rows, $, win });
	}));
}

function select(options) {
	return { name: 'billing_probe', attributes: { type: 'select', label: 'Probe', priority: '160', options } };
}

let passed = 0;
let failed = 0;
async function check(name, fn) {
	try {
		await fn();
		passed++;
		console.log('ok - ' + name);
	} catch (error) {
		failed++;
		console.log('not ok - ' + name + ': ' + error.message.split('\n')[0]);
	}
}

(async () => {
	await check('options stored as a list (0..10) show one row each', async () => {
		const { rows } = await modal(select(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10']));
		assert.equal(rows.length, 11);
		assert.deepEqual(rows[0], ['0', '0']);
		assert.deepEqual(rows[10], ['10', '10']);
	});

	await check('options stored as value => text still show one row each', async () => {
		const { rows } = await modal(select({ No: 'No', Yes: 'Yes' }));
		assert.deepEqual(rows, [['No', 'No'], ['Yes', 'Yes']]);
	});

	await check('a field with no options opens with one blank row to fill in', async () => {
		const { rows } = await modal(select([]));
		assert.deepEqual(rows, [['', '']]);
	});

	await check('a field with no options key at all opens with one blank row', async () => {
		const { rows } = await modal({ name: 'billing_probe', attributes: { type: 'select', label: 'Probe' } });
		assert.deepEqual(rows, [['', '']]);
	});

	await check('quotes and markup in an option stay plain text', async () => {
		const text = '5" bags <img data-probe src="data:,">';
		const { rows, $ } = await modal(select({ 'big "one"': text }));
		assert.deepEqual(rows, [['big "one"', text]]);
		assert.equal($('[data-probe]').length, 0);
	});

	await check('the rows are what the form posts', async () => {
		const { $ } = await modal(select(['0', '1', '2']));
		const posted = $('#field-modal form').serializeArray().filter((p) => p.name === 'option_value[]').map((p) => p.value);
		assert.deepEqual(posted, ['0', '1', '2']);
	});

	console.log('\n' + passed + ' passed, ' + failed + ' failed');
	process.exitCode = failed ? 1 : 0;
})().catch((error) => {
	console.error('not ok - ' + error.message);
	process.exit(1);
});
