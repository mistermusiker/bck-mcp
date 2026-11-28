/**
 * bck-mcp - hub: page "All sites" (ask again, details, back up now, update bck-mcp, add and
 * remove sites, the mails of the hub, switching it off) and section "Hub" in the settings
 * (switch on, connect, rights, disconnect, accept a key).
 *
 * @package BCK_MCP
 */
(function () {
	'use strict';

	var __ = wp.i18n.__, _x = wp.i18n._x, _n = wp.i18n._n, sprintf = wp.i18n.sprintf;
	var data = window.bckHub || {};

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
		body.append('action', 'bck_mcp_hub_' + action);
		body.append('_ajax_nonce', data.nonce);
		Object.keys(fields || {}).forEach(function (k) {
			body.append(k, fields[k]);
		});
		return fetch(data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) {
				return r.json().catch(function () {
					/* translators: %s: HTTP status code, e.g. 500 */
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

	function fail(title) {
		return function (e) {
			window.bckAlert({ title: title, message: e.message, type: 'error' });
		};
	}

	function setError(d, text) {
		var el = d.body.querySelector('.bck-dialog-error');
		if (el) {
			el.textContent = text || '';
		}
	}

	/* What the hub can do on a site, as checkboxes: viewing always, the rest as allowed. */
	function rightsHtml(startId, startOn, scheduleOn, updateOn) {
		return '<label class="bck-dialog-check bck-hub-check"><input type="checkbox" checked disabled> ' + esc(__('see whether the backups run (times, sizes, error messages)', 'bck-mcp')) + '</label>' +
			'<label class="bck-dialog-check bck-hub-check"><input type="checkbox" id="' + startId + '"' + (startOn ? ' checked' : '') + '> ' + esc(__('start a backup, at most three a day', 'bck-mcp')) + '</label>' +
			'<label class="bck-dialog-check bck-hub-check"><input type="checkbox" id="bck-hub-allow-schedule"' + (scheduleOn ? ' checked' : '') + '> ' + esc(__('turn the schedule on and change its time, never turn it off', 'bck-mcp')) + '</label>' +
			'<label class="bck-dialog-check bck-hub-check"><input type="checkbox" id="bck-hub-allow-update"' + (updateOn ? ' checked' : '') + '> ' + esc(__('update bck-mcp, only to signed versions from GitHub that already run on the hub', 'bck-mcp')) + '</label>';
	}

	var NEVER = __('Never: delete backups, turn the schedule off, restore the site, change other settings, install other software, see your key line or content.', 'bck-mcp');
	var SELF = 'self'; // Id of the hub itself in the list of sites.

	/* ---------------------------------------------------------------- */
	/* Page "All sites"                                                  */
	/* ---------------------------------------------------------------- */

	var summary = $('bck-hub-summary');
	var timers = {};
	var EVERY = 60000; // While the page is open, every site is asked once a minute.
	var ROUNDS = 120; // At most two hours, then the page stops asking by itself.

	function rowOf(id) {
		return document.querySelector('tr.bck-hub-row[data-site="' + id + '"]');
	}

	function detailOf(id) {
		return document.querySelector('tr.bck-hub-detail[data-detail="' + id + '"]');
	}

	function isOpen(id) {
		var d = detailOf(id);
		return !!(d && !d.hidden);
	}

	/* Replace the row and its details row by the new HTML from the server. */
	function replaceRow(id, html) {
		var row = rowOf(id);
		var det = detailOf(id);
		if (!row) {
			return;
		}
		var tpl = document.createElement('tbody');
		tpl.innerHTML = html;
		while (tpl.firstChild) {
			row.parentNode.insertBefore(tpl.firstChild, row);
		}
		row.parentNode.removeChild(row);
		if (det && det.parentNode) {
			det.parentNode.removeChild(det);
		}
	}

	function updateSummary() {
		if (!summary) {
			return;
		}
		post('summary', {}).then(function (r) {
			summary.innerHTML = r.html;
		}).catch(function () {});
	}

	function busy(id, on) {
		var row = rowOf(id);
		if (row) {
			row.classList.toggle('is-asking', on);
			row.setAttribute('aria-busy', on ? 'true' : 'false');
		}
	}

	function watchRunning(id, running) {
		if (timers[id]) {
			clearTimeout(timers[id].t);
		}
		if (!running) {
			delete timers[id];
			return;
		}
		var n = timers[id] ? timers[id].n + 1 : 0;
		if (n > 90) {
			delete timers[id];
			return;
		}
		timers[id] = {
			n: n,
			t: setTimeout(function () {
				refresh(id, true).then(function (r) {
					if (r && !r.running) {
						updateSummary();
					}
				});
			}, 20000)
		};
	}

	/*
	 * Ask a site again. light: ask the site in any case, Google Drive only when due. quiet: no
	 * "Asking …" in the row, and the row is only replaced when something changed.
	 */
	function refresh(id, force, light, quiet) {
		if (!quiet) {
			busy(id, true);
		}
		return post('refresh', { id: id, force: force ? '1' : '0', light: light ? '1' : '0', open: isOpen(id) ? '1' : '0' })
			.then(function (r) {
				var row = rowOf(id);
				if (!quiet || !row || row.getAttribute('data-html') !== r.html) {
					replaceRow(id, r.html);
					row = rowOf(id);
					if (row) {
						row.setAttribute('data-html', r.html);
					}
				}
				watchRunning(id, r.running);
				return r;
			})
			.catch(function (e) {
				busy(id, false);
				if (quiet) {
					return null; // A missed minute is no news; the next round asks again.
				}
				var row = rowOf(id);
				if (row) {
					var say = row.querySelector('.bck-hub-say');
					if (say) {
						/* translators: %s: error message */
						say.textContent = sprintf(__('Asking failed: %s', 'bck-mcp'), e.message);
					}
				}
				return null;
			});
	}

	function siteIds() {
		return Array.prototype.map.call(document.querySelectorAll('tr.bck-hub-row'), function (row) {
			return row.getAttribute('data-site');
		});
	}

	/* On opening the page: every site is asked at once, Google Drive only when due. */
	function refreshAll() {
		Promise.all(siteIds().map(function (id) {
			return refresh(id, true, true);
		})).then(updateSummary);
	}

	/*
	 * Once a minute while the page is visible: ask every site quietly, so a backup started on
	 * the site itself shows up here without reloading. Sites with a running task are asked
	 * every 20 seconds anyway (watchRunning).
	 */
	function poll() {
		var rounds = 0;
		setInterval(function () {
			// Not while hidden, and not while a dialog is open: it may belong to a row.
			if (document.hidden || rounds >= ROUNDS || document.querySelector('.bck-dialog-overlay')) {
				return;
			}
			rounds++;
			var ids = siteIds().filter(function (id) {
				return !timers[id];
			});
			if (!ids.length) {
				return;
			}
			Promise.all(ids.map(function (id) {
				return refresh(id, true, true, true);
			})).then(updateSummary);
		}, EVERY);
	}

	/* Open the details of a site and bring them into view (links in the summary on top). */
	function openDetails(id) {
		var row = rowOf(id);
		var det = detailOf(id);
		if (!row || !det) {
			return;
		}
		if (det.hidden) {
			var btn = row.querySelector('[data-hub-toggle]');
			if (btn) {
				toggle(btn);
			}
		}
		row.scrollIntoView({ behavior: 'smooth', block: 'start' });
		var focus = row.querySelector('[data-hub-toggle]');
		if (focus) {
			focus.focus({ preventScroll: true });
		}
	}

	/*
	 * "Back up now": ask the site first. If a backup already runs there or starting is not
	 * possible any more, the row shows it and no dialog opens.
	 */
	function startClicked(btn) {
		var id = btn.getAttribute('data-hub-start');
		var label = btn.getAttribute('data-label');
		btn.disabled = true;
		refresh(id, true, true).then(function (r) {
			updateSummary();
			if (!r) {
				btn.disabled = false; // The row says why asking failed.
				return;
			}
			if (r.running) {
				window.bckAlert({
					/* translators: %s: site address, e.g. my-site.com */
					title: sprintf(__('A backup is already running on %s', 'bck-mcp'), label),
					message: __('The row shows its progress and is updated by itself.', 'bck-mcp'),
					type: 'info'
				});
				return;
			}
			var fresh = rowOf(id) ? rowOf(id).querySelector('[data-hub-start]') : null;
			if (!r.can_start || !fresh) {
				window.bckAlert({ title: __('“Back up now” is not available right now', 'bck-mcp'), message: r.why || '', type: 'info' });
				return;
			}
			startDialog(fresh);
		});
	}

	function toggle(btn) {
		var row = btn.closest('tr.bck-hub-row');
		var det = row ? detailOf(row.getAttribute('data-site')) : null;
		if (!det) {
			return;
		}
		det.hidden = !det.hidden;
		btn.setAttribute('aria-expanded', det.hidden ? 'false' : 'true');
	}

	function startDialog(btn) {
		var id = btn.getAttribute('data-hub-start');
		var label = btn.getAttribute('data-label');
		var left = parseInt(btn.getAttribute('data-left'), 10);
		// The first backup of a site is always a full backup: nothing to choose.
		var first = btn.getAttribute('data-first') === '1';
		/* translators: %d: number of backups the hub may still start today */
		var leftText = left >= 0 ? sprintf(_n('The hub may start %d more backup on this site today.', 'The hub may start %d more backups on this site today.', left, 'bck-mcp'), left) + ' ' : '';
		window.bckDialog({
			/* translators: %s: site address, e.g. my-site.com */
			title: first ? sprintf(__('Make the first backup of %s', 'bck-mcp'), label) : sprintf(__('Start backup for %s', 'bck-mcp'), label),
			html: first
				? '<p>' + esc(__('The first backup is a full backup of the whole site. Depending on the size of the site, this takes a few minutes.', 'bck-mcp')) + '</p>' +
				'<p class="bck-dialog-meta">' + esc(__('You can close the page afterwards. The backup keeps running on the site and then goes to Google Drive.', 'bck-mcp')) + '</p>' +
				'<p class="bck-dialog-error"></p>'
				: '<label class="bck-hub-opt"><input type="radio" name="bck-hub-kind" value="daily" checked>' +
				'<span class="bck-hub-opt-text"><span><strong>' + esc(__('Daily backup', 'bck-mcp')) + '</strong> ' + esc(__('(recommended)', 'bck-mcp')) + '</span><small>' + esc(__('Backs up everything that is new or changed since the last full backup. Usually takes a few minutes.', 'bck-mcp')) + '</small></span></label>' +
				'<label class="bck-hub-opt"><input type="radio" name="bck-hub-kind" value="full">' +
				'<span class="bck-hub-opt-text"><span><strong>' + esc(__('Full backup', 'bck-mcp')) + '</strong></span><small>' + esc(__('Backs up the whole site. Takes as long as on Sundays.', 'bck-mcp')) + '</small></span></label>' +
				'<p class="bck-dialog-meta">' + esc(leftText) + esc(__('You can close the page afterwards. The backup keeps running on the site and then goes to Google Drive.', 'bck-mcp')) + '</p>' +
				'<p class="bck-dialog-error"></p>',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{
					text: __('Start backup', 'bck-mcp'),
					kind: 'primary',
					onClick: function (d, b) {
						var kind = d.body.querySelector('input[name="bck-hub-kind"]:checked');
						b.disabled = true;
						b.textContent = __('Starting …', 'bck-mcp');
						setError(d, '');
						post('start', { id: id, kind: first ? 'full' : (kind ? kind.value : 'daily'), open: isOpen(id) ? '1' : '0' })
							.then(function (r) {
								d.close();
								replaceRow(id, r.html);
								watchRunning(id, r.running);
								updateSummary();
								if (r.note) {
									window.bckAlert({ title: __('Full backup started', 'bck-mcp'), message: r.note, type: 'info' });
								}
							})
							.catch(function (e) {
								b.disabled = false;
								b.textContent = __('Start backup', 'bck-mcp');
								setError(d, e.message);
							});
					}
				}
			]
		});
	}

	/* One entry for updateDialog() from an update button of a row. */
	function updateItem(b) {
		return {
			id: b.getAttribute('data-hub-update'),
			label: b.getAttribute('data-label'),
			from: b.getAttribute('data-from'),
			version: b.getAttribute('data-version')
		};
	}

	/*
	 * Every site that can be updated now, the hub first. A site that waits only for the hub is
	 * included when the hub itself is updated in the same go.
	 */
	function updateAll() {
		var buttons = Array.prototype.slice.call(document.querySelectorAll('tr.bck-hub-row [data-hub-update]'));
		var own = buttons.some(function (b) {
			return b.getAttribute('data-hub-update') === SELF && b.getAttribute('aria-disabled') !== 'true';
		});
		var items = buttons.filter(function (b) {
			return b.getAttribute('aria-disabled') !== 'true' || (own && b.getAttribute('data-hub-first-update') === '1');
		}).map(updateItem);
		items.sort(function (a, b) {
			return (a.id === SELF ? 0 : 1) - (b.id === SELF ? 0 : 1);
		});
		return items;
	}

	/*
	 * Update bck-mcp on one or more sites, one after the other. Each site fetches the signed
	 * release from GitHub itself; the dialog shows what each one answered. Afterwards the page
	 * reloads, so the rows and the button on top show the new state.
	 */
	function updateDialog(items) {
		if (!items.length) {
			return;
		}
		var version = items[0].version;
		var many = items.length > 1;
		var withHub = items.some(function (it) { return it.id === SELF; });
		var running = false;
		var finished = false;
		var changed = false;
		var stopped = false;
		var list = '<ul class="bck-hub-update-list">' + items.map(function (it) {
			/* translators: 1: version now, e.g. 0.9.13, 2: new version, e.g. 0.9.14 */
			return '<li data-update-item="' + esc(it.id) + '"><strong>' + esc(it.label) + '</strong> <span class="bck-hub-update-state">' + esc(sprintf(__('from %1$s to %2$s', 'bck-mcp'), it.from, it.version)) + '</span></li>';
		}).join('') + '</ul>';
		var d = window.bckDialog({
			/* translators: %d: number of sites; %s: site address, e.g. my-site.com */
			title: many ? sprintf(_n('Update bck-mcp on %d site', 'Update bck-mcp on %d sites', items.length, 'bck-mcp'), items.length) : sprintf(__('Update bck-mcp on %s', 'bck-mcp'), items[0].label),
			html:
				'<p>' + esc(many
					/* translators: %s: version, e.g. 0.9.14 */
					? sprintf(__('Each site fetches bck-mcp %s from GitHub itself, checks the signature and installs it. That usually takes less than a minute per site.', 'bck-mcp'), version)
					/* translators: 1: site address, e.g. my-site.com, 2: version, e.g. 0.9.14 */
					: sprintf(__('%1$s fetches bck-mcp %2$s from GitHub itself, checks the signature and installs it. That usually takes less than a minute.', 'bck-mcp'), items[0].label, version)) + '</p>' +
				list +
				(withHub && many ? '<p class="bck-dialog-meta">' + esc(__('The hub comes first, because a site installs only versions that already run on the hub.', 'bck-mcp')) + '</p>' : '') +
				'<p class="bck-dialog-meta">' + esc(__('If a backup or check is running on a site, the site installs the update as soon as it is finished.', 'bck-mcp')) + '</p>' +
				'<p class="bck-dialog-meta">' + esc(__('Please leave this page open until every site has answered.', 'bck-mcp')) + '</p>' +
				'<p class="bck-dialog-error"></p>',
			sticky: true,
			onClose: function () {
				stopped = true;
				if (changed) {
					window.location.reload();
				}
			},
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{
					/* translators: %d: number of sites; %s: version, e.g. 0.9.14 */
					text: many ? sprintf(_n('Update %d site', 'Update %d sites', items.length, 'bck-mcp'), items.length) : sprintf(__('Update to %s', 'bck-mcp'), version),
					kind: 'primary',
					onClick: function (dd, b) {
						if (finished) {
							dd.cancel(); // Runs onClose, which reloads the page after a change.
							return;
						}
						if (running) {
							return;
						}
						running = true;
						b.disabled = true;
						b.textContent = __('Updating …', 'bck-mcp');
						dd.button(0).hidden = true;
						var ok = 0;
						var step = function (i) {
							if (stopped) {
								return;
							}
							if (i >= items.length) {
								finished = true;
								b.disabled = false;
								b.textContent = __('Close', 'bck-mcp');
								/* translators: 1: number of sites that answered well, 2: number of sites */
								setError(dd, ok < items.length ? sprintf(__('%1$s of %2$s sites done. The lines above say what went wrong.', 'bck-mcp'), ok, items.length) : '');
								b.focus();
								return;
							}
							var it = items[i];
							var li = dd.body.querySelector('[data-update-item="' + it.id + '"]');
							var state = li ? li.querySelector('.bck-hub-update-state') : null;
							if (state) {
								state.textContent = __('updating …', 'bck-mcp');
							}
							post('update', { id: it.id, open: isOpen(it.id) ? '1' : '0' })
								.then(function (r) {
									ok++;
									if (r.status !== 'current') {
										changed = true;
									}
									if (state) {
										if (r.status === 'waiting') {
											/* translators: %s: version, e.g. 0.9.14 */
											state.textContent = sprintf(__('waits until the running backup or check is finished, then installs %s', 'bck-mcp'), r.version);
										} else if (r.status === 'current') {
											/* translators: %s: version, e.g. 0.9.14 */
											state.textContent = sprintf(__('already runs %s', 'bck-mcp'), r.version);
										} else {
											/* translators: %s: version, e.g. 0.9.14 */
											state.textContent = sprintf(__('now runs %s', 'bck-mcp'), r.version);
										}
									}
									if (li) {
										li.classList.add(r.status === 'waiting' ? 'is-wait' : 'is-ok');
									}
									if (!r.reload && r.html) {
										replaceRow(it.id, r.html);
									}
								})
								.catch(function (e) {
									if (state) {
										/* translators: %s: error message */
										state.textContent = sprintf(__('did not work: %s', 'bck-mcp'), e.message);
									}
									if (li) {
										li.classList.add('is-bad');
									}
								})
								.then(function () {
									step(i + 1);
								});
						};
						step(0);
					}
				}
			]
		});
		return d;
	}

	function removeSite(btn) {
		var id = btn.getAttribute('data-hub-remove');
		var label = btn.getAttribute('data-label');
		window.bckConfirm({
			title: __('Remove site from the overview?', 'bck-mcp'),
			/* translators: %s: site address, e.g. my-site.com */
			message: sprintf(__('%s then backs up on its own, without a hub: by its own schedule and with the same key. The hub no longer shows the site, no longer checks it and no longer mails when it falls silent.', 'bck-mcp'), label) + '\n\n' +
				__('You can add it again at any time with “Add site”.', 'bck-mcp'),
			confirmText: __('Remove', 'bck-mcp'),
			confirmClass: 'danger',
			onConfirm: function () {
				post('remove', { id: id }).then(function (r) {
					var row = rowOf(id);
					var det = detailOf(id);
					if (row) { row.parentNode.removeChild(row); }
					if (det) { det.parentNode.removeChild(det); }
					if (summary) { summary.innerHTML = r.summary; }
					if (!r.told) {
						/* translators: %s: site address, e.g. my-site.com */
						window.bckAlert({ title: __('Removed', 'bck-mcp'), message: sprintf(__('%s did not answer. It is no longer in the overview. On the site itself the connection still shows until you disconnect it there under Settings, Hub.', 'bck-mcp'), label), type: 'info' });
					} else {
						/* translators: %s: site address, e.g. my-site.com */
						window.bckAlert({ title: __('Site removed', 'bck-mcp'), message: sprintf(__('%s is no longer in this overview. The site has dropped the connection as well. From now on it backs up on its own, without a hub: by its own schedule and with the same key.', 'bck-mcp'), label), type: 'success' });
					}
				}).catch(fail(__('Removing failed', 'bck-mcp')));
			}
		});
	}

	/* Add site: check the address, open the site in a new tab, wait for the confirmation there.
	   The tab is opened at the click, so no popup blocker stops it. */
	function addDialog(prefill, suggest) {
		var d = window.bckDialog({
			title: __('Add site', 'bck-mcp'),
			html:
				'<label class="bck-hub-dlabel" for="bck-hub-url">' + esc(__('Address of the site', 'bck-mcp')) + '</label>' +
				'<input type="text" id="bck-hub-url" class="bck-dialog-input bck-hub-input" placeholder="' + esc(__('for example my-site.com', 'bck-mcp')) + '" autocomplete="url" spellcheck="false" value="' + esc(prefill || '') + '">' +
				'<label class="bck-hub-dlabel bck-hub-gap" for="bck-hub-time">' + esc(__('Schedule of the site: every night at', 'bck-mcp')) + '</label>' +
				'<input type="time" id="bck-hub-time" class="bck-dialog-input bck-hub-input bck-hub-time" step="60" value="' + esc(suggest || '02:00') + '">' +
				'<p class="bck-dialog-meta bck-hub-after">' + esc(__('The suggested time is one at which none of your other sites backs up yet. If the schedule of the site is still off, the site turns it on at this time when you confirm. A schedule that is already on stays as it is.', 'bck-mcp')) + '</p>' +
				/* translators: %s: version number, e.g. 0.7.0 */
				'<p class="bck-dialog-meta bck-hub-gap">' + esc(sprintf(__('Check first: bck-mcp %s or newer is installed there and connected to Google Drive, in the same Google account as this hub. And you can log in to the WP admin there.', 'bck-mcp'), data.minPeer)) + '</p>' +
				'<p class="bck-dialog-meta">' + esc(__('After “Next”, the site opens in a new tab. You confirm the connection there. This tab waits until then.', 'bck-mcp')) + '</p>' +
				'<p class="bck-dialog-error"></p>',
			focus: '#bck-hub-url',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{
					text: __('Next', 'bck-mcp'),
					kind: 'primary',
					onClick: function (dd, b) { go(dd, b); }
				}
			]
		});
		var input = d.body.querySelector('#bck-hub-url');
		var time = d.body.querySelector('#bck-hub-time');
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				go(d, d.button(1));
			}
		});

		function go(dd, b) {
			var url = input.value.trim();
			var wanted = time && time.value ? time.value : '';
			if (!url) {
				setError(dd, __('Please enter the address of the site, for example my-site.com.', 'bck-mcp'));
				input.focus();
				return;
			}
			var tab = null;
			try {
				tab = window.open('', '_blank');
			} catch (e) {
				tab = null;
			}
			if (tab) {
				try {
					tab.document.title = __('Preparing the connection …', 'bck-mcp');
					tab.document.body.innerHTML = '<p style="font:15px sans-serif;margin:40px">' + esc(__('The hub is checking the address. One moment …', 'bck-mcp')) + '</p>';
				} catch (e) { /* ignore */ }
			}
			b.disabled = true;
			b.textContent = __('Checking …', 'bck-mcp');
			setError(dd, '');
			post('add', { url: url, time: wanted })
				.then(function (r) {
					if (tab) {
						try { tab.opener = null; } catch (e) { /* ignore */ }
						tab.location.href = r.open;
					}
					dd.close();
					waitDialog(r, url, wanted, !tab);
				})
				.catch(function (e) {
					if (tab) {
						tab.close();
					}
					b.disabled = false;
					b.textContent = __('Next', 'bck-mcp');
					setError(dd, e.message);
					input.focus();
				});
		}
	}

	function waitDialog(r, url, wanted, blocked) {
		var stop = false;
		var d = window.bckDialog({
			title: __('Waiting for your confirmation', 'bck-mcp'),
			sticky: true,
			html:
				/* translators: %s: site address, e.g. my-site.com */
				'<p>' + sprintf(esc(__('In the new tab, %s shows the question “Connect to the hub?”. Please click “Connect” there.', 'bck-mcp')), '<strong>' + esc(r.label) + '</strong>') + '</p>' +
				(blocked ? '<p class="bck-hub-note">' + esc(__('The browser blocked the new tab. Please click “Open tab”.', 'bck-mcp')) + '</p>' : '') +
				'<p class="bck-dialog-meta">' + esc(__('If a login page appears there, log in. If an error or an empty page appears, first log in on the site and then click “Open tab” here. The link is valid for 10 minutes.', 'bck-mcp')) + '</p>' +
				(r.note ? '<p class="bck-hub-note">' + esc(r.note) + '</p>' : '') +
				'<p class="bck-hub-waiting"><span class="bck-hub-pulse" aria-hidden="true"></span><span>' + esc(__('waiting …', 'bck-mcp')) + '</span></p>',
			buttons: [
				{
					text: __('Cancel', 'bck-mcp'),
					kind: 'secondary',
					onClick: function (dd) {
						stop = true;
						post('pair_cancel', { code: r.code }).catch(function () {});
						dd.close();
					}
				},
				{
					text: __('Open tab', 'bck-mcp'),
					kind: blocked ? 'primary' : 'secondary',
					onClick: function () {
						var t = window.open(r.open, '_blank', 'noopener');
						if (!t) {
							window.location.href = r.open;
						}
					}
				}
			],
			onClose: function () {
				stop = true;
				post('pair_cancel', { code: r.code }).catch(function () {});
			}
		});

		function poll() {
			if (stop) {
				return;
			}
			post('pair_status', { code: r.code }).then(function (s) {
				if (stop) {
					return;
				}
				if (s.state === 'done') {
					stop = true;
					/* translators: %s: site address, e.g. my-site.com */
					d.body.innerHTML = '<p><strong>' + esc(__('Connected.', 'bck-mcp')) + '</strong> ' + esc(sprintf(__('The hub now asks %s for the first time.', 'bck-mcp'), r.label)) + '</p>';
					setTimeout(function () { window.location.reload(); }, 1200);
					return;
				}
				if (s.state === 'expired') {
					stop = true;
					d.close();
					window.bckDialog({
						title: __('Not connected', 'bck-mcp'),
						html: '<p>' + esc(__('The confirmation did not come within 10 minutes. The old link is no longer valid.', 'bck-mcp')) + '</p>',
						buttons: [
							{ text: __('Close', 'bck-mcp'), kind: 'secondary' },
							{ text: __('Try again', 'bck-mcp'), kind: 'primary', onClick: function (dd) { dd.close(); addDialog(url, wanted); } }
						]
					});
					return;
				}
				setTimeout(poll, 3000);
			}).catch(function () {
				setTimeout(poll, 5000);
			});
		}
		setTimeout(poll, 3000);
	}

	/* Schedule of a site: turn it on or change the time. Turning it off is only possible on the
	   site itself; so there is no switch here. */
	function scheduleDialog(btn) {
		var id = btn.getAttribute('data-hub-schedule');
		var on = btn.getAttribute('data-on') === '1';
		var label = btn.getAttribute('data-label');
		var saveText = on ? __('Save time', 'bck-mcp') : __('Turn schedule on', 'bck-mcp');
		var d = window.bckDialog({
			/* translators: %s: site address, e.g. my-site.com */
			title: on ? sprintf(__('Time for %s', 'bck-mcp'), label) : sprintf(__('Turn schedule on for %s', 'bck-mcp'), label),
			html:
				'<label class="bck-hub-dlabel" for="bck-hub-schedule-time">' + esc(__('A backup every night at', 'bck-mcp')) + '</label>' +
				'<input type="time" id="bck-hub-schedule-time" class="bck-dialog-input bck-hub-input bck-hub-time" step="60" value="' + esc(btn.getAttribute('data-time') || '02:00') + '">' +
				'<p class="bck-dialog-meta bck-hub-after">' + esc(__('A full backup on Sundays, a daily backup on the other days. Ideally a time at which none of your other sites backs up.', 'bck-mcp')) + '</p>' +
				'<p class="bck-dialog-meta">' + esc(__('The schedule can only be turned off on the site itself. The change shows up in the log there, started by “Hub”.', 'bck-mcp')) + '</p>' +
				'<p class="bck-dialog-error"></p>',
			focus: '#bck-hub-schedule-time',
			buttons: [
				{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
				{
					text: saveText,
					kind: 'primary',
					onClick: function (dd, b) {
						var value = dd.body.querySelector('#bck-hub-schedule-time').value;
						if (!value) {
							setError(dd, __('Please choose a time.', 'bck-mcp'));
							return;
						}
						b.disabled = true;
						b.textContent = __('Saving …', 'bck-mcp');
						setError(dd, '');
						post('schedule', { id: id, time: value, open: '1' })
							.then(function (r) {
								dd.close();
								replaceRow(id, r.html);
								updateSummary();
								window.bckAlert({ title: __('Schedule saved', 'bck-mcp'), message: r.message, type: 'success' });
							})
							.catch(function (e) {
								b.disabled = false;
								b.textContent = saveText;
								setError(dd, e.message);
							});
					}
				}
			]
		});
		return d;
	}

	if (summary) {
		document.addEventListener('click', function (e) {
			var t = e.target;
			var b = t.closest('[data-hub-toggle]');
			if (b) {
				toggle(b);
				return;
			}
			b = t.closest('[data-hub-start]');
			if (b) {
				if (b.getAttribute('aria-disabled') === 'true') {
					window.bckAlert({ title: __('“Back up now” is not available right now', 'bck-mcp'), message: b.getAttribute('data-why') || '', type: 'info' });
				} else {
					startClicked(b);
				}
				return;
			}
			b = t.closest('[data-hub-update]');
			if (b) {
				if (b.getAttribute('aria-disabled') === 'true') {
					window.bckAlert({ title: b.getAttribute('data-title') || __('Updating is not possible right now', 'bck-mcp'), message: b.getAttribute('data-why') || '', type: 'info' });
				} else if (b.getAttribute('data-hub-first-update') === '1') {
					// The site installs only what runs on the hub: the hub first, then this site.
					var own = document.querySelector('tr.bck-hub-row [data-hub-update="' + SELF + '"]');
					updateDialog(own ? [updateItem(own), updateItem(b)] : [updateItem(b)]);
				} else {
					updateDialog([updateItem(b)]);
				}
				return;
			}
			b = t.closest('#bck-hub-github');
			if (b) {
				b.disabled = true;
				b.textContent = __('Asking GitHub …', 'bck-mcp');
				post('github', {}).then(function () { window.location.reload(); }).catch(fail(__('Asking GitHub failed', 'bck-mcp')));
				return;
			}
			b = t.closest('#bck-hub-update-all');
			if (b) {
				updateDialog(updateAll());
				return;
			}
			b = t.closest('[data-hub-first]');
			if (b) {
				// "Make the first backup now" in the sentence on top: the same as "Back up now" in the row.
				var firstRow = rowOf(b.getAttribute('data-hub-first'));
				var firstBtn = firstRow ? firstRow.querySelector('[data-hub-start]') : null;
				if (firstBtn) {
					b.disabled = true;
					startClicked(firstBtn);
				}
				return;
			}
			b = t.closest('[data-hub-open]');
			if (b) {
				e.preventDefault();
				openDetails(b.getAttribute('data-hub-open'));
				return;
			}
			b = t.closest('[data-hub-refresh]');
			if (b) {
				b.disabled = true;
				b.textContent = __('Asking …', 'bck-mcp');
				refresh(b.getAttribute('data-hub-refresh'), true, false).then(updateSummary);
				return;
			}
			b = t.closest('[data-hub-remove]');
			if (b) {
				removeSite(b);
				return;
			}
			b = t.closest('[data-hub-schedule]');
			if (b) {
				scheduleDialog(b);
				return;
			}
			b = t.closest('#bck-hub-add') || t.closest('[data-hub-add-again]');
			if (b) {
				addDialog('', b.getAttribute('data-suggest') || '');
			}
		});
		refreshAll();
		poll();
	}

	/* ---------------------------------------------------------------- */
	/* Section "Hub" in the settings                                     */
	/* ---------------------------------------------------------------- */

	var enable = $('bck-hub-enable');
	if (enable) {
		enable.addEventListener('click', function () {
			var ready = enable.getAttribute('data-ready') === '1';
			var html = '<p>' + esc(__('The hub shows the backups of several sites on one page, checks each of them every morning at 07:00, also in Google Drive itself, and sends a mail when a site falls silent. It can never delete, restore or change settings.', 'bck-mcp')) + '</p>';
			if (ready) {
				var fp = '<b>' + esc(enable.getAttribute('data-fp')) + '</b>';
				var checked = enable.getAttribute('data-checked');
				var keyText = checked
					/* translators: 1: key ID, e.g. MRM2-QBWM, 2: date */
					? sprintf(esc(__('Key for all sites: the key of this site, fingerprint %1$s, verified on %2$s.', 'bck-mcp')), fp, esc(checked))
					/* translators: %s: key ID, e.g. MRM2-QBWM */
					: sprintf(esc(__('Key for all sites: the key of this site, fingerprint %s.', 'bck-mcp')), fp);
				html += '<div class="bck-hub-keybox">' + keyText + ' ' +
					esc(__('Its key line, which you already keep, will also open the backups of the connected sites from now on.', 'bck-mcp')) + '</div>' +
					'<label class="bck-hub-dlabel" for="bck-hub-mail-new">' + esc(__('Send weekly summary and notifications to', 'bck-mcp')) + '</label>' +
					'<input type="email" id="bck-hub-mail-new" class="bck-dialog-input bck-hub-input" value="' + esc(enable.getAttribute('data-mail')) + '">' +
					'<p class="bck-dialog-meta bck-hub-after">' + esc(__('The weekly summary arrives every Monday at 07:00, even when all is well.', 'bck-mcp')) + '</p>';
			} else {
				html += '<p class="bck-hub-note">' + esc(enable.getAttribute('data-why')) + '</p>';
			}
			html += '<p class="bck-dialog-error"></p>';
			window.bckDialog({
				title: __('Make this site the hub', 'bck-mcp'),
				html: html,
				focus: ready ? '#bck-hub-mail-new' : null,
				buttons: [
					{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
					{
						text: __('Switch hub on', 'bck-mcp'),
						kind: 'primary',
						disabled: !ready,
						onClick: function (d, b) {
							var mail = d.body.querySelector('#bck-hub-mail-new');
							b.disabled = true;
							b.textContent = __('Switching on …', 'bck-mcp');
							setError(d, '');
							post('enable', { mail: mail ? mail.value : '' })
								.then(function (r) { window.location.href = r.url; })
								.catch(function (e) {
									b.disabled = false;
									b.textContent = __('Switch hub on', 'bck-mcp');
									setError(d, e.message);
								});
						}
					}
				]
			});
		});
	}

	/* Address of the hub mails: shown on the page, changed in a dialog. */
	var mailChange = $('bck-hub-mail-change');
	if (mailChange) {
		mailChange.addEventListener('click', function () {
			var d = window.bckDialog({
				title: __('Hub mails', 'bck-mcp'),
				html:
					'<label class="bck-hub-dlabel" for="bck-hub-mail">' + esc(__('Send hub mails to', 'bck-mcp')) + '</label>' +
					'<input type="email" id="bck-hub-mail" class="bck-dialog-input bck-hub-input" value="' + esc(mailChange.getAttribute('data-mail') || '') + '" placeholder="' + esc(mailChange.getAttribute('data-default') || '') + '">' +
					'<p class="bck-dialog-meta bck-hub-after">' + esc(__('Weekly summary and notifications. Leave empty for the address from the WordPress settings.', 'bck-mcp')) + '</p>' +
					'<p class="bck-dialog-error"></p>',
				focus: '#bck-hub-mail',
				buttons: [
					{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
					{
						text: __('Save', 'bck-mcp'),
						kind: 'primary',
						onClick: function (dd, b) {
							b.disabled = true;
							setError(dd, '');
							post('mail', { mail: dd.body.querySelector('#bck-hub-mail').value })
								.then(function () { window.location.reload(); })
								.catch(function (e) { b.disabled = false; setError(dd, e.message); });
						}
					}
				]
			});
			d.body.querySelector('#bck-hub-mail').addEventListener('keydown', function (e) {
				if (e.key === 'Enter') {
					e.preventDefault();
					d.button(1).click();
				}
			});
		});
	}

	var disable = $('bck-hub-disable');
	if (disable) {
		disable.addEventListener('click', function () {
			window.bckConfirm({
				title: __('Switch the hub off?', 'bck-mcp'),
				message: __('The connected sites keep backing up on their own, each by its own schedule and with the same key. The page “All sites”, the morning check and the hub mails stop.', 'bck-mcp') + '\n\n' +
					__('The connections stay stored. If you switch the hub on again, everything continues.', 'bck-mcp'),
				confirmText: __('Switch off', 'bck-mcp'),
				onConfirm: function () {
					post('disable', {})
						.then(function (r) {
							// The page All sites is gone then; the settings offer the way back on.
							if (r && r.url) { window.location.href = r.url; } else { window.location.reload(); }
						})
						.catch(fail(__('Switching off failed', 'bck-mcp')));
				}
			});
		});
	}

	var rights = $('bck-hub-rights');
	if (rights) {
		rights.addEventListener('click', function () {
			var on = rights.getAttribute('data-start') === '1';
			var schedule = rights.getAttribute('data-schedule') === '1';
			var upd = rights.getAttribute('data-update') === '1';
			window.bckDialog({
				title: __('What the hub may do here', 'bck-mcp'),
				html:
					rightsHtml('bck-hub-allow', on, schedule, upd) +
					'<p class="bck-dialog-meta">' + esc(NEVER) + '</p>' +
					'<p class="bck-dialog-error"></p>',
				buttons: [
					{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
					{
						text: __('Save', 'bck-mcp'),
						kind: 'primary',
						onClick: function (d, b) {
							b.disabled = true;
							post('rights', {
								start: d.body.querySelector('#bck-hub-allow').checked ? '1' : '0',
								schedule: d.body.querySelector('#bck-hub-allow-schedule').checked ? '1' : '0',
								update: d.body.querySelector('#bck-hub-allow-update').checked ? '1' : '0'
							})
								.then(function () { window.location.reload(); })
								.catch(function (e) { b.disabled = false; setError(d, e.message); });
						}
					}
				]
			});
		});
	}

	var unlink = $('bck-hub-unlink');
	if (unlink) {
		unlink.addEventListener('click', function () {
			window.bckConfirm({
				title: __('Disconnect from the hub?', 'bck-mcp'),
				/* translators: %s: address of the hub, e.g. my-site.com */
				message: sprintf(__('The hub %s will no longer see this site and can no longer start anything here.', 'bck-mcp'), unlink.getAttribute('data-label')) + '\n\n' +
					__('This site then backs up on its own, without a hub: by its own schedule and with the same key.', 'bck-mcp'),
				confirmText: _x('Disconnect', 'hub link', 'bck-mcp'),
				onConfirm: function () {
					post('unlink', {}).then(function () { window.location.reload(); }).catch(fail(__('Disconnecting failed', 'bck-mcp')));
				}
			});
		});
	}

	var adopt = $('bck-hub-adopt');
	if (adopt) {
		adopt.addEventListener('click', function () {
			adopt.disabled = true;
			post('adopt', {})
				.then(function (r) {
					window.bckAlert({ title: __('Key accepted', 'bck-mcp'), message: r.message, type: 'success', onClose: function () { window.location.reload(); } });
				})
				.catch(function (e) {
					adopt.disabled = false;
					fail(__('Accepting failed', 'bck-mcp'))(e);
				});
		});
	}

	/* Link request from a hub: the address carries bck_hub and bck_code. */
	var pair = $('bck-hub-pair');
	if (pair) {
		var hub = pair.getAttribute('data-hub');
		var code = pair.getAttribute('data-code');
		var wish = pair.getAttribute('data-time') || '';
		try {
			var clean = new URL(window.location.href);
			clean.searchParams.delete('bck_hub');
			clean.searchParams.delete('bck_code');
			clean.searchParams.delete('bck_time');
			window.history.replaceState(null, '', clean.toString());
		} catch (e) { /* ignore */ }

		post('pair_info', { hub: hub, code: code })
			.then(function (info) {
				if (info.linked) {
					window.bckDialog({
						title: __('Already connected to a hub', 'bck-mcp'),
						/* translators: %s: address of the other hub, e.g. my-site.com */
						html: '<p>' + sprintf(esc(__('This site already belongs to the hub %s. Disconnect it here under “Hub” first, then choose “Add site” again in the new hub.', 'bck-mcp')), '<strong>' + esc(info.linked) + '</strong>') + '</p>',
						buttons: [{ text: __('Close', 'bck-mcp'), kind: 'primary' }]
					});
					return;
				}
				var keyFp = '<b>' + esc(info.key_fp) + '</b>';
				var key;
				if (info.key_state === 'same') {
					/* translators: %s: key ID, e.g. MRM2-QBWM */
					key = sprintf(esc(__('This site keeps encrypting new backups with your key %s. It is the same as in the hub.', 'bck-mcp')), keyFp);
				} else if (info.key_state === 'new') {
					/* translators: %s: key ID, e.g. MRM2-QBWM */
					key = sprintf(esc(__('From now on, new backups of this site are encrypted with your shared key, fingerprint %s.', 'bck-mcp')), keyFp) + ' ' +
						esc(__('You do not need a new key line.', 'bck-mcp')) +
						/* translators: %s: key ID, e.g. MRM2-QBWM */
						'<br>' + esc(sprintf(__('Older backups stay readable with the previous key %s. Please keep its line.', 'bck-mcp'), info.own_fp));
				} else {
					/* translators: %s: key ID, e.g. MRM2-QBWM */
					key = sprintf(esc(__('From now on, new backups of this site are encrypted with your shared key, fingerprint %s.', 'bck-mcp')), keyFp) + ' ' +
						esc(__('You do not need a key of your own here.', 'bck-mcp'));
				}
				var schedule = '<p class="bck-hub-dlabel bck-hub-gap">' + esc(__('Schedule', 'bck-mcp')) + '</p>';
				if (info.schedule_on) {
					/* translators: %s: time, e.g. 02:00 */
					schedule += '<p class="bck-dialog-meta">' + esc(sprintf(__('Already on: every night at %s. It stays that way.', 'bck-mcp'), info.schedule_time)) + '</p>';
				} else {
					var at = '<input type="time" id="bck-hub-schedule-at" class="bck-dialog-input bck-hub-input bck-hub-time bck-hub-inline-time" step="60" value="' + esc(wish || info.schedule_time || '02:00') + '">';
					/* translators: %s: time field */
					schedule += '<label class="bck-dialog-check bck-hub-check"><input type="checkbox" id="bck-hub-schedule-on"' + (wish ? ' checked' : '') + '> ' + sprintf(esc(__('turn on now: every night at %s', 'bck-mcp')), at) + '</label>';
				}
				/* Once connected, the result stays until it is closed: it names the key that
				   encrypts from now on. The button closes the tab the hub opened; a tab that
				   cannot be closed by a script shows the page again instead. */
				var done = false;
				var leave = function () {
					window.close();
					setTimeout(function () { window.location.reload(); }, 400);
				};
				var d = window.bckDialog({
					title: __('Connect to the hub?', 'bck-mcp'),
					html:
						/* translators: 1: address of the hub, 2: address of this site */
						'<p>' + sprintf(esc(__('The hub %1$s wants to add %2$s to its overview. There you can then see at a glance whether the backups of this site are running.', 'bck-mcp')), '<strong>' + esc(info.hub_label) + '</strong>', esc(info.site)) + '</p>' +
						'<p class="bck-hub-dlabel">' + esc(__('The hub may', 'bck-mcp')) + '</p>' +
						rightsHtml('bck-hub-allow-start', true, true, true) +
						'<p class="bck-dialog-meta bck-hub-gap">' + esc(NEVER) + '</p>' +
						'<div class="bck-hub-keybox">' + key + '</div>' +
						schedule +
						'<p class="bck-dialog-meta">' + esc(__('You can disconnect at any time under bck-mcp, Settings, Hub.', 'bck-mcp')) + '</p>' +
						'<p class="bck-dialog-error"></p>',
					sticky: true,
					onClose: function () {
						if (done) {
							window.location.reload();
						}
					},
					buttons: [
						{ text: __('Cancel', 'bck-mcp'), kind: 'secondary' },
						{
							text: __('Connect', 'bck-mcp'),
							kind: 'primary',
							onClick: function (dd, b) {
								if (done) {
									leave();
									return;
								}
								b.disabled = true;
								b.textContent = __('Connecting …', 'bck-mcp');
								setError(dd, '');
								var scheduleOn = dd.body.querySelector('#bck-hub-schedule-on');
								var scheduleAt = dd.body.querySelector('#bck-hub-schedule-at');
								post('pair_confirm', {
									hub: hub,
									code: code,
									start: dd.body.querySelector('#bck-hub-allow-start').checked ? '1' : '0',
									schedule: dd.body.querySelector('#bck-hub-allow-schedule').checked ? '1' : '0',
									update: dd.body.querySelector('#bck-hub-allow-update').checked ? '1' : '0',
									time: scheduleOn && scheduleOn.checked && scheduleAt ? scheduleAt.value : ''
								})
									.then(function (r) {
										/* translators: %s: address of the hub, e.g. my-site.com */
										dd.body.innerHTML = '<p><strong>' + esc(__('Connected.', 'bck-mcp')) + '</strong> ' + esc(sprintf(__('The hub %s now shows this site.', 'bck-mcp'), r.hub_label)) + '</p>' +
											/* translators: %s: key ID, e.g. MRM2-QBWM */
											(r.key_changed ? '<p>' + esc(sprintf(__('From now on, this site encrypts new backups with the shared key %s.', 'bck-mcp'), r.fp)) + '</p>' : '') +
											/* translators: %s: key ID, e.g. MRM2-QBWM */
											(r.key_changed && info.key_state === 'new' ? '<p>' + esc(sprintf(__('Older backups stay readable with the previous key %s. Please keep its line.', 'bck-mcp'), info.own_fp)) + '</p>' : '') +
											(r.schedule_note ? '<p>' + esc(r.schedule_note) + '</p>' : '') +
											(r.update_note ? '<p>' + esc(r.update_note) + '</p>' : '');
										done = true;
										var title = dd.overlay.querySelector('.bck-dialog-header h3');
										if (title) {
											title.textContent = __('Connected to the hub', 'bck-mcp');
										}
										dd.button(0).hidden = true;
										b.disabled = false;
										b.textContent = __('Close tab', 'bck-mcp');
										b.focus();
									})
									.catch(function (e) {
										b.disabled = false;
										b.textContent = __('Connect', 'bck-mcp');
										setError(dd, e.message);
									});
							}
						}
					]
				});
				return d;
			})
			.catch(function (e) {
				window.bckAlert({ title: __('Connecting is not possible', 'bck-mcp'), message: e.message, type: 'error' });
			});
	}
})();
