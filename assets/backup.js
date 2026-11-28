/**
 * bck-mcp - page "Backups" (back up now, upload, download, delete, weeks and details that fold open), key
 * and the dialogs for schedule, notifications and updates on the page "Settings", the key line check, opening
 * a backup as a test and the check in Google Drive on the page "Restore", and the
 * interrupted-step test on the page "Diagnostics".
 *
 * @package BCK_MCP
 */
(function () {
	'use strict';

	var __ = wp.i18n.__, _x = wp.i18n._x, sprintf = wp.i18n.sprintf;
	var data = window.bckBackup || {};
	var polling = false;

	function $(id) {
		return document.getElementById(id);
	}

	function esc(str) {
		var d = document.createElement('div');
		d.textContent = String(str == null ? '' : str);
		return d.innerHTML;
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
					// The server said no and named the reason; told apart from "no answer came".
					var refusal = new Error((j && j.data && j.data.message) || __('Unknown error. Reload the page and try again.', 'bck-mcp'));
					refusal.refused = true;
					throw refusal;
				}
				return j.data;
			});
	}

	function fail(title) {
		return function (e) {
			window.bckAlert({ title: title, message: e.message, type: 'error' });
		};
	}

	/* ---------------------------------------------------------------- */
	/* Key                                                               */
	/* ---------------------------------------------------------------- */

	/* Copy via the clipboard API, otherwise by selecting the shown line (execCommand). */
	function copyText(text, button, source) {
		var label = button.textContent;
		var done = function () {
			button.textContent = __('Copied', 'bck-mcp');
			setTimeout(function () { button.textContent = label; }, 1500);
		};
		var fallback = function () {
			var ok = false;
			try {
				var range = document.createRange();
				range.selectNodeContents(source);
				var sel = window.getSelection();
				sel.removeAllRanges();
				sel.addRange(range);
				ok = document.execCommand('copy');
				sel.removeAllRanges();
			} catch (e) {
				ok = false;
			}
			if (ok) {
				done();
			} else {
				window.bckAlert({ title: __('Copying is not possible', 'bck-mcp'), message: __('Please select the key line in the dialog and copy it: Ctrl+C, on a Mac Cmd+C.', 'bck-mcp'), type: 'info' });
			}
		};
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done).catch(fallback);
		} else {
			fallback();
		}
	}

	/*
	 * The line is shown only here. The dialog does not close on a click beside it or on ESC;
	 * Cancel and × discard the new key (it was never used), the previous key stays active.
	 */
	function showKey(k) {
		var html =
			'<p>' + esc(__('This is your key line. It is shown only this once. Keep the key line in two safe places, for example in the password manager and on a USB stick. Never in the same Google Drive as the backups. Without it no backup can be opened.', 'bck-mcp')) + '</p>' +
			'<div class="bck-keyline">' + esc(k.line) + '</div>' +
			// translators: 1: key ID, e.g. MRM2-QBWM, 2: date, 3: name of the site
			'<p class="bck-dialog-meta">' + esc(sprintf(__('Key ID %1$s · created %2$s · %3$s', 'bck-mcp'), k.fingerprint, k.created, data.site)) + '</p>' +
			'<p class="bck-dialog-meta">' + esc(__('Print prints the emergency sheet with this line, to keep in a safe. Print it straight on a printer, not as a PDF: a PDF would be one more file with the key.', 'bck-mcp')) + '</p>' +
			'<label class="bck-dialog-check"><input type="checkbox" id="bck-key-saved"> ' + esc(__('I have saved the key.', 'bck-mcp')) + '</label>' +
			'<p class="bck-dialog-meta" style="margin:12px 0 0">' + esc(__('Cancel discards this new key. A key that was active so far stays active.', 'bck-mcp')) + '</p>';
		var discarding = false;
		var d = window.bckDialog({
			title: __('New backup key', 'bck-mcp'),
			html: html,
			wide: true,
			sticky: true,
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{ text: __('Copy key', 'bck-mcp'), kind: 'secondary', onClick: function (dlg, btn) { copyText(k.line, btn, dlg.overlay.querySelector('.bck-keyline')); } },
				{ text: __('Print', 'bck-mcp'), kind: 'secondary', onClick: function (dlg, btn) {
					btn.disabled = true;
					printSheet(k)
						.then(function () { btn.disabled = false; })
						.catch(function (e) {
							btn.disabled = false;
							window.bckAlert({ title: __('Printing not possible', 'bck-mcp'), message: e.message, type: 'error' });
						});
				} },
				{ text: __('Continue to the check', 'bck-mcp'), kind: 'primary', disabled: true, onClick: function (dlg) { dlg.close(); verifyDialog(true); } }
			],
			onClose: function () {
				if (discarding) { return; }
				discarding = true;
				post('key_discard', { fp: k.fingerprint })
					.then(function () { location.reload(); })
					.catch(function (e) {
						window.bckAlert({ title: __('Key not discarded', 'bck-mcp'), message: e.message, type: 'error', onClose: function () { location.reload(); } });
					});
			}
		});
		var box = d.overlay.querySelector('#bck-key-saved');
		box.addEventListener('change', function () {
			d.button(3).disabled = !box.checked;
		});
		d.button(1).focus();
	}

	/*
	 * Print the emergency sheet with the new line: the sheet loads in a hidden frame of this page,
	 * gets the line there (it is checked in the browser, not sent again) and is printed. The frame
	 * is removed after printing.
	 */
	function printSheet(k) {
		var old = document.getElementById('bck-print-frame');
		if (old) {
			old.parentNode.removeChild(old);
		}
		var frame = document.createElement('iframe');
		frame.id = 'bck-print-frame';
		frame.tabIndex = -1;
		frame.setAttribute('aria-hidden', 'true');
		frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
		return new Promise(function (resolve, reject) {
			frame.onload = function () {
				var w = frame.contentWindow;
				if (!w || !w.bckSheet) {
					frame.parentNode.removeChild(frame);
					reject(new Error(__('The emergency sheet could not be loaded. Please reload the page.', 'bck-mcp')));
					return;
				}
				w.bckSheet.insert(k.line, k.fingerprint).then(function (r) {
					if (r.error) {
						frame.parentNode.removeChild(frame);
						reject(new Error(r.error));
						return;
					}
					w.addEventListener('afterprint', function () {
						if (frame.parentNode) {
							frame.parentNode.removeChild(frame);
						}
					});
					w.focus();
					w.print();
					resolve();
				}, reject);
			};
			frame.src = data.sheet;
			document.body.appendChild(frame);
		});
	}

	function verifyDialog(afterCreate) {
		var html =
			'<p>' + esc(afterCreate
				? __('Paste the line you just saved here, preferably from your file, not from the clipboard. That way you know it was saved completely. The plugin checks whether it is complete and matches the public key, and forgets it right away.', 'bck-mcp')
				: __('Paste your saved key line. The plugin checks whether it is complete and matches the public key, and forgets it right away.', 'bck-mcp')) +
			'</p>' +
			'<input type="password" class="bck-dialog-input" id="bck-key-input" autocomplete="off" spellcheck="false" placeholder="bck_priv_…">' +
			'<div class="bck-dialog-error" id="bck-key-error"></div>';
		var d = window.bckDialog({
			title: __('Check key', 'bck-mcp'),
			html: html,
			wide: true,
			sticky: true,
			focus: '#bck-key-input',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{ text: _x('Check', 'button', 'bck-mcp'), kind: 'primary', onClick: check }
			],
			onClose: afterCreate ? function () { location.reload(); } : null
		});
		var input = d.overlay.querySelector('#bck-key-input');
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				check(d, d.button(1));
			}
		});
		function check(dlg, btn) {
			var err = dlg.overlay.querySelector('#bck-key-error');
			err.textContent = '';
			btn.disabled = true;
			post('key_verify', { line: input.value })
				.then(function (r) {
					input.value = '';
					dlg.close();
					window.bckAlert({ title: __('Key checked', 'bck-mcp'), message: r.message, type: 'success', onClose: function () { location.reload(); } });
				})
				.catch(function (e) {
					btn.disabled = false;
					err.textContent = e.message;
					input.focus();
				});
		}
	}

	function generate(button) {
		var go = function () {
			button.disabled = true;
			post('key_generate')
				.then(function (k) { button.disabled = false; showKey(k); })
				.catch(function (e) { button.disabled = false; fail(__('Key not created', 'bck-mcp'))(e); });
		};
		if (button.getAttribute('data-has-active') === '1') {
			window.bckConfirm({
				title: __('Change key', 'bck-mcp'),
				message: __('A new key is created. It becomes active as soon as you have checked its line; until then the previous key stays active.', 'bck-mcp') +
					'\n\n' + __('Keep the previous line: it opens all backups that were locked with the old key.', 'bck-mcp'),
				confirmText: __('Create new key', 'bck-mcp'),
				onConfirm: go
			});
		} else {
			go();
		}
	}

	/* ---------------------------------------------------------------- */
	/* Progress                                                          */
	/* ---------------------------------------------------------------- */

	function poll() {
		if (polling) {
			return;
		}
		var progress = $('bck-job-progress');
		if (!progress) {
			return; // This page shows no progress (Settings).
		}
		polling = true;
		var cancel = $('bck-job-cancel');
		progress.hidden = false;
		if (cancel) { cancel.hidden = false; }
		Array.prototype.forEach.call(document.querySelectorAll('#bck-backup-now, [data-download], [data-delete], #bck-verify-open, #bck-upload-start, [data-restore], #bck-drive-check, #bck-restore-discard, #bck-restore-apply, #bck-restore-undo, #bck-restore-old-delete'), function (b) { b.disabled = true; });
		var kill = $('bck-test-kill');
		if (kill) { kill.disabled = false; }

		function tick() {
			post('job_status')
				.then(function (s) {
					if (s.status === 'running') {
						if (cancel) { cancel.setAttribute('data-type', s.type || ''); } // The cancel dialog names what runs.
						// translators: 1: progress of the job, 2: number of the current step
						progress.textContent = sprintf(__('%1$s (step %2$s)', 'bck-mcp'), s.text, s.steps + 1);
						setTimeout(tick, 2000);
						return;
					}
					polling = false;
					if (s.status === 'done') {
						// After a backup the upload starts right away; give it a moment.
						progress.textContent = s.type === 'backup' ? __('Backup done, the upload to Google Drive starts …', 'bck-mcp') : __('Done.', 'bck-mcp');
						setTimeout(function () { location.reload(); }, s.type === 'backup' ? 2500 : 300);
					} else if (s.status === 'failed') {
						var failed = {
							backup: __('Backup failed', 'bck-mcp'),
							upload: __('Upload failed', 'bck-mcp'),
							verify: __('Test failed', 'bck-mcp'),
							restore: __('Preparing failed', 'bck-mcp')
						};
						window.bckAlert({ title: failed[s.type] || __('Job failed', 'bck-mcp'), message: s.error || __('Unknown error. Reload the page and try again.', 'bck-mcp'), type: 'error', onClose: function () { location.reload(); } });
					} else {
						location.reload();
					}
				})
				.catch(function () {
					setTimeout(tick, 4000);
				});
		}
		tick();
	}

	/* ---------------------------------------------------------------- */
	/* Download                                                          */
	/* ---------------------------------------------------------------- */

	/*
	 * Ask for the key line, let the server check it, then start the download. The server
	 * decrypts while sending; the browser shows the transfer, this page shows the outcome.
	 * The dialog does not close on a click beside it or on ESC, so a pasted line is not lost.
	 */
	function downloadDialog(button) {
		var id = button.getAttribute('data-download');
		var name = button.getAttribute('data-name') || id;
		var daily = button.getAttribute('data-kind') === 'daily';
		var html =
			'<p>' + (daily
				// translators: 1: id of the daily backup, 2: id of its full backup
				? sprintf(esc(__('You get the complete state of the daily backup %1$s: the full backup %2$s with all changes up to that day and the database of that day.', 'bck-mcp')), '<strong>' + esc(name) + '</strong>', esc(button.getAttribute('data-base-id')))
				// translators: %s: id of the full backup
				: sprintf(esc(__('You get the full backup %s: all files and the database.', 'bck-mcp')), '<strong>' + esc(name) + '</strong>')) +
			'</p>' +
			'<p>' + esc(__('Your browser downloads an archive file (.tar). It holds the database (database.sql) and the folder files with all files of the website. On a Mac a double click opens the archive, on Windows for example 7-Zip. Decryption happens during the download; no decrypted file is created on the server. The key line is not stored.', 'bck-mcp')) + '</p>' +
			'<input type="password" class="bck-dialog-input" id="bck-download-line" autocomplete="off" spellcheck="false" placeholder="bck_priv_…">' +
			'<div class="bck-dialog-error" id="bck-download-error"></div>';
		var d = window.bckDialog({
			title: __('Download backup', 'bck-mcp'),
			html: html,
			wide: true,
			sticky: true,
			focus: '#bck-download-line',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{ text: __('Download', 'bck-mcp'), kind: 'primary', onClick: start }
			]
		});
		var input = d.overlay.querySelector('#bck-download-line');
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				start(d, d.button(1));
			}
		});
		function start(dlg, btn) {
			var err = dlg.overlay.querySelector('#bck-download-error');
			err.textContent = '';
			if (!input.value.trim()) {
				err.textContent = __('Please paste the key line.', 'bck-mcp');
				input.focus();
				return;
			}
			btn.disabled = true;
			post('download_prepare', { id: id, line: input.value })
				.then(function (r) {
					submitDownload({ action: 'bck_mcp_download', _wpnonce: data.dlNonce, id: id, ticket: r.ticket, line: input.value });
					input.value = '';
					dlg.close();
					// translators: 1: file name, 2: size, e.g. 1.2 GB
					showDownload('waiting', sprintf(__('Download starts: %1$s (%2$s) …', 'bck-mcp'), r.name, r.size));
					pollDownload(r.ticket);
				})
				.catch(function (e) {
					btn.disabled = false;
					err.textContent = e.message;
					input.focus();
				});
		}
	}

	/* Post the request into a hidden frame: the answer is a file, so this page stays. */
	function submitDownload(fields) {
		var frame = $('bck-download-frame');
		if (!frame) {
			frame = document.createElement('iframe');
			frame.id = 'bck-download-frame';
			frame.name = 'bck-download-frame';
			frame.style.display = 'none';
			document.body.appendChild(frame);
		}
		var form = document.createElement('form');
		form.method = 'post';
		form.action = data.postUrl;
		form.target = frame.name;
		form.style.display = 'none';
		Object.keys(fields).forEach(function (k) {
			var i = document.createElement('input');
			i.type = 'hidden';
			i.name = k;
			i.value = fields[k];
			form.appendChild(i);
		});
		document.body.appendChild(form);
		form.submit();
		setTimeout(function () { form.parentNode.removeChild(form); }, 1000);
	}

	function showDownload(state, text) {
		var box = $('bck-download-status');
		box.hidden = false;
		var cls = { done: 'bck-ready', waiting: 'bck-progress', running: 'bck-progress', cancelled: 'bck-alert' };
		box.className = cls[state] || 'bck-error';
		box.textContent = text;
	}

	function pollDownload(ticket) {
		var lock = document.querySelectorAll('[data-download], [data-delete]');
		Array.prototype.forEach.call(lock, function (b) { b.disabled = true; });
		function tick() {
			post('download_status', { ticket: ticket })
				.then(function (s) {
					showDownload(s.state, s.text);
					if (s.state === 'waiting' || s.state === 'running') {
						setTimeout(tick, 2000);
						return;
					}
					Array.prototype.forEach.call(lock, function (b) { b.disabled = false; });
				})
				.catch(function () {
					setTimeout(tick, 4000);
				});
		}
		setTimeout(tick, 1500);
	}

	/* ---------------------------------------------------------------- */
	/* Schedule and Drive                                                */
	/* ---------------------------------------------------------------- */

	/* The switch saves at once, "Save" takes over the time and the address. */
	/*
	 * Settings: schedule, notifications and the waiting time of updates are changed in dialogs.
	 * Schedule and notifications save the same three values; each dialog changes its part and
	 * sends the others as they are.
	 */
	function scheduleFields(button, changes) {
		var f = {
			enabled: button.getAttribute('data-enabled') === '1' ? '1' : '0',
			time: button.getAttribute('data-time') || '',
			mail: button.getAttribute('data-mail') || ''
		};
		Object.keys(changes).forEach(function (k) { f[k] = changes[k]; });
		return f;
	}

	function saveFrom(d, b, action, fields) {
		var error = d.body.querySelector('.bck-dialog-error');
		b.disabled = true;
		error.textContent = '';
		post(action, fields)
			.then(function () { location.reload(); })
			.catch(function (e) {
				b.disabled = false;
				error.textContent = e.message;
			});
	}

	function onEnter(d, selector) {
		var el = d.body.querySelector(selector);
		if (el) {
			el.addEventListener('keydown', function (e) {
				if (e.key === 'Enter') {
					e.preventDefault();
					d.button(1).click();
				}
			});
		}
	}

	/* Schedule: on or off, and the time. Switching it off asks once more. */
	function scheduleDialog(button) {
		var wasOn = button.getAttribute('data-enabled') === '1';
		var d = window.bckDialog({
			title: __('Schedule', 'bck-mcp'),
			html:
				'<label class="bck-dialog-check bck-dialog-row"><input type="checkbox" id="bck-sd-on"' + (wasOn ? ' checked' : '') + '> ' + esc(__('Make a backup every night', 'bck-mcp')) + '</label>' +
				'<label class="bck-hub-dlabel" for="bck-sd-time">' + esc(_x('Time', 'time of day', 'bck-mcp')) + '</label>' +
				'<input type="time" id="bck-sd-time" class="bck-dialog-input bck-hub-input bck-hub-time" step="60" value="' + esc(button.getAttribute('data-time') || '') + '">' +
				'<p class="bck-dialog-meta bck-hub-after">' + esc(button.getAttribute('data-about') || '') + '</p>' +
				'<p class="bck-dialog-error"></p>',
			focus: wasOn ? '#bck-sd-time' : '#bck-sd-on',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{
					text: __('Save', 'bck-mcp'),
					kind: 'primary',
					onClick: function (dd, b) {
						var on = dd.body.querySelector('#bck-sd-on').checked;
						var fields = scheduleFields(button, { enabled: on ? '1' : '0', time: dd.body.querySelector('#bck-sd-time').value });
						if (wasOn && !on) {
							window.bckConfirm({
								title: __('Switch the schedule off?', 'bck-mcp'),
								message: __('Then no backup is made at night any more. Backups are only made when you start one by hand.', 'bck-mcp'),
								confirmText: __('Switch off', 'bck-mcp'),
								confirmClass: 'danger',
								onConfirm: function () { saveFrom(dd, b, 'schedule_save', fields); }
							});
							return;
						}
						saveFrom(dd, b, 'schedule_save', fields);
					}
				}
			]
		});
		var on = d.body.querySelector('#bck-sd-on');
		var time = d.body.querySelector('#bck-sd-time');
		var sync = function () { time.disabled = !on.checked; };
		on.addEventListener('change', sync);
		sync();
		onEnter(d, '#bck-sd-time');
	}

	/* Notifications: the address the mails about problems go to. */
	function mailDialog(button) {
		var d = window.bckDialog({
			title: __('Notifications', 'bck-mcp'),
			html:
				'<label class="bck-hub-dlabel" for="bck-md-mail">' + esc(__('Send notifications about problems to', 'bck-mcp')) + '</label>' +
				'<input type="email" id="bck-md-mail" class="bck-dialog-input bck-hub-input" value="' + esc(button.getAttribute('data-mail') || '') + '" placeholder="' + esc(button.getAttribute('data-default') || '') + '">' +
				'<p class="bck-dialog-meta bck-hub-after">' + esc(button.getAttribute('data-hint') || '') + '</p>' +
				'<p class="bck-dialog-error"></p>',
			focus: '#bck-md-mail',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{
					text: __('Save', 'bck-mcp'),
					kind: 'primary',
					onClick: function (dd, b) {
						saveFrom(dd, b, 'schedule_save', scheduleFields(button, { mail: dd.body.querySelector('#bck-md-mail').value }));
					}
				}
			]
		});
		onEnter(d, '#bck-md-mail');
	}

	/* Updates: how long automatic updates wait. */
	/* Settings, Updates: one choice as radio cards (the choices come from the server). */
	function updatesDialog(button) {
		var choices = [];
		try { choices = JSON.parse(button.getAttribute('data-choices') || '[]'); } catch (err) { choices = []; }
		var current = button.getAttribute('data-mode');
		var cards = choices.map(function (c) {
			return '<label class="bck-hub-opt"><input type="radio" name="bck-ud-mode" value="' + esc(c.value) + '"' + (c.value === current ? ' checked' : '') + '>' +
				'<span class="bck-hub-opt-text"><span><strong>' + esc(c.title) + '</strong>' + (c.recommended ? ' ' + esc(__('(recommended)', 'bck-mcp')) : '') + '</span>' +
				'<small>' + esc(c.text) + '</small></span></label>';
		}).join('');
		window.bckDialog({
			title: __('Updates', 'bck-mcp'),
			html:
				'<p>' + esc(__('When does this site install a new version of bck-mcp?', 'bck-mcp')) + '</p>' +
				cards +
				'<p class="bck-dialog-error"></p>',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{
					text: __('Save', 'bck-mcp'),
					kind: 'primary',
					onClick: function (dd, b) {
						var chosen = dd.body.querySelector('input[name="bck-ud-mode"]:checked');
						saveFrom(dd, b, 'updates_save', { mode: chosen ? chosen.value : '' });
					}
				}
			]
		});
	}

	/* Open a backup as a test: the form from the template in a dialog. */
	function verifyStartDialog() {
		var tpl = $('bck-verify-template');
		if (!tpl) {
			window.bckAlert({ title: __('No full backup', 'bck-mcp'), message: __('The test needs a full backup on the server.', 'bck-mcp'), type: 'info' });
			return;
		}
		var d = window.bckDialog({
			title: __('Open a backup as a test', 'bck-mcp'),
			html: tpl.innerHTML,
			wide: true,
			sticky: true,
			focus: '#bck-verify-line',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{ text: _x('Start test', 'test decryption', 'bck-mcp'), kind: 'primary', onClick: start }
			]
		});
		var full = d.overlay.querySelector('#bck-verify-full');
		var daily = d.overlay.querySelector('#bck-verify-daily');
		var line = d.overlay.querySelector('#bck-verify-line');
		function filterDays() {
			var first = '';
			Array.prototype.forEach.call(daily.options, function (o) {
				if (!o.value) { return; }
				var match = o.getAttribute('data-base-id') === full.value;
				o.hidden = !match;
				o.disabled = !match;
				if (match && !first) { first = o.value; }
			});
			daily.value = first;
		}
		full.addEventListener('change', filterDays);
		filterDays();
		line.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				start(d, d.button(1));
			}
		});
		function start(dlg, btn) {
			var err = dlg.overlay.querySelector('#bck-verify-error');
			err.textContent = '';
			if (!line.value.trim()) {
				err.textContent = __('Please paste the key line.', 'bck-mcp');
				line.focus();
				return;
			}
			btn.disabled = true;
			post('verify_start', { full_id: full.value, daily_id: daily.value, line: line.value })
				.then(function (s) {
					line.value = '';
					dlg.close();
					var p = $('bck-job-progress');
					if (p) { p.textContent = s.text || __('Started …', 'bck-mcp'); }
					poll();
				})
				.catch(function (e) {
					btn.disabled = false;
					err.textContent = e.message;
					line.focus();
				});
		}
	}

	/*
	 * Restore, first part: the backup comes from the row of the list; choose the scope and paste
	 * the key line. The job fetches,
	 * checks and unpacks the backup next to the website. Once it has started, the page is loaded
	 * again and shows its progress in the row.
	 */
	function restoreDialog(chosen) {
		var tpl = $('bck-restore-template');
		if (!tpl) {
			return;
		}
		var d = window.bckDialog({
			title: __('Put a backup in', 'bck-mcp'),
			html: tpl.innerHTML,
			wide: true,
			sticky: true,
			focus: '#bck-restore-line',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{ text: __('Prepare a backup', 'bck-mcp'), kind: 'primary', onClick: start }
			]
		});
		// The backup was chosen in the list; the dialog names it and where it comes from.
		d.overlay.querySelector('#bck-restore-name').textContent = chosen.getAttribute('data-name');
		d.overlay.querySelector('#bck-restore-note').textContent = chosen.getAttribute('data-note');
		var id = chosen.getAttribute('data-restore');
		var line = d.overlay.querySelector('#bck-restore-line');
		line.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				start(d, d.button(1));
			}
		});
		function start(dlg, btn) {
			var err = dlg.overlay.querySelector('#bck-restore-error');
			var scope = dlg.overlay.querySelector('input[name="bck-restore-scope"]:checked');
			err.textContent = '';
			if (!line.value.trim()) {
				err.textContent = __('Please paste the key line.', 'bck-mcp');
				line.focus();
				return;
			}
			btn.disabled = true;
			post('restore_start', { id: id, scope: scope ? scope.value : 'all', line: line.value })
				.then(function () {
					line.value = '';
					dlg.close();
					// The page then shows the card of the running job: progress and "Cancel".
					location.reload();
				})
				.catch(function (e) {
					btn.disabled = false;
					err.textContent = e.message;
					line.focus();
				});
		}
	}

	/*
	 * Restore, second part: put the prepared backup in. The dialog says what happens and asks
	 * the two questions that are asked every time. The request can take a while, and when the
	 * files of WordPress change under it, its answer may not arrive. Only a refusal that names
	 * its reason leaves the dialog open; in every other case the page is loaded again and
	 * shows what is there.
	 */
	function reloadSoon() {
		setTimeout(function () { location.reload(); }, 8000);
	}

	function applyDialog() {
		var tpl = $('bck-apply-template');
		if (!tpl) {
			return;
		}
		var d = window.bckDialog({
			title: __('Put the backup in', 'bck-mcp'),
			html: tpl.innerHTML,
			wide: true,
			sticky: true,
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{ text: _x('Put in now', 'restore', 'bck-mcp'), kind: 'danger', onClick: go }
			]
		});
		function chosen(name) {
			var el = d.overlay.querySelector('input[name="' + name + '"]:checked');
			return el ? el.value : 'current';
		}
		function go(dlg, btn) {
			var err = dlg.overlay.querySelector('#bck-apply-error');
			err.textContent = '';
			btn.disabled = true;
			btn.textContent = __('Putting the backup in …', 'bck-mcp');
			post('restore_apply', { settings: chosen('bck-apply-settings'), config: chosen('bck-apply-config') })
				.then(function () { location.reload(); })
				.catch(function (e) {
					if (e && e.refused) {
						btn.disabled = false;
						btn.textContent = _x('Put in now', 'restore', 'bck-mcp');
						err.textContent = e.message;
						return;
					}
					// No answer: the request may still be at work. Never offer the button again.
					err.textContent = __('No answer came back. The page loads again in a moment and shows what is there.', 'bck-mcp');
					reloadSoon();
				});
		}
	}

	/*
	 * "Back up now": the same dialog as on the page "All sites" of a hub. The daily backup is
	 * the recommended choice; without a full backup there is nothing it could build on, so the
	 * first backup is a full one.
	 */
	function startDialog(btn) {
		var hasFull = btn.getAttribute('data-full') === '1';
		var daily = hasFull
			? '<label class="bck-hub-opt"><input type="radio" name="bck-kind" value="daily" checked>' +
				'<span class="bck-hub-opt-text"><span><strong>' + esc(__('Daily backup', 'bck-mcp')) + '</strong> ' + esc(__('(recommended)', 'bck-mcp')) + '</span><small>' + esc(__('Backs up everything that is new or changed since the last full backup. Usually takes a few minutes.', 'bck-mcp')) + '</small></span></label>'
			: '';
		window.bckDialog({
			/* translators: %s: site address, e.g. my-site.com */
			title: sprintf(__('Start backup for %s', 'bck-mcp'), btn.getAttribute('data-label') || ''),
			html: daily +
				'<label class="bck-hub-opt"><input type="radio" name="bck-kind" value="full"' + (hasFull ? '' : ' checked') + '>' +
				'<span class="bck-hub-opt-text"><span><strong>' + esc(__('Full backup', 'bck-mcp')) + '</strong></span><small>' + esc(hasFull ? __('Backs up the whole site. Takes as long as on Sundays.', 'bck-mcp') : __('Backs up the whole site. The first backup is always a full backup.', 'bck-mcp')) + '</small></span></label>' +
				'<p class="bck-dialog-meta">' + esc(__('You can close the page afterwards. The backup keeps running on the site and then goes to Google Drive.', 'bck-mcp')) + '</p>' +
				'<p class="bck-dialog-error"></p>',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{
					text: __('Start backup', 'bck-mcp'),
					kind: 'primary',
					onClick: function (d, b) {
						var kind = d.body.querySelector('input[name="bck-kind"]:checked');
						var error = d.body.querySelector('.bck-dialog-error');
						b.disabled = true;
						b.textContent = __('Starting …', 'bck-mcp');
						error.textContent = '';
						post('backup_start', { kind: kind ? kind.value : 'full' })
							.then(function (s) {
								d.close();
								$('bck-job-progress').textContent = s.text || __('Started …', 'bck-mcp');
								poll();
							})
							.catch(function (e) {
								b.disabled = false;
								b.textContent = __('Start backup', 'bck-mcp');
								error.textContent = e.message;
							});
					}
				}
			]
		});
	}

	/* Fold the details of one backup open and shut. */
	function toggleDetail(button) {
		var box = $(button.getAttribute('aria-controls'));
		if (!box) {
			return;
		}
		box.hidden = !box.hidden;
		button.setAttribute('aria-expanded', box.hidden ? 'false' : 'true');
	}

	/* Fold the weeks in the table open and shut. */
	function toggleGroup(button) {
		var body = button.closest('tbody');
		var open = button.getAttribute('aria-expanded') !== 'true';
		button.setAttribute('aria-expanded', open ? 'true' : 'false');
		if (open) {
			body.removeAttribute('data-closed');
		} else {
			body.setAttribute('data-closed', '1');
		}
		var icon = button.querySelector('.dashicons');
		if (icon) {
			icon.className = 'dashicons dashicons-arrow-' + (open ? 'down' : 'right') + '-alt2';
		}
	}

	/*
	 * Location "Server": the folder on the server has no address in the browser, so the
	 * link opens its path and the files in it.
	 */
	function filesDialog(button) {
		var files = [];
		try { files = JSON.parse(button.getAttribute('data-files') || '[]'); } catch (err) { files = []; }
		var rows = files.map(function (f) {
			return '<tr><td><code>' + esc(f[0]) + '</code></td><td class="bck-dialog-size">' + esc(f[1]) + '</td></tr>';
		}).join('');
		window.bckDialog({
			title: __('On the server', 'bck-mcp'),
			wide: true,
			html:
				'<p>' + esc(__('The backup is in the folder', 'bck-mcp')) + '</p>' +
				'<p><code class="bck-dialog-path">' + esc(button.getAttribute('data-path') || '').replace(/\//g, '/<wbr>') + '</code></p>' +
				'<table class="bck-dialog-files"><thead><tr><th>' + esc(_x('File', 'column', 'bck-mcp')) + '</th><th class="bck-dialog-size">' + esc(_x('Size', 'column', 'bck-mcp')) + '</th></tr></thead><tbody>' + rows + '</tbody></table>' +
				'<p class="bck-dialog-note">' + esc(__('The folder is locked from outside and can only be reached through the file manager or FTP of your host. You can put a backup in on the page Restore. “Download” gives it to you decrypted on your computer. For both you need your key line.', 'bck-mcp')) + '</p>',
			buttons: [{ text: __('Close', 'bck-mcp'), kind: 'primary' }]
		});
	}

	/* ---------------------------------------------------------------- */
	/* Clicks                                                            */
	/* ---------------------------------------------------------------- */

	document.addEventListener('click', function (e) {
		var t = e.target;
		// A button in the sentence on top of a page stands for a button further down.
		var press = t.closest('[data-press]');
		if (press) {
			var stands = $(press.getAttribute('data-press'));
			if (stands && !stands.disabled) {
				stands.click();
			}
			return;
		}
		// Saving the rescue page: fetch the file and hand it to the browser, so the page is
		// loaded again only after the file has arrived (it then shows "saved"). An open dialog
		// is left alone. If fetching fails, the link works as a plain download.
		var save = t.closest('[data-reload]');
		if (save) {
			e.preventDefault();
			fetch(save.href, { credentials: 'same-origin' })
				.then(function (r) {
					if (!r.ok) {
						throw new Error(String(r.status));
					}
					var name = /filename="([^"]+)"/.exec(r.headers.get('Content-Disposition') || '');
					return r.blob().then(function (b) { return { blob: b, name: name ? name[1] : 'bck-mcp-rescue.html' }; });
				})
				.then(function (f) {
					var a = document.createElement('a');
					var url = URL.createObjectURL(f.blob);
					a.href = url;
					a.download = f.name;
					document.body.appendChild(a);
					a.click();
					a.remove();
					setTimeout(function () {
						URL.revokeObjectURL(url);
						if (!document.querySelector('.bck-dialog-overlay')) {
							location.reload();
						}
					}, 1500);
				})
				.catch(function () { window.location.href = save.href; });
			return;
		}
		if (t.id === 'bck-key-generate') {
			generate(t);
			return;
		}
		if (t.id === 'bck-key-verify') {
			verifyDialog(false);
			return;
		}
		if (t.id === 'bck-backup-now') {
			startDialog(t);
			return;
		}
		var more = t.closest('.bck-detail-toggle');
		if (more) {
			toggleDetail(more);
			return;
		}
		if (t.id === 'bck-job-cancel') {
			// Title and button name what is cancelled; a plain "Cancel" would read as "close the dialog".
			var kinds = {
				backup: [__('Cancel backup', 'bck-mcp'), __('The backup ends at its next step. The unfinished backup is deleted.', 'bck-mcp'), _x('Cancel backup', 'button', 'bck-mcp')],
				upload: [__('Cancel upload', 'bck-mcp'), __('The upload ends at its next step. Next time it continues where it stopped.', 'bck-mcp'), _x('Cancel upload', 'button', 'bck-mcp')],
				verify: [__('Cancel test', 'bck-mcp'), __('The test ends at its next step. Nothing changes in the backup.', 'bck-mcp'), _x('Cancel test', 'button', 'bck-mcp')],
				restore: [__('Cancel preparing', 'bck-mcp'), __('The job ends at its next step. What was fetched and unpacked so far is removed. The website stays as it is.', 'bck-mcp'), _x('Cancel preparing', 'button', 'bck-mcp')]
			};
			var job = kinds[t.getAttribute('data-type')] || kinds.backup;
			window.bckConfirm({
				title: job[0],
				message: job[1],
				confirmText: job[2],
				cancelText: __('Keep running', 'bck-mcp'),
				confirmClass: 'danger',
				onConfirm: function () {
					post('job_cancel').catch(fail(__('Cancelling is not possible', 'bck-mcp')));
				}
			});
			return;
		}
		var dl = t.closest('[data-download]');
		if (dl) {
			downloadDialog(dl);
			return;
		}
		var place = t.closest('[data-files]');
		if (place) {
			filesDialog(place);
			return;
		}
		var del = t.closest('[data-delete]');
		if (del) {
			t = del;
			var id = t.getAttribute('data-delete');
			window.bckConfirm({
				title: __('Delete backup', 'bck-mcp'),
				message: t.getAttribute('data-drive') === '1'
					// translators: %s: backup id
					? sprintf(__('The backup %s is deleted on the server. It stays in Google Drive.', 'bck-mcp'), t.getAttribute('data-name') || id)
					// translators: %s: backup id
					: sprintf(__('The backup %s is deleted on the server. It is not in Google Drive and cannot be restored afterwards.', 'bck-mcp'), t.getAttribute('data-name') || id),
				confirmText: __('Delete', 'bck-mcp'),
				confirmClass: 'danger',
				onConfirm: function () {
					post('backup_delete', { id: id })
						.then(function () { location.reload(); })
						.catch(fail(__('Not deleted', 'bck-mcp')));
				}
			});
			return;
		}
		if (t.id === 'bck-schedule-change') {
			scheduleDialog(t);
			return;
		}
		if (t.id === 'bck-mail-change') {
			mailDialog(t);
			return;
		}
		if (t.id === 'bck-updates-change') {
			updatesDialog(t);
			return;
		}
		if (t.id === 'bck-verify-open') {
			verifyStartDialog();
			return;
		}
		var chosen = t.closest('[data-restore]');
		if (chosen) {
			restoreDialog(chosen);
			return;
		}
		if (t.id === 'bck-restore-apply') {
			applyDialog();
			return;
		}
		if (t.id === 'bck-restore-undo') {
			window.bckConfirm({
				title: __('Undo putting the backup in', 'bck-mcp'),
				message: __('The website becomes what it was right before the backup was put in. What has been added since then is lost. The backup then lies prepared next to the website again.', 'bck-mcp'),
				confirmText: _x('Undo', 'button', 'bck-mcp'),
				confirmClass: 'danger',
				onConfirm: function () {
					t.disabled = true;
					post('restore_undo')
						.then(function () { location.reload(); })
						.catch(function (e) {
							if (e && e.refused) { t.disabled = false; fail(__('Undoing is not possible', 'bck-mcp'))(e); } else { reloadSoon(); }
						});
				}
			});
			return;
		}
		if (t.id === 'bck-restore-old-delete') {
			window.bckConfirm({
				title: __('Delete the old state', 'bck-mcp'),
				message: t.getAttribute('data-confirm') || '',
				confirmText: __('Delete', 'bck-mcp'),
				confirmClass: 'danger',
				onConfirm: function () {
					t.disabled = true;
					post('restore_old_delete')
						.then(function () { location.reload(); })
						.catch(function (e) {
							if (e && e.refused) { t.disabled = false; fail(__('Deleting is not possible', 'bck-mcp'))(e); } else { reloadSoon(); }
						});
				}
			});
			return;
		}
		if (t.id === 'bck-restore-cancel') {
			window.bckConfirm({
				title: __('Cancel preparing', 'bck-mcp'),
				message: __('The job ends at its next step. What was fetched and unpacked so far is removed. The website stays as it is.', 'bck-mcp'),
				confirmText: _x('Cancel preparing', 'button', 'bck-mcp'),
				cancelText: __('Keep running', 'bck-mcp'),
				confirmClass: 'danger',
				onConfirm: function () {
					post('job_cancel').catch(fail(__('Cancelling is not possible', 'bck-mcp')));
				}
			});
			return;
		}
		if (t.id === 'bck-restore-discard') {
			window.bckConfirm({
				title: __('Discard the prepared backup', 'bck-mcp'),
				message: __('The unpacked files and the tables next to the website are removed. The website and the backups stay as they are.', 'bck-mcp'),
				confirmText: _x('Discard', 'button', 'bck-mcp'),
				confirmClass: 'danger',
				onConfirm: function () {
					t.disabled = true;
					post('restore_discard')
						.then(function () { location.reload(); })
						.catch(function (e) { t.disabled = false; fail(__('Discarding is not possible', 'bck-mcp'))(e); });
				}
			});
			return;
		}
		var groupButton = t.closest('.bck-group-toggle');
		if (groupButton) {
			toggleGroup(groupButton);
			return;
		}
		if (t.id === 'bck-mail-test') {
			t.disabled = true;
			post('mail_test')
				.then(function (r) { t.disabled = false; window.bckAlert({ title: __('Test mail', 'bck-mcp'), message: r.message, type: 'success' }); })
				.catch(function (e) { t.disabled = false; fail(__('Test mail not sent', 'bck-mcp'))(e); });
			return;
		}
		if (t.id === 'bck-drive-check') {
			// One button for Google Drive: first add the backups that are there but missing from
			// the list (several short calls), then check every file of the last 14 days.
			var line = $('bck-import-progress');
			var label = t.textContent;
			var stop = function () {
				t.disabled = false;
				t.textContent = label;
				if (line) { line.hidden = true; }
			};
			var checkFiles = function (read) {
				if (line) { line.hidden = false; line.textContent = __('Checking every file of the last 14 days …', 'bck-mcp'); }
				post('drive_check')
					.then(function (c) {
						stop();
						var text = [read.message, c.message].filter(function (s) { return s; }).join('\n\n');
						var type = c.ok === false ? 'error' : (read.ok === false ? 'info' : 'success');
						window.bckAlert({ title: __('Backups in Google Drive checked', 'bck-mcp'), message: text, type: type, onClose: function () { location.reload(); } });
					})
					.catch(function (e) {
						stop();
						window.bckAlert({ title: __('Check not possible', 'bck-mcp'), message: e.message, type: 'error', onClose: function () { if (read.added) { location.reload(); } } });
					});
			};
			var readDrive = function (more) {
				post('drive_import', more ? { more: '1' } : {})
					.then(function (r) {
						if (!r.done) {
							if (line) { line.hidden = false; line.textContent = r.text; }
							readDrive(true);
							return;
						}
						checkFiles(r);
					})
					.catch(function (e) { stop(); fail(__('Check not possible', 'bck-mcp'))(e); });
			};
			t.disabled = true;
			t.textContent = _x('Checking …', 'Google Drive check', 'bck-mcp');
			readDrive(false);
			return;
		}
		if (t.id === 'bck-upload-start') {
			t.disabled = true;
			post('upload_start')
				.then(function (s) {
					$('bck-job-progress').textContent = s.text || __('Upload starts …', 'bck-mcp');
					poll();
				})
				.catch(function (err) { t.disabled = false; fail(__('Upload not started', 'bck-mcp'))(err); });
			return;
		}
		if (t.id === 'bck-test-kill') {
			window.bckConfirm({
				title: __('Test an interruption', 'bck-mcp'),
				message: __('The next step of the running job ends without saving, as if the host stopped a process. The job should then continue on its own.', 'bck-mcp'),
				confirmText: __('Interrupt the next step', 'bck-mcp'),
				onConfirm: function () {
					post('test_kill')
						.then(function (r) { window.bckAlert({ title: __('Interruption set', 'bck-mcp'), message: r.message, type: 'info' }); })
						.catch(fail(__('Test not possible', 'bck-mcp')));
				}
			});
			return;
		}
	});

	if (data.running) {
		poll();
	}
})();
