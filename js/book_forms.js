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

	async function save(form) {
		// A new login has a new CSRF token, so always ask for the current one
		const check = await fetch('books.php?session_check=1', { cache: 'no-store' });
		if (check.status === 401) return { expired: true };
		const session = await readJson(check);
		if (!check.ok || !session) return { error: 'Server error. Nothing was saved.' };
		if (String(session.user_id) !== formUser) {
			return { error: 'You are now logged in as another user. Nothing was saved.' };
		}

		form.dataset.formToken = form.dataset.formToken || newToken();
		const body = new FormData(form);
		body.set('ajax', '1');
		body.set('csrf_token', session.csrf_token);
		body.set('form_user', formUser);
		body.set('form_token', form.dataset.formToken);

		const response = await fetch(window.location.href.split('#')[0], { method: 'POST', body: body });
		if (response.status === 401) return { expired: true };
		const data = await readJson(response);
		if (response.ok && data && data.redirect) return { redirect: data.redirect };
		return { error: (data && data.error) || 'Server error. Please check whether the change was saved.' };
	}

	document.addEventListener('submit', async function(event) {
		const form = event.target;
		// defaultPrevented: the user answered No in the confirm() of a row button
		if (event.defaultPrevented || (form.getAttribute('method') || '').toUpperCase() !== 'POST') return;
		event.preventDefault();
		if (form.dataset.saving) return;
		form.dataset.saving = '1';
		const button = form.querySelector('[type="submit"]');
		if (button) button.disabled = true;

		try {
			const result = await save(form);
			if (result.redirect) {
				window.location.href = result.redirect;
				return;
			}
			if (result.expired) {
				showMessage(form, 'Your session has expired. Nothing was saved, and what you typed is still here.', true);
			} else {
				showMessage(form, result.error, false);
			}
		} catch (e) {
			showMessage(form, 'No connection to the server. What you typed is still here; please try again.', false);
		}
		delete form.dataset.saving;
		if (button) button.disabled = false;
	});

	// Opening a popup again starts a new form
	document.addEventListener('show.bs.modal', function(event) {
		event.target.querySelectorAll('form').forEach(function(form) { delete form.dataset.formToken; });
		event.target.querySelectorAll('.form-message').forEach(function(box) { box.remove(); });
	});
})();
