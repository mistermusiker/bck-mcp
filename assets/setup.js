/**
 * bck-mcp - page "Setup" (server check by itself, schedule with cron job, first backup) and the
 * buttons "Set up cron job" and "Remove cron job" on the page "Settings".
 * Creating and checking the key is done by backup.js, as on the page "Settings".
 *
 * @package BCK_MCP
 */
(function () {
	'use strict';

	var __ = wp.i18n.__, sprintf = wp.i18n.sprintf;

	var data = window.bckSetup || {};

	function $(id) {
		return document.getElementById(id);
	}

	function post(action, fields) {
		var body = new URLSearchParams();
		body.append('action', 'bck_mcp_' + action);
		body.append('_ajax_nonce', data.nonce);
		Object.keys(fields || {}).forEach(function (k) {
			body.append(k, fields[k]);
		});
		return fetch(data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) {
				return r.json().catch(function () {
					// translators: %s: HTTP status code, e.g. 500
					throw new Error(sprintf(__('The server did not answer usably (HTTP %s). Reload the page and try again. If it stays that way, copy the report under Diagnostics.', 'bck-mcp'), r.status));
				});
			})
			.then(function (j) {
				if (!j || !j.success) {
					throw new Error((j && j.data && j.data.message) || __('Unknown error. Reload the page and try again.', 'bck-mcp'));
				}
				return j.data;
			});
	}

	function busy(button, on, label) {
		if (!button) { return; }
		if (on) {
			button.dataset.label = button.textContent;
			button.textContent = label;
			button.disabled = true;
		} else {
			button.textContent = button.dataset.label || button.textContent;
			button.disabled = false;
		}
	}

	function fail(title, button) {
		return function (e) {
			busy(button, false);
			window.bckAlert({ title: title, message: e.message, type: 'error' });
		};
	}

	/* Small copy button next to an address: the text goes to the clipboard, the icon turns into
	   a check mark and "Copied" stands next to it for a moment. Without the clipboard the
	   address is selected, ready for Ctrl+C. */
	function copyText(button) {
		var icon = button.querySelector('.dashicons');
		var note = button.nextElementSibling && button.nextElementSibling.classList.contains('bck-copy-done') ? button.nextElementSibling : null;
		function done() {
			if (icon) { icon.className = 'dashicons dashicons-yes'; }
			if (note) { note.textContent = button.getAttribute('data-done') || ''; }
			setTimeout(function () {
				if (icon) { icon.className = 'dashicons dashicons-admin-page'; }
				if (note) { note.textContent = ''; }
			}, 1500);
		}
		function select() {
			var source = $(button.getAttribute('data-copy-from'));
			if (!source) { return; }
			var range = document.createRange();
			range.selectNodeContents(source);
			var sel = window.getSelection();
			sel.removeAllRanges();
			sel.addRange(range);
		}
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(button.getAttribute('data-copy-text')).then(done, select);
		} else {
			select();
		}
	}

	/* Step 1: check the server. Runs by itself when the server was never checked. */
	function check(button) {
		var progress = $('bck-setup-check-progress');
		var retry = $('bck-setup-check-retry');
		busy(button, true, __('Checking…', 'bck-mcp'));
		if (progress) { progress.hidden = false; }
		if (retry) { retry.hidden = true; }
		post('setup_check')
			.then(function () { location.reload(); })
			.catch(function (e) {
				busy(button, false);
				if (progress) { progress.hidden = true; }
				if (retry) { retry.hidden = false; }
				window.bckAlert({ title: __('Check not finished', 'bck-mcp'), message: e.message, type: 'error' });
			});
	}

	/* Step 4: turn the schedule on, with a cron job if wanted. */
	function schedule(button) {
		var cron = $('bck-setup-cron');
		busy(button, true, __('Turning on…', 'bck-mcp'));
		post('setup_schedule', {
			time: $('bck-setup-time').value,
			mail: $('bck-setup-mail').value,
			cron: cron && cron.checked ? '1' : '0'
		})
			.then(function (r) {
				if (r.cron === 'error') {
					window.bckAlert({ title: __('Cron job not added', 'bck-mcp'), message: r.cron_message, type: 'info', onClose: function () { location.reload(); } });
					return;
				}
				location.reload();
			})
			.catch(fail(__('Schedule not turned on', 'bck-mcp'), button));
	}

	/* First full backup; the page Backups shows the progress. */
	function first(button) {
		busy(button, true, __('Starting…', 'bck-mcp'));
		post('setup_first')
			.then(function (r) { location.href = r.url; })
			.catch(fail(__('Backup not started', 'bck-mcp'), button));
	}

	function cronInstall(button) {
		busy(button, true, __('Adding…', 'bck-mcp'));
		post('cron_install')
			.then(function (r) {
				window.bckAlert({ title: __('Cron job set up', 'bck-mcp'), message: r.message, type: 'success', onClose: function () { location.reload(); } });
			})
			.catch(fail(__('Cron job not set up', 'bck-mcp'), button));
	}

	function cronRemove(button) {
		window.bckConfirm({
			title: __('Remove cron job', 'bck-mcp'),
			message: __('The plugin takes its line out of the cron job list of this web space. Other entries stay as they are.', 'bck-mcp') + '\n\n' + __('After that, a run starts only with the first page view after the planned time.', 'bck-mcp'),
			confirmText: __('Remove cron job', 'bck-mcp'),
			onConfirm: function () {
				busy(button, true, __('Removing…', 'bck-mcp'));
				post('cron_remove')
					.then(function (r) {
						window.bckAlert({ title: __('Cron job removed', 'bck-mcp'), message: r.message, type: 'success', onClose: function () { location.reload(); } });
					})
					.catch(fail(__('Cron job not removed', 'bck-mcp'), button));
			}
		});
	}

	document.addEventListener('click', function (e) {
		var t = e.target.closest('button');
		if (!t || t.disabled) { return; }
		if (t.hasAttribute('data-copy-text')) { copyText(t); return; }
		if (t.id === 'bck-setup-check') { check(t); return; }
		if (t.id === 'bck-setup-schedule-on') { schedule(t); return; }
		if (t.id === 'bck-setup-first') { first(t); return; }
		if (t.id === 'bck-cron-install') { cronInstall(t); return; }
		if (t.id === 'bck-cron-remove') { cronRemove(t); }
	});

	/* Enter in the time or address field turns the schedule on. */
	['bck-setup-time', 'bck-setup-mail'].forEach(function (id) {
		var field = $(id);
		if (!field) { return; }
		field.addEventListener('keydown', function (e) {
			var go = $('bck-setup-schedule-on');
			if (e.key === 'Enter' && go && !go.disabled) {
				e.preventDefault();
				schedule(go);
			}
		});
	});

	if (data.autoCheck && $('bck-setup-check-progress')) {
		check(null);
	}
})();
