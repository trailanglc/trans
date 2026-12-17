/**
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

(function () {
	var saveForm = document.getElementById('trans-settings-form');
	if (!saveForm) {
		return;
	}

	var note = document.getElementById('trans-unsaved-config');
	var submitHint = document.getElementById('trans-host-submit-hint');
	var saving = false;
	var draft = document.getElementById('trans-host-draft');
	var base = document.getElementById('trans-base-url');
	var keyInput = document.getElementById('trans-api-key');
	var watched = ['trans-base-url', 'trans-model', 'trans-api-key', 'trans-glossary', 'trans-confirm-host'];

	function fieldDirty(id) {
		var el = document.getElementById(id);
		if (!el) {
			return false;
		}
		if (el.type === 'checkbox') {
			return el.checked !== el.defaultChecked;
		}
		if (el.type === 'password') {
			return el.value !== '';
		}
		return el.value !== el.defaultValue;
	}

	function formDirty() {
		return watched.some(fieldDirty);
	}

	function hostOf(value) {
		try {
			return new URL(value).hostname.toLowerCase();
		} catch (error) {
			return '';
		}
	}

	var confirmBox = document.getElementById('trans-confirm-host');
	var lastTypedHost = base ? hostOf(base.value) : '';

	function hostNeedsConfirm() {
		if (!base) {
			return false;
		}
		var typed = hostOf(base.value);
		var confirmed = (base.getAttribute('data-confirmed-host') || '').toLowerCase();
		return typed !== '' && typed !== confirmed;
	}

	function sync() {
		if (draft && base) {
			var typed = hostOf(base.value);
			var confirmed = (base.getAttribute('data-confirmed-host') || '').toLowerCase();
			draft.hidden = typed === '' || typed === confirmed;
			if (confirmBox && typed !== lastTypedHost) {
				if (typed === hostOf(base.defaultValue)) {
					confirmBox.checked = confirmBox.defaultChecked;
				} else if (typed !== confirmed) {
					// Host mới: bỏ tick để bắt buộc xác nhận lại — user tick rồi Lưu một lần.
					confirmBox.checked = false;
				}
				lastTypedHost = typed;
			}
		}
		if (submitHint) {
			submitHint.hidden = true;
		}
		if (note) {
			note.hidden = !formDirty();
		}
	}

	saveForm.addEventListener('submit', function (event) {
		var keyTyped = keyInput && keyInput.value.trim() !== '';
		var confirmed = confirmBox && confirmBox.checked;
		if (hostNeedsConfirm() && !keyTyped && !confirmed) {
			event.preventDefault();
			saving = false;
			if (submitHint) {
				submitHint.hidden = false;
			}
			if (confirmBox) {
				confirmBox.focus();
			}
			return;
		}
		saving = true;
	});

	watched.forEach(function (id) {
		var el = document.getElementById(id);
		if (el) {
			el.addEventListener('input', sync);
			el.addEventListener('change', sync);
		}
	});

	window.addEventListener('beforeunload', function (event) {
		if (saving || !formDirty()) {
			return;
		}
		event.preventDefault();
		event.returnValue = '';
	});

	function setBusy(form, busy) {
		var button = document.querySelector('[form="' + form.id + '"]');
		if (!button) {
			return;
		}
		button.disabled = busy;
		button.setAttribute('aria-busy', busy ? 'true' : 'false');
	}

	function showMessage(id, text) {
		var el = document.getElementById(id);
		if (!el) {
			return;
		}
		el.textContent = text || '';
		el.hidden = !text;
	}

	document.querySelectorAll('form.trans-remote').forEach(function (form) {
		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
				return;
			}
			setBusy(form, true);
			var target = form.getAttribute('data-status');
			window.fetch(window.ajaxurl, {
				method: 'POST',
				credentials: 'same-origin',
				body: new FormData(form)
			}).then(function (response) {
				return response.json();
			}).then(function (payload) {
				var data = payload && payload.data ? payload.data : {};
				if (!payload || !payload.success) {
					showMessage(target, data.message || 'Không thực hiện được. Hãy tải lại trang.');
					return;
				}
				if (form.id === 'trans-load-models') {
					var list = document.getElementById('trans-model-options');
					if (list) {
						list.replaceChildren();
						(data.models || []).forEach(function (model) {
							var option = document.createElement('option');
							option.value = model;
							list.appendChild(option);
						});
					}
					showMessage('trans-model-status', data.message || '');
				}
				if (form.id === 'trans-check-connection') {
					var card = document.getElementById('trans-connection');
					if (card) {
						card.setAttribute('data-state', data.state || 'error');
					}
					showMessage('trans-connection-title', data.title || '');
					showMessage('trans-connection-detail', data.detail || '');
				}
				if (form.id === 'trans-delete-key') {
					showMessage('trans-key-status', data.status || '');
					showMessage('trans-key-notice', data.message || '');
					var remove = document.querySelector('[form="trans-delete-key"]');
					if (remove) {
						remove.hidden = !data.has_saved;
					}
				}
			}).catch(function () {
				showMessage(target, 'Không thực hiện được. Hãy tải lại trang.');
			}).finally(function () {
				setBusy(form, false);
			});
		});
	});
}());
