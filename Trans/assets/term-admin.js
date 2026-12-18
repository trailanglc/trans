(() => {
  const form = document.querySelector('[data-term-queue]');
  if (!form) return;
  const all = form.querySelector('[data-term-all]');
  const boxes = [...form.querySelectorAll('input[name="ids[]"]')];
  const bulk = form.querySelector('[data-term-bulk]');
  const marker = document.querySelector('[data-term-active]');
  const notice = document.querySelector('[data-term-notice]');
  const summary = document.querySelector('[data-term-summary]');
  const rows = [...form.querySelectorAll('[data-term-source]')];
  const originalDisabled = new Set(boxes.filter(b => b.disabled));
  let submitting = false;
  let polling = false;
  let generation = 0;
  let assisting = false;
  let timer;
  let revision = marker?.dataset.termRevision || '';
  let active = JSON.parse(marker?.dataset.termSources || '{}');
  let count = Number(marker?.dataset.termCount || 0);
  let paused = marker?.dataset.termPaused === '1';
  const configured = typeof transTerms !== 'undefined' && !!marker;
  const update = () => {
    rows.forEach(row => {
      const status = active[row.dataset.termSource];
      const blocked = !!status;
      const box = row.querySelector('input[name="ids[]"]');
      if (box) box.disabled = originalDisabled.has(box) || blocked;
      row.querySelectorAll('[data-term-enqueue], [data-term-direct]').forEach(b => b.disabled = blocked || submitting);
      const hint = row.querySelector('[data-term-row-status]');
      if (hint) {
        hint.textContent = status ? ({pending:'Đang chờ', direct_pending:'Đang chuẩn bị dịch trực tiếp', running:'Đang dịch', mapping:'Đang gắn danh mục'}[status] || status) : '';
        hint.className = status ? 'trans-queue-badge is-' + (['mapping','direct_pending'].includes(status) ? 'running' : status) : '';
        hint.style.marginInlineStart = status ? '6px' : '';
      }
    });
    const available = boxes.filter(b => !b.disabled);
    if (bulk) bulk.disabled = submitting || !available.some(b => b.checked);
    if (all) {
      all.disabled = submitting || !available.length;
      all.checked = !!available.length && available.every(b => b.checked);
      all.indeterminate = available.some(b => b.checked) && !all.checked;
    }
  };
  all?.addEventListener('change', () => { boxes.forEach(b => { if (!b.disabled) b.checked = all.checked; }); update(); });
  boxes.forEach(b => b.addEventListener('change', update));
  const showNotice = (messages, error = false) => {
    if (!notice) return;
    notice.hidden = false;
    notice.className = 'notice inline ' + (error ? 'notice-warning' : 'notice-success');
    notice.replaceChildren();
    const p = document.createElement('p');
    p.textContent = messages.join(' · ');
    notice.append(p);
  };
  async function request(body) {
    const response = await fetch(transTerms.ajaxUrl, {method:'POST', credentials:'same-origin', body, cache:'no-store'});
    const json = await response.json();
    if (!response.ok || !json.success) throw new Error(json?.data?.message || 'Không nhận được phản hồi hợp lệ từ server.');
    return json.data;
  }
  function schedule(delay) {
    clearTimeout(timer);
    timer = setTimeout(poll, delay);
  }
  // The assist may take a while to translate. It must never block status polling or enqueue.
  async function assist() {
    if (!configured || assisting || paused || count < 1) return;
    assisting = true;
    try {
      await request(new URLSearchParams({action:'trans_term_assist',nonce:transTerms.nonce}));
    } catch (_) {
      // Cron/CLI can still process the queue if browser assistance fails.
    } finally {
      assisting = false;
    }
  }
  function replaceHistory(html) {
    const current = document.querySelector('#trans-term-history');
    if (!current) return;
    const open = new Set([...current.querySelectorAll('tr[data-term-job] details[open]')].map(d => d.closest('tr').dataset.termJob));
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const next = doc.querySelector('#trans-term-history');
    if (!next) return;
    next.querySelectorAll('tr[data-term-job] details').forEach(d => {
      if (open.has(d.closest('tr').dataset.termJob)) d.open = true;
    });
    current.replaceWith(next);
  }
  function updateLinks(links) {
    links.forEach(link => {
      const row = rows.find(r => r.dataset.termSource === String(link.source_id));
      if (!row || link.blocked || !link.translated) return;
      const target = row.querySelector('[data-term-target]');
      if (!target) return;
      const existing = target.querySelector('a');
      if (!existing || existing.textContent !== link.name || existing.getAttribute('href') !== link.url ||
          target.querySelector('.description')?.textContent !== 'Đã dịch bằng Trans') {
        const name = document.createElement(link.url ? 'a' : 'span');
        if (link.url) name.href = link.url;
        name.textContent = link.name;
        const detail = document.createElement('div');
        detail.className = 'description';
        detail.textContent = 'Đã dịch bằng Trans';
        target.replaceChildren(name, document.createTextNode(' #' + link.id), detail);
      }
      const description = row.querySelector('[data-term-description]');
      if (description) description.textContent = link.description;
      const button = row.querySelector('[data-term-enqueue]');
      if (button) button.textContent = 'Xếp dịch lại';
    });
  }
  async function poll() {
    if (!configured) return;
    if (polling || submitting) { schedule(1000); return; }
    polling = true;
    const started = generation;
    try {
      const body = new URLSearchParams({
        action:'trans_term_poll', nonce:transTerms.pollNonce, taxonomy:form.elements.taxonomy.value, revision
      });
      rows.forEach(row => body.append('sources[]', row.dataset.termSource));
      const data = await request(body);
      // A concurrent enqueue owns the optimistic state; it will schedule a new poll.
      if (!submitting && started === generation) {
        if (data.history) replaceHistory(data.history);
        revision = data.revision || '';
        count = Number(data.count || 0);
        paused = !!data.paused;
        active = data.active || {};
        updateLinks(data.links || []);
        if (summary) summary.textContent = data.summary;
        update();
        void assist();
      }
    } catch (_) {
      // Retain the last confirmed state and retry.
    } finally {
      polling = false;
      schedule(started !== generation ? 0 : (count && !paused ? 6000 : 15000));
    }
  }
  if (configured) {
    form.addEventListener('submit', async event => {
      if (form.elements.command.value === 'direct') return;
      event.preventDefault();
      if (submitting) return;
      const button = event.submitter;
      const body = new FormData(form);
      if (button?.name === 'single') body.set('single', button.value);
      else if (!boxes.some(b => b.checked && !b.disabled)) return;
      body.set('action', 'trans_term_translate');
      body.set('command', 'queue');
      const oldText = button?.textContent;
      submitting = true;
      generation++;
      update();
      if (button) button.textContent = 'Đang xếp…';
      try {
        const result = await request(body);
        const accepted = new Set();
        result.results.forEach(item => {
          if (item.code === 'queued') {
            active[item.source_id] = 'pending';
            accepted.add(String(item.source_id));
            count++;
          }
        });
        boxes.forEach(b => { if (accepted.has(b.value)) b.checked = false; });
        showNotice(result.results.map(r => '#' + r.source_id + ': ' + r.message),
          result.results.some(r => r.code !== 'queued'));
      } catch (error) {
        showNotice(['Chưa xác nhận được yêu cầu. Kiểm tra lịch sử trước khi thử lại.', error.message], true);
      } finally {
        submitting = false;
        if (button) button.textContent = oldText;
        update();
        schedule(0);
        void assist();
      }
    });
    schedule(count && !paused ? 1000 : 6000);
  }
  form.querySelectorAll('[data-term-direct]').forEach(button => {
    button.addEventListener('click', () => {
      if (submitting || button.disabled) return;
      if (!confirm('Dịch và lưu trực tiếp bản Anh của danh mục này?')) return;
      form.elements.command.value = 'direct';
      const single = document.createElement('input');
      single.type = 'hidden'; single.name = 'single'; single.value = button.dataset.termDirect;
      form.append(single); form.submit();
    });
  });
  document.querySelectorAll('[data-assign-vi]').forEach(button => {
    button.form.addEventListener('submit', event => {
      if (!confirm('Xác nhận danh mục này là nguồn tiếng Việt?')) event.preventDefault();
    });
  });
  update();
})();
