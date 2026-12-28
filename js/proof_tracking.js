// The "Author proofs" popup on books.php: shows where the PDF is and records what happened.
// It never sends mail; the reminder text is only prepared.
(function() {
	'use strict';

	const modal = document.getElementById('proofModal');
	if (!modal) return;
	const main = document.querySelector('[data-form-user]');
	const isAdmin = modal.dataset.admin === '1';
	const content = modal.querySelector('.modal-body');

	let bookId = null;
	let state = null;
	let openForm = null; // name of the action whose form is shown
	let busy = false;
	let changed = false;
	let lastTry = null; // the same data sent again must not be recorded twice

	function el(tag, props, ...children) {
		const node = document.createElement(tag);
		for (const [name, value] of Object.entries(props || {})) {
			if (name in node && name !== 'list') node[name] = value; else node.setAttribute(name, value);
		}
		node.append(...children.filter(child => child !== null && child !== undefined));
		return node;
	}

	const day = date => (date ? date.split('-').reverse().map(Number).join('. ') + '.' : '');
	const current = () => state.rounds[0] || null;

	const EVENTS = {
		started: 'PDF sent', superseded: 'Replaced by a newer version', downloaded: 'Downloaded', download_date: 'Download date corrected',
		sent_date: 'Sending date corrected', reminder: 'Reminder sent', renewal: 'New link sent', snooze: 'Reminder postponed',
		days: 'Reminder term changed', corrections: 'Corrections received', approved: 'Approved', cancelled: 'Round cancelled', reopened: 'Round reopened',
	};
	// A late confirmation can also belong to an older version, so the round is always chosen
	const downloads = known => state.rounds.filter(round => Boolean(round.downloaded_on) === known);
	const roundField = known => ['round', 'PDF', 'select', () => (downloads(known)[0] || {}).id,
		downloads(known).map(round => [round.id, 'v' + round.version + ', round ' + round.round_no + ', sent ' + day(round.started_on)])];
	const OUTCOMES = { corrections: 'Corrections received', approved: 'Approved', superseded: 'Replaced by a newer version', cancelled: 'Cancelled' };

	function eventNote(event) {
		const d = event.details;
		if (event.type === 'started') return 'v' + d.version + ', ' + d.contact + (d.method === 'link' ? ', link' : ', without a link');
		if (event.type === 'superseded') return 'v' + d.version;
		if (event.type === 'snooze') return 'until ' + day(d.until);
		if (event.type === 'days') return d.old + ' → ' + d.new + ' days';
		if (event.type === 'download_date' || event.type === 'sent_date') return (day(d.old) || 'none') + ' → ' + (day(d.new) || 'none');
		return d.reason || '';
	}

	// Fields of each action: [name, label, type, starting value, more]
	const today = () => state.today;
	const dateField = label => ['date', label, 'date', today];
	const methodField = ['method', 'How it was sent', 'select', () => 'link', { link: 'Link (Transfer, Smash…)', other: 'Another way, download unknown' }];
	const ACTIONS = {
		start: {
			label: () => (state.rounds.length ? 'New version' : 'Start tracking'), icon: 'send', save: 'Save',
			note: () => (current() && current().open ? 'The open round will be closed as replaced by the new version.' : ''),
			fields: () => {
				const last = current();
				const next = !last ? 1 : Number(last.version) + (last.outcome === 'cancelled' ? 0 : 1);
				const people = Object.fromEntries(state.contacts.map(person => [person.id, person.name]));
				const contact = last && people[last.id_contact] ? last.id_contact : (state.contacts[0] || {}).id;
				return [
					['version', 'Version', 'number', () => next],
					last ? null : ['round', 'Author round', 'number', () => 1],
					['contact', 'Main contact', 'select', () => contact, people],
					dateField('Sent on'), methodField,
					last ? null : ['editor_ok', 'The editor has approved the book for author proofs', 'checkbox'],
				].filter(Boolean);
			},
		},
		downloaded: { label: () => 'Downloaded', icon: 'download', fields: () => [roundField(false), dateField('Downloaded on')] },
		reminder: {
			label: () => 'Prepare reminder', icon: 'envelope', save: 'I have sent it',
			note: () => (current().link_expires_on && !current().downloaded_on && current().link_expires_on <= state.today
				? 'The link expired on ' + day(current().link_expires_on) + ' The reminder contains no link; send a new one separately if it is needed.' : ''),
			fields: () => [['body', 'Text', 'textarea', () => state.reminder.body], dateField('Sent on')],
		},
		corrections: {
			label: () => 'Corrections received', icon: 'pencil-square',
			fields: () => [dateField('Received on'), ['set_process', 'Set the book status to "process"', 'checkbox', () => Number(state.book.id_status) === 3]],
		},
		approved: { label: () => 'Approved', icon: 'check2-circle', fields: () => [dateField('Approved on')] },
		renewal: { label: () => 'New link sent', icon: 'link-45deg', fields: () => [dateField('Sent on'), methodField] },
		snooze: { label: () => 'Postpone reminder', icon: 'alarm', fields: () => [['date', 'Remind me on', 'date', () => '']] },
		days: { label: () => 'Change term', icon: 'calendar-week', fields: () => [['days', 'Days until the reminder', 'number', () => current().reminder_days]] },
		sent_date: { label: () => 'Correct sending date', icon: 'calendar-event', fields: () => [['date', 'Sent on', 'date', () => current().started_on]] },
		download_date: {
			label: () => 'Correct download date', icon: 'calendar-check',
			note: () => 'Leave the date empty if the PDF was not downloaded.',
			fields: () => [roundField(true), ['date', 'Downloaded on', 'date', () => downloads(true)[0].downloaded_on, { optional: true }]],
		},
		cancel: { label: () => 'Cancel round', icon: 'x-circle', fields: () => [dateField('Cancelled on'), ['reason', 'Reason', 'text', () => '']] },
		reopen: { label: () => 'Reopen round', icon: 'arrow-counterclockwise', note: () => 'The last round will be open again and the book status will be "correct.".', fields: () => [] },
	};

	function available() {
		const round = current();
		if (!isAdmin) return [[], []];
		if (!round) return [['start'], []];
		const late = [downloads(false).length ? 'downloaded' : null, downloads(true).length ? 'download_date' : null].filter(Boolean);
		if (!round.open) return [['start'], [...late, 'reopen']];
		return [
			[round.downloaded_on ? null : 'downloaded', 'reminder', 'corrections', 'approved'].filter(Boolean),
			['start', 'renewal', 'snooze', 'days', 'sent_date', ...late.filter(name => round.downloaded_on || name !== 'downloaded'), 'cancel'],
		];
	}

	function summary() {
		const round = current();
		if (!round) return el('div', { className: 'alert alert-info alert-keep' }, 'This book is not tracked yet, so it has no reminders.');
		const downloaded = round.downloaded_on ? day(round.downloaded_on) : (round.reminder_kind === 'unknown' ? 'unknown' : 'not yet');
		const rows = [
			['Version', 'v' + round.version + ', author round ' + round.round_no],
			['Main contact', round.contact_name],
			['Sent', day(round.started_on)],
			['Downloaded', downloaded],
		];
		if (round.open) {
			if (round.link_expires_on) rows.push(['Link', (round.link_expires_on <= state.today ? 'expired ' : 'valid until ') + day(round.link_expires_on)]);
			rows.push(['Waiting for', round.reminder_kind === 'download' ? 'download' : 'corrections or approval']);
			const stopped = { 4: ' (none while the book is finished)', 5: ' (none while the book is paused)' }[state.book.id_status] || '';
			rows.push(['Reminder', day(round.reminder_on) + (round.snooze_until ? ' (postponed)' : '') + stopped]);
		} else {
			rows.push(['Closed', OUTCOMES[round.outcome] + ', ' + day(round.closed_on)]);
		}
		const list = el('dl', { className: 'row mb-2' });
		rows.forEach(([name, value]) => list.append(el('dt', { className: 'col-5 col-sm-4' }, name), el('dd', { className: 'col-7 col-sm-8 mb-1' }, value)));
		const box = el('div', {}, list);
		if (round.due) box.prepend(el('div', { className: 'alert alert-warning alert-keep' }, 'It is time to send a reminder to ' + round.contact_name + '.'));
		return box;
	}

	function button(name, style) {
		const action = ACTIONS[name];
		return el('button', {
			type: 'button', className: 'btn btn-sm ' + (openForm === name ? 'btn-primary' : style),
			onclick: () => { if (busy) return; openForm = openForm === name ? null : name; render(); },
		}, el('i', { className: 'bi bi-' + action.icon }), ' ' + action.label());
	}

	function field([name, label, type, start, more], index) {
		const id = 'proof-' + name;
		const value = start ? start() : '';
		if (type === 'checkbox') {
			return el('div', { className: 'form-check mb-3' },
				el('input', { type, id, name, value: '1', className: 'form-check-input', checked: value === true }),
				el('label', { className: 'form-check-label', htmlFor: id }, label));
		}
		let input;
		if (type === 'select') {
			input = el('select', { id, name, className: 'form-select', required: true });
			(Array.isArray(more) ? more : Object.entries(more)).forEach(([key, text]) => input.append(new Option(text, key)));
			if (value !== undefined) input.value = value;
		} else if (type === 'textarea') {
			input = el('textarea', { id, name, className: 'form-control', rows: 10, value });
		} else {
			input = el('input', { type, id, name, className: 'form-control', value: value ?? '', required: !(more && more.optional) });
			if (type === 'number') input.min = 1;
			if (type === 'date' && openForm !== 'snooze') input.max = state.today;
			if (name === 'reason') input.maxLength = 500;
		}
		return el('div', { className: 'mb-3' }, el('label', { className: 'form-label', htmlFor: id }, label), input);
	}

	function mailTools(form) {
		const body = () => form.elements.body.value;
		const link = el('button', { type: 'button', className: 'btn btn-sm btn-outline-primary me-2', disabled: !state.reminder.email,
			onclick: () => { window.location.href = 'mailto:' + encodeURIComponent(state.reminder.email) + '?subject=' + encodeURIComponent(state.reminder.subject) + '&body=' + encodeURIComponent(body().replace(/\n/g, '\r\n')); },
		}, state.reminder.email ? 'Open in mail' : 'No e-mail address');
		const copy = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary',
			onclick: async () => {
				try { await navigator.clipboard.writeText(body()); copy.textContent = 'Copied'; }
				catch (e) { form.elements.body.select(); copy.textContent = 'Press Ctrl+C'; }
			},
		}, 'Copy text');
		return el('div', { className: 'mb-3' }, link, copy);
	}

	function actionForm(name) {
		const action = ACTIONS[name];
		const form = el('form', { className: 'border rounded p-3 mb-3', id: 'proof-form' });
		const note = action.note ? action.note() : '';
		if (note) form.append(el('p', { className: 'text-muted small' }, note));
		action.fields().forEach(item => form.append(field(item)));
		if (name === 'download_date') {
			form.elements.round.addEventListener('change', () => {
				form.elements.date.value = state.rounds.find(round => String(round.id) === form.elements.round.value).downloaded_on;
			});
		}
		if (name === 'reminder') form.querySelector('textarea').closest('.mb-3').after(mailTools(form));
		if (name === 'start' && !state.contacts.length) {
			form.append(el('p', { className: 'text-danger' }, 'Add a person to the book first.'));
		} else {
			form.append(el('button', { type: 'submit', className: 'btn btn-primary' }, action.save || 'Save'));
		}
		form.addEventListener('submit', event => {
			event.preventDefault();
			send(name, form);
		});
		return form;
	}

	function log() {
		if (!state.events.length) return null;
		const numbers = Object.fromEntries(state.rounds.map(round => [round.id, round.round_no]));
		const rows = el('tbody');
		state.events.forEach(event => rows.append(el('tr', {},
			el('td', { className: 'text-nowrap' }, day(event.happened_on)), el('td', {}, String(numbers[event.id_round] || '')),
			el('td', {}, EVENTS[event.type] || event.type, el('div', { className: 'small text-muted' }, eventNote(event))))));
		return el('div', { className: 'table-responsive' }, el('table', { className: 'table table-sm mt-3 mb-0' },
			el('thead', {}, el('tr', {}, el('th', {}, 'Date'), el('th', {}, 'Round'), el('th', {}, 'Event'))), rows));
	}

	function render() {
		const [first, more] = available();
		const buttons = el('div', { className: 'd-flex flex-wrap gap-2 mb-2' }, ...first.map(name => button(name, 'btn-outline-primary')));
		const others = el('div', { className: 'd-flex flex-wrap gap-2 mb-3' }, ...more.map(name => button(name, 'btn-outline-secondary')));
		content.replaceChildren(...[el('h6', { className: 'mb-3' }, state.book.title), summary(), buttons, others,
			openForm ? actionForm(openForm) : null, log()].filter(Boolean));
	}

	function message(text, login) {
		content.querySelectorAll('.proof-message').forEach(box => box.remove());
		const box = el('div', { className: 'proof-message alert alert-warning alert-keep', role: 'alert' }, text);
		if (login) box.append(' ', el('a', { href: 'login.php', target: '_blank', rel: 'noopener', className: 'alert-link' }, 'Log in in a new tab'), ', then return here and try again.');
		(document.getElementById('proof-form') || content).prepend(box);
		box.scrollIntoView({ block: 'nearest' });
	}

	async function json(url, options) {
		const abort = new AbortController();
		const timer = setTimeout(() => abort.abort(), 30000);
		try {
			const response = await fetch(url, { cache: 'no-store', signal: abort.signal, ...options });
			let data = null;
			try { data = await response.json(); } catch (e) { /* not JSON: handled as a server error */ }
			return { ok: response.ok && data !== null, status: response.status, data: data || {} };
		} finally {
			clearTimeout(timer);
		}
	}

	async function send(name, form) {
		if (busy) return;
		const body = new URLSearchParams(new FormData(form));
		body.set('action', name);
		body.set('book_id', bookId);
		body.set('token', state.token);
		body.set('form_user', main.dataset.formUser);
		if (name !== 'start' && !body.has('round')) body.set('round', current().id);
		const data = body.toString();
		if (!lastTry || lastTry.data !== data) {
			lastTry = { data, id: Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('') };
		}
		body.set('operation_id', lastTry.id);

		busy = true;
		form.inert = true;
		try {
			// A new login has a new CSRF token, so always ask for the current one
			const session = await json('books.php?session_check=1');
			let result = session;
			if (session.ok) {
				body.set('csrf_token', session.data.csrf_token);
				result = await json('proof_api.php', { method: 'POST', body });
			}
			if (result.ok) {
				changed = true;
				lastTry = null;
				openForm = null;
				state = result.data;
				render();
			} else if (result.status === 401) {
				message('Your session has expired. Nothing was saved, and what you entered is still here.', true);
			} else {
				if (result.data.state) {
					changed = true;
					state = result.data.state;
					openForm = null;
					render();
				}
				message(result.data.error || 'Server error. Please check whether the change was saved.');
			}
		} catch (e) {
			message('No connection to the server. What you entered is still here; please try again.');
		} finally {
			busy = false;
			form.inert = false;
		}
	}

	modal.addEventListener('show.bs.modal', async event => {
		const id = event.relatedTarget.dataset.bookId;
		bookId = id;
		state = openForm = lastTry = null;
		changed = false;
		content.replaceChildren(el('div', { className: 'text-center' }, el('div', { className: 'spinner-border', role: 'status' })));
		let result;
		try {
			result = await json('proof_api.php?book_id=' + encodeURIComponent(id));
		} catch (e) {
			result = { data: { error: 'No connection to the server.' } };
		}
		if (bookId !== id) return; // another book was opened meanwhile
		if (result.ok) {
			state = result.data;
			render();
		} else {
			content.replaceChildren();
			message(result.data.error || 'Server error.', result.status === 401);
		}
	});

	modal.addEventListener('hide.bs.modal', event => { if (busy) event.preventDefault(); });
	// The list and the edit form still show the old status
	modal.addEventListener('hidden.bs.modal', () => { if (changed) window.location.reload(); });
})();
