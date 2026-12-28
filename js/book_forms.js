// Saves the forms on books.php without leaving the page, so that an expired session,
// a rejected save or a lost connection never throws away what was typed.
(function() {
	'use strict';

	const main = document.querySelector('[data-form-user]');
	if (!main) return;
	const formUser = main.dataset.formUser;

	function newToken() {
		const bytes = crypto.getRandomValues(new Uint8Array(16));
		return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
	}

	// The form being saved. Only one at a time: until its save ends no popup opens or closes,
	// so nothing can leave the page or cover a message while an answer is still on its way.
	let savingForm = null;
	const SAVE_TIMEOUT = 30000;

	// The message goes into the popup that holds the form, or to the top of the page for the row buttons
	function showMessage(form, text, withLogin) {
		const place = form.querySelector('.modal-body') || main;
		let box = place.querySelector(':scope > .form-message');
		if (!box) {
			box = document.createElement('div');
			box.className = 'form-message alert alert-warning alert-keep';
			box.setAttribute('role', 'alert');
			place.prepend(box);
		}
		box.textContent = text;
		if (withLogin) {
			const link = document.createElement('a');
			link.href = 'login.php';
			link.target = '_blank';
			link.rel = 'noopener';
			link.className = 'alert-link';
			link.textContent = 'Log in in a new tab';
			box.append(' ', link, ', then return here and try again.');
		}
		box.scrollIntoView({ block: 'nearest' });
	}
	window.showBookFormMessage = showMessage;

	async function readJson(response) {
		try { return await response.json(); } catch (e) { return null; }
	}

	async function save(body, signal) {
		// A new login has a new CSRF token, so always ask for the current one
		const check = await fetch('books.php?session_check=1', { cache: 'no-store', signal: signal });
		if (check.status === 401) return { expired: true };
		const session = await readJson(check);
		if (!check.ok || !session) return { error: 'Server error. Nothing was saved.' };
		if (String(session.user_id) !== formUser) {
			return { error: 'You are now logged in as another user. Nothing was saved.' };
		}
		body.set('csrf_token', session.csrf_token);

		const response = await fetch(window.location.href.split('#')[0], { method: 'POST', body: body, signal: signal });
		if (response.status === 401) return { expired: true };
		const data = await readJson(response);
		if (response.ok && data && data.redirect) return { redirect: data.redirect };
		return {
			error: (data && data.error) || 'Server error. Please check whether the change was saved.',
			conflict: Boolean(data && data.conflict),
			version: data && data.version,
			confirm: data && data.confirm,
		};
	}

	async function trySave(body) {
		const abort = new AbortController();
		const timer = setTimeout(function() { abort.abort(); }, SAVE_TIMEOUT);
		try {
			return await save(body, abort.signal);
		} catch (e) {
			return { offline: true };
		} finally {
			clearTimeout(timer);
		}
	}

	function setBusy(form, busy) {
		const button = form.querySelector('[type="submit"]');
		if (button) button.disabled = busy;
		// Anything typed after Save would not be part of it
		const body = form.querySelector('.modal-body');
		if (body) body.inert = busy;
	}

	document.addEventListener('submit', async function(event) {
		const form = event.target;
		// defaultPrevented: the user answered No in the confirm() of a row button
		if (event.defaultPrevented || (form.getAttribute('method') || '').toUpperCase() !== 'POST') return;
		event.preventDefault();
		if (savingForm) return;
		savingForm = form;

		const token = form.dataset.formToken = form.dataset.formToken || newToken();
		const body = new FormData(form);
		body.set('ajax', '1');
		body.set('form_user', formUser);
		body.set('form_token', token);
		setBusy(form, true);

		let result = await trySave(body);
		if (result.confirm) {
			// Only the server knows who is on the book now. Yes is sent with this save only, not kept in the form.
			if (window.confirm(result.confirm)) {
				body.set('remove_all_authors', '1');
				result = await trySave(body);
			} else {
				result = { error: 'Nothing was saved. The authors are still on the book.' };
			}
		}

		if (result.redirect) {
			window.location.href = result.redirect; // stays locked while the page is being left
			return;
		}
		savingForm = null;
		setBusy(form, false);
		// An edit may be sent again as a new change; a new book may not, or it would be added twice
		if (result.conflict && body.has('edit_book')) {
			delete form.dataset.formToken;
			// The book as this form saved it; if someone else has changed it since, the server still refuses
			if (result.version) form.querySelector('[name="version"]').value = result.version;
		}
		if (result.expired) {
			showMessage(form, 'Your session has expired. Nothing was saved, and what you typed is still here.', true);
		} else if (result.offline) {
			showMessage(form, 'No connection to the server. What you typed is still here; please try again.', false);
		} else {
			showMessage(form, result.error, false);
		}
	});

	function waitForSave(event) {
		if (!savingForm) return false;
		event.preventDefault();
		showMessage(savingForm, 'Saving, please wait…', false);
		return true;
	}

	document.addEventListener('hide.bs.modal', waitForSave);

	// Opening a popup again starts a new form
	document.addEventListener('show.bs.modal', function(event) {
		if (waitForSave(event)) return;
		event.target.querySelectorAll('form').forEach(function(form) { delete form.dataset.formToken; });
		event.target.querySelectorAll('.form-message').forEach(function(box) { box.remove(); });
	});

	// The Back button can bring the page back as it was left: locked and with old data
	window.addEventListener('pageshow', function(event) {
		if (event.persisted) window.location.reload();
	});
})();
