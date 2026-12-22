/**
 * DoorKeeper, anti-bot check: loads the ALTCHA widget only when needed and ties it to its form.
 * The widget script is downloaded at the first need: on comments and forum posts, by default, only when the
 * visitor touches the form.
 */
(function () {
	'use strict';
	var d = document, loading = null;

	function loadWidget(src) {
		if (window.customElements && customElements.get('altcha-widget')) {
			return Promise.resolve();
		}
		if (!loading) {
			loading = new Promise(function (ok, ko) {
				var s = d.createElement('script');
				s.src = src;
				s.defer = true;
				s.onload = ok;
				s.onerror = ko;
				d.head.appendChild(s);
			}).then(function () { return customElements.whenDefined('altcha-widget'); });
		}
		return loading;
	}

	// The site's own strings, in the widget's global registry, for the page language.
	function setStrings(w) {
		try {
			var reg = globalThis.$altcha && globalThis.$altcha.i18n;
			if (reg && typeof reg.set === 'function' && w.dataset.dkStrings) {
				reg.set((d.documentElement.lang || 'en').split('-')[0], JSON.parse(w.dataset.dkStrings));
			}
		} catch (e) {}
	}

	function state(w) { return typeof w.getState === 'function' ? w.getState() : ''; }
	function start(w) {
		if (typeof w.verify === 'function' && state(w) !== 'verified' && state(w) !== 'verifying') {
			w.verify();
		}
	}

	function bind(w) {
		var form = w.closest('form');
		var ready = function () {
			return loadWidget(w.dataset.dkSrc).then(function () {
				setStrings(w);
				// Expired (the comment took more than 20 minutes): a new one is fetched by itself.
				if (!w.dataset.dkBound) {
					w.dataset.dkBound = '1';
					w.addEventListener('statechange', function (e) {
						if (e.detail && e.detail.state === 'expired') {
							start(w);
						}
					});
				}
			});
		};

		// Submit button off until the check is verified.
		var buttons = form && w.dataset.dkLock ? form.querySelectorAll('button[type=submit], input[type=submit], button:not([type])') : [];
		var lock = function (on) {
			buttons.forEach(function (b) {
				b.disabled = on;
				b.classList.toggle('dk-altcha-wait', on);
				if (on) {
					b.title = w.dataset.dkWait || '';
				} else {
					b.removeAttribute('title');
				}
			});
		};
		if (buttons.length) {
			lock(true);
			w.addEventListener('statechange', function (e) { lock(!(e.detail && e.detail.state === 'verified')); });
		}

		if (w.getAttribute('auto') === 'off' && form) {
			// Comments and forum: nothing until the visitor touches the form.
			form.addEventListener('focusin', function () { ready().then(function () { start(w); }); }, { once: true });
		} else {
			ready();
		}

		if (!form) {
			return;
		}
		// Forms sent by script (Contact Form 7): the page is not reloaded and its own handler sends the form.
		var ajax = !!w.dataset.dkAjax;
		var pass = false;
		var send = function (submitter) {
			if (ajax && form.requestSubmit) {
				// A new submit event, now verified: the form's own handler sends it. It goes through this one
				// untouched, whatever the widget reports at that instant.
				pass = true;
				try { form.requestSubmit(submitter || undefined); } catch (err) { form.requestSubmit(); } finally { pass = false; }
			} else {
				HTMLFormElement.prototype.submit.call(form);
			}
		};
		// Sent before the check is over: wait for it, then send. For script-sent forms this runs first (capture
		// phase) and stops the others, or the form would go without the solution.
		form.addEventListener('submit', function (e) {
			if (pass || state(w) === 'verified') {
				return;
			}
			e.preventDefault();
			if (ajax) {
				e.stopImmediatePropagation();
			}
			var submitter = e.submitter;
			ready().then(function () {
				var go = function (ev) {
					if (ev.detail && ev.detail.state === 'verified') {
						w.removeEventListener('statechange', go);
						send(submitter);
					}
				};
				w.addEventListener('statechange', go);
				start(w);
				if (state(w) === 'verified') {
					w.removeEventListener('statechange', go);
					send(submitter);
				}
			});
		}, ajax);
		if (ajax) {
			// Each solution works once and the page stays: after every answer (sent, errors, spam) a new check.
			// A tick later, so the form's own reset after a sent message is over.
			form.addEventListener('wpcf7submit', function () {
				setTimeout(function () {
					ready().then(function () {
						if (typeof w.reset === 'function') { w.reset(); }
						start(w);
					});
				}, 0);
			});
		}
	}

	function init() { d.querySelectorAll('altcha-widget.dk-altcha').forEach(bind); }
	if (d.readyState === 'loading') {
		d.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
