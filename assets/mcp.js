/**
 * bck-mcp - page MCP Server: copy, main switch, delete with confirmation, Cursor link.
 *
 * @package BCK_MCP
 */
(function () {
	'use strict';

	var __ = wp.i18n.__, sprintf = wp.i18n.sprintf;

	function copy(source, button) {
		var text = source.textContent.trim();
		var label = button.textContent;
		var done = function () {
			button.textContent = __('Copied', 'bck-mcp');
			setTimeout(function () { button.textContent = label; }, 1500);
		};
		// Without the Clipboard API: copy through a temporary text field, so hidden sources work too.
		var fallback = function () {
			var ok = false;
			var area = document.createElement('textarea');
			area.value = text;
			area.setAttribute('readonly', '');
			area.style.position = 'fixed';
			area.style.top = '-1000px';
			area.style.opacity = '0';
			document.body.appendChild(area);
			try {
				area.select();
				ok = document.execCommand('copy');
			} catch (e) {
				ok = false;
			}
			document.body.removeChild(area);
			if (ok) {
				done();
			} else {
				window.bckAlert({ title: __('Copying not possible', 'bck-mcp'), message: __('Please select the text and copy it: Ctrl+C, on a Mac Cmd+C.', 'bck-mcp'), type: 'info' });
			}
		};
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, fallback);
		} else {
			fallback();
		}
	}

	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-copy]');
		if (b) {
			var source = document.querySelector(b.getAttribute('data-copy'));
			if (source) { copy(source, b); }
			return;
		}
		var c = e.target.closest('[data-cursor]');
		if (c) {
			window.location.href = c.getAttribute('data-cursor');
		}
	});

	var toggle = document.getElementById('bck-mcp-toggle');
	if (toggle) {
		toggle.addEventListener('change', function () {
			toggle.disabled = true;
			toggle.form.submit();
		});
	}

	// One click, one access token: a double click must not create a second token that nobody sees.
	var createForm = document.querySelector('form.bck-mcp-token-form');
	if (createForm) {
		createForm.addEventListener('submit', function () {
			var b = createForm.querySelector('button[type="submit"]');
			if (b) { setTimeout(function () { b.disabled = true; }, 0); }
		});
	}

	Array.prototype.forEach.call(document.querySelectorAll('form.bck-mcp-delete'), function (form) {
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			window.bckConfirm({
				title: __('Delete access token', 'bck-mcp'),
				message: sprintf(
					/* translators: %s: name of the access token */
					__('Delete the access token “%s”? Programs that use it get no answer afterwards. This cannot be undone, but you can create a new access token at any time.', 'bck-mcp'),
					form.getAttribute('data-name') || ''
				),
				confirmText: __('Delete', 'bck-mcp'),
				confirmClass: 'danger',
				onConfirm: function () { form.submit(); }
			});
		});
	});

	// After a form was sent, "Reload" loads the page fresh instead of sending the form again.
	// A new access token is no longer visible after that.
	if (window.history && window.history.replaceState) {
		window.history.replaceState(null, '', window.location.href);
	}
})();
