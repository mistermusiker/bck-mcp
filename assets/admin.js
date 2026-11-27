/**
 * bck-mcp - page "Diagnostics" (server tests, report) and the copy buttons for the address and
 * the line of the cron job on the page "Settings".
 *
 * @package BCK_MCP
 */
(function () {
	'use strict';

	var __ = wp.i18n.__, _n = wp.i18n._n, sprintf = wp.i18n.sprintf;
	var data = window.bckData || {};

	function $(id) {
		return document.getElementById(id);
	}

	function post(action, extra) {
		var body = new URLSearchParams();
		body.append('action', 'bck_mcp_' + action);
		body.append('_ajax_nonce', data.nonce);
		Object.keys(extra || {}).forEach(function (k) {
			body.append(k, extra[k]);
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
		if (on) {
			button.dataset.label = button.textContent;
			button.textContent = label || __('Running …', 'bck-mcp');
			button.disabled = true;
		} else {
			button.textContent = button.dataset.label || button.textContent;
			button.disabled = false;
		}
	}

	function progress(key, text) {
		var el = $('bck-progress-' + key);
		if (!el) { return; }
		el.hidden = !text;
		el.textContent = text || '';
	}

	/* Result into the row of the test list; the card "Server" at the top shows the new state at once. */
	function show(key, d) {
		var result = $('bck-result-' + key);
		if (result) { result.innerHTML = d.html; }
		var chip = $('bck-chip-' + key);
		if (chip && d.chip) { chip.innerHTML = d.chip; }
		var time = $('bck-time-' + key);
		if (time) { time.textContent = d.time || ''; }
		var more = $('bck-more-' + key);
		if (more && d.open) { more.open = true; }
		progress(key, '');
		var stat = $('bck-stat-server');
		if (stat && d.stat) {
			stat.outerHTML = d.stat;
		}
	}

	function failed(key, button, err) {
		busy(button, false);
		progress(key, '');
		window.bckAlert({ title: __('Test not completed', 'bck-mcp'), message: err.message, type: 'error' });
	}

	/* Seconds with one decimal in the number format of the page language. */
	function secs(n) {
		return (Math.round(n * 10) / 10).toLocaleString(document.documentElement.lang || undefined) + ' s';
	}

	/* State from the chip of an answer: bad, warn or ok. */
	function stateOf(chip) {
		if (/bck-chip-bad/.test(chip || '')) { return 'bad'; }
		if (/bck-chip-warn/.test(chip || '')) { return 'warn'; }
		return 'ok';
	}

	/* Simple tests: one call, one result. Returns a promise with the state;
	   quiet: no error dialog, "Run all quick tests" reports everything at the end. */
	function runSimple(key, button, label, quiet) {
		busy(button, true, label);
		return post(key)
			.then(function (d) {
				show(key, d);
				busy(button, false);
				return { state: stateOf(d.chip) };
			})
			.catch(function (e) {
				if (quiet) {
					busy(button, false);
					progress(key, '');
				} else {
					failed(key, button, e);
				}
				return { state: 'bad', error: e.message };
			});
	}

	/* CPU time limit: two runs the browser starts without waiting for them. */
	function runLimit(button) {
		window.bckConfirm({
			title: __('Measure the CPU time limit', 'bck-mcp'),
			message:
				// translators: %s: number of seconds, e.g. 95
				sprintf(__('The test keeps the server busy with computing for up to %s seconds. The site stays reachable.', 'bck-mcp'), data.limitSeconds) +
				'\n\n' + __('Please keep this page open until the result appears.', 'bck-mcp'),
			confirmText: __('Start test', 'bck-mcp'),
			onConfirm: function () {
				busy(button, true, __('Running …', 'bck-mcp'));
				progress('limit', __('Starting the test runs …', 'bck-mcp'));
				post('limit_start')
					.then(function (d) {
						['cpu', 'idle'].forEach(function (mode) {
							post('limit_worker', { mode: mode, run: d.run }).catch(function () { /* Being cut off is the result of the measurement. */ });
						});
						pollLimit(button, Date.now());
					})
					.catch(function (e) { failed('limit', button, e); });
			}
		});
	}

	function describe(w) {
		if (!w || w.state === 'starting') { return __('starting', 'bck-mcp'); }
		if (w.state === 'missing') { return __('did not arrive', 'bck-mcp'); }
		var t = secs(w.wall);
		if (w.cpu !== null && w.cpu !== undefined) {
			// translators: 1: elapsed time, e.g. 12.5 s, 2: CPU time, e.g. 12.1 s
			t = sprintf(__('%1$s (%2$s CPU time)', 'bck-mcp'), t, secs(w.cpu));
		}
		// translators: %s: elapsed time, e.g. 95 s (90.2 s CPU time)
		if (w.state === 'done') { return sprintf(__('done after %s', 'bck-mcp'), t); }
		// translators: %s: elapsed time, e.g. 30 s (29.8 s CPU time)
		if (w.state === 'stopped') { return sprintf(__('stopped after %s', 'bck-mcp'), t); }
		return t;
	}

	/* Message for a test that gave no result in time. */
	function noResult(seconds) {
		// translators: %s: number of seconds
		return new Error(sprintf(__('No result after %s seconds.', 'bck-mcp'), seconds));
	}

	function pollLimit(button, started) {
		setTimeout(function () {
			post('limit_status')
				.then(function (d) {
					if (d.finished) {
						show('limit', d);
						busy(button, false);
						return;
					}
					// translators: 1: state of the run with load, 2: state of the run without load
					progress('limit', sprintf(__('With load: %1$s · Without load: %2$s', 'bck-mcp'), describe(d.workers.cpu), describe(d.workers.idle)));
					if (Date.now() - started > (data.limitSeconds + 60) * 1000) {
						failed('limit', button, noResult(data.limitSeconds + 60));
						return;
					}
					pollLimit(button, started);
				})
				.catch(function (e) { failed('limit', button, e); });
		}, 2000);
	}

	/* Loopback: a chain of calls, progress every second. Promise as in runSimple. */
	function runChain(button, quiet) {
		return new Promise(function (resolve) {
			function stop(e) {
				if (quiet) {
					busy(button, false);
					progress('chain', '');
				} else {
					failed('chain', button, e);
				}
				resolve({ state: 'bad', error: e.message });
			}
			busy(button, true, __('Running …', 'bck-mcp'));
			progress('chain', __('Test call …', 'bck-mcp'));
			post('chain_start')
				.then(function () { pollChain(button, Date.now(), resolve, stop); })
				.catch(stop);
		});
	}

	function pollChain(button, started, resolve, stop) {
		setTimeout(function () {
			post('chain_status')
				.then(function (d) {
					if (d.finished) {
						show('chain', d);
						busy(button, false);
						resolve({ state: stateOf(d.chip) });
						return;
					}
					// translators: 1: result of the test call, 2: calls arrived, 3: calls in the chain
					progress('chain', sprintf(__('Test call: %1$s · Chain: %2$s of %3$s arrived', 'bck-mcp'), d.ping, d.count, d.total));
					if (Date.now() - started > 90000) {
						stop(noResult(90));
						return;
					}
					pollChain(button, started, resolve, stop);
				})
				.catch(stop);
		}, 1000);
	}

	/* All quick tests one after the other: Environment, Packing and encryption, Loopback, Plugin
	   cron job and, when Google is connected, the Test upload. Not included: CPU time limit
	   (95 s of load) and Large upload test (1.5 GB). At the end a dialog sums up the result. */
	var NAMES = {
		environment: __('Environment', 'bck-mcp'),
		throughput: __('Packing and encryption', 'bck-mcp'),
		chain: __('Loopback', 'bck-mcp'),
		cronjob: __('Plugin cron job', 'bck-mcp'),
		probe: __('Test upload', 'bck-mcp')
	};

	function runAll(button) {
		var results = [];
		var skipped = [];
		var others = document.querySelectorAll('.bck-run, #bck-probe, #bck-big');
		var was = [];
		Array.prototype.forEach.call(others, function (b) { was.push(b.disabled); b.disabled = true; });
		busy(button, true, __('Tests running …', 'bck-mcp'));

		var steps = ['environment', 'throughput', 'chain', 'cronjob'].map(function (key) {
			return function () {
				var b = document.querySelector('.bck-run[data-test="' + key + '"]');
				if (!b) { return Promise.resolve(); }
				var run = key === 'chain' ? runChain(b, true) : runSimple(key, b, b.dataset.busy, true);
				return run.then(function (r) { r.key = key; results.push(r); });
			};
		});
		steps.push(function () {
			var pb = $('bck-probe');
			var index = Array.prototype.indexOf.call(others, pb);
			if (!pb || !window.bckRunProbe || (index >= 0 && was[index])) {
				skipped.push(__('Test upload (connect to Google Drive first)', 'bck-mcp'));
				return Promise.resolve();
			}
			return window.bckRunProbe(pb, true).then(function (r) { r.key = 'probe'; results.push(r); });
		});

		steps.reduce(function (p, step) { return p.then(step); }, Promise.resolve()).then(function () {
			Array.prototype.forEach.call(others, function (b, i) { b.disabled = was[i]; });
			busy(button, false);
			var bad = results.filter(function (r) { return r.state === 'bad'; });
			var warn = results.filter(function (r) { return r.state === 'warn'; });
			var ok = results.length - bad.length - warn.length;
			var lines = [];
			if (!bad.length && !warn.length) {
				// translators: %s: number of quick tests
				lines.push(sprintf(_n('%s quick test is OK.', 'All %s quick tests are OK.', results.length, 'bck-mcp'), results.length));
			} else {
				// translators: 1: number of quick tests that are OK, 2: number of all quick tests
				lines.push(sprintf(_n('%1$s of %2$s quick tests is OK.', '%1$s of %2$s quick tests are OK.', ok, 'bck-mcp'), ok, results.length));
				if (bad.length) {
					// translators: %s: list of test names
					lines.push(sprintf(__('Problem: %s.', 'bck-mcp'), bad.map(function (r) { return NAMES[r.key] + (r.error ? ' (' + r.error + ')' : ''); }).join(', ')));
				}
				if (warn.length) {
					// translators: %s: list of test names
					lines.push(sprintf(__('Please look at: %s.', 'bck-mcp'), warn.map(function (r) { return NAMES[r.key]; }).join(', ')));
				}
				lines.push(__('The details are open in the row of each test.', 'bck-mcp'));
			}
			if (skipped.length) {
				// translators: %s: list of test names
				lines.push(sprintf(__('Skipped: %s.', 'bck-mcp'), skipped.join(', ')));
			}
			lines.push(__('Not included: CPU time limit and Large upload test. You start these one by one.', 'bck-mcp'));
			window.bckAlert({
				title: bad.length ? __('Quick tests with a problem', 'bck-mcp') : (warn.length ? __('Quick tests with a note', 'bck-mcp') : __('Quick tests OK', 'bck-mcp')),
				message: lines.join('\n\n'),
				type: bad.length ? 'error' : (warn.length ? 'info' : 'success')
			});
		});
	}

	/* Text to the clipboard, otherwise shown selected in the text field. */
	function copyText(text, fallback, okMessage) {
		function showFallback() {
			if (fallback) {
				fallback.hidden = false;
				fallback.value = text;
				fallback.focus();
				fallback.select();
			}
		}
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text)
				.then(function () {
					window.bckAlert({ title: __('Copied', 'bck-mcp'), message: okMessage, type: 'success' });
				})
				.catch(showFallback);
		} else {
			showFallback();
		}
	}

	/* Copy the line next to the button; the button says "Copied" for a moment. Without the
	   clipboard the line is selected, ready for Ctrl+C. */
	function copyLine(button) {
		var source = $(button.getAttribute('data-copy'));
		if (!source) { return; }
		var label = button.textContent;
		function select() {
			var range = document.createRange();
			range.selectNodeContents(source);
			var sel = window.getSelection();
			sel.removeAllRanges();
			sel.addRange(range);
		}
		function done() {
			button.textContent = button.getAttribute('data-done') || label;
			setTimeout(function () { button.textContent = label; }, 1500);
		}
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(source.textContent).then(done, select);
		} else {
			select();
		}
	}

	document.addEventListener('click', function (e) {
		var button = e.target.closest('.bck-run');
		if (button) {
			var key = button.dataset.test;
			if (key === 'environment' || key === 'throughput' || key === 'cronjob') { runSimple(key, button, button.dataset.busy); }
			if (key === 'limit') { runLimit(button); }
			if (key === 'chain') { runChain(button); }
			return;
		}
		if (e.target.id === 'bck-run-all') {
			runAll(e.target);
			return;
		}
		var copy = e.target.closest('[data-copy]');
		if (copy) {
			copyLine(copy);
			return;
		}
		if (e.target.id === 'bck-report') {
			var rb = e.target;
			busy(rb, true, __('Creating …', 'bck-mcp'));
			post('report')
				.then(function (d) {
					busy(rb, false);
					$('bck-report-text').value = d.text;
					$('bck-report-text').hidden = false;
					copyText(d.text, $('bck-report-text'), __('The report is on the clipboard. You can now paste it, for example into a mail or into the chat with Claude.', 'bck-mcp'));
				})
				.catch(function (err) { failed('report', rb, err); });
		}
	});
})();
