/* DoorKeeper — settings page. */
(function () {
	'use strict';

	// An option that depends on another one shows only while that one is on.
	document.querySelectorAll('[data-dk-needs]').forEach(function (row) {
		var main = document.getElementById('dk-' + row.dataset.dkNeeds);
		if (!main) { return; }
		var sync = function () { row.hidden = !main.checked; };
		main.addEventListener('change', sync);
		sync();
	});

	// Back to a card from the address (Check again → #more for the card with id dk-more), once the page is complete.
	// The hash names no element, so the browser makes no jump of its own: one move, to the right place. Placed by
	// hand because WordPress keeps room for its admin bar in anchor jumps (scroll-padding) also on phones, where
	// the bar does not stay at the top but scrolls away: here the room is the bar's height only while it is fixed.
	var anchor = location.hash.length > 1 ? document.getElementById('dk-' + location.hash.slice(1)) : null;
	if (anchor && anchor.classList.contains('dk-card')) {
		window.addEventListener('load', function () {
			setTimeout(function () {
				var bar = document.getElementById('wpadminbar');
				var room = bar && 'fixed' === getComputedStyle(bar).position ? bar.offsetHeight : 0;
				window.scrollTo(0, anchor.getBoundingClientRect().top + window.pageYOffset - room - 12);
			}, 50);
		});
	}

	// Copy: clipboard API, or select the text when it is not available (plain http, old browsers).
	var copy = document.querySelector('.dk-copy');
	if (copy) {
		copy.addEventListener('click', function () {
			var text = document.getElementById('dk-cmd');
			var label = copy.textContent;
			var done = function () {
				copy.textContent = copy.dataset.done;
				setTimeout(function () { copy.textContent = label; }, 1500);
			};
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text.textContent).then(done);
			} else {
				var range = document.createRange();
				range.selectNodeContents(text);
				var sel = getSelection();
				sel.removeAllRanges();
				sel.addRange(range);
			}
		});
	}

	// Files to check (File integrity): View shows the end of the file below the row, read only. The server
	// takes the file by its list and place in the last check, never a path from here.
	var cfg = window.doorkeeperAdmin || {};
	function post(action, i, k) {
		var body = new FormData();
		body.append('action', action);
		body.append('_ajax_nonce', cfg.nonce);
		body.append('i', i);
		body.append('k', k || 'logs');
		return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); });
	}
	// The View button is an eye (open / crossed out), so it never changes size: only its label, for screen readers and the tooltip.
	function state(btn, text, pressed) {
		var sr = btn.querySelector('.screen-reader-text');
		btn.title = text;
		if (sr) { sr.textContent = text; }
		if (null !== pressed) { btn.setAttribute('aria-pressed', pressed ? 'true' : 'false'); }
	}
	document.querySelectorAll('.dk-log-view').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var li = btn.closest('li');
			var open = li.querySelector('.dk-log-box');
			if (open) {
				open.remove();
				state(btn, cfg.view, false);
				return;
			}
			btn.disabled = true;
			state(btn, cfg.loading, null);
			post('doorkeeper_log_view', btn.dataset.i, btn.dataset.k).then(function (res) {
				btn.disabled = false;
				state(btn, cfg.hide, true);
				var box = document.createElement('div');
				box.className = 'dk-log-box';
				if (!res || !res.success) {
					box.append(Object.assign(document.createElement('p'), { textContent: (res && res.data && res.data.message) || cfg.error }));
					li.append(box);
					return;
				}
				var pre = document.createElement('pre');
				pre.textContent = res.data.text || cfg.empty;
				box.append(pre);
				if (res.data.note) {
					box.append(Object.assign(document.createElement('p'), { className: 'dk-note', textContent: res.data.note }));
				}
				li.append(box);
				pre.scrollTop = pre.scrollHeight; // Newest lines in sight.
			}).catch(function () { btn.disabled = false; state(btn, cfg.view, false); });
		});
	});

	// Anti-bot check: the browser really loads the widget. If it refuses it (wrong Content-Type with nosniff, a
	// missing file), the box says what the server sent, since protected forms cannot be sent until it is fixed.
	var mime = document.getElementById('dk-altcha-mime');
	if (mime && cfg.widget) {
		var w = document.createElement('script');
		w.src = cfg.widget;
		w.onerror = function () {
			fetch(w.src, { method: 'HEAD', cache: 'no-store' }).then(function (r) {
				return r.ok ? (r.headers.get('content-type') || '?') : 'HTTP ' + r.status;
			}, function () { return '?'; }).then(function (t) {
				var p = mime.querySelector('p');
				p.textContent = p.textContent.replace('%TYPE%', t.split(';')[0]);
				mime.hidden = false;
			});
		};
		document.head.appendChild(w);
	}

	// File integrity: the check button stays off until the consent box is ticked (the server asks for it too).
	document.querySelectorAll('.dk-integrity-run').forEach(function (form) {
		var box = form.querySelector('input[name="dk_consent"]');
		var btn = form.querySelector('input[type="submit"], button[type="submit"]');
		if (!box || !btn) return;
		var sync = function () { btn.disabled = !box.checked; };
		box.addEventListener('change', sync);
		sync();
	});

	// Login address: the value goes to a hidden input, the field shows dots; holding the eye shows it,
	// a tap in the field shows it while editing. The dots are text, so they look the same in every browser.
	var field = document.getElementById('dk-slug');
	var eye = document.querySelector('.dk-eye');
	if (!field || !eye) {
		return;
	}
	var real = document.getElementById('dk-slug-real');
	if (!real) {
		return;
	}
	var shown = false; // The page arrives with the dots.

	function mask(on) {
		if (on === !shown) {
			return;
		}
		if (on) {
			real.value = field.value;
			field.value = real.value ? '•'.repeat(Math.min(real.value.length, 12)) : '';
		} else {
			field.value = real.value;
		}
		shown = !on;
		eye.setAttribute('aria-pressed', on ? 'false' : 'true');
	}

	// Hold the eye to see it (mouse, finger, or Space/Enter from the keyboard); let go and the dots come back.
	function show(e) {
		if (e) {
			e.preventDefault();
		}
		if (document.activeElement !== field) {
			mask(false);
		}
	}
	function hide() {
		if (document.activeElement !== field) {
			mask(true);
		}
	}
	var isKey = function (e) { return ' ' === e.key || 'Enter' === e.key; };
	eye.addEventListener('pointerdown', show);
	['pointerup', 'pointerleave', 'pointercancel'].forEach(function (ev) { eye.addEventListener(ev, hide); });
	eye.addEventListener('keydown', function (e) { if (isKey(e)) { show(e); } });
	eye.addEventListener('keyup', function (e) { if (isKey(e)) { hide(); } });
	eye.addEventListener('blur', hide);
	eye.addEventListener('contextmenu', function (e) { e.preventDefault(); });

	// It is a search field (to keep password managers out): there Escape empties it, and an empty address
	// turns the hidden login off on Save. Escape does nothing here.
	field.addEventListener('keydown', function (e) {
		if ('Escape' === e.key) {
			e.preventDefault();
		}
	});
	field.addEventListener('focus', function () { mask(false); });
	field.addEventListener('input', function () { real.value = field.value; });
	field.addEventListener('blur', function () { mask(true); });
	// Back to wp-login.php: an empty address turns the hidden login off on Save.
	var reset = document.querySelector('.dk-reset');
	if (reset) {
		reset.addEventListener('click', function () {
			real.value = '';
			field.value = '';
			shown = false;
			eye.setAttribute('aria-pressed', 'false');
			var note = document.createElement('span');
			note.textContent = reset.dataset.done;
			reset.replaceWith(note);
		});
	}
	field.form.addEventListener('submit', function () {
		if (shown) {
			real.value = field.value;
		}
	});
})();
