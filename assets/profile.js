/**
 * DoorKeeper, Profile and Edit user: the login name and author address fields move into WordPress's own
 * "Name" section. Next to the username (which WordPress shows greyed out) a "Change" link opens the field
 * to rename it; the author address sits right below. Without this script they stay in their own section.
 */
(function () {
	'use strict';
	var cfg = window.doorkeeperProfile || {};
	var userRow = document.querySelector('tr.user-user-login-wrap');
	var loginRow = document.querySelector('tr.doorkeeper-login-row');
	var slugRow = document.querySelector('tr.doorkeeper-slug-row');
	var table = document.querySelector('table.doorkeeper-account');
	if (!userRow || !loginRow || !slugRow || !table) {
		return;
	}
	var userCell = userRow.querySelector('td');
	var input = loginRow.querySelector('input');
	var heading = document.getElementById('doorkeeper-account');

	// "Change" after WordPress's greyed-out field, before its "cannot be changed" note.
	var change = Object.assign(document.createElement('button'), { type: 'button', className: 'button-link doorkeeper-change', textContent: cfg.change || 'Change' });
	var field = userCell.querySelector('#user_login');
	field.insertAdjacentElement('afterend', change);
	field.insertAdjacentText('afterend', ' ');
	// WordPress's "cannot be changed" note is no longer true: only "Change" is left (what changes it, and how,
	// is said once the field opens).
	var note = userCell.querySelector('.description');
	if (note) {
		note.remove();
	}
	// The warning about an obvious login name stays in sight, under the username.
	var weak = loginRow.querySelector('.doorkeeper-weak');
	if (weak) {
		userCell.appendChild(weak);
	}

	// "Cancel" next to the new name: back to the username as it is, nothing typed.
	var cancel = Object.assign(document.createElement('button'), { type: 'button', className: 'button-link doorkeeper-cancel', textContent: cfg.cancel || 'Cancel' });
	input.insertAdjacentElement('afterend', cancel);
	input.insertAdjacentText('afterend', ' ');

	// Into the Name section: the rename row (hidden until Change), then the author address.
	loginRow.hidden = true;
	userRow.after(loginRow);
	loginRow.after(slugRow);
	table.remove();
	if (heading) {
		heading.remove();
	}
	// Links to #doorkeeper-account (from the DoorKeeper settings) land on the username.
	userRow.id = 'doorkeeper-account';
	if (location.hash === '#doorkeeper-account') {
		userRow.scrollIntoView();
	}

	// Checked while typing, with the rules applied on save: the problem shows under the field before the profile
	// is sent, and the profile is not sent with one. The server checks again (and alone knows names already taken).
	var msg = cfg.msg || {};
	var weakList = cfg.weak || [];
	var slugInput = slugRow.querySelector('input');
	// As WordPress's sanitize_title() for an author address: lowercase, no accents, dots and spaces as hyphens.
	var title = function (s) {
		return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\./g, '-').replace(/[^a-z0-9_\s-]/g, '').trim().replace(/[\s-]+/g, '-');
	};
	var say = function (box, text) {
		var p = box.parentNode.querySelector('.doorkeeper-live');
		if (!p) {
			p = Object.assign(document.createElement('p'), { className: 'description doorkeeper-live' });
			p.style.color = '#b32d2e';
			p.setAttribute('role', 'status');
			box.parentNode.insertBefore(p, box.parentNode.querySelector('p.description'));
		}
		p.textContent = text ? '✗ ' + text.charAt(0).toUpperCase() + text.slice(1) : '';
		p.hidden = !text;
		box.setAttribute('aria-invalid', text ? 'true' : 'false');
		return !text;
	};
	var loginProblem = function () {
		var v = input.value.trim();
		if ('' === v || loginRow.hidden) return '';
		if (/[^A-Za-z0-9 _.\-@]/.test(v)) return msg.chars;
		if (v.length > 60) return msg.long;
		if (weakList.indexOf(v.toLowerCase()) > -1) return msg.guess;
		return '';
	};
	var slugProblem = function () {
		if (!slugInput || slugInput.value === slugInput.defaultValue) return '';
		var s = title(slugInput.value);
		var login = '' !== input.value.trim() && !loginRow.hidden ? input.value.trim() : field.value;
		if ('' === s) return msg.empty;
		if (s.length > 50) return msg.slugLong;
		if (s === title(login)) return msg.slugLogin;
		return '';
	};
	var checkLogin = function () { return say(input, loginProblem()); };
	var checkSlug = function () { return slugInput ? say(slugInput, slugProblem()) : true; };
	input.addEventListener('input', function () { checkLogin(); checkSlug(); });
	if (slugInput) {
		slugInput.addEventListener('input', checkSlug);
	}
	var form = input.form;
	if (form) {
		form.addEventListener('submit', function (e) {
			var okLogin = checkLogin();
			var okSlug = checkSlug();
			if (!okLogin || !okSlug) {
				e.preventDefault();
				(okLogin ? slugInput : input).focus();
			}
		});
	}

	change.addEventListener('click', function () {
		userRow.hidden = true;
		loginRow.hidden = false;
		input.focus();
	});
	cancel.addEventListener('click', function () {
		input.value = '';
		say(input, '');
		checkSlug();
		loginRow.hidden = true;
		userRow.hidden = false;
		change.focus();
	});
})();
