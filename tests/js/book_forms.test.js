// Run: node --test tests/js/book_forms.test.js
// Runs the real js/book_forms.js with a minimal page and server answers that the test controls.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../js/book_forms.js'), 'utf8');
const settle = () => new Promise(resolve => setTimeout(resolve, 5));

function box() {
	return { textContent: '', setAttribute() {}, append() {}, scrollIntoView() {}, remove() { this.removed = true; } };
}

function place() {
	return {
		message: null,
		querySelector() { return this.message && !this.message.removed ? this.message : null; },
		prepend(item) { this.message = item; },
	};
}

function openPage() {
	const listeners = {};
	const requests = [];
	const main = Object.assign(place(), { dataset: { formUser: '7' } });
	const body = place();
	const button = { disabled: false };
	const form = {
		fields: {}, dataset: {}, button,
		getAttribute: () => 'POST',
		querySelector: selector => (selector === '.modal-body' ? body : button),
	};
	const modal = {
		querySelector: selector => (selector === '.modal-body' ? body : { value: form.fields.id }),
		querySelectorAll: selector => (selector === 'form' ? [form] : (body.message ? [body.message] : [])),
	};
	const window = { location: { href: 'http://test/books.php', reloads: 0, reload() { this.reloads++; } } };
	class FormData {
		constructor(source) { this.data = { ...source.fields }; }
		set(name, value) { this.data[name] = value; }
		get(name) { return this.data[name] ?? null; }
		has(name) { return name in this.data; }
	}
	const fetch = (url, options = {}) => new Promise((resolve, reject) => {
		requests.push({
			url, body: options.body && options.body.data,
			answer: (status, json) => resolve({ status, ok: status < 300, json: async () => json }),
			fail: () => reject(new TypeError('offline')),
		});
	});
	vm.runInNewContext(source, {
		window, fetch, FormData, crypto: globalThis.crypto, Uint8Array, Array, String,
		document: {
			querySelector: () => main,
			createElement: box,
			addEventListener: (name, handler) => { listeners[name] = handler; },
		},
	});
	return {
		form, button, requests, window, main, body,
		open(fields) { form.fields = fields; listeners['show.bs.modal']({ target: modal }); },
		close() { listeners['hidden.bs.modal']({ target: modal }); },
		submit() { listeners.submit({ target: form, preventDefault() {} }); },
		message: () => (body.message && !body.message.removed ? body.message.textContent : ''),
	};
}

const session = { csrf_token: 'fresh', user_id: 7 };

test('A01: a save sends the book that was submitted, not the one opened meanwhile', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A', title: 'Book A', note: 'for A' });
	page.submit();
	page.open({ edit_book: '1', id: 'B', title: 'Book B', note: 'for B' });
	page.requests[0].answer(200, session);
	await settle();
	assert.equal(page.requests[1].body.id, 'A');
	assert.equal(page.requests[1].body.note, 'for A');
	assert.equal(page.requests[1].body.csrf_token, 'fresh');
});

test('A01: the end of an earlier save does not leave the form opened meanwhile', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A', title: 'Book A' });
	page.submit();
	page.open({ edit_book: '1', id: 'B', title: 'Book B' });
	assert.equal(page.button.disabled, false, 'book B can be saved at once');
	page.requests[0].answer(200, session);
	await settle();
	page.requests[1].answer(200, { redirect: 'books.php?page=1' });
	await settle();
	assert.equal(page.window.location.href, 'http://test/books.php');
	assert.match(page.message(), /Book A/);
	assert.match(page.message(), /was saved/);
});

test('A01: a failed earlier save is reported with the name of its book', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A', title: 'Book A' });
	page.submit();
	page.open({ edit_book: '1', id: 'B', title: 'Book B' });
	page.requests[0].answer(401, {});
	await settle();
	assert.match(page.message(), /Book A/);
	assert.match(page.message(), /[Nn]othing was saved/);
});

test('A01: both books can be saved one after the other with different tokens', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A', title: 'Book A' });
	page.submit();
	page.open({ edit_book: '1', id: 'B', title: 'Book B' });
	page.submit();
	page.requests[0].answer(200, session);
	page.requests[1].answer(200, session);
	await settle();
	const [a, b] = page.requests.slice(2).map(r => r.body);
	assert.deepEqual([a.id, b.id], ['A', 'B']);
	assert.notEqual(a.form_token, b.form_token);
});

test('A02: after a conflict an edited book can be saved again, a new book cannot be added twice', async () => {
	for (const [kind, tokenChanges] of [['edit_book', true], ['add_book', false]]) {
		const page = openPage();
		page.open({ [kind]: '1', title: 'Book' });
		const tokens = [];
		for (const attempt of [0, 1]) {
			page.submit();
			page.requests[attempt * 2].answer(200, session);
			await settle();
			tokens.push(page.requests[attempt * 2 + 1].body.form_token);
			page.requests[attempt * 2 + 1].answer(409, { error: 'Not saved', conflict: true });
			await settle();
			assert.equal(page.message(), 'Not saved');
		}
		assert.equal(tokens[0] !== tokens[1], tokenChanges, kind);
	}
});

test('an unchanged save after a lost answer keeps its token', async () => {
	const page = openPage();
	page.open({ add_book: '1', title: 'Book' });
	page.submit();
	page.requests[0].answer(200, session);
	await settle();
	page.requests[1].fail();
	await settle();
	page.submit();
	page.requests[2].answer(200, session);
	await settle();
	assert.equal(page.requests[1].body.form_token, page.requests[3].body.form_token);
});

test('a finished save goes to the page the server names', async () => {
	const page = openPage();
	page.open({ add_book: '1', title: 'Book' });
	page.submit();
	page.requests[0].answer(200, session);
	await settle();
	page.requests[1].answer(200, { redirect: 'books.php?page=1' });
	await settle();
	assert.equal(page.window.location.href, 'books.php?page=1');
});

test('A01: after an earlier save the list refreshes once the other form is closed', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A', title: 'Book A' });
	page.submit();
	page.open({ edit_book: '1', id: 'B', title: 'Book B' });
	page.requests[0].answer(200, session);
	await settle();
	page.requests[1].answer(200, { redirect: 'books.php?page=1' });
	await settle();
	assert.equal(page.window.location.reloads, 0);
	page.close();
	assert.equal(page.window.location.reloads, 1);
});

test('A01: the same book opened again during the save is marked as old data', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A', title: 'Book A' });
	page.submit();
	page.open({ edit_book: '1', id: 'A', title: 'Book A' });
	page.requests[0].answer(200, session);
	await settle();
	page.requests[1].answer(200, { redirect: 'books.php?page=1' });
	await settle();
	assert.match(page.message(), /old data/);
});

test('the fields are locked while saving and open again after an error', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A', title: 'Book A' });
	page.submit();
	assert.equal(page.body.inert, true);
	page.requests[0].answer(401, {});
	await settle();
	assert.equal(page.body.inert, false);
	assert.equal(page.button.disabled, false);
});
