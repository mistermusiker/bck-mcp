/**
 * bck-mcp - Google Drive: check and close the connection (Settings page), test upload and large
 * upload test (Diagnostics page).
 *
 * @package BCK_MCP
 */
(function () {
	'use strict';

	var __ = wp.i18n.__, _x = wp.i18n._x, sprintf = wp.i18n.sprintf;
	var data = window.bckGoogle || {};

	function $(id) {
		return document.getElementById(id);
	}

	function post(action) {
		var body = new URLSearchParams();
		body.append('action', 'bck_mcp_' + action);
		body.append('_ajax_nonce', data.nonce);
		return fetch(data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) {
				return r.json().catch(function () {
					// translators: %d: HTTP status code
					throw new Error(sprintf(__('The server answered with HTTP %d without usable data.', 'bck-mcp'), r.status));
				});
			})
			.then(function (j) {
				if (!j || !j.success) {
					throw new Error((j && j.data && j.data.message) || __('Unknown error.', 'bck-mcp'));
				}
				return j.data;
			});
	}

	/* The card at the top and the row of the test list show the new state at once. */
	function stat(which, d) {
		var el = $('bck-stat-' + which);
		if (el && d.stat) {
			el.outerHTML = d.stat;
		}
		var chip = $('bck-chip-' + which);
		if (chip && d.chip) { chip.innerHTML = d.chip; }
		var time = $('bck-time-' + which);
		if (time && d.time) { time.textContent = d.time; }
		var more = $('bck-more-' + which);
		if (more) { more.open = true; }
	}

	/* A number in the format of the page language (the lang attribute WordPress sets). */
	function num(value) {
		try {
			return value.toLocaleString(document.documentElement.lang || undefined);
		} catch (e) {
			return value.toLocaleString();
		}
	}

	function mb(bytes) {
		return num(Math.round(bytes / 1048576 * 10) / 10) + ' MB';
	}

	/* Copy buttons: text to the clipboard, otherwise select the value. */
	function copy(button) {
		var text = button.getAttribute('data-copy');
		var done = function () {
			var label = button.textContent;
			button.textContent = __('Copied', 'bck-mcp');
			setTimeout(function () { button.textContent = label; }, 1500);
		};
		var fallback = function () {
			var code = button.parentNode.querySelector('code');
			if (code) {
				var range = document.createRange();
				range.selectNodeContents(code);
				var sel = window.getSelection();
				sel.removeAllRanges();
				sel.addRange(range);
			}
		};
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done).catch(fallback);
		} else {
			fallback();
		}
	}

	/* Test upload: start, then chunk by chunk to the end. Returns a promise that ends with the
	   state ({ state: ok | bad, error }); "Run all quick tests" in admin.js waits for it.
	   quiet: show no error dialog, the caller reports the result. */
	function runProbe(button, quiet) {
		return new Promise(function (resolve) {
			var progress = $('bck-progress-probe');
			button.disabled = true;
			progress.hidden = false;
			progress.textContent = __('Encrypting the test file and preparing the upload …', 'bck-mcp');

			function fail(e) {
				button.disabled = false;
				progress.hidden = true;
				if (!quiet) {
					window.bckAlert({ title: __('Test upload not finished', 'bck-mcp'), message: e.message, type: 'error' });
				}
				resolve({ state: 'bad', error: e.message });
			}
			function next() {
				post('probe_step')
					.then(function (d) {
						if (d.done) {
							$('bck-result-probe').innerHTML = d.html;
							var chip = $('bck-chip-probe');
							if (chip && d.chip) { chip.innerHTML = d.chip; }
							var time = $('bck-time-probe');
							if (time && d.time) { time.textContent = d.time; }
							stat('probe', d);
							progress.hidden = true;
							button.disabled = false;
							resolve({ state: /bck-chip-bad/.test(d.chip || '') ? 'bad' : 'ok' });
							return;
						}
						// translators: 1: size uploaded, e.g. 16 MB, 2: size of the test file, e.g. 32 MB
						progress.textContent = sprintf(__('%1$s of %2$s uploaded …', 'bck-mcp'), mb(d.offset), mb(d.size));
						next();
					})
					.catch(fail);
			}
			post('probe_start')
				.then(function (d) {
					// translators: 1: size uploaded, e.g. 16 MB, 2: size of the test file, e.g. 32 MB
					progress.textContent = sprintf(__('%1$s of %2$s uploaded …', 'bck-mcp'), '0', mb(d.size));
					next();
				})
				.catch(fail);
		});
	}
	window.bckRunProbe = runProbe;

	function size(bytes) {
		if (bytes >= 1073741824) {
			return num(Math.round(bytes / 1073741824 * 100) / 100) + ' GB';
		}
		return mb(bytes);
	}

	/* Large upload test: start, then up to 8 seconds of upload per request, part by part. */
	function runBig(button) {
		var progress = $('bck-progress-big');
		button.disabled = true;
		progress.hidden = false;
		progress.textContent = __('Creating the folder and encrypting part 1 …', 'bck-mcp');

		function show(d) {
			// translators: 1: number of the part, 2: number of parts, 3: size uploaded, e.g. 1.2 GB, 4: total size, e.g. 1.5 GB
			progress.textContent = sprintf(__('Part %1$s of %2$s, %3$s of %4$s uploaded …', 'bck-mcp'), d.part, d.parts, size(d.bytes), size(d.total));
		}
		function fail(e) {
			button.disabled = false;
			progress.hidden = true;
			window.bckAlert({ title: __('Large upload test not finished', 'bck-mcp'), message: e.message, type: 'error' });
		}
		function next() {
			post('big_step')
				.then(function (d) {
					if (d.done) {
						$('bck-result-big').innerHTML = d.html;
						stat('big', d);
						progress.hidden = true;
						button.disabled = false;
						return;
					}
					show(d);
					next();
				})
				.catch(fail);
		}
		post('big_start')
			.then(function (d) {
				show(d);
				next();
			})
			.catch(fail);
	}

	document.addEventListener('click', function (e) {
		var copyButton = e.target.closest('[data-copy]');
		if (copyButton) {
			copy(copyButton);
			return;
		}
		if (e.target.id === 'bck-probe') {
			runProbe(e.target);
			return;
		}
		if (e.target.id === 'bck-big') {
			runBig(e.target);
			return;
		}
		if (e.target.id === 'bck-google-check') {
			var b = e.target;
			b.disabled = true;
			post('google_check')
				.then(function (d) {
					b.disabled = false;
					window.bckAlert({ title: __('Connection checked', 'bck-mcp'), message: d.message, type: 'success' });
				})
				.catch(function (err) {
					b.disabled = false;
					window.bckAlert({ title: __('Connection problem', 'bck-mcp'), message: err.message, type: 'error' });
				});
		}
	});

	/* Disconnect only after confirming in the dialog. */
	var form = $('bck-disconnect');
	if (form) {
		form.addEventListener('submit', function (e) {
			if (form.dataset.confirmed === '1') {
				return;
			}
			e.preventDefault();
			window.bckConfirm({
				title: __('Disconnect from Google', 'bck-mcp'),
				message: __('After this, the plugin cannot upload anything until you connect again. The backups in Google Drive are kept.', 'bck-mcp'),
				confirmText: _x('Disconnect', 'confirm button', 'bck-mcp'),
				confirmClass: 'danger',
				onConfirm: function () {
					form.dataset.confirmed = '1';
					form.submit();
				}
			});
		});
	}
})();
