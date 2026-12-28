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
		querySelector: selector => (selector === '.modal-body' ? body : selector === '[name="version"]' ? version : button),
	};
	const version = { set value(value) { form.fields.version = value; } };
	const modal = {
		querySelector: selector => (selector === '.modal-body' ? body : { value: form.fields.id }),
		querySelectorAll: selector => (selector === 'form' ? [form] : (body.message ? [body.message] : [])),
	};
	const timers = [];
	const questions = [];
	const window = { answer: true, confirm(text) { questions.push(text); return this.answer; }, addEventListener: (name, handler) => { listeners[name] = handler; }, location: { href: 'http://test/books.php', reloads: 0, reload() { this.reloads++; } } };
	class FormData {
		constructor(source) { this.data = { ...source.fields }; }
		set(name, value) { this.data[name] = value; }
		get(name) { return this.data[name] ?? null; }
		has(name) { return name in this.data; }
	}
	const fetch = (url, options = {}) => new Promise((resolve, reject) => {
		requests.push({
			url, body: options.body && { ...options.body.data }, // as sent, whatever changes later
			answer: (status, json) => resolve({ status, ok: status < 300, json: async () => json }),
			fail: () => reject(new TypeError('offline')),
		});
		if (options.signal) options.signal.addEventListener('abort', () => reject(new Error('aborted')));
	});
	vm.runInNewContext(source, {
		window, fetch, FormData, AbortController, crypto: globalThis.crypto,
		setTimeout: (handler, ms) => timers.push({ handler, ms }), clearTimeout: id => { timers[id - 1].cleared = true; }, Uint8Array, Array, String,
		document: {
			querySelector: () => main,
			createElement: box,
			addEventListener: (name, handler) => { listeners[name] = handler; },
		},
	});
	return {
		form, button, requests, window, main, body,
		timers, questions,
		// Like Bootstrap: a popup neither opens nor closes when the event is cancelled
		fire(name) {
			const event = { target: modal, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
			if (listeners[name]) listeners[name](event);
			return !event.defaultPrevented;
		},
		open(fields) {
			if (!this.fire('show.bs.modal')) return false;
			form.fields = fields;
			return true;
		},
		close() { return this.fire('hide.bs.modal'); },
		restore() { listeners.pageshow({ persisted: true }); },
		submit() { listeners.submit({ target: form, preventDefault() {} }); },
		message: () => (body.message && !body.message.removed ? body.message.textContent : ''),
	};
}

const session = { csrf_token: 'fresh', user_id: 7 };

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

test('R03: after a conflict the edit continues from the version the server names', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A', version: 'opened' });
	page.submit();
	page.requests[0].answer(200, session);
	await settle();
	page.requests[1].answer(409, { error: 'Not saved', conflict: true, version: 'saved' });
	await settle();
	page.submit();
	page.requests[2].answer(200, session);
	await settle();
	assert.equal(page.requests[3].body.version, 'saved');

	// Changed by someone else: no new version is offered, so Save again cannot overwrite it
	page.requests[3].answer(409, { error: 'Changed' });
	await settle();
	page.submit();
	page.requests[4].answer(200, session);
	await settle();
	assert.equal(page.requests[5].body.version, 'saved');
});

test('AR02: what the server asks about is saved only after Yes', async () => {
	for (const answer of [true, false]) {
		const page = openPage();
		page.window.answer = answer;
		page.open({ edit_book: '1', id: 'A', version: 'opened' });
		page.submit();
		page.requests[0].answer(200, session);
		await settle();
		page.requests[1].answer(409, { error: 'Not saved', confirm: 'Remove all?' });
		await settle();
		assert.deepEqual(page.questions, ['Remove all?']);
		if (!answer) {
			assert.equal(page.requests.length, 2);
			assert.match(page.message(), /Nothing was saved/);
			assert.equal(page.close(), true);
			continue;
		}
		assert.equal(page.close(), false);
		page.requests[2].answer(200, session);
		await settle();
		const [first, second] = [page.requests[1].body, page.requests[3].body];
		assert.equal('remove_all_authors' in first, false);
		assert.deepEqual({ ...second }, { ...first, remove_all_authors: '1' });
		page.requests[3].fail();
		await settle();
		// Yes was for that save only
		page.submit();
		page.requests[4].answer(200, session);
		await settle();
		assert.equal('remove_all_authors' in page.requests[5].body, false);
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

test('A01: a save sends what was in the form when Save was clicked', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A', note: 'for A' });
	page.submit();
	page.form.fields = { edit_book: '1', id: 'B', note: 'for B' };
	page.requests[0].answer(200, session);
	await settle();
	assert.equal(page.requests[1].body.id, 'A');
	assert.equal(page.requests[1].body.note, 'for A');
	assert.equal(page.requests[1].body.csrf_token, 'fresh');
});

test('A06, A07, A08: no other form opens and this one stays until the save ends', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A' });
	page.submit();
	const locked = () => {
		assert.equal(page.close(), false);
		assert.equal(page.open({ edit_book: '1', id: 'B' }), false);
	};
	locked();
	assert.match(page.message(), /[Ss]aving/);
	page.requests[0].answer(200, session);
	await settle();
	locked();
	page.requests[1].answer(200, { redirect: 'books.php?page=1' });
	await settle();
	locked(); // the page is being left
	assert.equal(page.window.location.href, 'books.php?page=1');
});

test('only one save runs at a time', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A' });
	page.submit();
	page.submit();
	assert.equal(page.requests.length, 1);
});

test('after a failed save the form can be closed and another one opened', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A' });
	page.submit();
	page.requests[0].answer(401, {});
	await settle();
	assert.equal(page.close(), true);
	assert.equal(page.open({ edit_book: '1', id: 'B' }), true);
	assert.equal(page.message(), '');
});

test('a server that does not answer does not lock the form for ever', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A' });
	page.submit();
	page.requests[0].answer(200, session);
	await settle();
	assert.equal(page.timers.length, 1);
	assert.equal(page.timers[0].ms, 30000);
	page.timers[0].handler();
	await settle();
	assert.match(page.message(), /still here/);
	assert.equal(page.body.inert, false);
	assert.equal(page.close(), true);
});

test('the timer stops when the save ends', async () => {
	const page = openPage();
	page.open({ edit_book: '1', id: 'A' });
	page.submit();
	page.requests[0].answer(401, {});
	await settle();
	assert.equal(page.timers[0].cleared, true);
});

test('a page brought back with the Back button is loaded again', () => {
	const page = openPage();
	page.restore();
	assert.equal(page.window.location.reloads, 1);
});
