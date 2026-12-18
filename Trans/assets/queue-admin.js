/**
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

(function () {
	'use strict';
	if (!window.transQueue) {
		return;
	}
	var cfg = window.transQueue;
	var i18n = cfg.i18n || {};
	var timer = null;
	var polling = false;
	var refreshPending = false;
	var retries = new Set();
	var assisting = false;

	// Give cron/CLI first chance. The server checks pause, running jobs and leases again.
	function assistQueue() {
		if (assisting || !cfg.assistNonce) {
			return;
		}
		assisting = true;
		var body = new URLSearchParams({ action: 'trans_queue_assist', nonce: cfg.assistNonce });
		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (result) {
				if (result.success && result.data.more) {
					window.setTimeout(assistQueue, 500);
				}
			})
			.catch(function () { setPollError(i18n.pollError); })
			.finally(function () { assisting = false; });
	}

	function setText(sel, text) {
		var el = document.querySelector(sel);
		if (el) {
			el.textContent = text == null ? '' : String(text);
		}
	}

	function fmtCount(v) {
		return v === null || typeof v === 'undefined' ? '—' : String(v);
	}

	function sprintf(template) {
		var args = Array.prototype.slice.call(arguments, 1);
		return String(template || '').replace(/%(\d+)\$d|%d/g, function (match, idx) {
			if (match.indexOf('$') !== -1) {
				return String(args[parseInt(idx, 10) - 1]);
			}
			return String(args.shift());
		});
	}

	function replacePanel(selector, markup) {
		var panel = document.querySelector(selector);
		if (panel && typeof markup === 'string' && !panel.contains(document.activeElement)) {
			if (panel.innerHTML !== markup) panel.innerHTML = markup;
			return true;
		}
	}

	function setPollError(message) {
		var status = document.querySelector('[data-queue-poll-message]');
		if (status) {
			status.textContent = message;
			status.hidden = !message;
		}
	}

	function hasOpenJobsInDom() {
		return !!(
			document.querySelector('[data-job-status="pending"], [data-job-status="retry"], [data-job-status="running"]') ||
			document.querySelector('.trans-queue-badge.is-pending, .trans-queue-badge.is-retry, .trans-queue-badge.is-running')
		);
	}

	var pollDelay = 0;
	function ensurePollTimer(active) {
		var delay = active ? (cfg.pollMs || 5000) : (cfg.idlePollMs || 10000);
		if (delay === pollDelay) return;
		clearInterval(timer);
		pollDelay = delay;
		timer = setInterval(poll, delay);
	}

	function poll(manual) {
		if (cfg.tab !== 'queue') {
			return;
		}
		if (hasOpenJobsInDom()) {
			cfg.active = true;
		}
		if (polling && manual === true) {
			refreshPending = true;
			return;
		}
		if (polling || (document.hidden && manual !== true)) {
			return;
		}
		var url = new URL(cfg.ajaxUrl, window.location.href);
		url.searchParams.set('action', 'trans_queue_poll');
		url.searchParams.set('nonce', cfg.nonce);
		var historyPanel = document.querySelector('[data-queue-history]');
		var healthPanel = document.querySelector('[data-queue-health-panel]');
		if (historyPanel) url.searchParams.set('history_revision', historyPanel.dataset.revision || '');
		if (healthPanel) url.searchParams.set('health_open', healthPanel.closest('details').open ? '1' : '0');
		var params = new URLSearchParams(window.location.search);
		['status', 'paged', 'group_id'].forEach(function (key) {
			if (params.has(key)) {
				url.searchParams.set(key, params.get(key));
			}
		});
		polling = true;
		fetch(url, { credentials: 'same-origin' })
			.then(function (r) {
				if (!r.ok) {
					throw new Error('http');
				}
				return r.json();
			})
			.then(function (data) {
				if (!data || !data.success || !data.data) {
					throw new Error('response');
				}
				var snap = data.data.snapshot || {};
				if (snap.ready > 0 && snap.oldest_wait_seconds >= 3 && snap.health.code !== 'paused' && (!snap.running || snap.expired_lease)) {
					assistQueue();
				}
				document.querySelectorAll('[data-queue-summary] [data-k]').forEach(function (el) {
					var key = el.getAttribute('data-k');
					if (key && Object.prototype.hasOwnProperty.call(snap, key)) {
						el.textContent = fmtCount(snap[key]);
					}
				});
				replacePanel('[data-queue-health-panel]', data.data.health_html);
				if (data.data.query_ok) {
					if (replacePanel('[data-queue-history]', data.data.history_html)) {
						historyPanel.dataset.revision = data.data.history_revision || '';
					}
					replacePanel('[data-queue-group]', data.data.group_html);
					setPollError('');
				} else {
					setPollError(i18n.pollError);
				}
				cfg.active = !!data.data.active || !data.data.query_ok || hasOpenJobsInDom();
				ensurePollTimer(cfg.active);
			})
			.catch(function () {
				setPollError(i18n.pollError);
				ensurePollTimer(false);
			})
			.finally(function () {
				polling = false;
				if (refreshPending) {
					refreshPending = false;
					poll(true);
				}
			});
	}

	function initMissing() {
		var root = document.querySelector('[data-missing-root]');
		if (!root) {
			return;
		}

		var selected = {};
		var filterKey = '';
		var loading = false;
		var submitting = false;
		var lastGoodBody = '';
		var slotsFree = parseInt(root.getAttribute('data-slots') || String(cfg.slotsFree || 0), 10) || 0;

		var body = root.querySelector('[data-missing-body]');
		var actionBar = root.querySelector('[data-missing-actionbar]');
		var actionText = root.querySelector('[data-missing-action-text]');
		var actionWarn = root.querySelector('[data-missing-action-warn]');
		var enqueueBtn = root.querySelector('[data-missing-enqueue]');
		var messageEl = root.querySelector('[data-missing-message]');
		var selectPage = root.querySelector('[data-missing-select-page]');
		var clearBtn = root.querySelector('[data-missing-clear]');
		var selectedCount = root.querySelector('[data-missing-selected-count]');
		var filters = root.querySelector('[data-missing-filters]');

		function currentFilterKey() {
			var type = (root.querySelector('[data-missing-type]') || {}).value || 'all';
			var s = ((root.querySelector('[data-missing-s]') || {}).value || '').trim();
			var id = ((root.querySelector('[data-missing-id]') || {}).value || '').trim();
			return type + '|' + s + '|' + id;
		}

		function showMessage(text, isError) {
			if (!messageEl) {
				return;
			}
			messageEl.textContent = text || '';
			messageEl.hidden = !text;
			messageEl.classList.toggle('is-error', !!isError);
		}

		function selectedIds() {
			return Object.keys(selected).map(function (id) {
				return parseInt(id, 10);
			});
		}

		function syncChecks() {
			root.querySelectorAll('[data-missing-check]').forEach(function (input) {
				var id = String(input.value);
				input.checked = !!selected[id];
			});
			var pageChecks = root.querySelectorAll('[data-missing-check]');
			var allOn = pageChecks.length > 0;
			pageChecks.forEach(function (input) {
				if (!input.checked) {
					allOn = false;
				}
			});
			if (selectPage) {
				selectPage.checked = allOn;
			}
		}

		function updateActionBar() {
			var ids = selectedIds();
			var count = ids.length;
			if (clearBtn) {
				clearBtn.hidden = count === 0;
			}
			if (selectedCount) {
				selectedCount.hidden = count === 0;
				selectedCount.textContent = count ? String(count) + ' mục đã chọn' : '';
			}
			if (!actionBar || !enqueueBtn || !actionText) {
				return;
			}
			if (!count) {
				actionBar.hidden = true;
				return;
			}
			actionBar.hidden = false;
			actionText.textContent = sprintf(i18n.selectedBar || 'Đã chọn %1$d · Còn %2$d chỗ', count, slotsFree);
			var over = count > slotsFree;
			if (actionWarn) {
				if (over) {
					actionWarn.hidden = false;
					actionWarn.textContent = sprintf(
						i18n.overSlots || 'Đã chọn %1$d mục nhưng chỉ còn %2$d chỗ. Hãy bỏ chọn %3$d mục.',
						count,
						slotsFree,
						count - slotsFree
					);
				} else {
					actionWarn.hidden = true;
					actionWarn.textContent = '';
				}
			}
			if (submitting) {
				enqueueBtn.disabled = true;
				enqueueBtn.textContent = 'Đang xếp hàng…';
				return;
			}
			enqueueBtn.textContent = sprintf(i18n.enqueueBtn || 'Xếp %d mục vào hàng đợi', count);
			enqueueBtn.disabled = over || loading;
		}

		function clearSelection() {
			selected = {};
			syncChecks();
			updateActionBar();
		}

		function bindRowChecks() {
			root.querySelectorAll('[data-missing-check]').forEach(function (input) {
				input.addEventListener('change', function () {
					var id = String(input.value);
					if (input.checked) {
						selected[id] = true;
					} else {
						delete selected[id];
					}
					updateActionBar();
					syncChecks();
				});
			});
			syncChecks();
			updateActionBar();
		}

		function renderItems(data) {
			if (!body) {
				return;
			}
			var status = data.status || '';
			slotsFree = typeof data.slots_free === 'number' ? data.slots_free : slotsFree;
			root.setAttribute('data-status', status);
			root.setAttribute('data-page', String(data.page || 1));
			root.setAttribute('data-total', data.total === null ? '' : String(data.total || 0));
			root.setAttribute('data-slots', String(slotsFree));

			if (status === 'polylang_not_ready' || status === 'query_error') {
				body.innerHTML =
					'<div class="notice notice-error inline"><p>' +
					escapeHtml(data.message || i18n.loadError) +
					'</p><p><button type="button" class="button" data-missing-reload">' +
					escapeHtml(i18n.retry || 'Thử lại') +
					'</button></p></div>';
				bindReload();
				updateActionBar();
				return;
			}

			var items = data.items || [];
			if (!items.length || status === 'empty') {
				body.innerHTML =
					'<p class="trans-missing-empty">' +
					escapeHtml(data.message || i18n.emptyDone || '') +
					'</p>' + renderPager(data);
				bindPager();
				updateActionBar();
				return;
			}

			var rows = items
				.map(function (item) {
					return renderRow(item);
				})
				.join('');
			var cards = items
				.map(function (item) {
					return renderCard(item);
				})
				.join('');
			var pager = renderPager(data);
			body.innerHTML =
				'<table class="widefat striped trans-missing-table"><thead><tr>' +
				'<td class="check-column"></td><th>Tiêu đề</th><th>Loại</th><th>Cập nhật</th>' +
				'</tr></thead><tbody data-missing-rows>' +
				rows +
				'</tbody></table>' +
				'<div class="trans-queue-cards trans-missing-cards" data-missing-cards>' +
				cards +
				'</div>' +
				pager;
			lastGoodBody = body.innerHTML;
			bindRowChecks();
			bindPager();
		}

		function escapeHtml(str) {
			return String(str || '')
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;');
		}

		function titleHtml(item) {
			var title = escapeHtml(item.title || i18n.emptyTitle || '');
			if (item.edit_url) {
				return '<a href="' + escapeHtml(item.edit_url) + '">' + title + '</a>';
			}
			return title;
		}

		function renderRow(item) {
			var lock = !item.selectable;
			var check = lock
				? '<span class="dashicons dashicons-lock" title="' + escapeHtml(item.lock_reason || '') + '"></span>'
				: '<input type="checkbox" value="' + item.id + '" data-missing-check />';
			var reason =
				lock && item.lock_reason
					? '<br><span class="trans-queue-error">' + escapeHtml(item.lock_reason) + '</span>'
					: '';
			return (
				'<tr data-missing-id="' +
				item.id +
				'" data-selectable="' +
				(lock ? '0' : '1') +
				'"><th class="check-column">' +
				check +
				'</th><td><strong class="trans-queue-source-title">' +
				titleHtml(item) +
				'</strong>' +
				reason +
				'<div class="trans-queue-source-meta">#' +
				item.id +
				'</div></td><td>' +
				escapeHtml(item.type_label || '') +
				'</td><td>' +
				escapeHtml(item.modified || '') +
				'</td></tr>'
			);
		}

		function renderCard(item) {
			var lock = !item.selectable;
			var check = lock
				? '<span class="dashicons dashicons-lock"></span> '
				: '<input type="checkbox" value="' + item.id + '" data-missing-check /> ';
			var reason =
				lock && item.lock_reason
					? '<p class="trans-queue-error">' + escapeHtml(item.lock_reason) + '</p>'
					: '';
			return (
				'<article class="trans-queue-card" data-missing-id="' +
				item.id +
				'"><div class="trans-queue-card-top"><label class="trans-missing-card-check">' +
				check +
				'<strong class="trans-queue-source-title">' +
				titleHtml(item) +
				'</strong></label></div><p class="trans-queue-source-meta">' +
				escapeHtml(item.type_label || '') +
				' · #' +
				item.id +
				' · ' +
				escapeHtml(item.modified || '') +
				'</p>' +
				reason +
				'</article>'
			);
		}

		function renderPager(data) {
			var page = Number(data.page) || 1;
			if (page === 1 && !data.has_more) return '';
			var html = '<div class="tablenav"><div class="tablenav-pages" data-missing-pagination>';
			if (page > 1) {
				html += '<button type="button" class="button" data-missing-page="' + (page - 1) + '">« Trang trước</button> ';
			}
			html += '<span class="button disabled" aria-current="page">' + page + '</span>';
			if (data.has_more) {
				html += ' <button type="button" class="button" data-missing-page="' + (page + 1) + '">Trang sau »</button>';
			}
			html += '</div></div>';
			return html;
		}

		function bindPager() {
			root.querySelectorAll('[data-missing-page]').forEach(function (a) {
				a.addEventListener('click', function (e) {
					e.preventDefault();
					loadList(parseInt(a.getAttribute('data-missing-page'), 10) || 1);
				});
			});
		}

		function bindReload() {
			root.querySelectorAll('[data-missing-reload]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					loadList(parseInt(root.getAttribute('data-page') || '1', 10) || 1, true);
				});
			});
		}

		function loadList(page, force) {
			if (loading) {
				return;
			}
			loading = true;
			updateActionBar();
			showMessage(i18n.loading || 'Đang tải…', false);
			var type = (root.querySelector('[data-missing-type]') || {}).value || 'all';
			var s = ((root.querySelector('[data-missing-s]') || {}).value || '').trim();
			var id = ((root.querySelector('[data-missing-id]') || {}).value || '').trim();
			var url = new URL(cfg.ajaxUrl, window.location.href);
			url.searchParams.set('action', 'trans_queue_missing_list');
			url.searchParams.set('nonce', cfg.missingNonce || '');
			url.searchParams.set('post_type', type);
			url.searchParams.set('s', s);
			url.searchParams.set('paged', String(page || 1));
			if (id) {
				url.searchParams.set('id', id);
			}
			fetch(url, { credentials: 'same-origin' })
				.then(function (r) {
					if (!r.ok) {
						throw new Error('http');
					}
					return r.json();
				})
				.then(function (payload) {
					if (!payload || !payload.success || !payload.data) {
						throw new Error('response');
					}
					showMessage('', false);
					renderItems(payload.data);
					var nextUrl = new URL(window.location.href);
					nextUrl.searchParams.set('tab', 'missing');
					nextUrl.searchParams.set('paged', String(payload.data.page || 1));
					nextUrl.searchParams.set('post_type', type);
					if (s) {
						nextUrl.searchParams.set('s', s);
					} else {
						nextUrl.searchParams.delete('s');
					}
					if (id) {
						nextUrl.searchParams.set('id', id);
					} else {
						nextUrl.searchParams.delete('id');
					}
					window.history.replaceState({}, '', nextUrl.toString());
				})
				.catch(function () {
					showMessage(i18n.loadError || '', true);
					if (force && lastGoodBody && body) {
						body.innerHTML = lastGoodBody;
						bindRowChecks();
						bindPager();
					}
					var retry =
						'<p><button type="button" class="button" data-missing-reload">' +
						escapeHtml(i18n.retry || 'Thử lại') +
						'</button></p>';
					if (messageEl && !messageEl.querySelector('[data-missing-reload]')) {
						messageEl.insertAdjacentHTML('afterend', retry);
						bindReload();
					} else {
						bindReload();
					}
				})
				.finally(function () {
					loading = false;
					updateActionBar();
				});
		}

		filterKey = currentFilterKey();
		if (body) {
			lastGoodBody = body.innerHTML;
		}
		bindRowChecks();
		bindPager();
		bindReload();

		if (selectPage) {
			selectPage.addEventListener('change', function () {
				root.querySelectorAll('[data-missing-check]').forEach(function (input) {
					var id = String(input.value);
					if (selectPage.checked) {
						selected[id] = true;
						input.checked = true;
					} else {
						delete selected[id];
						input.checked = false;
					}
				});
				updateActionBar();
			});
		}
		if (clearBtn) {
			clearBtn.addEventListener('click', clearSelection);
		}
		if (filters) {
			filters.addEventListener('submit', function (e) {
				e.preventDefault();
				var next = currentFilterKey();
				if (next !== filterKey) {
					clearSelection();
					filterKey = next;
				}
				loadList(1);
			});
			var typeEl = root.querySelector('[data-missing-type]');
			if (typeEl) {
				typeEl.addEventListener('change', function () {
					clearSelection();
					filterKey = currentFilterKey();
					loadList(1);
				});
			}
		}
		if (enqueueBtn) {
			enqueueBtn.addEventListener('click', function () {
				var ids = selectedIds();
				if (!ids.length) {
					window.alert(i18n.needSelect || '');
					return;
				}
				if (submitting || loading || ids.length > slotsFree) {
					return;
				}
				submitting = true;
				updateActionBar();
				var form = new FormData();
				form.append('action', 'trans_queue_group');
				form.append('nonce', cfg.groupNonce || '');
				ids.forEach(function (id) {
					form.append('post_ids[]', String(id));
				});
				fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: form })
					.then(function (r) {
						return r.json();
					})
					.then(function (payload) {
						if (!payload || !payload.success || !payload.data) {
							throw new Error('response');
						}
						var data = payload.data;
						slotsFree = typeof data.slots_free === 'number' ? data.slots_free : slotsFree;
						if (!data.ok) {
							var msg = data.message || i18n.enqueueError || '';
							if (data.code === 'need_slots') {
								msg = sprintf(
									i18n.overSlots || msg,
									ids.length,
									data.slots_free || 0,
									Math.max(0, ids.length - (data.slots_free || 0))
								);
							}
							showMessage(msg, true);
							(data.skipped || []).forEach(function (row) {
								if (row && row.post_id && row.code && row.code !== 'enqueue') {
									/* keep invalid selections so user can fix */
								}
							});
							updateActionBar();
							return;
						}
						var queued = data.queued || [];
						queued.forEach(function (row) {
							var pid = String((row && row.post_id) || '');
							if (pid) {
								delete selected[pid];
							}
						});
						var n = queued.length;
						if (n) {
							syncChecks();
							updateActionBar();
							assistQueue();
						}
						var toast =
							sprintf(i18n.enqueued || 'Đã xếp %d mục.', n) +
							' <a href="' +
							escapeHtml(cfg.queueUrl || '#') +
							'">' +
							escapeHtml(i18n.viewQueue || 'Xem hàng đợi') +
							'</a>';
						showMessage('', false);
						var notice = document.createElement('div');
						notice.className = 'notice notice-success is-dismissible';
						notice.innerHTML = '<p>' + toast + '</p>';
						var wrap = document.getElementById('trans-queue-app');
						if (wrap) {
							wrap.insertBefore(notice, wrap.children[1] || null);
						}
						loadList(parseInt(root.getAttribute('data-page') || '1', 10) || 1);
					})
					.catch(function () {
						showMessage(i18n.enqueueError || '', true);
					})
					.finally(function () {
						submitting = false;
						updateActionBar();
					});
			});
		}
	}

	if (cfg.tab === 'queue') {
		document.addEventListener('click', function (event) {
			var link = event.target.closest('[data-queue-retry]');
			if (!link) return;
			if (link.hasAttribute('aria-disabled')) {
				event.preventDefault();
				return;
			}
			if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
			event.preventDefault();
			var params = new URL(link.href).searchParams;
			var id = params.get('job_id');
			if (retries.has(id)) return;
			retries.add(id);
			var originalLabel = link.textContent;
			link.textContent = 'Đang gửi…';
			link.setAttribute('aria-disabled', 'true');
			fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: params })
				.then(function (response) { return response.json(); })
				.then(function (payload) {
					var result = payload && payload.data;
					if (!payload.success || !result || !['queued', 'queued_no_schedule', 'in_progress'].includes(result.code)) {
						throw new Error((result && result.message) || i18n.enqueueError);
					}
					link.blur();
					link.textContent = result.code === 'in_progress' ? 'Đang xử lý' : 'Đã xếp hàng';
					assistQueue();
					cfg.active = true;
					ensurePollTimer(true);
					poll(true);
				})
				.catch(function (error) {
					link.removeAttribute('aria-disabled');
					link.textContent = originalLabel;
					setPollError(error instanceof SyntaxError ? i18n.enqueueError : error.message);
				})
				.finally(function () { retries.delete(id); });
		});
		var details = document.querySelector('[data-queue-health-panel]')?.closest('details');
		if (details) details.addEventListener('toggle', function () {
			if (details.open) poll(true);
		});
		cfg.active = !!cfg.active || hasOpenJobsInDom();
		ensurePollTimer(cfg.active);
		if (cfg.active) {
			poll(true);
		}
		document.addEventListener('visibilitychange', function () {
			if (!document.hidden) {
				poll(true);
			}
		});
	}
	var refresh = document.querySelector('[data-queue-refresh]');
	if (refresh) {
		refresh.addEventListener('click', function () {
			poll(true);
		});
	}
	initMissing();
})();
