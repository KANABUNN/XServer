/* =====================================================================
   部員名簿フォーム（利用者画面）
   - 団体確認（ID7 の団体メールへ確認コード）→ 名簿の編集 → 提出前の確認 → 提出
   - 下書きはサーバーに保存する（個人情報をブラウザに残さない）
   - 提出しても kintone へは書き込まれない。総合管理事務局が確認・accept した内容だけが反映される。
   - 団体には kintone や反映の状況を見せない。状態は「確認中」「承認済み」「差し戻し」だけを表示する。
   public.js から FitscRoster.mount(host, form) で呼ばれる。common.js の apiGet / apiPost を使う。
   ===================================================================== */
(function () {
  'use strict';

  const API = 'api/roster.php';
  const AUTOSAVE_MS = 2500;
  const icon = (name, cls) => (window.UI ? UI.icon(name, cls) : '');
  const esc = (value) => escapeHtml(value == null ? '' : String(value));
  const toast = (message, opts) => (window.UI ? UI.toast(message, opts) : window.alert(message));

  function newKey() {
    return `n${Date.now().toString(36)}${Math.random().toString(36).slice(2, 7)}`;
  }

  function mount(host, form) {
    const app = {
      host,
      form,
      view: 'loading',
      state: null,
      rows: [],
      draftVersion: 0,
      dirty: false,
      saving: false,
      saveTimer: null,
      lastSavedAt: '',
      errorsByKey: {},
      preview: null,
      pendingCode: null,
      directory: null,
      options: null,
    };
    host.dataset.rosterMounted = '1';
    load(app);
    return app;
  }

  /* ---------------- 通信 ---------------- */
  async function call(app, action, payload = {}) {
    return apiPost(API, { action, form_id: app.form.id, ...payload });
  }

  async function load(app) {
    app.view = 'loading';
    render(app);
    let result;
    try {
      result = await apiGet(`${API}?action=state&form_id=${encodeURIComponent(app.form.id)}`);
    } catch (error) {
      const info = describeApiError(error);
      renderFatal(app, info.message);
      return;
    }
    if (!result.ok) {
      renderFatal(app, result.message || '名簿の状態を取得できませんでした。');
      return;
    }
    if (!result.authenticated) {
      app.view = 'auth';
      app.state = result;
      render(app);
      loadDirectory(app);
      return;
    }
    app.state = result;
    app.options = result.options;
    cachedRoles = result.options?.roles || [];
    applyDraft(app, result.draft);
    app.view = (result.draft && result.draft.exists) || !result.latest ? 'edit' : 'summary';
    app.preview = null;
    render(app);
  }

  function applyDraft(app, draft) {
    app.rows = (draft?.rows || []).map((row) => ({ ...row, key: row.key || newKey() }));
    app.draftVersion = Number(draft?.draft_version || 0);
    app.dirty = false;
    app.lastSavedAt = draft?.updated_at || '';
    app.errorsByKey = {};
  }

  async function loadDirectory(app) {
    try {
      const result = await apiGet(`${API}?action=directory&form_id=${encodeURIComponent(app.form.id)}`);
      app.directory = result.ok ? (result.groups || []) : [];
      if (!result.ok && result.message) toast(result.message, { type: 'error', title: '団体一覧を取得できませんでした' });
    } catch (error) {
      app.directory = [];
    }
    const list = app.host.querySelector('#roster-group-list');
    if (list) {
      list.innerHTML = app.directory.map((g) => `<option value="${esc(g.code)}">${esc(g.name)}（${esc(g.rank)}）</option>`).join('');
    }
  }

  function handleApiFailure(app, result, title) {
    if (result.auth_required) {
      toast(result.message || '団体の確認が必要です。', { type: 'warning', title: '団体確認の有効期限切れ' });
      load(app);
      return;
    }
    if (result.reason === 'stale') {
      toast(result.message, { type: 'warning', title: '最新の状態を読み込み直します', duration: 7000 });
      load(app);
      return;
    }
    if (result.reload_required) {
      UI.confirm({ title: 'ページの再読み込みが必要です', message: result.message, okText: '再読み込み', tone: 'warning' }).then((ok) => { if (ok) window.location.reload(); });
      return;
    }
    toast(result.message || '処理に失敗しました。', { type: 'error', title, duration: 7000 });
  }

  /* ---------------- 描画 ---------------- */
  function renderFatal(app, message) {
    app.host.innerHTML = `
      <div class="fp-state fp-state--muted" role="alert">
        <span class="fp-state__icon">${icon('alert-triangle', 'ico--xl')}</span>
        <h2>名簿フォームを表示できません</h2>
        <p>${esc(message)}</p>
        <button type="button" class="btn" data-rs="reload">${icon('refresh')}再読み込み</button>
      </div>`;
    app.host.querySelector('[data-rs="reload"]')?.addEventListener('click', () => load(app));
  }

  function render(app) {
    if (app.view === 'loading') {
      app.host.innerHTML = '<div class="rs-pad stack"><span class="skeleton" style="height:22px;width:40%"></span><span class="skeleton" style="height:160px"></span></div>';
      return;
    }
    if (app.view === 'auth') { renderAuth(app); return; }
    app.host.innerHTML = `
      <div class="rs" data-roster>
        ${groupHeaderHtml(app)}
        ${statusPanelHtml(app)}
        <div data-rs-body></div>
        ${historyHtml(app)}
      </div>`;
    app.host.querySelector('[data-rs="logout"]')?.addEventListener('click', () => logout(app));
    const body = app.host.querySelector('[data-rs-body]');
    if (app.view === 'summary') renderSummary(app, body);
    else if (app.view === 'preview') renderPreview(app, body);
    else renderEditor(app, body);
  }

  function renderAuth(app) {
    const pending = app.pendingCode;
    const year = app.state?.fiscal_year ? `${app.state.fiscal_year}年度` : '';
    app.host.innerHTML = `
      <div class="rs rs-pad stack">
        <div class="alert alert--info" role="note">
          ${icon('shield')}
          <div class="alert__body">
            <strong>${esc(year)} 部員名簿の提出には団体の確認が必要です</strong>
            <p>団体識別記号を選ぶと、総合管理事務局に登録されている<strong>団体メールアドレス</strong>へ確認コードを送ります。団体メールを確認できる方が入力してください。</p>
          </div>
        </div>
        <div class="steps rs-steps" aria-label="手順">
          <div class="step ${pending ? 'is-done' : 'is-active'}"><span class="step__label">1. 団体を選ぶ</span></div>
          <div class="step ${pending ? 'is-active' : ''}"><span class="step__label">2. 確認コードを入力</span></div>
          <div class="step"><span class="step__label">3. 名簿を入力・提出</span></div>
        </div>
        ${pending ? `
          <form class="stack" data-rs="verify-form" autocomplete="off">
            <p><strong>${esc(pending.group_name)}</strong>（${esc(pending.group_code)}）の団体メール <span class="mono">${esc(pending.email_masked)}</span> へ確認コードを送りました。</p>
            <label class="field rs-code-field">
              <span class="field__label">確認コード（6桁）</span>
              <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="8" pattern="[0-9０-９]*" required placeholder="123456">
            </label>
            <div class="cluster">
              <button type="submit" class="btn btn--primary">${icon('check')}確認する</button>
              <button type="button" class="btn btn--ghost" data-rs="back-to-group">${icon('arrow-left')}団体を選び直す</button>
            </div>
            <p class="small-note">コードの有効期限は${esc(String(pending.expires_at || '').slice(11, 16))}までです。届かない場合は迷惑メールフォルダもご確認ください。</p>
          </form>` : `
          <form class="stack" data-rs="request-form" autocomplete="off">
            <label class="field">
              <span class="field__label">団体識別記号${'<span class="req">必須</span>'}</span>
              <input type="text" name="group_code" list="roster-group-list" required placeholder="例：CA056" spellcheck="false" autocapitalize="characters">
              <datalist id="roster-group-list">${(app.directory || []).map((g) => `<option value="${esc(g.code)}">${esc(g.name)}（${esc(g.rank)}）</option>`).join('')}</datalist>
              <span class="field__hint" data-rs="group-hint">入力すると団体名の候補が表示されます。</span>
            </label>
            <div><button type="submit" class="btn btn--primary">${icon('mail')}確認コードを団体メールへ送る</button></div>
          </form>`}
      </div>`;

    const requestForm = app.host.querySelector('[data-rs="request-form"]');
    if (requestForm) {
      const input = requestForm.elements.group_code;
      const hint = app.host.querySelector('[data-rs="group-hint"]');
      input.addEventListener('input', () => {
        const code = input.value.trim().toUpperCase();
        const match = (app.directory || []).find((g) => g.code === code);
        hint.textContent = match ? `${match.name}（${match.rank}）` : '入力すると団体名の候補が表示されます。';
      });
      requestForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = requestForm.querySelector('button[type="submit"]');
        button.classList.add('is-loading');
        button.disabled = true;
        try {
          const result = await call(app, 'request_code', { group_code: input.value.trim() });
          if (!result.ok) { handleApiFailure(app, result, '確認コードを送れませんでした'); return; }
          app.pendingCode = result;
          renderAuth(app);
          app.host.querySelector('input[name="code"]')?.focus();
          toast(result.message, { type: 'success', title: '確認コードを送信しました', duration: 6000 });
        } catch (error) {
          const info = describeApiError(error);
          toast(info.message, { type: 'error', title: '確認コードを送れませんでした', detail: info.detail });
        } finally {
          button.classList.remove('is-loading');
          button.disabled = false;
        }
      });
    }
    const verifyForm = app.host.querySelector('[data-rs="verify-form"]');
    if (verifyForm) {
      verifyForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = verifyForm.querySelector('button[type="submit"]');
        button.classList.add('is-loading');
        button.disabled = true;
        try {
          const result = await call(app, 'verify_code', { code: verifyForm.elements.code.value });
          if (!result.ok) {
            if (result.reason === 'expired') { app.pendingCode = null; renderAuth(app); }
            handleApiFailure(app, result, '確認できませんでした');
            return;
          }
          app.pendingCode = null;
          toast('', { type: 'success', title: `${result.group_name} を確認しました`, duration: 3000 });
          load(app);
        } catch (error) {
          const info = describeApiError(error);
          toast(info.message, { type: 'error', title: '確認できませんでした', detail: info.detail });
        } finally {
          if (document.contains(button)) { button.classList.remove('is-loading'); button.disabled = false; }
        }
      });
      app.host.querySelector('[data-rs="back-to-group"]')?.addEventListener('click', () => { app.pendingCode = null; renderAuth(app); });
    }
  }

  function groupHeaderHtml(app) {
    const g = app.state.group || {};
    return `
      <div class="rs-group">
        <div class="rs-group__main">
          <span class="rs-group__icon">${icon('users')}</span>
          <div>
            <div class="rs-group__name">${esc(g.name)} <span class="mono text-subtle">${esc(g.code)}</span></div>
            <div class="rs-group__meta">${esc(app.state.fiscal_year)}年度 ・ ${esc(g.rank)} ・ 団体メール ${esc(g.email_masked)} で確認済み（${esc(g.auth_expires_at)} まで有効）</div>
          </div>
        </div>
        <button type="button" class="btn btn--ghost btn--sm" data-rs="logout">${icon('log-out')}団体確認を終了</button>
      </div>`;
  }

  function stateTone(state) {
    return {
      submitted: 'info', returned: 'warning', accepted: 'accent', draft: '',
      not_applicable: '', queued: 'info', running: 'info', applied: 'success', failed: 'danger', conflict: 'warning', unknown: 'warning',
    }[state] ?? '';
  }

  function badge(label, tone) {
    return `<span class="badge badge--dot${tone ? ` badge--${tone}` : ''}">${esc(label)}</span>`;
  }

  function statusPanelHtml(app) {
    const c = app.state.case;
    if (!c || !c.latest_revision_number) {
      return `<div class="alert alert--neutral rs-note">${icon('info')}<div class="alert__body">まだ提出していません。「既存の部員名簿から部員一覧を取得」を押すか、部員を追加して入力してください。</div></div>`;
    }
    const latest = app.state.latest;
    const returnReason = latest && latest.review_state === 'returned' ? (latest.reviews || []).slice(-1)[0] : null;
    return `
      <div class="rs-status">
        <div class="cluster">
          <span class="text-subtle text-sm">第${esc(c.latest_revision_number)}版</span>
          ${badge(c.review_label, stateTone(c.review_state))}
        </div>
        ${returnReason ? `
          <div class="alert alert--warning" role="status">
            ${icon('return')}
            <div class="alert__body">
              <strong>第${esc(latest.revision_number)}版の提出が差し戻されました（${esc(returnReason.at)}）</strong>
              <p class="pre-line allow-select">${esc(returnReason.reason)}</p>
              <p class="small-note">内容を修正して、もう一度提出してください。</p>
            </div>
          </div>` : ''}
        ${c.submit_blocked ? `<div class="alert alert--info">${icon('clock')}<div class="alert__body">前回の提出を処理中のため、しばらく新しい提出はできません。下書きの保存はできます。</div></div>` : ''}
        ${c.pending_acceptance ? `<p class="small-note text-warning">${icon('alert-triangle', 'ico--sm')}第${esc(c.latest_revision_number)}版は承認済みです。いま新しく提出すると、第${esc(c.latest_revision_number)}版に代わって新しい提出を確認します。</p>` : ''}
      </div>`;
  }

  function historyHtml(app) {
    const history = app.state.history || [];
    if (!history.length) return '';
    return `
      <details class="rs-history">
        <summary>${icon('history')}提出履歴（${history.length}件）</summary>
        <ol class="rs-history__list">
          ${history.map((h) => `
            <li>
              <div class="cluster">
                <strong>第${esc(h.revision_number)}版</strong>
                ${badge(h.review_label, stateTone(h.review_state))}
                <span class="text-subtle text-sm">${esc(h.submitted_at)} ・ ${esc(h.submitter_name)} ・ 在籍・入部 ${esc(h.active_count)}名 / 卒部・退部 ${esc(h.inactive_count)}名</span>
              </div>
              ${(h.reviews || []).map((r) => `<p class="rs-history__reason pre-line allow-select">${icon('return', 'ico--sm')}差し戻し理由（${esc(r.at)}）：${esc(r.reason)}</p>`).join('')}
            </li>`).join('')}
        </ol>
      </details>`;
  }

  /* ---------------- 提出済みの表示 ---------------- */
  function renderSummary(app, body) {
    const latest = app.state.latest;
    body.innerHTML = `
      <section class="rs-section">
        <div class="cluster cluster--between">
          <h3 class="rs-section__title">${icon('file-check')}第${esc(latest.revision_number)}版の提出内容</h3>
          <button type="button" class="btn btn--primary" data-rs="edit-latest">${icon('pen')}修正して再提出する</button>
        </div>
        ${countsHtml(latest.rows, app)}
        ${readonlyTableHtml(latest.rows)}
        ${latest.officers ? `<h3 class="rs-section__title">${icon('shield')}役員</h3>${officerSummaryHtml(latest.officers)}` : ''}
      </section>`;
    body.querySelector('[data-rs="edit-latest"]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      button.classList.add('is-loading');
      try {
        const result = await call(app, 'edit_from_latest', { draft_version: app.draftVersion });
        if (!result.ok) { handleApiFailure(app, result, '編集を始められませんでした'); return; }
        await load(app);
      } catch (error) {
        toast(describeApiError(error).message, { type: 'error' });
      } finally {
        button.classList.remove('is-loading');
      }
    });
  }

  function readonlyTableHtml(rows) {
    return `
      <div class="table-wrap rs-table-wrap">
        <table class="table table--compact rs-table rs-table--readonly">
          <thead><tr><th>No.</th><th>状態</th><th>氏名</th><th>学籍番号</th><th>役職</th><th>電話番号</th><th>団体メール</th><th>HP更新</th></tr></thead>
          <tbody>
            ${rows.map((r, i) => `
              <tr>
                <td data-label="No." class="num">${i + 1}</td>
                <td data-label="状態">${esc(r.membership_status)}</td>
                <td data-label="氏名">${esc(r.name)}</td>
                <td data-label="学籍番号" class="mono">${esc(r.student_id)}</td>
                <td data-label="役職">${esc(rowRoles(r).map(roleLabel).join('・') || roleLabel('-'))}</td>
                <td data-label="電話番号" class="mono">${esc(r.phone_number)}</td>
                <td data-label="団体メール">${r.uses_group_email ? '使用' : '—'}</td>
                <td data-label="HP更新">${r.is_website_editor ? '担当' : '—'}</td>
              </tr>`).join('')}
          </tbody>
        </table>
      </div>`;
  }


  /* ---------------- 役職のチェック（兼務は複数チェック） ---------------- */
  function officerEnabled(app) { return Boolean(app.state?.settings?.officer_sync); }

  /** チェックの並び（画面の表示順）。部員名簿に入る役職は選択肢の順（order）で最も上のもの */
  const ROLE_CHOICES = ['代表者', '副代表者', '会計長', '副会計長', '総務', 'マネージャー'];

  function roleLimits(app) { return app.options?.role_limits || {}; }
  function requiredRoles(app) { return officerEnabled(app) ? (app.options?.required_roles || []) : []; }
  function exclusivePairs(app) { return app.options?.exclusive_role_pairs || []; }

  function primaryRole(roles) {
    let best = '-';
    (roles || []).forEach((role) => {
      const order = roleDefsFrom().find((d) => d.value === role)?.order ?? 100;
      const bestOrder = roleDefsFrom().find((d) => d.value === best)?.order ?? 100;
      if (order < bestOrder) best = role;
    });
    return best;
  }

  function rowRoles(row) {
    if (Array.isArray(row.roles)) return row.roles;
    return row.role && row.role !== '-' ? [row.role] : [];
  }

  /** 在籍・入部の部員のうち、役職ごとにチェックしている行のキー */
  function roleHolders(app) {
    const active = activeStatuses(app);
    const holders = {};
    app.rows.forEach((row) => {
      if (!active.includes(row.membership_status)) return;
      rowRoles(row).forEach((role) => { (holders[role] = holders[role] || []).push(row.key); });
    });
    return holders;
  }

  /** この行でこの役職をチェックできない理由（できるなら空） */
  function roleBlockReason(app, row, role, holders) {
    if (rowRoles(row).includes(role)) return '';
    const pair = exclusivePairs(app).find((p) => p.includes(role));
    const partner = pair ? pair.find((r) => r !== role) : null;
    if (partner && rowRoles(row).includes(partner)) return `${roleLabel(pair[0])}と${roleLabel(pair[1])}は兼務できません`;
    const limit = roleLimits(app)[role];
    if (limit && activeStatuses(app).includes(row.membership_status) && (holders[role] || []).length >= limit) {
      return `${roleLabel(role)}は${limit}人までです`;
    }
    return '';
  }

  function rolesCellHtml(app, row, index, holders) {
    return `<div class="rs-roles" role="group" aria-label="${index + 1}行目の役職">${ROLE_CHOICES.map((role) => {
      const checked = rowRoles(row).includes(role);
      const reason = roleBlockReason(app, row, role, holders);
      return `<label class="check rs-role${reason ? ' is-disabled' : ''}"${reason ? ` title="${esc(reason)}"` : ''}><input type="checkbox" data-role="${esc(role)}"${checked ? ' checked' : ''}${reason ? ' disabled' : ''}><span>${esc(roleLabel(role))}</span></label>`;
    }).join('')}</div>`;
  }

  /** 役職ごとの人数（上限・必須）の表示 */
  function roleStatusHtml(app) {
    const holders = roleHolders(app);
    const limits = roleLimits(app);
    const required = requiredRoles(app);
    const items = ROLE_CHOICES.filter((role) => limits[role] || required.includes(role)).map((role) => {
      const count = (holders[role] || []).length;
      const limit = limits[role];
      const missing = required.includes(role) && count === 0;
      const over = limit && count > limit;
      return `<span class="rs-role-count${missing || over ? ' is-warn' : count ? ' is-ok' : ''}">${esc(roleLabel(role))} <strong>${count}</strong>${limit ? `/${limit}` : ''}${required.includes(role) ? '<small>必須</small>' : ''}</span>`;
    });
    return items.length ? `<div class="rs-role-status" aria-live="polite"><span class="text-subtle text-sm">役職（在籍・入部）</span>${items.join('')}</div>` : '';
  }

  /** チェックの可否と人数の表示を、行を描き直さずに更新する（入力中のフォーカスを保つ） */
  function refreshRoleState(app) {
    const holders = roleHolders(app);
    app.host.querySelectorAll('tr[data-key]').forEach((tr) => {
      const row = app.rows.find((r) => r.key === tr.dataset.key);
      if (!row) return;
      tr.querySelectorAll('input[data-role]').forEach((input) => {
        const reason = roleBlockReason(app, row, input.dataset.role, holders);
        input.disabled = Boolean(reason);
        const label = input.closest('.rs-role');
        label.classList.toggle('is-disabled', Boolean(reason));
        if (reason) label.title = reason; else label.removeAttribute('title');
      });
    });
    const node = app.host.querySelector('[data-rs="role-status"]');
    if (node) node.innerHTML = roleStatusHtml(app);
  }

  function officerSummaryHtml(items) {
    if (!items) return '';
    return `
      <div class="table-wrap rs-table-wrap">
        <table class="table table--compact rs-officer-table">
          <thead><tr><th>役員</th><th>部員</th><th>学籍番号</th><th>兼務</th></tr></thead>
          <tbody>${items.map((o) => `
            <tr><td>${esc(o.label)}${o.required ? ' <span class="req">必須</span>' : ''}</td><td>${o.student_id ? esc(o.name) : '<span class="text-subtle">なし</span>'}</td><td class="mono">${esc(o.student_id)}</td><td>${(o.concurrent || []).length ? esc(o.concurrent.join('・')) : '—'}</td></tr>`).join('')}
          </tbody>
        </table>
      </div>`;
  }

  /* ---------------- 編集 ---------------- */
  let cachedRoles = [];
  function roleDefsFrom() { return cachedRoles; }
  function roleLabel(value) {
    const def = roleDefsFrom().find((d) => d.value === value);
    return def ? def.label : (value || '');
  }
  function activeStatuses(app) { return app.options?.active_statuses || ['入部', '在籍']; }

  function phoneRequired(app, row) {
    const s = app.state.settings || {};
    if (!activeStatuses(app).includes(row.membership_status)) return false;
    if (s.phone_required_scope === 'none') return false;
    if (s.phone_required_scope === 'all') return true;
    if (!row.role || row.role === '-') return false;
    if (row.role === 'マネージャー') return Boolean(s.phone_required_manager);
    return true;
  }

  function counts(app, rows) {
    const active = activeStatuses(app);
    const c = { total: rows.length, active: 0, inactive: 0, unset: 0 };
    rows.forEach((r) => {
      if (active.includes(r.membership_status)) c.active += 1;
      else if (!r.membership_status) c.unset += 1;
      else c.inactive += 1;
    });
    return c;
  }

  function countsHtml(rows, app) {
    const c = counts(app, rows);
    return `
      <div class="rs-counts" aria-live="polite">
        <span class="rs-count rs-count--active"><small>在籍・入部</small><strong>${c.active}</strong>名</span>
        <span class="rs-count"><small>卒部・退部</small><strong>${c.inactive}</strong>名</span>
        ${c.unset ? `<span class="rs-count rs-count--warn"><small>状態未設定</small><strong>${c.unset}</strong>名</span>` : ''}
        <span class="rs-count rs-count--total"><small>合計</small><strong>${c.total}</strong>名</span>
      </div>`;
  }

  function renderEditor(app, body) {
    const base = app.state.draft?.base;
    const s = app.state.settings || {};
    const phoneRule = s.phone_required_scope === 'all' ? '在籍・入部の全員'
      : s.phone_required_scope === 'none' ? '必須なし'
        : `役職のある在籍・入部の部員${s.phone_required_manager ? '（マネージャーを含む）' : '（マネージャーを除く）'}`;
    body.innerHTML = `
      <section class="rs-section">
        <div class="rs-toolbar">
          <div class="cluster">
            <button type="button" class="btn" data-rs="load-kintone">${icon('download')}既存の部員名簿から部員一覧を取得</button>
            <button type="button" class="btn btn--ghost" data-rs="sort">${icon('list')}役職順に並べる</button>
          </div>
          <div data-rs="counts">${countsHtml(app.rows, app)}</div>
        </div>
        <p class="small-note">${base && base.loaded
          ? `${icon('cloud', 'ico--sm')}既存の部員名簿（${esc(base.fetched_at)} 取得・${esc(base.row_count)}名）をもとに編集しています。登録済みの部員は削除できません。卒部・退部した部員は「状態」を変更してください。`
          : `${icon('info', 'ico--sm')}既存の部員名簿は取得していません。登録済みの部員がいる場合は、先に「既存の部員名簿から部員一覧を取得」を押すと二重登録を防げます。`}
          電話番号の必須：${esc(phoneRule)}。</p>
        <p class="small-note">${icon('pen', 'ico--sm')}氏名は姓と名に分けて入力してください。役職は担当するものにチェックを入れます（兼務は複数チェック）。${officerEnabled(app)
          ? `役職にチェックを入れた在籍・入部の部員が役員として登録されます。部長・主将、副部長・副主将、会計長は必須です。役員の所属・大学のメールアドレスは学籍番号から登録するため、入力は不要です。${Number(app.options?.officer_min_active_members || 0) ? `入部・在籍の部員は${Number(app.options.officer_min_active_members)}人以上必要です。` : ''}`
          : ''}</p>
        <div data-rs="role-status">${roleStatusHtml(app)}</div>
        <div class="table-wrap rs-table-wrap">
          <table class="table table--compact rs-table" data-rs="table">
            <thead><tr>
              <th class="rs-col-no">No.</th><th>状態<span class="req">必須</span></th><th>姓<span class="req">必須</span></th><th>名<span class="req">必須</span></th><th>学籍番号<span class="req">必須</span></th>
              <th>役職</th><th>電話番号</th><th class="rs-col-check">団体メール<br>使用者</th><th class="rs-col-check">HP更新<br>担当者</th><th class="rs-col-op"><span class="sr-only">操作</span></th>
            </tr></thead>
            <tbody data-rs="tbody"></tbody>
          </table>
        </div>
        <div data-rs="empty" class="empty"${app.rows.length ? ' hidden' : ''}><span class="empty__icon">${icon('users')}</span><span>部員がまだいません。「部員を追加」または「既存の部員名簿から部員一覧を取得」から始めてください。</span></div>
        <div class="rs-add-row"><button type="button" class="btn" data-rs="add-row">${icon('plus')}部員を追加</button></div>
        <div class="fp-submit rs-submit">
          <div class="fp-submit__status"><span class="fp-saved" data-rs="save-status">${saveStatusText(app)}</span></div>
          <div class="fp-submit__actions">
            <button type="button" class="btn btn--ghost" data-rs="save">${icon('save')}<span>下書きを保存</span></button>
            <button type="button" class="btn btn--primary btn--lg" data-rs="preview">${icon('eye')}<span>提出内容を確認</span></button>
          </div>
        </div>
      </section>`;
    renderRows(app);
    bindEditor(app, body);
  }

  function saveStatusText(app) {
    if (app.saving) return `${icon('refresh', 'ico--sm')}保存しています…`;
    if (app.dirty) return `${icon('pen', 'ico--sm')}未保存の変更があります`;
    if (app.lastSavedAt) return `${icon('check', 'ico--sm')}下書きをサーバーに保存済み（${esc(String(app.lastSavedAt).slice(5, 16))}）`;
    return `${icon('save', 'ico--sm')}入力内容はサーバーに下書き保存されます`;
  }

  function updateSaveStatus(app) {
    const node = app.host.querySelector('[data-rs="save-status"]');
    if (node) node.innerHTML = saveStatusText(app);
  }

  function rowHtml(app, row, index, holders) {
    const statuses = app.options?.statuses || ['入部', '在籍', '卒部', '退部'];
    const errors = app.errorsByKey[row.key] || {};
    const fromKintone = Boolean(row.kintone_row_id);
    const required = phoneRequired(app, row);
    const invalid = (field) => (errors[field] ? ' aria-invalid="true"' : '');
    const errorText = Object.values(errors).join(' ');
    return `
      <tr data-key="${esc(row.key)}" class="${errorText ? 'is-invalid' : ''}">
        <td class="rs-col-no num" data-label="No.">${index + 1}${fromKintone ? `<span class="rs-origin" title="既存の部員名簿に登録済みの部員">${icon('cloud', 'ico--sm')}</span>` : ''}</td>
        <td data-label="状態"><select data-f="membership_status"${invalid('membership_status')} aria-label="${index + 1}行目の状態">
          <option value="">選択</option>${statuses.map((s) => `<option${s === row.membership_status ? ' selected' : ''}>${esc(s)}</option>`).join('')}
        </select></td>
        <td data-label="姓"><input type="text" data-f="family_name" value="${esc(row.family_name)}" maxlength="50"${invalid('family_name')} aria-label="${index + 1}行目の姓" autocomplete="off"></td>
        <td data-label="名"><input type="text" data-f="personal_name" value="${esc(row.personal_name)}" maxlength="50"${invalid('personal_name')} aria-label="${index + 1}行目の名" autocomplete="off"></td>
        <td data-label="学籍番号"><input type="text" data-f="student_id" value="${esc(row.student_id)}" maxlength="32" class="mono"${invalid('student_id')} aria-label="${index + 1}行目の学籍番号" inputmode="text" autocomplete="off" spellcheck="false"></td>
        <td data-label="役職" class="rs-col-roles${errors.roles ? ' is-invalid' : ''}">${rolesCellHtml(app, row, index, holders)}</td>
        <td data-label="電話番号"><input type="tel" data-f="phone_number" value="${esc(row.phone_number)}" maxlength="20" class="mono"${invalid('phone_number')} placeholder="${required ? '必須' : '任意'}" aria-label="${index + 1}行目の電話番号" autocomplete="off"></td>
        <td data-label="団体メール使用者" class="rs-col-check"><label class="check"><input type="checkbox" data-f="uses_group_email"${row.uses_group_email ? ' checked' : ''}><span class="rs-check-label">使用</span></label></td>
        <td data-label="HP更新担当者" class="rs-col-check"><label class="check"><input type="checkbox" data-f="is_website_editor"${row.is_website_editor ? ' checked' : ''}><span class="rs-check-label">担当</span></label></td>
        <td class="rs-col-op">${fromKintone ? '' : `<button type="button" class="btn btn--ghost btn--icon btn--sm" data-rs="remove" aria-label="${index + 1}行目を削除" title="この行を削除">${icon('trash')}</button>`}</td>
      </tr>
      ${errorText ? `<tr class="rs-row-error" data-error-for="${esc(row.key)}"><td colspan="10">${icon('alert-circle', 'ico--sm')}${esc(errorText)}</td></tr>` : ''}`;
  }

  function renderRows(app) {
    const tbody = app.host.querySelector('[data-rs="tbody"]');
    if (!tbody) return;
    const holders = roleHolders(app);
    tbody.innerHTML = app.rows.map((row, i) => rowHtml(app, row, i, holders)).join('');
    const empty = app.host.querySelector('[data-rs="empty"]');
    if (empty) empty.hidden = app.rows.length > 0;
    refreshCounts(app);
    refreshRoleState(app);
  }

  function refreshCounts(app) {
    const node = app.host.querySelector('[data-rs="counts"]');
    if (node) node.innerHTML = countsHtml(app.rows, app);
  }

  function markDirty(app) {
    app.dirty = true;
    updateSaveStatus(app);
    window.clearTimeout(app.saveTimer);
    app.saveTimer = window.setTimeout(() => saveDraft(app), AUTOSAVE_MS);
  }

  async function saveDraft(app, { quiet = true } = {}) {
    window.clearTimeout(app.saveTimer);
    if (app.saving) { app.saveTimer = window.setTimeout(() => saveDraft(app, { quiet }), 800); return true; }
    if (!app.dirty && quiet) return true;
    app.saving = true;
    updateSaveStatus(app);
    try {
      const result = await call(app, 'save_draft', { rows: app.rows, draft_version: app.draftVersion });
      if (!result.ok) { handleApiFailure(app, result, '下書きを保存できませんでした'); return false; }
      app.draftVersion = result.draft_version;
      app.lastSavedAt = result.saved_at || '';
      app.dirty = false;
      if (!quiet) toast('', { type: 'success', title: '下書きを保存しました', duration: 2200 });
      return true;
    } catch (error) {
      const info = describeApiError(error);
      toast(info.message, { type: 'error', title: '下書きを保存できませんでした', detail: info.detail });
      return false;
    } finally {
      app.saving = false;
      updateSaveStatus(app);
    }
  }

  function bindEditor(app, body) {
    const tbody = body.querySelector('[data-rs="tbody"]');
    const onField = (event) => {
      const target = event.target;
      const field = target?.dataset?.f;
      const tr = target?.closest('tr[data-key]');
      if (!field || !tr) return;
      const row = app.rows.find((r) => r.key === tr.dataset.key);
      if (!row) return;
      row[field] = target.type === 'checkbox' ? target.checked : target.value;
      if (target.getAttribute('aria-invalid') === 'true') target.removeAttribute('aria-invalid');
      if (field === 'membership_status') {
        const phone = tr.querySelector('[data-f="phone_number"]');
        if (phone) phone.placeholder = phoneRequired(app, row) ? '必須' : '任意';
        refreshCounts(app);
        refreshRoleState(app);
      }
      markDirty(app);
    };
    const onRole = (event) => {
      const target = event.target;
      const role = target?.dataset?.role;
      const tr = target?.closest('tr[data-key]');
      if (!role || !tr || event.type !== 'change') return;
      const row = app.rows.find((r) => r.key === tr.dataset.key);
      if (!row) return;
      const roles = rowRoles(row).filter((r) => r !== role);
      if (target.checked) roles.push(role);
      row.roles = ROLE_CHOICES.filter((r) => roles.includes(r));
      row.role = primaryRole(row.roles);
      target.closest('.rs-col-roles')?.classList.remove('is-invalid');
      const phone = tr.querySelector('[data-f="phone_number"]');
      if (phone) phone.placeholder = phoneRequired(app, row) ? '必須' : '任意';
      refreshRoleState(app);
      markDirty(app);
    };
    tbody.addEventListener('change', onRole);
    tbody.addEventListener('input', onField);
    tbody.addEventListener('change', onField);
    tbody.addEventListener('click', async (event) => {
      const button = event.target.closest('[data-rs="remove"]');
      if (!button) return;
      const tr = button.closest('tr[data-key]');
      const row = app.rows.find((r) => r.key === tr?.dataset.key);
      if (!row) return;
      const name = [row.family_name, row.personal_name].filter(Boolean).join(' ');
      if (name || row.student_id) {
        const ok = await UI.confirm({ title: 'この行を削除しますか？', message: `${name || '（氏名未入力）'} ${row.student_id || ''}`, okText: '削除する', tone: 'danger' });
        if (!ok) return;
      }
      app.rows = app.rows.filter((r) => r !== row);
      delete app.errorsByKey[row.key];
      renderRows(app);
      markDirty(app);
    });

    body.querySelector('[data-rs="add-row"]').addEventListener('click', () => {
      const max = Number(app.state.settings?.max_rows || 500);
      if (app.rows.length >= max) { toast(`名簿は${max}行までです。`, { type: 'warning' }); return; }
      const row = { key: newKey(), kintone_row_id: null, membership_status: '入部', family_name: '', personal_name: '', name: '', student_id: '', roles: [], role: '-', phone_number: '', uses_group_email: false, is_website_editor: false };
      app.rows.push(row);
      renderRows(app);
      markDirty(app);
      const input = app.host.querySelector(`tr[data-key="${CSS.escape(row.key)}"] [data-f="family_name"]`);
      input?.focus();
      input?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    });

    body.querySelector('[data-rs="sort"]').addEventListener('click', () => {
      const active = activeStatuses(app);
      const order = (role) => (roleDefsFrom().find((d) => d.value === role)?.order ?? 100);
      app.rows = app.rows.map((r, i) => [r, i]).sort((a, b) => {
        const aa = active.includes(a[0].membership_status) ? 0 : 1;
        const bb = active.includes(b[0].membership_status) ? 0 : 1;
        return aa - bb || order(primaryRole(rowRoles(a[0]))) - order(primaryRole(rowRoles(b[0]))) || a[1] - b[1];
      }).map((pair) => pair[0]);
      renderRows(app);
      markDirty(app);
      toast('', { type: 'info', title: '在籍・入部を先に、役職順に並べました', duration: 2600 });
    });

    body.querySelector('[data-rs="load-kintone"]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      if (app.rows.length) {
        const ok = await UI.confirm({
          title: '既存の部員名簿から部員一覧を取得しますか？',
          message: '現在の下書きの内容は、登録済みの部員名簿で置き換わります。',
          okText: '取得する',
          tone: 'warning',
        });
        if (!ok) return;
      }
      if (app.dirty && !(await saveDraft(app))) return;
      button.classList.add('is-loading');
      button.disabled = true;
      try {
        const result = await call(app, 'load_kintone', { draft_version: app.draftVersion });
        if (!result.ok) { handleApiFailure(app, result, '部員一覧を取得できませんでした'); return; }
        toast('', { type: 'success', title: `既存の部員名簿から${result.rows.length}名を取得しました`, duration: 3000 });
        await load(app);
        const unset = app.rows.filter((r) => !r.membership_status).length;
        if (unset) toast(`${unset}名の「状態」が未設定です。提出前に選択してください。`, { type: 'warning', title: '状態を選んでください', duration: 8000 });
      } catch (error) {
        toast(describeApiError(error).message, { type: 'error', title: '部員一覧を取得できませんでした' });
      } finally {
        if (document.contains(button)) { button.classList.remove('is-loading'); button.disabled = false; }
      }
    });

    body.querySelector('[data-rs="save"]').addEventListener('click', () => saveDraft(app, { quiet: false }));
    body.querySelector('[data-rs="preview"]').addEventListener('click', (event) => openPreview(app, event.currentTarget));
  }

  async function openPreview(app, button) {
    button.classList.add('is-loading');
    button.disabled = true;
    try {
      if (app.dirty && !(await saveDraft(app))) return;
      const result = await call(app, 'preview', { rows: app.rows });
      if (!result.ok) { handleApiFailure(app, result, '確認できませんでした'); return; }
      app.errorsByKey = {};
      (result.validation?.errors || []).forEach((e) => {
        if (!e.key) return;
        app.errorsByKey[e.key] = app.errorsByKey[e.key] || {};
        app.errorsByKey[e.key][e.field || 'row'] = e.message.replace(/^\d+行目：/, '');
      });
      app.preview = result;
      app.view = 'preview';
      render(app);
      app.host.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch (error) {
      toast(describeApiError(error).message, { type: 'error', title: '確認できませんでした' });
    } finally {
      if (document.contains(button)) { button.classList.remove('is-loading'); button.disabled = false; }
    }
  }

  /* ---------------- 提出前の確認 ---------------- */
  function kindLabel(kind) {
    return { added: '追加', changed: '変更', unchanged: '変更なし', ambiguous: '要確認' }[kind] || kind;
  }

  function renderPreview(app, body) {
    const p = app.preview;
    const errors = p.validation?.errors || [];
    const warnings = p.validation?.warnings || [];
    const sum = p.diff?.summary || {};
    const changed = (p.diff?.entries || []).filter((e) => e.kind !== 'unchanged');
    const blocked = Boolean(app.state.case?.submit_blocked);
    body.innerHTML = `
      <section class="rs-section stack">
        <h3 class="rs-section__title">${icon('eye')}提出内容の確認</h3>
        ${errors.length ? `
          <div class="alert alert--danger" role="alert">${icon('alert-circle')}
            <div class="alert__body"><strong>${errors.length}件の不足・誤りがあります。修正してから提出してください。</strong>
              <ul class="rs-msg-list">${errors.slice(0, 30).map((e) => `<li>${esc(e.message)}</li>`).join('')}${errors.length > 30 ? `<li>ほか${errors.length - 30}件</li>` : ''}</ul>
            </div>
          </div>` : `<div class="alert alert--success">${icon('check-circle')}<div class="alert__body">必須項目はすべて入力されています。</div></div>`}
        ${warnings.length ? `<div class="alert alert--warning">${icon('alert-triangle')}<div class="alert__body"><ul class="rs-msg-list">${warnings.map((w) => `<li>${esc(w.message)}</li>`).join('')}</ul></div></div>` : ''}
        ${countsHtml(p.rows, app)}
        <div class="rs-diff-summary">
          ${p.base && p.base.loaded ? `<span>既存の部員名簿（${esc(p.base.fetched_at)} 取得）との違い：</span>` : '<span>既存の部員名簿を取得していないため、すべて新規として表示しています：</span>'}
          <span class="chip">追加 ${sum.added || 0}</span><span class="chip">変更 ${sum.changed || 0}</span>
          <span class="chip">うち状態変更 ${sum.status_changed || 0}</span>${sum.student_id_corrected ? `<span class="chip">学籍番号の訂正 ${sum.student_id_corrected}</span>` : ''}
          ${sum.kept ? `<span class="chip">提出に含まれない登録済み部員 ${sum.kept}（削除されません）</span>` : ''}
        </div>
        ${changed.length ? `
          <div class="table-wrap rs-table-wrap">
            <table class="table table--compact rs-diff-table">
              <thead><tr><th>No.</th><th>区分</th><th>氏名</th><th>学籍番号</th><th>変更内容</th></tr></thead>
              <tbody>${changed.map((e) => `
                <tr><td class="num">${esc(e.no)}</td><td>${badge(kindLabel(e.kind), e.kind === 'added' ? 'success' : e.kind === 'ambiguous' ? 'warning' : 'info')}</td>
                <td>${esc(e.name)}</td><td class="mono">${esc(e.student_id)}</td>
                <td>${e.kind === 'added' ? `${esc(e.status)}・${esc(e.role_label)}` : e.changes.map((c) => `<div>${esc(c.label)}：<span class="text-subtle">${esc(c.from)}</span> → <strong>${esc(c.to)}</strong></div>`).join('')}</td></tr>`).join('')}
              </tbody>
            </table>
          </div>` : '<p class="small-note">既存の部員名簿から変更はありません。</p>'}
        ${p.diff?.kept?.length ? `<details><summary>提出に含まれない登録済みの部員（${p.diff.kept.length}名・名簿にはそのまま残ります）</summary><ul class="rs-msg-list">${p.diff.kept.map((k) => `<li>${esc(k.name)} <span class="mono">${esc(k.student_id)}</span> ${esc(k.status || '')}</li>`).join('')}</ul></details>` : ''}
        ${p.officers ? `<div class="stack stack--sm"><h3 class="rs-section__title">${icon('shield')}役員</h3>${officerSummaryHtml(p.officers)}<p class="small-note">役職にチェックを入れた在籍・入部の部員です。同じ役職が複数いるときは、名簿の上から順に1・2・3となります。</p></div>` : ''}
        <label class="field rs-submitter">
          <span class="field__label">提出者の氏名<span class="req">必須</span></span>
          <input type="text" name="submitter_name" maxlength="100" autocomplete="name" placeholder="例：福岡 太郎（部長）">
        </label>
        <div class="alert alert--neutral">${icon('info')}<div class="alert__body">提出した内容は、総合管理事務局が確認して承認します。内容に問題があれば、理由を添えて差し戻されます。</div></div>
        <div class="fp-submit rs-submit">
          <div class="fp-submit__status"></div>
          <div class="fp-submit__actions">
            <button type="button" class="btn btn--ghost" data-rs="back">${icon('arrow-left')}<span>戻って修正</span></button>
            <button type="button" class="btn btn--primary btn--lg" data-rs="submit"${errors.length || blocked ? ' disabled' : ''}>${icon('send')}<span>${esc(app.form.settings?.submit_button_label && app.form.settings.submit_button_label !== '送信する' ? app.form.settings.submit_button_label : 'この内容で提出する')}</span></button>
          </div>
        </div>
      </section>`;
    body.querySelector('[data-rs="back"]').addEventListener('click', () => { app.view = 'edit'; render(app); });
    body.querySelector('[data-rs="submit"]').addEventListener('click', (event) => submit(app, event.currentTarget));
  }

  async function submit(app, button) {
    const nameInput = app.host.querySelector('input[name="submitter_name"]');
    const submitterName = (nameInput?.value || '').trim();
    if (!submitterName) {
      nameInput?.setAttribute('aria-invalid', 'true');
      nameInput?.focus();
      toast('提出者の氏名を入力してください。', { type: 'error' });
      return;
    }
    const ok = await UI.confirm({ title: '部員名簿を提出しますか？', message: `在籍・入部 ${counts(app, app.preview.rows).active}名 / 合計 ${app.preview.rows.length}名で提出します。`, okText: '提出する' });
    if (!ok) return;
    button.classList.add('is-loading');
    button.disabled = true;
    try {
      const result = await call(app, 'submit', { rows: app.rows, draft_version: app.draftVersion, submitter_name: submitterName });
      if (!result.ok) {
        if (result.reason === 'validation') {
          app.view = 'edit';
          render(app);
        }
        if (result.reason === 'busy' && result.draft_version) app.draftVersion = result.draft_version;
        handleApiFailure(app, result, '提出できませんでした');
        return;
      }
      app.host.innerHTML = `
        <div class="fp-state fp-state--success" role="status" tabindex="-1" id="rs-success">
          <span class="fp-state__icon fp-state__icon--check"><svg viewBox="0 0 52 52" class="fp-check" aria-hidden="true"><circle cx="26" cy="26" r="24"/><path d="m15 27 7.5 7.5L37 19"/></svg></span>
          <h2>第${esc(result.revision_number)}版を提出しました</h2>
          <p class="allow-select">${esc(result.message)}</p>
          <p class="small-note">確認中・承認済み・差し戻しの状況は、この画面でいつでも確認できます。</p>
          <div class="cluster" style="justify-content:center"><button type="button" class="btn" data-rs="reload">${icon('history')}提出状況を見る</button></div>
        </div>`;
      app.host.querySelector('#rs-success')?.focus({ preventScroll: true });
      app.host.querySelector('[data-rs="reload"]').addEventListener('click', () => load(app));
    } catch (error) {
      const info = describeApiError(error);
      toast(info.message, { type: 'error', title: '提出できませんでした', detail: info.detail, duration: 8000 });
    } finally {
      if (document.contains(button)) { button.classList.remove('is-loading'); button.disabled = false; }
    }
  }

  async function logout(app) {
    if (app.dirty) await saveDraft(app);
    try { await call(app, 'logout'); } catch (error) { /* noop */ }
    app.pendingCode = null;
    load(app);
  }

  window.addEventListener('beforeunload', (event) => {
    const dirty = document.querySelector('[data-roster]') && window.FitscRoster?._dirty?.();
    if (dirty) { event.preventDefault(); event.returnValue = ''; }
  });

  let current = null;
  window.FitscRoster = {
    mount(host, form) {
      current = mount(host, form);
      return current;
    },
    _dirty() { return Boolean(current && current.dirty); },
  };
})();
