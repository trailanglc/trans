/**
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

(function () {
	var root = document.getElementById('trans-chrome-root');
	if (!root) {
		return;
	}

	root.querySelectorAll('[data-trans-filter]').forEach(function (box) {
		box.addEventListener('change', function () {
			var onlyNeeds = box.checked;
			var scope = box.getAttribute('data-trans-filter');
			root.querySelectorAll('[data-trans-filter-row="' + scope + '"]').forEach(function (row) {
				var needs = row.getAttribute('data-needs-action') === '1';
				row.classList.toggle('trans-chrome-hidden', onlyNeeds && !needs);
			});
		});
	});

	var stale = root.getAttribute('data-preview-stale') === '1';
	var syncForm = document.getElementById('trans-chrome-sync-form');
	if (stale && syncForm) {
		var submit = syncForm.querySelector('input[type="submit"], button[type="submit"]');
		if (submit) {
			submit.disabled = true;
			submit.setAttribute('aria-disabled', 'true');
		}
	}
})();
