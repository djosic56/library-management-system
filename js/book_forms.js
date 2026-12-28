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

	// The popup that is open now, and a number that changes each time a popup opens
	let openModal = null;
	let opened = 0;
	// An earlier save finished while another popup was open, so the list still shows old data
	let staleList = false;

	function showMessage(form, text, withLogin) {
		showIn(form.querySelector('.modal-body') || main, text, withLogin);
	}

	function showIn(place, text, withLogin) {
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

	async function save(body) {
		// A new login has a new CSRF token, so always ask for the current one
		const check = await fetch('books.php?session_check=1', { cache: 'no-store' });
		if (check.status === 401) return { expired: true };
		const session = await readJson(check);
		if (!check.ok || !session) return { error: 'Server error. Nothing was saved.' };
		if (String(session.user_id) !== formUser) {
			return { error: 'You are now logged in as another user. Nothing was saved.' };
		}
		body.set('csrf_token', session.csrf_token);

		const response = await fetch(window.location.href.split('#')[0], { method: 'POST', body: body });
		if (response.status === 401) return { expired: true };
		const data = await readJson(response);
		if (response.ok && data && data.redirect) return { redirect: data.redirect };
		return {
			error: (data && data.error) || 'Server error. Please check whether the change was saved.',
			conflict: Boolean(data && data.conflict),
		};
	}

	function setBusy(form, busy) {
		const button = form.querySelector('[type="submit"]');
		if (button) button.disabled = busy;
		// Anything typed after Save would not be part of it
		const body = form.querySelector('.modal-body');
		if (body) body.inert = busy;
	}

	// Another popup was opened before the save ended: report it there and leave that form alone
	function reportEarlierSave(body, result) {
		const name = body.get('title') ? '"' + body.get('title') + '"' : 'The earlier change';
		const place = (openModal && openModal.querySelector('.modal-body')) || main;
		if (!result.redirect) {
			const text = result.expired ? 'Your session has expired. Nothing was saved.' : result.error;
			showIn(place, name + ': ' + text, result.expired);
			return;
		}
		if (!openModal) {
			window.location.href = result.redirect;
			return;
		}
		staleList = true;
		const idField = openModal.querySelector('form [name="id"]');
		const sameBook = body.has('id') && idField && idField.value === body.get('id');
		showIn(place, name + ' was saved. ' + (sameBook
			? 'This form still shows the old data, so close it and open the book again.'
			: 'The list will refresh when you close this form.'), false);
	}

	document.addEventListener('submit', async function(event) {
		const form = event.target;
		// defaultPrevented: the user answered No in the confirm() of a row button
		if (event.defaultPrevented || (form.getAttribute('method') || '').toUpperCase() !== 'POST') return;
		event.preventDefault();
		if (form.dataset.saving) return;

		// Copy everything now: the same popup can show another book before the server answers
		const token = form.dataset.formToken = form.dataset.formToken || newToken();
		const attempt = form.dataset.saving = newToken();
		const openedAtSubmit = opened;
		const body = new FormData(form);
		body.set('ajax', '1');
		body.set('form_user', formUser);
		body.set('form_token', token);
		setBusy(form, true);

		let result;
		try {
			result = await save(body);
		} catch (e) {
			result = { offline: true, error: 'No connection to the server. Please check whether the change was saved.' };
		}

		const sameOpening = opened === openedAtSubmit;
		if (!(sameOpening && result.redirect) && form.dataset.saving === attempt) {
			delete form.dataset.saving;
			setBusy(form, false);
		}
		// An edit may be sent again as a new change; a new book may not, or it would be added twice
		if (result.conflict && body.has('edit_book') && form.dataset.formToken === token) {
			delete form.dataset.formToken;
		}

		if (!sameOpening) {
			reportEarlierSave(body, result);
		} else if (result.redirect) {
			window.location.href = result.redirect;
		} else if (result.expired) {
			showMessage(form, 'Your session has expired. Nothing was saved, and what you typed is still here.', true);
		} else if (result.offline) {
			showMessage(form, 'No connection to the server. What you typed is still here; please try again.', false);
		} else {
			showMessage(form, result.error, false);
		}
	});

	// Opening a popup again starts a new form
	document.addEventListener('show.bs.modal', function(event) {
		opened++;
		openModal = event.target;
		event.target.querySelectorAll('form').forEach(function(form) {
			delete form.dataset.formToken;
			delete form.dataset.saving;
			setBusy(form, false);
		});
		event.target.querySelectorAll('.form-message').forEach(function(box) { box.remove(); });
	});

	document.addEventListener('hidden.bs.modal', function(event) {
		if (openModal !== event.target) return;
		openModal = null;
		if (staleList) window.location.reload();
	});
})();
