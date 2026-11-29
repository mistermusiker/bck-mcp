/**
 * bck-mcp - dialogs.
 *
 * Usage:
 *   bckConfirm({ title, message, confirmText, cancelText, confirmClass, onConfirm })
 *   bckAlert({ title, message, type, closeText, onClose })   // type: 'error' | 'success' | 'info'
 *
 * Three zones: header (grey, title and ×), body, footer (Cancel before the primary action).
 * ESC, a click on the backdrop and × close; the focus starts on the primary action.
 *
 * @package BCK_MCP
 */
(function () {
	'use strict';

	var __ = wp.i18n.__, _x = wp.i18n._x;

	var style = document.createElement('style');
	style.textContent = [
		'.bck-dialog-overlay { position: fixed; inset: 0; background: rgba(0,0,0,.6); display: flex; align-items: center; justify-content: center; z-index: 100001; padding: 20px; box-sizing: border-box; animation: bckFade .15s ease; }',
		'@keyframes bckFade { from { opacity: 0; } to { opacity: 1; } }',
		'.bck-dialog-box { background: #fff; border-radius: 8px; min-width: 400px; max-width: 500px; width: 90%; max-height: 100%; box-shadow: 0 20px 60px rgba(0,0,0,.15); overflow: hidden; display: flex; flex-direction: column; animation: bckSlide .15s ease; }',
		'@keyframes bckSlide { from { transform: translateY(-10px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }',
		'.bck-dialog-header { display: flex; justify-content: space-between; align-items: center; padding: 15px 20px; background: #f6f7f7; border-bottom: 1px solid #c3c4c7; flex-shrink: 0; }',
		'.bck-dialog-header h3 { margin: 0; font-size: 16px; font-weight: 600; color: #1d2327; display: flex; align-items: center; }',
		'.bck-dialog-close { background: none; border: none; font-size: 24px; cursor: pointer; color: #646970; padding: 0; line-height: 1; }',
		'.bck-dialog-close:hover { color: #1d2327; }',
		'.bck-dialog-body { padding: 20px; font-size: 14px; line-height: 1.5; color: #374151; white-space: pre-line; overflow-y: auto; min-height: 0; }',
		'.bck-dialog-footer { display: flex; justify-content: flex-end; gap: 12px; padding: 16px 24px 20px; border-top: 1px solid #e5e7eb; flex-shrink: 0; }',
		'.bck-dialog-btn { padding: 8px 16px; border-radius: 6px; font-size: 14px; font-weight: 500; cursor: pointer; border: none; line-height: 1.4; }',
		'.bck-dialog-overlay [hidden] { display: none !important; }',
		'.bck-dialog-btn-secondary { background: #fff; color: #374151; border: 1px solid #d1d5db; }',
		'.bck-dialog-btn-secondary:hover { background: #f9fafb; }',
		'.bck-dialog-btn-primary { background: #1e40af; color: #fff; }',
		'.bck-dialog-btn-primary:hover { background: #1e3a8a; }',
		'.bck-dialog-btn-danger { background: #dc2626; color: #fff; }',
		'.bck-dialog-btn-danger:hover { background: #b91c1c; }',
		'.bck-dialog-btn:focus-visible, .bck-dialog-close:focus-visible { outline: 2px solid #1e40af; outline-offset: 2px; }',
		'.bck-dialog-icon { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; border-radius: 50%; margin-right: 8px; font-size: 12px; flex-shrink: 0; }',
		'.bck-dialog-icon-error { background: #fee2e2; color: #dc2626; }',
		'.bck-dialog-icon-success { background: #dcfce7; color: #16a34a; }',
		'.bck-dialog-icon-info { background: #dbeafe; color: #1e40af; }',
		'.bck-dialog-btn:disabled { opacity: .5; cursor: not-allowed; }',
		'.bck-dialog-wide { max-width: 560px; }',
		'.bck-dialog-html { white-space: normal; }',
		'.bck-dialog-html p { margin: 0 0 12px; }',
		'.bck-dialog-input { width: 100%; box-sizing: border-box; padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 14px; font-family: Menlo, Consolas, monospace; }',
		'.bck-dialog-input:focus { border-color: #1e40af; box-shadow: 0 0 0 2px rgba(30,64,175,.15); outline: none; }',
		'.bck-keyline { font-family: Menlo, Consolas, monospace; font-size: 13px; background: #f6f7f7; border: 1px solid #d1d5db; border-radius: 6px; padding: 10px 12px; word-break: break-all; user-select: all; margin: 0 0 8px; }',
		'.bck-dialog-meta { color: #646970; font-size: 13px; margin: 0 0 12px; }',
		'.bck-dialog-check { display: flex; gap: 8px; align-items: center; }',
		'.bck-dialog-error { color: #b91c1c; margin-top: 8px; }',
		'.bck-dialog-error:empty { display: none; }',
		'@media (max-width: 480px) { .bck-dialog-box { min-width: 0; } }',
		'@media (prefers-reduced-motion: reduce) { .bck-dialog-overlay, .bck-dialog-box { animation: none; } }'
	].join('\n');
	document.head.appendChild(style);

	function esc(str) {
		var d = document.createElement('div');
		d.textContent = String(str == null ? '' : str);
		return d.innerHTML;
	}

	/*
	 * sticky: a click beside the box and ESC do not close the dialog (only × and the buttons).
	 * For dialogs whose content is lost on closing, e.g. the key line shown once.
	 */
	function open(html, onClose, sticky) {
		var overlay = document.createElement('div');
		overlay.className = 'bck-dialog-overlay';
		overlay.innerHTML = html;
		document.body.appendChild(overlay);

		function close() {
			document.removeEventListener('keydown', onKey);
			if (overlay.parentNode) {
				overlay.parentNode.removeChild(overlay);
			}
		}
		function cancel() {
			close();
			if (onClose) { onClose(); }
		}
		function onKey(e) {
			if (e.key === 'Escape' && !sticky) { cancel(); }
		}
		overlay.addEventListener('click', function (e) {
			if (e.target === overlay && !sticky) { cancel(); }
		});
		document.addEventListener('keydown', onKey);
		overlay.querySelector('.bck-dialog-close').addEventListener('click', cancel);
		return { overlay: overlay, close: close, cancel: cancel };
	}

	window.bckConfirm = function (opts) {
		var btn = opts.confirmClass === 'danger' ? 'bck-dialog-btn-danger' : 'bck-dialog-btn-primary';
		var d = open(
			'<div class="bck-dialog-box" role="dialog" aria-modal="true">' +
				'<div class="bck-dialog-header"><h3>' + esc(opts.title || _x('Confirm', 'dialog title', 'bck-mcp')) + '</h3>' +
				'<button type="button" class="bck-dialog-close" aria-label="' + esc(__('Close', 'bck-mcp')) + '">&times;</button></div>' +
				'<div class="bck-dialog-body">' + esc(opts.message || '') + '</div>' +
				'<div class="bck-dialog-footer">' +
					'<button type="button" class="bck-dialog-btn bck-dialog-btn-secondary">' + esc(opts.cancelText || __('Cancel', 'bck-mcp')) + '</button>' +
					'<button type="button" class="bck-dialog-btn ' + btn + '">' + esc(opts.confirmText || _x('OK', 'button', 'bck-mcp')) + '</button>' +
				'</div>' +
			'</div>'
		);
		var primary = d.overlay.querySelector('.' + btn);
		d.overlay.querySelector('.bck-dialog-btn-secondary').addEventListener('click', d.cancel);
		primary.addEventListener('click', function () {
			d.close();
			if (opts.onConfirm) { opts.onConfirm(); }
		});
		primary.focus();
	};

	/*
	 * Free dialog with HTML body and own buttons:
	 *   bckDialog({ title, html, wide, sticky, buttons: [{ text, kind: 'secondary'|'primary'|'danger', disabled, onClick(d, btn) }], onClose, focus })
	 * A button without onClick closes the dialog like × (onClose runs).
	 */
	window.bckDialog = function (opts) {
		var buttons = (opts.buttons || []).map(function (b, i) {
			var cls = b.kind === 'danger' ? 'bck-dialog-btn-danger' : (b.kind === 'primary' ? 'bck-dialog-btn-primary' : 'bck-dialog-btn-secondary');
			return '<button type="button" class="bck-dialog-btn ' + cls + '" data-i="' + i + '"' + (b.disabled ? ' disabled' : '') + '>' + esc(b.text) + '</button>';
		}).join('');
		var d = open(
			'<div class="bck-dialog-box' + (opts.wide ? ' bck-dialog-wide' : '') + '" role="dialog" aria-modal="true">' +
				'<div class="bck-dialog-header"><h3>' + esc(opts.title || '') + '</h3>' +
				'<button type="button" class="bck-dialog-close" aria-label="' + esc(__('Close', 'bck-mcp')) + '">&times;</button></div>' +
				'<div class="bck-dialog-body bck-dialog-html">' + (opts.html || '') + '</div>' +
				'<div class="bck-dialog-footer">' + buttons + '</div>' +
			'</div>',
			opts.onClose,
			!!opts.sticky
		);
		Array.prototype.forEach.call(d.overlay.querySelectorAll('.bck-dialog-footer [data-i]'), function (btn) {
			btn.addEventListener('click', function () {
				var b = opts.buttons[+btn.getAttribute('data-i')];
				if (b.onClick) { b.onClick(d, btn); } else { d.cancel(); }
			});
		});
		d.body = d.overlay.querySelector('.bck-dialog-body');
		d.button = function (i) { return d.overlay.querySelector('.bck-dialog-footer [data-i="' + i + '"]'); };
		var f = opts.focus ? d.overlay.querySelector(opts.focus) : d.overlay.querySelector('.bck-dialog-btn-primary:not([disabled]), .bck-dialog-btn-danger:not([disabled])');
		if (f) { f.focus(); }
		return d;
	};

	window.bckAlert = function (opts) {
		var icons = {
			error: '<span class="bck-dialog-icon bck-dialog-icon-error">!</span>',
			success: '<span class="bck-dialog-icon bck-dialog-icon-success">✓</span>',
			info: '<span class="bck-dialog-icon bck-dialog-icon-info">i</span>'
		};
		var d = open(
			'<div class="bck-dialog-box" role="dialog" aria-modal="true">' +
				'<div class="bck-dialog-header"><h3>' + (icons[opts.type] || icons.info) + esc(opts.title || _x('Note', 'dialog title', 'bck-mcp')) + '</h3>' +
				'<button type="button" class="bck-dialog-close" aria-label="' + esc(__('Close', 'bck-mcp')) + '">&times;</button></div>' +
				'<div class="bck-dialog-body">' + esc(opts.message || '') + '</div>' +
				'<div class="bck-dialog-footer">' +
					'<button type="button" class="bck-dialog-btn bck-dialog-btn-primary">' + esc(opts.closeText || __('Close', 'bck-mcp')) + '</button>' +
				'</div>' +
			'</div>',
			opts.onClose
		);
		var primary = d.overlay.querySelector('.bck-dialog-btn-primary');
		primary.addEventListener('click', d.cancel);
		primary.focus();
	};
})();
