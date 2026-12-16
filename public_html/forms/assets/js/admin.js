const STATUS_DEFINITIONS = {
  all: { label: 'すべて', className: 'status-all' },
  new: { label: '未確認', className: 'status-new' },
  reviewing: { label: '確認中', className: 'status-reviewing' },
  on_hold: { label: '保留', className: 'status-on-hold' },
  resolved: { label: '対応済', className: 'status-resolved' },
  rejected: { label: '差戻し', className: 'status-rejected' },
};

// 「最近使ったフォーム」は廃止。以前に保存した一覧はブラウザから消しておく
const RETIRED_RECENT_FORMS_STORAGE_KEY = 'forms.admin.recentFormIds.v2';
const EXPANDED_FOLDERS_STORAGE_KEY = 'forms.admin.expandedFolderIds.v2';
const WORKSPACE_TAB_STORAGE_KEY = 'forms.admin.activeWorkspaceTab.v2';
const WORKSPACE_TABS = new Set(['overview', 'settings', 'fields', 'responses']);

const adminState = {
  forms: [],
  folders: [],
  activeFormId: 0,
  activeWorkspaceTab: readSessionValue(WORKSPACE_TAB_STORAGE_KEY, 'overview'),
  formSearch: '',
  formSearchOrganizationQuery: '',
  formSearchOrganizationFormIds: new Set(),
  formSearchOrganizationPending: false,
  formSearchOrganizationError: '',
  expandedFolderIds: new Set(readNumberList(EXPANDED_FOLDERS_STORAGE_KEY)),
  folderExpansionInitialized: false,
  entriesResult: null,
  activeEntryId: 0,
  activeEntryHistory: null,
};

let formOrganizationSearchController = null;

const formContextMenuState = {
  formId: 0,
  anchor: null,
  view: 'main',
  clientX: 0,
  clientY: 0,
  busy: false,
  error: '',
  renameValue: '',
  openedByKeyboard: false,
};

function readSessionValue(key, fallback) {
  try {
    return window.sessionStorage.getItem(key) || fallback;
  } catch (error) {
    return fallback;
  }
}

function readNumberList(key) {
  try {
    const parsed = JSON.parse(window.localStorage.getItem(key) || '[]');
    if (!Array.isArray(parsed)) return [];
    return parsed.map(Number).filter((value) => Number.isInteger(value) && value > 0);
  } catch (error) {
    return [];
  }
}

function writeNumberList(key, values) {
  try {
    window.localStorage.setItem(key, JSON.stringify(Array.from(values)));
  } catch (error) {
    // プライベートブラウズ等で保存できない場合も、現在の画面内では継続する。
  }
}

function createFormOrganizationSearchController() {
  const searchApi = window.FormsAdminFormSearch;
  if (!searchApi?.createOrganizationSearchController) {
    return null;
  }

  return searchApi.createOrganizationSearchController({
    debounceMs: 250,
    search: async (query) => {
      const params = new URLSearchParams({
        search_scope: 'submission_organization',
        query,
      });
      const result = await apiGet(`api/admin_forms.php?${params.toString()}`);
      if (!result.ok) {
        throw new Error(result.message || '提出団体からフォームを検索できませんでした。');
      }
      return result.matching_form_ids || [];
    },
    onStateChange: (state) => {
      adminState.formSearchOrganizationQuery = state.query;
      adminState.formSearchOrganizationFormIds = state.matchingFormIds;
      adminState.formSearchOrganizationPending = state.pending;
      adminState.formSearchOrganizationError = state.error;
      renderFormList();
    },
  });
}

function getFolder(folderId) {
  return adminState.folders.find((folder) => folder.id === Number(folderId)) || null;
}

function getFolderPath(folderId) {
  const names = [];
  const visited = new Set();
  let current = getFolder(folderId);
  while (current && !visited.has(current.id)) {
    visited.add(current.id);
    names.unshift(current.name);
    current = current.parent_id ? getFolder(current.parent_id) : null;
  }
  return names.join(' / ') || '未分類';
}

function getFolderDescendantIds(folderId) {
  const result = new Set([Number(folderId)]);
  let changed = true;
  while (changed) {
    changed = false;
    adminState.folders.forEach((folder) => {
      if (folder.parent_id && result.has(folder.parent_id) && !result.has(folder.id)) {
        result.add(folder.id);
        changed = true;
      }
    });
  }
  return result;
}

function buildFolderOptions(selectedId = null, rootLabel = '未分類', excludedIds = new Set()) {
  const childrenByParent = new Map();
  adminState.folders.forEach((folder) => {
    const parentKey = folder.parent_id || 0;
    if (!childrenByParent.has(parentKey)) childrenByParent.set(parentKey, []);
    childrenByParent.get(parentKey).push(folder);
  });
  childrenByParent.forEach((folders) => folders.sort((a, b) => (
    Number(a.sort_order || 0) - Number(b.sort_order || 0)
    || String(a.name).localeCompare(String(b.name), 'ja')
    || a.id - b.id
  )));

  const options = [`<option value="">${escapeHtml(rootLabel)}</option>`];
  const visited = new Set();
  const appendChildren = (parentId, depth) => {
    (childrenByParent.get(parentId) || []).forEach((folder) => {
      if (visited.has(folder.id) || excludedIds.has(folder.id)) return;
      visited.add(folder.id);
      const prefix = depth ? `${'　'.repeat(depth)}└ ` : '';
      const selected = Number(selectedId) === folder.id ? ' selected' : '';
      options.push(`<option value="${folder.id}"${selected}>${escapeHtml(prefix + folder.name)}</option>`);
      appendChildren(folder.id, depth + 1);
    });
  };
  appendChildren(0, 0);

  // 壊れた親参照が存在しても管理画面から救済できるよう、孤立フォルダーも末尾へ出す。
  adminState.folders.forEach((folder) => {
    if (visited.has(folder.id) || excludedIds.has(folder.id)) return;
    const selected = Number(selectedId) === folder.id ? ' selected' : '';
    options.push(`<option value="${folder.id}"${selected}>${escapeHtml(folder.name)}</option>`);
  });
  return options.join('');
}

function refreshFolderSelects() {
  const currentFormFolderId = getActiveForm()?.folder_id || null;
  const formSelect = document.getElementById('form-folder-select');
  if (formSelect) formSelect.innerHTML = buildFolderOptions(currentFormFolderId);
  const newFormSelect = document.getElementById('new-form-folder-select');
  if (newFormSelect) newFormSelect.innerHTML = buildFolderOptions(newFormSelect.value || null);
}

function persistExpandedFolders() {
  writeNumberList(EXPANDED_FOLDERS_STORAGE_KEY, adminState.expandedFolderIds);
}

function expandFolderPath(folderId) {
  const visited = new Set();
  let currentId = Number(folderId || 0);
  adminState.expandedFolderIds.add(currentId);
  while (currentId > 0 && !visited.has(currentId)) {
    visited.add(currentId);
    const folder = getFolder(currentId);
    if (!folder?.parent_id) break;
    currentId = folder.parent_id;
    adminState.expandedFolderIds.add(currentId);
  }
  persistExpandedFolders();
}

function getStatusMeta(status) {
  return STATUS_DEFINITIONS[status] || STATUS_DEFINITIONS.new;
}

const icon = (name, cls) => (window.UI ? UI.icon(name, cls) : '');

function switchWorkspaceTab(tab) {
  let nextTab = WORKSPACE_TABS.has(tab) ? tab : 'overview';
  // 部員名簿フォームには追加項目がない
  if (nextTab === 'fields' && formTypeOf(getActiveForm()) === 'roster') nextTab = 'settings';
  const changed = adminState.activeWorkspaceTab !== nextTab;
  adminState.activeWorkspaceTab = nextTab;
  if (changed && window.scrollY > 120) window.scrollTo({ top: 0, behavior: 'smooth' });
  try {
    window.sessionStorage.setItem(WORKSPACE_TAB_STORAGE_KEY, nextTab);
  } catch (error) {
    // 状態保存が使えなくてもタブ切替自体は継続する。
  }
  document.querySelectorAll('[data-workspace-tab]').forEach((button) => {
    const isActive = button.dataset.workspaceTab === nextTab;
    button.classList.toggle('active', isActive);
    button.setAttribute('aria-selected', isActive ? 'true' : 'false');
  });
  document.querySelectorAll('[data-workspace-panel]').forEach((panel) => {
    panel.classList.toggle('hidden', panel.dataset.workspacePanel !== nextTab);
  });
}

function setWorkspaceButtonsDisabled(isDisabled) {
  document.querySelectorAll('[data-workspace-tab]').forEach((button) => {
    button.disabled = isDisabled;
  });
  document.querySelectorAll('[data-switch-workspace]').forEach((button) => {
    button.disabled = isDisabled;
  });
}

function createStatusBadge(status, label = null) {
  const meta = getStatusMeta(status);
  return `<span class="status-badge ${escapeHtml(meta.className)}">${escapeHtml(label || meta.label)}</span>`;
}

function availabilityBadge(availability = {}, isActive = true) {
  if (!isActive) {
    return '<span class="badge">非公開</span>';
  }
  const status = availability.status || 'always_open';
  const labelMap = {
    always_open: '常時公開',
    open: '公開期間内',
    scheduled: '受付前',
    closed: '受付終了',
    inactive: '非公開',
  };
  const toneMap = { always_open: 'success', open: 'success', scheduled: 'info', closed: 'warning', inactive: '' };
  const tone = toneMap[status] ?? '';
  return `<span class="badge${tone ? ` badge--${tone}` : ''} badge--dot">${escapeHtml(availability.label || labelMap[status] || '公開状態')}</span>`;
}

function formatAvailabilityWindow(availability = {}, settings = {}) {
  const startDate = availability.start_date || settings.public_start_date || '';
  const startTime = availability.start_time || settings.public_start_time || '';
  const endDate = availability.end_date || settings.public_end_date || '';
  const endTime = availability.end_time || settings.public_end_time || '';

  const startLabel = startDate ? `${startDate}${startTime ? ` ${startTime}` : ''}` : '';
  const endLabel = endDate ? `${endDate}${endTime ? ` ${endTime}` : ''}` : '';

  if (!startLabel && !endLabel) {
    return '常時公開';
  }
  if (startLabel && endLabel) {
    return `${startLabel} 〜 ${endLabel}`;
  }
  return startLabel ? `${startLabel} 以降` : `${endLabel} まで`;
}

function syncDeleteButtonState(form = null) {
  const button = document.getElementById('delete-form-button');
  if (!button) return;
  button.disabled = !form || !form.id;
  button.title = form?.id ? '' : '保存済みのフォームのみ削除できます';
}

function formatFileSize(bytes = 0) {
  const size = Number(bytes || 0);
  if (!Number.isFinite(size) || size <= 0) return '';
  if (size >= 1024 * 1024) return `${(size / 1024 / 1024).toFixed(1)} MB`;
  if (size >= 1024) return `${Math.ceil(size / 1024)} KB`;
  return `${size} B`;
}

// 配布ファイル（複数対応。旧形式の単一ファイル設定も一覧に含める）
function distributionFiles(settings = {}) {
  const files = [];
  if (Array.isArray(settings.distribution_files)) {
    settings.distribution_files.forEach((file) => {
      if (!file || !file.relative_path) return;
      files.push({
        id: String(file.id || ''),
        original_name: String(file.original_name || file.stored_name || '配布ファイル'),
        size_bytes: Number(file.size_bytes || 0),
        uploaded_at: String(file.uploaded_at || ''),
      });
    });
  }
  if (!files.length && settings.distribution_file_relative_path) {
    files.push({
      id: String(settings.distribution_file_id || ''),
      original_name: String(settings.distribution_file_original_name || '配布ファイル'),
      size_bytes: Number(settings.distribution_file_size_bytes || 0),
      uploaded_at: String(settings.distribution_file_uploaded_at || ''),
    });
  }
  return files;
}

function renderDistributionFileStatus(form = null) {
  const root = document.getElementById('distribution-file-status');
  if (!root) return;
  const files = distributionFiles(form?.settings || {});
  if (!form || !form.id) {
    root.innerHTML = '<p class="small-note">フォームを保存すると配布ファイルを登録できます。</p>';
    return;
  }
  if (!files.length) {
    root.innerHTML = `<p class="small-note">${icon('file', 'ico--sm')} 配布ファイルは未登録です。</p>`;
    return;
  }
  root.innerHTML = files.map((file, index) => {
    const params = new URLSearchParams({ form_id: String(form.id) });
    if (file.id) params.set('file_id', file.id);
    params.set('csrf_token', csrfToken);
    const meta = [formatFileSize(file.size_bytes), file.uploaded_at].filter(Boolean).join(' / ');
    return `
      <div class="distribution-admin-file-item">
        <span class="list-item__icon">${icon('file-text')}</span>
        <div class="file-ready-main">
          <strong>${escapeHtml(file.original_name || `配布ファイル${index + 1}`)}</strong>
          ${meta ? `<span class="small-note">${escapeHtml(meta)}</span>` : ''}
        </div>
        <a class="btn btn--ghost btn--icon btn--sm" href="api/admin_download_form_asset.php?${params.toString()}" target="_blank" rel="noopener" aria-label="ダウンロードして確認" title="ダウンロードして確認">${icon('download')}</a>
        <button type="button" class="btn btn--danger-ghost btn--icon btn--sm" data-delete-distribution-file="${escapeHtml(file.id)}" aria-label="削除" title="削除">${icon('trash')}</button>
      </div>
    `;
  }).join('');
}

// 保存の結果（form / forms / folders）を取り込み、選んでいるフォームの表示を描き直す。
// 開いているダイアログの入力欄には触れない（配布ファイルの一覧だけは描き直す）
function mergeUpdatedForm(result = {}) {
  if (Array.isArray(result.forms)) {
    adminState.forms = result.forms;
  } else if (result.form?.id) {
    const index = adminState.forms.findIndex((form) => form.id === result.form.id);
    if (index >= 0) adminState.forms[index] = result.form;
  }
  if (Array.isArray(result.folders)) {
    adminState.folders = result.folders;
  }
  if (result.form?.id) {
    adminState.activeFormId = result.form.id;
  }
  const activeForm = result.form || getActiveForm();
  renderOverallStats();
  renderFormList();
  renderWorkspaceHeader(activeForm);
  renderSelectedFormSidebar(activeForm);
  renderOverview(activeForm);
  renderSettingsTiles(activeForm);
  renderDistributionFileStatus(activeForm);
}

function fieldRowDataToHtml(field = {}) {
  const template = document.getElementById('field-row-template');
  const fragment = template.content.cloneNode(true);
  const root = fragment.querySelector('[data-field-row]');
  root.querySelector('[data-field="field_label"]').value = field.field_label || '';
  root.querySelector('[data-field="field_key"]').value = field.field_key || '';
  root.querySelector('[data-field="field_type"]').value = field.field_type || 'text';
  root.querySelector('[data-field="placeholder"]').value = field.placeholder || '';
  root.querySelector('[data-field="help_text"]').value = field.help_text || '';
  root.querySelector('[data-field="options_text"]').value = (field.options || []).join('\n');
  root.querySelector('[data-field="default_value"]').value = field.default_value || '';
  root.querySelector('[data-field="is_required"]').checked = Boolean(field.is_required);
  root.querySelector('[data-field="is_enabled"]').checked = field.is_enabled !== false;
  syncFieldCard(root);
  return fragment;
}

const FIELD_TYPE_LABELS = {
  text: '1行テキスト',
  textarea: '複数行テキスト',
  date: '日付',
  number: '数値',
  select: '選択',
  checkbox: 'チェック',
};

// 追加項目カードの見出し・種類バッジ・選択肢欄の表示を入力内容に合わせる
function syncFieldCard(card) {
  if (!card) return;
  const label = card.querySelector('[data-field="field_label"]')?.value.trim();
  const type = card.querySelector('[data-field="field_type"]')?.value || 'text';
  const enabled = card.querySelector('[data-field="is_enabled"]')?.checked !== false;
  const title = card.querySelector('[data-field-title]');
  const badge = card.querySelector('[data-field-type-badge]');
  const optionsWrap = card.querySelector('[data-field-options-wrap]');
  if (title) title.textContent = label || '新しい項目';
  if (badge) badge.textContent = FIELD_TYPE_LABELS[type] || type;
  if (optionsWrap) optionsWrap.hidden = type !== 'select';
  card.classList.toggle('is-disabled', !enabled);
}

function collectFields() {
  return Array.from(document.querySelectorAll('[data-field-row]')).map((row) => ({
    field_label: row.querySelector('[data-field="field_label"]').value,
    field_key: row.querySelector('[data-field="field_key"]').value,
    field_type: row.querySelector('[data-field="field_type"]').value,
    placeholder: row.querySelector('[data-field="placeholder"]').value,
    help_text: row.querySelector('[data-field="help_text"]').value,
    options_text: row.querySelector('[data-field="options_text"]').value,
    default_value: row.querySelector('[data-field="default_value"]').value,
    is_required: row.querySelector('[data-field="is_required"]').checked,
    is_enabled: row.querySelector('[data-field="is_enabled"]').checked,
  }));
}

function getActiveForm() {
  return adminState.forms.find((form) => form.id === adminState.activeFormId) || null;
}

function renderOverallStats() {
  const total = adminState.forms.length;
  const active = adminState.forms.filter((form) => Boolean(form.is_active)).length;
  const inactive = total - active;
  const setCount = (id, value) => {
    const el = document.getElementById(id);
    if (el) el.textContent = String(value);
  };
  setCount('overall-form-count', total);
  setCount('overall-active-form-count', active);
  setCount('overall-inactive-form-count', inactive);
}

function formHoverDetailsHtml(form) {
  const availability = form.availability || {};
  const settings = form.settings || {};
  const statusLabel = form.is_active ? (availability.label || '公開中') : '非公開';
  const rows = [
    ['状態', statusLabel],
    ['保存先', getFolderPath(form.folder_id)],
    ['公開期間', formatAvailabilityWindow(availability, settings)],
    ['slug', form.slug || '未設定'],
    ['追加項目', `${Array.isArray(form.fields) ? form.fields.length : 0}件`],
  ];

  return `
    <strong class="form-hover-tooltip-title">${escapeHtml(form.name)}</strong>
    <span class="form-hover-tooltip-rows">
      ${rows.map(([label, value]) => `
        <span class="form-hover-tooltip-row">
          <span class="form-hover-tooltip-label">${escapeHtml(label)}</span>
          <span class="form-hover-tooltip-value">${escapeHtml(value)}</span>
        </span>
      `).join('')}
    </span>
    ${form.description
      ? `<span class="form-hover-tooltip-description">${escapeHtml(form.description)}</span>`
      : '<span class="form-hover-tooltip-description muted-description">説明は未設定です。</span>'}
    <span class="form-hover-tooltip-context-hint">右クリックで公開設定・移動・名前変更</span>
  `;
}

function ensureFormHoverTooltip() {
  let tooltip = document.getElementById('form-hover-tooltip');
  if (tooltip) return tooltip;
  tooltip = document.createElement('div');
  tooltip.id = 'form-hover-tooltip';
  tooltip.className = 'form-hover-tooltip';
  tooltip.setAttribute('role', 'tooltip');
  tooltip.hidden = true;
  document.body.appendChild(tooltip);
  return tooltip;
}

function positionFormHoverTooltip(button, tooltip) {
  const buttonRect = button.getBoundingClientRect();
  const tooltipRect = tooltip.getBoundingClientRect();
  const viewportWidth = document.documentElement.clientWidth;
  const viewportHeight = document.documentElement.clientHeight;
  const gap = 12;
  const edge = 12;
  let placement = 'right';
  let left = buttonRect.right + gap;
  let top = buttonRect.top + ((buttonRect.height - tooltipRect.height) / 2);

  if (viewportWidth < 720) {
    placement = 'below';
    left = Math.min(Math.max(edge, buttonRect.left), Math.max(edge, viewportWidth - tooltipRect.width - edge));
    top = buttonRect.bottom + 8;
    if (top + tooltipRect.height > viewportHeight - edge) {
      placement = 'above';
      top = buttonRect.top - tooltipRect.height - 8;
    }
  } else if (left + tooltipRect.width > viewportWidth - edge) {
    placement = 'left';
    left = buttonRect.left - tooltipRect.width - gap;
  }

  left = Math.min(Math.max(edge, left), Math.max(edge, viewportWidth - tooltipRect.width - edge));
  top = Math.min(Math.max(edge, top), Math.max(edge, viewportHeight - tooltipRect.height - edge));
  tooltip.dataset.placement = placement;
  tooltip.style.left = `${Math.round(left)}px`;
  tooltip.style.top = `${Math.round(top)}px`;
}

function showFormHoverTooltip(button) {
  const form = adminState.forms.find((item) => item.id === Number(button.dataset.formTooltip));
  if (!form) return;
  const tooltip = ensureFormHoverTooltip();
  tooltip.innerHTML = formHoverDetailsHtml(form);
  tooltip.hidden = false;
  tooltip.classList.add('is-visible');
  positionFormHoverTooltip(button, tooltip);
  button.setAttribute('aria-describedby', tooltip.id);
}

function hideFormHoverTooltip() {
  const tooltip = document.getElementById('form-hover-tooltip');
  if (!tooltip) return;
  tooltip.classList.remove('is-visible');
  tooltip.hidden = true;
}

function bindFormHoverTooltips() {
  ['form-list'].forEach((rootId) => {
    const root = document.getElementById(rootId);
    if (!root) return;

    root.addEventListener('pointerover', (event) => {
      const button = event.target.closest('[data-form-tooltip]');
      if (!button || !root.contains(button) || button.contains(event.relatedTarget)) return;
      showFormHoverTooltip(button);
    });
    root.addEventListener('pointerout', (event) => {
      const button = event.target.closest('[data-form-tooltip]');
      if (!button || button.contains(event.relatedTarget)) return;
      hideFormHoverTooltip();
    });
    root.addEventListener('focusin', (event) => {
      const button = event.target.closest('[data-form-tooltip]');
      if (button && root.contains(button)) showFormHoverTooltip(button);
    });
    root.addEventListener('focusout', (event) => {
      const button = event.target.closest('[data-form-tooltip]');
      if (!button || button.contains(event.relatedTarget)) return;
      hideFormHoverTooltip();
    });
  });

  window.addEventListener('resize', hideFormHoverTooltip);
  window.addEventListener('scroll', hideFormHoverTooltip, true);
}

function getContextMenuForm() {
  return adminState.forms.find((form) => form.id === formContextMenuState.formId) || null;
}

function ensureFormContextMenu() {
  let menu = document.getElementById('form-context-menu');
  if (menu) return menu;

  menu = document.createElement('div');
  menu.id = 'form-context-menu';
  menu.className = 'form-context-menu';
  menu.setAttribute('role', 'menu');
  menu.setAttribute('aria-label', 'フォームの簡易コマンド');
  menu.setAttribute('aria-hidden', 'true');
  menu.tabIndex = -1;
  menu.hidden = true;
  document.body.appendChild(menu);

  menu.addEventListener('click', async (event) => {
    const button = event.target.closest('button');
    if (!button || button.disabled || formContextMenuState.busy) return;

    const nextView = button.dataset.contextView;
    if (nextView) {
      formContextMenuState.view = nextView;
      formContextMenuState.error = '';
      const form = getContextMenuForm();
      if (nextView === 'rename') formContextMenuState.renameValue = form?.name || '';
      renderFormContextMenu({ focus: true });
      return;
    }

    if (button.hasAttribute('data-context-visibility')) {
      const form = getContextMenuForm();
      if (!form) return;
      const isActive = button.dataset.contextVisibility === 'public';
      if (Boolean(form.is_active) === isActive) return;
      await quickUpdateFormFromContextMenu(
        { is_active: isActive },
        `「${form.name}」を${isActive ? '公開' : '非公開に'}しました。`
      );
      return;
    }

    if (button.hasAttribute('data-context-folder-id')) {
      const form = getContextMenuForm();
      if (!form) return;
      const rawFolderId = button.dataset.contextFolderId;
      const folderId = rawFolderId === 'root' ? null : Number(rawFolderId);
      if ((form.folder_id || null) === folderId) return;
      const destination = folderId ? getFolderPath(folderId) : '未分類';
      await quickUpdateFormFromContextMenu(
        { folder_id: folderId },
        `「${form.name}」を「${destination}」へ移動しました。`
      );
    }
  });

  menu.addEventListener('submit', async (event) => {
    const formElement = event.target.closest('[data-context-rename-form]');
    if (!formElement || formContextMenuState.busy) return;
    event.preventDefault();
    const targetForm = getContextMenuForm();
    if (!targetForm) return;
    const input = formElement.elements.form_name;
    const nextName = String(input?.value || '').trim();
    formContextMenuState.renameValue = nextName;
    if (!nextName) {
      formContextMenuState.error = 'フォーム名を入力してください。';
      renderFormContextMenu({ focus: true });
      return;
    }
    if (nextName === targetForm.name) {
      formContextMenuState.view = 'main';
      renderFormContextMenu({ focus: true });
      return;
    }
    await quickUpdateFormFromContextMenu(
      { name: nextName },
      `フォーム名を「${nextName}」へ変更しました。`
    );
  });

  menu.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.preventDefault();
      if (formContextMenuState.view !== 'main' && !formContextMenuState.busy) {
        formContextMenuState.view = 'main';
        formContextMenuState.error = '';
        renderFormContextMenu({ focus: true });
      } else {
        closeFormContextMenu({ restoreFocus: true });
      }
      return;
    }

    if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
    if (event.target.matches('input, textarea, select')) return;
    const focusable = Array.from(menu.querySelectorAll('button:not([disabled]), input:not([disabled])'))
      .filter((item) => item.offsetParent !== null);
    if (!focusable.length) return;
    event.preventDefault();
    const currentIndex = focusable.indexOf(document.activeElement);
    let nextIndex = 0;
    if (event.key === 'End') nextIndex = focusable.length - 1;
    if (event.key === 'ArrowDown') nextIndex = currentIndex < 0 ? 0 : (currentIndex + 1) % focusable.length;
    if (event.key === 'ArrowUp') nextIndex = currentIndex < 0 ? focusable.length - 1 : (currentIndex - 1 + focusable.length) % focusable.length;
    focusable[nextIndex].focus();
  });

  return menu;
}

function contextMenuFolderItems() {
  const byParent = new Map();
  adminState.folders.forEach((folder) => {
    const parentId = folder.parent_id || 0;
    if (!byParent.has(parentId)) byParent.set(parentId, []);
    byParent.get(parentId).push(folder);
  });
  byParent.forEach((folders) => folders.sort((a, b) => (
    Number(a.sort_order || 0) - Number(b.sort_order || 0)
    || String(a.name).localeCompare(String(b.name), 'ja')
    || a.id - b.id
  )));

  const result = [{ id: null, name: '未分類', path: '未分類', depth: 0 }];
  const visited = new Set();
  const appendChildren = (parentId, depth) => {
    (byParent.get(parentId) || []).forEach((folder) => {
      if (visited.has(folder.id)) return;
      visited.add(folder.id);
      result.push({ id: folder.id, name: folder.name, path: getFolderPath(folder.id), depth });
      appendChildren(folder.id, depth + 1);
    });
  };
  appendChildren(0, 0);

  // 親参照が壊れたフォルダーも移動先から除外せず、末尾へ表示する。
  adminState.folders.forEach((folder) => {
    if (visited.has(folder.id)) return;
    result.push({ id: folder.id, name: folder.name, path: getFolderPath(folder.id), depth: 0 });
  });
  return result;
}

function formContextMenuErrorHtml() {
  return formContextMenuState.error
    ? `<div class="form-context-menu-error" role="alert">${escapeHtml(formContextMenuState.error)}</div>`
    : '';
}

function formContextMenuMainHtml(form) {
  const busy = formContextMenuState.busy ? ' disabled' : '';
  const active = Boolean(form.is_active);
  return `
    <div class="form-context-menu-header">
      <span class="form-context-menu-kicker">簡易コマンド</span>
      <strong>${escapeHtml(form.name)}</strong>
    </div>
    ${formContextMenuErrorHtml()}
    <div class="form-context-menu-label">公開状態</div>
    <button type="button" class="form-context-menu-item ${active ? 'is-current' : ''}"
      role="menuitemradio" aria-checked="${active ? 'true' : 'false'}" data-context-visibility="public"${busy}>
      <span class="form-context-menu-status status-public" aria-hidden="true"></span>
      <span>公開</span><span class="form-context-menu-check" aria-hidden="true">${active ? '✓' : ''}</span>
    </button>
    <button type="button" class="form-context-menu-item ${!active ? 'is-current' : ''}"
      role="menuitemradio" aria-checked="${!active ? 'true' : 'false'}" data-context-visibility="private"${busy}>
      <span class="form-context-menu-status status-private" aria-hidden="true"></span>
      <span>非公開</span><span class="form-context-menu-check" aria-hidden="true">${!active ? '✓' : ''}</span>
    </button>
    <div class="form-context-menu-separator" role="separator"></div>
    <button type="button" class="form-context-menu-item form-context-menu-item-detail" role="menuitem" data-context-view="folders"${busy}>
      <span class="form-context-menu-icon" aria-hidden="true">${icon('folder', 'ico--sm')}</span>
      <span><strong>フォルダーへ移動</strong><small>${escapeHtml(getFolderPath(form.folder_id))}</small></span>
      <span class="form-context-menu-chevron" aria-hidden="true">${icon('chevron-right', 'ico--sm')}</span>
    </button>
    <button type="button" class="form-context-menu-item" role="menuitem" data-context-view="rename"${busy}>
      <span class="form-context-menu-icon" aria-hidden="true">${icon('pen', 'ico--sm')}</span>
      <span>名前を変更</span><span></span>
    </button>
    ${formContextMenuState.busy ? '<div class="form-context-menu-progress" role="status">保存しています…</div>' : ''}
  `;
}

function formContextMenuFoldersHtml(form) {
  const currentFolderId = form.folder_id || null;
  const busy = formContextMenuState.busy ? ' disabled' : '';
  return `
    <div class="form-context-menu-subhead">
      <button type="button" class="form-context-menu-back" data-context-view="main" aria-label="簡易コマンドへ戻る"${busy}>‹</button>
      <span><small>移動先を選択</small><strong>${escapeHtml(form.name)}</strong></span>
    </div>
    ${formContextMenuErrorHtml()}
    <div class="form-context-menu-folder-list" role="group" aria-label="移動先フォルダー">
      ${contextMenuFolderItems().map((folder) => {
        const isCurrent = currentFolderId === folder.id;
        const folderId = folder.id === null ? 'root' : String(folder.id);
        return `
          <button type="button" class="form-context-menu-item form-context-folder-item ${isCurrent ? 'is-current' : ''}"
            style="--context-folder-indent:${folder.depth * 13}px" role="menuitemradio" aria-checked="${isCurrent ? 'true' : 'false'}"
            data-context-folder-id="${folderId}" title="${escapeHtml(folder.path)}"${busy}>
            <span class="form-context-folder-glyph" aria-hidden="true"></span>
            <span>${escapeHtml(folder.name)}</span>
            <span class="form-context-menu-check" aria-hidden="true">${isCurrent ? '✓' : ''}</span>
          </button>`;
      }).join('')}
    </div>
    ${formContextMenuState.busy ? '<div class="form-context-menu-progress" role="status">移動しています…</div>' : ''}
  `;
}

function formContextMenuRenameHtml(form) {
  const busy = formContextMenuState.busy ? ' disabled' : '';
  const value = formContextMenuState.renameValue;
  return `
    <div class="form-context-menu-subhead">
      <button type="button" class="form-context-menu-back" data-context-view="main" aria-label="簡易コマンドへ戻る"${busy}>‹</button>
      <span><small>名前を変更</small><strong>${escapeHtml(form.name)}</strong></span>
    </div>
    ${formContextMenuErrorHtml()}
    <form class="form-context-rename-form" data-context-rename-form>
      <label for="context-form-name">新しいフォーム名</label>
      <input type="text" id="context-form-name" name="form_name" value="${escapeHtml(value)}" maxlength="150"
        autocomplete="off" required${busy}>
      <div class="form-context-rename-actions">
        <button type="button" class="form-context-secondary-button" data-context-view="main"${busy}>キャンセル</button>
        <button type="submit" class="form-context-primary-button"${busy}>変更</button>
      </div>
    </form>
    ${formContextMenuState.busy ? '<div class="form-context-menu-progress" role="status">変更しています…</div>' : ''}
  `;
}

function positionFormContextMenu() {
  const menu = ensureFormContextMenu();
  if (menu.hidden) return;
  const edge = 10;
  const viewportWidth = document.documentElement.clientWidth;
  const viewportHeight = document.documentElement.clientHeight;
  const rect = menu.getBoundingClientRect();
  const maxLeft = Math.max(edge, viewportWidth - rect.width - edge);
  const maxTop = Math.max(edge, viewportHeight - rect.height - edge);
  const left = Math.min(Math.max(edge, formContextMenuState.clientX), maxLeft);
  const top = Math.min(Math.max(edge, formContextMenuState.clientY), maxTop);
  menu.style.left = `${Math.round(left)}px`;
  menu.style.top = `${Math.round(top)}px`;
}

function focusFormContextMenu() {
  const menu = ensureFormContextMenu();
  let target = null;
  if (formContextMenuState.view === 'rename') {
    target = menu.querySelector('input[name="form_name"]');
  } else if (formContextMenuState.view === 'folders') {
    target = menu.querySelector('.form-context-folder-item.is-current')
      || menu.querySelector('.form-context-folder-item');
  } else {
    target = menu.querySelector('.form-context-menu-item:not([disabled])');
  }
  target?.focus();
  if (target?.matches('input[name="form_name"]')) target.select();
}

function renderFormContextMenu({ focus = false } = {}) {
  const menu = ensureFormContextMenu();
  const form = getContextMenuForm();
  if (!form) {
    closeFormContextMenu();
    return;
  }

  if (formContextMenuState.view === 'folders') {
    menu.innerHTML = formContextMenuFoldersHtml(form);
  } else if (formContextMenuState.view === 'rename') {
    menu.innerHTML = formContextMenuRenameHtml(form);
  } else {
    menu.innerHTML = formContextMenuMainHtml(form);
  }
  menu.hidden = false;
  menu.setAttribute('aria-hidden', 'false');
  menu.setAttribute('aria-busy', formContextMenuState.busy ? 'true' : 'false');
  positionFormContextMenu();
  if (focus) focusFormContextMenu();
}

function openFormContextMenu(formId, clientX, clientY, anchor, openedByKeyboard = false) {
  if (formContextMenuState.busy) return;
  const form = adminState.forms.find((item) => item.id === Number(formId));
  if (!form) return;
  hideFormHoverTooltip();
  formContextMenuState.anchor?.setAttribute('aria-expanded', 'false');
  formContextMenuState.formId = form.id;
  formContextMenuState.anchor = anchor || null;
  formContextMenuState.anchor?.setAttribute('aria-expanded', 'true');
  formContextMenuState.view = 'main';
  formContextMenuState.clientX = Number(clientX) || 0;
  formContextMenuState.clientY = Number(clientY) || 0;
  formContextMenuState.busy = false;
  formContextMenuState.error = '';
  formContextMenuState.renameValue = form.name;
  formContextMenuState.openedByKeyboard = openedByKeyboard;
  renderFormContextMenu({ focus: true });
}

function closeFormContextMenu({ restoreFocus = false, force = false } = {}) {
  if (formContextMenuState.busy && !force) return;
  const menu = document.getElementById('form-context-menu');
  const formId = formContextMenuState.formId;
  const anchor = formContextMenuState.anchor;
  anchor?.setAttribute('aria-expanded', 'false');
  if (menu) {
    menu.hidden = true;
    menu.setAttribute('aria-hidden', 'true');
    menu.removeAttribute('aria-busy');
    menu.innerHTML = '';
  }
  formContextMenuState.formId = 0;
  formContextMenuState.anchor = null;
  formContextMenuState.view = 'main';
  formContextMenuState.busy = false;
  formContextMenuState.error = '';
  formContextMenuState.renameValue = '';
  formContextMenuState.openedByKeyboard = false;
  if (restoreFocus) {
    const nextAnchor = anchor?.isConnected
      ? anchor
      : document.querySelector(`[data-select-form="${formId}"]`);
    nextAnchor?.focus();
  }
}

async function quickUpdateFormFromContextMenu(changes, successMessage) {
  const formId = formContextMenuState.formId;
  const openedByKeyboard = formContextMenuState.openedByKeyboard;
  if (!formId || formContextMenuState.busy) return;

  formContextMenuState.busy = true;
  formContextMenuState.error = '';
  renderFormContextMenu();

  try {
    const result = await apiPost('api/admin_forms.php', {
      action: 'quick_update',
      form_id: formId,
      changes,
    });
    if (!result.ok) {
      throw new Error(result.message || '簡易操作の保存に失敗しました。');
    }

    adminState.forms = Array.isArray(result.forms) ? result.forms : adminState.forms;
    adminState.folders = Array.isArray(result.folders) ? result.folders : adminState.folders;
    const updatedForm = result.form
      || adminState.forms.find((form) => form.id === formId)
      || null;
    if (updatedForm && Object.prototype.hasOwnProperty.call(changes, 'folder_id')) {
      expandFolderPath(updatedForm.folder_id);
    }

    closeFormContextMenu({ force: true });
    renderOverallStats();
    renderFormList();
    const activeForm = getActiveForm();
    if (activeForm?.id === formId) {
      renderWorkspaceHeader(activeForm);
      renderSelectedFormSidebar(activeForm);
      renderOverview(activeForm);
      // 基本設定のダイアログは開くたびに保存済みの値を入れるので、ボタンの表示だけ直す
      renderSettingsTiles(activeForm);
    }
    showFlashMessage(successMessage || result.message || 'フォームを更新しました。', 'success', {
      title: '簡易操作を保存しました',
      duration: 3200,
    });

    if (openedByKeyboard) {
      document.querySelector(`[data-select-form="${formId}"]`)?.focus();
    }
  } catch (error) {
    formContextMenuState.busy = false;
    formContextMenuState.error = error?.message || '通信に失敗しました。';
    renderFormContextMenu({ focus: true });
  }
}

function bindFormContextMenu() {
  const menu = ensureFormContextMenu();
  ['form-list'].forEach((rootId) => {
    const root = document.getElementById(rootId);
    if (!root) return;

    root.addEventListener('contextmenu', (event) => {
      const button = event.target.closest('[data-select-form]');
      if (!button || !root.contains(button)) return;
      event.preventDefault();
      openFormContextMenu(button.dataset.selectForm, event.clientX, event.clientY, button, false);
    });

    root.addEventListener('keydown', (event) => {
      if (event.key !== 'ContextMenu' && !(event.shiftKey && event.key === 'F10')) return;
      const button = event.target.closest('[data-select-form]');
      if (!button || !root.contains(button)) return;
      event.preventDefault();
      const rect = button.getBoundingClientRect();
      openFormContextMenu(button.dataset.selectForm, rect.right - 4, rect.top + 8, button, true);
    });
  });

  document.addEventListener('pointerdown', (event) => {
    if (menu.hidden || menu.contains(event.target)) return;
    closeFormContextMenu();
  }, true);
  document.addEventListener('contextmenu', (event) => {
    if (menu.hidden || menu.contains(event.target) || event.target.closest('[data-select-form]')) return;
    closeFormContextMenu();
  });
  window.addEventListener('resize', () => closeFormContextMenu());
  window.addEventListener('blur', () => closeFormContextMenu());
  window.addEventListener('scroll', (event) => {
    if (menu.hidden || menu.contains(event.target)) return;
    closeFormContextMenu();
  }, true);
}

function renderFormList() {
  const root = document.getElementById('form-list');
  if (!root) return;
  hideFormHoverTooltip();

  const searchApi = window.FormsAdminFormSearch;
  const normalizeSearchText = searchApi?.normalizeText
    ? searchApi.normalizeText
    : (value) => String(value ?? '').trim().toLowerCase();
  const keyword = normalizeSearchText(adminState.formSearch);
  const organizationQueryIsCurrent = keyword !== ''
    && normalizeSearchText(adminState.formSearchOrganizationQuery) === keyword;
  const organizationFormIds = organizationQueryIsCurrent
    ? adminState.formSearchOrganizationFormIds
    : new Set();
  const folderMap = new Map(adminState.folders.map((folder) => [folder.id, folder]));
  const childrenByParent = new Map();
  adminState.folders.forEach((folder) => {
    const parentId = folder.parent_id && folderMap.has(folder.parent_id) ? folder.parent_id : 0;
    if (!childrenByParent.has(parentId)) childrenByParent.set(parentId, []);
    childrenByParent.get(parentId).push(folder);
  });
  childrenByParent.forEach((folders) => folders.sort((a, b) => (
    Number(a.sort_order || 0) - Number(b.sort_order || 0)
    || String(a.name).localeCompare(String(b.name), 'ja')
    || a.id - b.id
  )));

  const formsByFolder = new Map();
  adminState.forms.forEach((form) => {
    const folderId = form.folder_id && folderMap.has(form.folder_id) ? form.folder_id : 0;
    if (!formsByFolder.has(folderId)) formsByFolder.set(folderId, []);
    formsByFolder.get(folderId).push(form);
  });
  formsByFolder.forEach((forms) => forms.sort((a, b) => (
    Number(a.sort_order || 0) - Number(b.sort_order || 0)
    || String(a.name).localeCompare(String(b.name), 'ja')
    || a.id - b.id
  )));

  const localFormMatches = (form) => searchApi?.matchesLocalForm
    ? searchApi.matchesLocalForm(form, keyword, getFolderPath(form.folder_id))
    : (!keyword || [form.name, form.slug, form.description, getFolderPath(form.folder_id)]
      .filter(Boolean)
      .some((value) => normalizeSearchText(value).includes(keyword)));
  const formMatches = (form) => localFormMatches(form)
    || organizationFormIds.has(Number(form.id));
  const folderMatches = (folder) => keyword && [folder.name, getFolderPath(folder.id)]
    .some((value) => normalizeSearchText(value).includes(keyword));

  const countFolderForms = (folderId, visited = new Set()) => {
    if (visited.has(folderId)) return 0;
    visited.add(folderId);
    let count = (formsByFolder.get(folderId) || []).length;
    (childrenByParent.get(folderId) || []).forEach((child) => {
      count += countFolderForms(child.id, new Set(visited));
    });
    return count;
  };

  const subtreeHasMatch = (folder, visited = new Set()) => {
    if (!keyword || folderMatches(folder)) return true;
    if (visited.has(folder.id)) return false;
    visited.add(folder.id);
    if ((formsByFolder.get(folder.id) || []).some(formMatches)) return true;
    return (childrenByParent.get(folder.id) || []).some((child) => subtreeHasMatch(child, new Set(visited)));
  };

  const renderFormButton = (form, depth) => {
    const isSelected = form.id === adminState.activeFormId;
    return `
      <button type="button" class="directory-form-button ${isSelected ? 'active' : ''} ${form.is_active ? 'is-public' : ''}"
        style="--tree-indent:${depth * 14}px" data-select-form="${form.id}" data-form-tooltip="${form.id}"
        aria-label="${escapeHtml(form.name)}を選択。右クリックで簡易操作" aria-current="${isSelected ? 'true' : 'false'}"
        aria-haspopup="menu" aria-expanded="false" aria-controls="form-context-menu">
        <span class="directory-form-name">${escapeHtml(form.name)}</span>
      </button>
    `;
  };

  const renderFolder = (folder, depth, visited = new Set(), forceAll = false) => {
    if (visited.has(folder.id)) return '';
    visited.add(folder.id);
    const forceSubtree = forceAll || folderMatches(folder);
    if (!forceSubtree && !subtreeHasMatch(folder)) return '';
    const expanded = keyword || adminState.expandedFolderIds.has(folder.id);
    const directForms = (formsByFolder.get(folder.id) || []).filter((form) => forceSubtree || formMatches(form));
    const childHtml = (childrenByParent.get(folder.id) || [])
      .map((child) => renderFolder(child, depth + 1, new Set(visited), forceSubtree))
      .join('');
    const formHtml = directForms.map((form) => renderFormButton(form, depth + 1)).join('');
    return `
      <div class="directory-folder-node" data-folder-node="${folder.id}">
        <div class="directory-folder-row" style="--tree-indent:${depth * 14}px">
          <button type="button" class="directory-folder-toggle" data-toggle-folder="${folder.id}"
            aria-expanded="${expanded ? 'true' : 'false'}" aria-label="${expanded ? '折りたたむ' : '展開する'}">›</button>
          <button type="button" class="directory-folder-main" data-toggle-folder="${folder.id}" title="${escapeHtml(getFolderPath(folder.id))}">
            <span class="folder-glyph" aria-hidden="true"></span>
            <span class="directory-folder-name">${escapeHtml(folder.name)}</span>
            <span class="directory-folder-count">${countFolderForms(folder.id)}</span>
          </button>
          <button type="button" class="directory-folder-edit" data-edit-folder="${folder.id}" aria-label="${escapeHtml(folder.name)}を編集" title="フォルダー設定">${icon('more', 'ico--sm')}</button>
        </div>
        <div class="directory-folder-children"${expanded ? '' : ' hidden'}>${childHtml}${formHtml}</div>
      </div>
    `;
  };

  const unfiledForms = (formsByFolder.get(0) || []).filter(formMatches);
  const unfiledMatches = !keyword || '未分類'.includes(keyword) || unfiledForms.length > 0;
  const unfiledExpanded = keyword || adminState.expandedFolderIds.has(0);
  const unfiledHtml = unfiledMatches && (unfiledForms.length || !keyword) ? `
    <div class="directory-folder-node" data-folder-node="0">
      <div class="directory-folder-row" style="--tree-indent:0px">
        <button type="button" class="directory-folder-toggle" data-toggle-folder="0" aria-expanded="${unfiledExpanded ? 'true' : 'false'}">›</button>
        <button type="button" class="directory-folder-main" data-toggle-folder="0">
          <span class="folder-glyph" aria-hidden="true"></span>
          <span class="directory-folder-name">未分類</span>
          <span class="directory-folder-count">${(formsByFolder.get(0) || []).length}</span>
        </button>
      </div>
      <div class="directory-folder-children"${unfiledExpanded ? '' : ' hidden'}>
        ${unfiledForms.map((form) => renderFormButton(form, 1)).join('')}
      </div>
    </div>
  ` : '';

  const folderHtml = (childrenByParent.get(0) || [])
    .map((folder) => renderFolder(folder, 0))
    .join('');
  const organizationSearchPending = organizationQueryIsCurrent
    && adminState.formSearchOrganizationPending;
  root.innerHTML = (folderHtml || unfiledHtml)
    ? `${folderHtml}${unfiledHtml}`
    : organizationSearchPending
      ? '<div class="directory-empty-state"><span class="spinner"></span><br>提出団体名からフォームを検索しています…</div>'
      : '<div class="directory-empty-state">条件に一致するフォームはありません。</div>';

  renderFormSearchStatus(
    keyword === '' ? adminState.forms.length : adminState.forms.filter(formMatches).length,
    organizationQueryIsCurrent
      ? adminState.forms.filter((form) => organizationFormIds.has(Number(form.id))).length
      : 0
  );

  const expandButton = document.getElementById('expand-all-folders-button');
  if (expandButton) {
    const allFolderIds = [0, ...adminState.folders.map((folder) => folder.id)];
    const allExpanded = allFolderIds.length > 0 && allFolderIds.every((id) => adminState.expandedFolderIds.has(id));
    const label = allExpanded ? 'すべて折りたたむ' : 'すべて展開';
    expandButton.setAttribute('aria-label', label);
    expandButton.title = label;
    expandButton.setAttribute('aria-pressed', allExpanded ? 'true' : 'false');
  }
}

function renderFormSearchStatus(matchCount = 0, organizationMatchCount = 0) {
  const root = document.getElementById('form-search-status');
  if (!root) return;

  root.classList.remove('is-searching', 'is-error');
  if (adminState.formSearch.trim() === '') {
    root.textContent = '';
    return;
  }

  if (adminState.formSearchOrganizationPending) {
    root.classList.add('is-searching');
    root.textContent = 'フォーム情報の一致を表示中。提出団体名も検索しています…';
    return;
  }

  if (adminState.formSearchOrganizationError) {
    root.classList.add('is-error');
    root.textContent = '提出団体名の検索に失敗したため、フォーム情報の一致のみ表示しています。';
    return;
  }

  const organizationNote = organizationMatchCount > 0
    ? `（提出団体名から ${organizationMatchCount}件）`
    : '';
  root.textContent = `${matchCount}件のフォームが一致しました${organizationNote}`;
}

function renderWorkspaceHeader(form) {
  const name = document.getElementById('workspace-form-name');
  const description = document.getElementById('workspace-form-description');
  const meta = document.getElementById('workspace-meta');

  if (!form) {
    name.textContent = 'フォームがありません';
    description.textContent = '左の「新しいフォーム」から作成します';
    meta.innerHTML = '';
    return;
  }

  name.textContent = form.name;
  description.textContent = `${getFolderPath(form.folder_id)} ・ ID ${form.id}${form.slug ? ` ・ ${form.slug}` : ''}`;
  meta.innerHTML = `
    ${availabilityBadge(form.availability, form.is_active)}
    <a class="btn btn--ghost btn--icon btn--sm" href="index.php#${encodeURIComponent(form.slug || `form-${form.id}`)}" target="_blank" rel="noopener" aria-label="利用者画面で開く" title="利用者画面で開く">${icon('external')}</a>
  `;
}

function renderSelectedFormSidebar(form) {
  const pill = document.getElementById('selected-form-status-pill');
  const body = document.getElementById('selected-form-sidebar-body');
  if (!pill || !body) return;

  if (!form) {
    pill.className = 'status-badge status-new';
    pill.textContent = '未選択';
    body.innerHTML = '<div class="empty-state">フォームを選択すると概要を表示します。</div>';
    return;
  }

  const summary = adminState.entriesResult?.summary || { total_count: 0, filtered_count: 0 };
  const availability = form.availability || {};
  pill.className = `status-badge ${form.is_active ? 'status-resolved' : 'status-on-hold'}`;
  pill.textContent = form.is_active ? (availability.label || '公開中') : '非公開';

  body.innerHTML = `
    <article class="mini-info-card">
      <strong>${escapeHtml(form.name)}</strong>
      <div class="meta-line">
        <span class="pill">${escapeHtml(getFolderPath(form.folder_id))}</span>
        <span class="pill">URL用の名前: ${escapeHtml(form.slug)}</span>
        <span class="pill">並び順 ${escapeHtml(String(form.sort_order ?? 0))}</span>
        ${availabilityBadge(form.availability, form.is_active)}
      </div>
    </article>
    <article class="mini-info-card">
      <div class="mini-stat-grid compact">
        <div class="mini-stat-card"><span class="mini-stat-label">最新回答</span><strong>${escapeHtml(String(summary.total_count || 0))}</strong></div>
        <div class="mini-stat-card"><span class="mini-stat-label">絞込結果</span><strong>${escapeHtml(String(summary.filtered_count || 0))}</strong></div>
      </div>
    </article>
    <article class="mini-info-card">
      <div class="small-note">${form.description ? escapeHtml(form.description) : '説明は未設定です。'}</div>
    </article>
  `;
}

function renderOverview(form) {
  const settings = form?.settings || {};
  const summary = adminState.entriesResult?.summary || { total_count: 0, filtered_count: 0, status_counts: [] };
  const fieldCount = (form?.fields || []).length;
  const requiredFieldCount = (form?.fields || []).filter((field) => Boolean(field.is_required)).length;
  const newCount = (summary.status_counts || []).find((item) => item.status === 'new')?.count || 0;
  const availability = form?.availability || {};

  document.getElementById('overview-kpi-status').textContent = form ? (form.is_active ? (availability.label || '公開中') : '非公開') : '未選択';
  document.getElementById('overview-kpi-fields').textContent = String(fieldCount);
  document.getElementById('overview-kpi-entries').textContent = String(summary.total_count || 0);
  document.getElementById('overview-kpi-new').textContent = String(newCount);
  const tabCount = document.getElementById('responses-tab-count');
  if (tabCount) {
    tabCount.textContent = String(newCount);
    tabCount.hidden = !form || !newCount;
    tabCount.title = `未確認 ${newCount}件`;
  }

  const infoRoot = document.getElementById('overview-form-info');
  if (!form) {
    infoRoot.innerHTML = '<div class="empty"><span>フォームを選択すると基本情報を表示します。</span></div>';
  } else {
    const infoItems = [
      ['フォーム名', escapeHtml(form.name)],
      ['フォームの種類', settings.form_type === 'roster' ? '部員名簿' : '通常のフォーム'],
      ['公開状態', availabilityBadge(availability, form.is_active)],
      ['公開期間', escapeHtml(formatAvailabilityWindow(availability, settings))],
      ['保存先', `${icon('folder', 'ico--sm')} ${escapeHtml(getFolderPath(form.folder_id))}`],
      ['URL用の名前', `<code>${escapeHtml(form.slug)}</code>`],
      ['一覧での並び順', escapeHtml(String(form.sort_order ?? 0))],
      ...(settings.form_type === 'roster' ? [] : [['追加項目', `${fieldCount}件 <span class="text-subtle">（必須 ${requiredFieldCount}件）</span>`]]),
      ['説明', form.description ? `<span class="pre-line allow-select">${escapeHtml(form.description)}</span>` : '<span class="text-subtle">未設定</span>'],
    ];
    infoRoot.innerHTML = infoItems.map(([label, value]) => `
      <div>
        <dt>${escapeHtml(label)}</dt>
        <dd>${value}</dd>
      </div>
    `).join('');
  }

  const settingPills = document.getElementById('overview-setting-pills');
  if (!form) {
    settingPills.innerHTML = '';
  } else {
    const hasDistributionFile = distributionFiles(settings).length > 0;
    const chip = (on, iconName, label) => `<span class="chip${on ? '' : ' is-off'}">${icon(iconName)}${escapeHtml(label)}</span>`;
    settingPills.innerHTML = [
      chip(settings.enable_date_field, 'calendar', settings.enable_date_field ? `日付入力（${settings.date_required ? '必須' : '任意'}）` : '日付入力なし'),
      chip(settings.allow_file_upload, 'paperclip', settings.allow_file_upload ? `添付（${settings.file_required ? '必須' : '任意'}・${settings.max_upload_files || 1}個まで）` : '添付なし'),
      chip(settings.distribution_enabled, 'download', settings.distribution_enabled ? `配布資料あり${hasDistributionFile ? '' : '（ファイル未登録）'}` : '配布資料なし'),
      chip(true, 'send', `ボタン「${settings.submit_button_label || '送信する'}」`),
      settings.form_type === 'roster' ? chip(true, 'users', `部員名簿フォーム（${settings.roster_fiscal_year || '年度未設定'}年度）`) : '',
      settings.form_type === 'roster' && settings.roster_officer_sync ? chip(true, 'shield', '役員の登録も受付') : '',
      settings.form_type === 'roster' ? chip(settings.roster_review_notify !== false, 'mail', settings.roster_review_notify !== false ? '差し戻し・承認をメールで通知' : 'メールで通知しない') : '',
    ].join('');
  }

  const periodNote = document.getElementById('overview-period-note');
  if (periodNote) {
    periodNote.textContent = form ? (availability.note || '') : '';
  }

  const statusRoot = document.getElementById('overview-status-summary');
  if (!form) {
    statusRoot.innerHTML = '<p class="small-note">回答状況はここに表示されます。</p>';
  } else {
    renderStatusSummary(statusRoot, summary.status_counts || []);
  }

  const fieldRoot = document.getElementById('overview-field-preview');
  if (!form || !fieldCount) {
    fieldRoot.innerHTML = `<div class="empty"><span class="empty__icon">${icon('list-checks')}</span><span>追加項目はまだありません。</span></div>`;
  } else {
    fieldRoot.innerHTML = form.fields.map((field) => `
      <div class="list-item">
        <span class="list-item__icon">${icon(field.field_type === 'date' ? 'calendar' : field.field_type === 'select' ? 'list' : field.field_type === 'checkbox' ? 'check-circle' : field.field_type === 'number' ? 'hash' : 'pen', 'ico--sm')}</span>
        <div class="list-item__main">
          <span class="list-item__title">${escapeHtml(field.field_label)}</span>
          <span class="list-item__meta">${escapeHtml(FIELD_TYPE_LABELS[field.field_type] || field.field_type)}${field.help_text ? ` ・ ${escapeHtml(field.help_text)}` : ''}</span>
        </div>
        <div class="list-item__side">
          ${field.is_required ? '<span class="badge badge--danger">必須</span>' : ''}
          ${field.is_enabled ? '' : '<span class="badge">無効</span>'}
        </div>
      </div>
    `).join('');
  }
}

const formTypeOf = (form) => (form?.settings?.form_type === 'roster' ? 'roster' : 'standard');

// 追加項目タブの入力欄を、保存済みの追加項目で作り直す
function fillFieldsEditor(form) {
  const fieldRoot = document.getElementById('field-builder-list');
  if (fieldRoot) {
    fieldRoot.innerHTML = '';
    (form?.fields || []).forEach((field) => fieldRoot.appendChild(fieldRowDataToHtml(field)));
  }
  syncDeleteButtonState(form);
}

/* ---- 基本設定：設定ごとのボタン（今の設定を表示）と、押すと開くダイアログ ----
   ダイアログは開くたびに保存済みの値を入れ、「保存」でその設定だけを保存する（action: update_settings）。 */
// フォームの列（managed_forms）にある設定。ほかは settings_json の中
const FORM_RECORD_SETTING_KEYS = new Set(['name', 'slug', 'description', 'folder_id', 'sort_order', 'is_active']);
// 保存済みの設定に値がないときに入れる値（今までの入力欄の初期値と同じ）
const SETTING_DEFAULTS = {
  enable_date_field: true,
  date_required: false,
  date_label: '希望日',
  allow_file_upload: false,
  file_required: false,
  file_label: '添付ファイル',
  allowed_extensions: 'pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png,zip',
  max_upload_size_mb: 5,
  max_upload_files: 1,
  distribution_enabled: false,
  distribution_title: '',
  distribution_body: '',
  distribution_download_label: '資料をダウンロード',
  public_start_date: '',
  public_start_time: '',
  public_end_date: '',
  public_end_time: '',
  submit_button_label: '送信する',
  completion_message: '送信を受け付けました。',
  roster_fiscal_year: '',
  roster_phone_required_scope: 'officers',
  roster_phone_required_manager: false,
  roster_officer_sync: false,
  roster_review_notify: true,
};
// 数値の入力欄を空にして保存したときに送る値（今までの保存と同じ）
const SETTING_NUMBER_FALLBACKS = { sort_order: 0, max_upload_size_mb: 5, max_upload_files: 1 };

/** 保存済みの設定の値（ない・空のときは今までの入力欄の初期値） */
function formSettingValue(form, name) {
  if (FORM_RECORD_SETTING_KEYS.has(name)) {
    if (name === 'sort_order') return form?.sort_order ?? 0;
    if (name === 'is_active') return Boolean(form?.is_active);
    return form?.[name] ?? '';
  }
  const value = form?.settings?.[name];
  const fallback = SETTING_DEFAULTS[name];
  if (value === undefined || value === null) return fallback ?? '';
  if (value === '' && typeof fallback === 'string' && fallback !== '') return fallback;
  return value;
}

const settingsBadge = (text, tone = '', dot = false) => `<span class="badge${tone ? ` badge--${tone}` : ''}${dot ? ' badge--dot' : ''}">${escapeHtml(text)}</span>`;
const settingsMuted = (text) => `<span class="text-subtle">${escapeHtml(text)}</span>`;
const settingsQuoted = (text) => `「${escapeHtml(text)}」`;

/** 公開期間だけで見た受付の状態（公開・非公開は見ない）。境界はサーバーと同じく開始 0:00:00・終了 23:59:59 */
function periodStatus(settings = {}) {
  const boundary = (date, time, isEnd) => {
    if (!date) return null;
    const at = new Date(`${date}T${time || (isEnd ? '23:59' : '00:00')}:${isEnd ? '59' : '00'}`);
    return Number.isNaN(at.getTime()) ? null : at;
  };
  const start = boundary(settings.public_start_date, settings.public_start_time, false);
  const end = boundary(settings.public_end_date, settings.public_end_time, true);
  if (!start && !end) return { key: 'always_open', label: '常時公開', tone: 'success' };
  const now = new Date();
  if (start && now < start) return { key: 'scheduled', label: '受付前', tone: 'info' };
  if (end && now > end) return { key: 'closed', label: '受付終了', tone: 'warning' };
  return { key: 'open', label: '公開期間内', tone: 'success' };
}

function formatPeriodBoundary(date, time, isEnd) {
  const [hours, minutes] = String(time || (isEnd ? '23:59' : '0:00')).split(':');
  return `${String(date).replaceAll('-', '/')} ${Number(hours)}:${minutes || '00'}`;
}

function rosterPhoneRequiredLabel(form) {
  const scope = formSettingValue(form, 'roster_phone_required_scope');
  if (scope === 'all') return '在籍・入部の全員';
  if (scope === 'none') return '必須にしない';
  return `役職のある在籍・入部の部員（マネージャー${formSettingValue(form, 'roster_phone_required_manager') ? 'も含む' : 'は除く'}）`;
}

// 設定ごとのボタンとダイアログ。fields はダイアログの入力欄の name（保存するときに送る設定）
const SETTINGS_SECTIONS = [
  {
    key: 'basic',
    title: '基本情報',
    icon: 'file-text',
    wide: true,
    fields: ['name', 'slug', 'description', 'folder_id', 'sort_order', 'is_active'],
    summary: (form) => ({
      badges: [
        form.is_active ? settingsBadge('公開', 'success', true) : settingsBadge('非公開', '', true),
        formTypeOf(form) === 'roster' ? settingsBadge('部員名簿', 'accent') : settingsBadge('通常のフォーム'),
      ],
      rows: [
        ['フォーム名', escapeHtml(form.name)],
        ['URL用の名前', form.slug ? `<code>${escapeHtml(form.slug)}</code>` : settingsMuted('未設定')],
        ['保存先フォルダー', escapeHtml(getFolderPath(form.folder_id))],
        ['一覧での並び順', escapeHtml(String(form.sort_order ?? 0))],
        ['説明', form.description ? escapeHtml(form.description) : settingsMuted('未設定'), { span: true, clamp: true }],
      ],
    }),
  },
  {
    key: 'roster',
    title: '部員名簿',
    icon: 'users',
    wide: true,
    only: 'roster',
    fields: ['roster_fiscal_year', 'roster_phone_required_scope', 'roster_phone_required_manager', 'roster_officer_sync', 'roster_review_notify'],
    summary: (form) => {
      const year = formSettingValue(form, 'roster_fiscal_year');
      return {
        badges: [year ? settingsBadge(`${year}年度`, 'accent') : settingsBadge('対象年度が未設定', 'warning')],
        rows: [
          ['電話番号の必須', escapeHtml(rosterPhoneRequiredLabel(form)), { span: true }],
          ['役員の登録', formSettingValue(form, 'roster_officer_sync') ? '受け付ける' : settingsMuted('受け付けない')],
          ['団体メールへの通知', formSettingValue(form, 'roster_review_notify') ? '差し戻し・承認を知らせる' : settingsMuted('知らせない')],
        ],
      };
    },
  },
  {
    key: 'period',
    title: '公開期間',
    icon: 'calendar',
    fields: ['public_start_date', 'public_start_time', 'public_end_date', 'public_end_time'],
    summary: (form) => {
      const settings = form.settings || {};
      const status = periodStatus(settings);
      // 非公開のフォームでは、期間の状態を色で強調しない
      const badge = settingsBadge(status.label, form.is_active ? status.tone : '', true);
      if (status.key === 'always_open') {
        return { badges: [badge], note: '期間の指定なし（公開している間はいつでも受け付けます）' };
      }
      return {
        badges: [badge],
        rows: [
          ['開始', settings.public_start_date ? escapeHtml(formatPeriodBoundary(settings.public_start_date, settings.public_start_time, false)) : settingsMuted('指定なし')],
          ['終了', settings.public_end_date ? escapeHtml(formatPeriodBoundary(settings.public_end_date, settings.public_end_time, true)) : settingsMuted('指定なし')],
        ],
      };
    },
  },
  {
    key: 'date',
    title: '日付入力',
    icon: 'calendar-plus',
    only: 'standard',
    fields: ['enable_date_field', 'date_required', 'date_label'],
    summary: (form) => (formSettingValue(form, 'enable_date_field')
      ? {
        badges: [settingsBadge(`表示する（${formSettingValue(form, 'date_required') ? '必須' : '任意'}）`, 'success')],
        rows: [['項目名', settingsQuoted(formSettingValue(form, 'date_label'))]],
      }
      : { off: true, badges: [settingsBadge('使わない')], note: '利用者画面に日付の入力欄を出しません。' }),
  },
  {
    key: 'file',
    title: '添付ファイル',
    icon: 'paperclip',
    only: 'standard',
    fields: ['allow_file_upload', 'file_required', 'file_label', 'max_upload_size_mb', 'max_upload_files', 'allowed_extensions'],
    summary: (form) => (formSettingValue(form, 'allow_file_upload')
      ? {
        badges: [settingsBadge(`受け付ける（${formSettingValue(form, 'file_required') ? '必須' : '任意'}）`, 'success')],
        rows: [
          ['項目名', settingsQuoted(formSettingValue(form, 'file_label'))],
          ['数と大きさ', escapeHtml(`${formSettingValue(form, 'max_upload_files')}個まで・1ファイル ${formSettingValue(form, 'max_upload_size_mb')}MB まで`)],
          ['ファイルの種類', escapeHtml(String(formSettingValue(form, 'allowed_extensions')).split(',').map((part) => part.trim()).filter(Boolean).join(', '))],
        ],
      }
      : { off: true, badges: [settingsBadge('使わない')], note: '利用者画面に添付ファイルの欄を出しません。' }),
  },
  {
    key: 'distribution',
    title: '利用者への配布資料',
    icon: 'download',
    only: 'standard',
    fields: ['distribution_enabled', 'distribution_title', 'distribution_body', 'distribution_download_label'],
    summary: (form) => {
      if (!formSettingValue(form, 'distribution_enabled')) {
        return { off: true, badges: [settingsBadge('使わない')], note: '利用者画面に配布資料を出しません。' };
      }
      const files = distributionFiles(form.settings || {});
      const title = formSettingValue(form, 'distribution_title');
      return {
        badges: [settingsBadge('表示する', 'success'), files.length ? '' : settingsBadge('ファイル未登録', 'warning')],
        rows: [
          ['見出し', title ? escapeHtml(title) : settingsMuted('未設定')],
          ['ファイル', files.length ? escapeHtml(`${files.length}件（${files[0].original_name}${files.length > 1 ? ' ほか' : ''}）`) : settingsMuted('まだありません')],
          ['ボタンの表示', settingsQuoted(formSettingValue(form, 'distribution_download_label'))],
        ],
      };
    },
  },
  {
    key: 'submit',
    title: '送信時の表示',
    icon: 'send',
    fields: ['submit_button_label', 'completion_message'],
    summary: (form) => ({
      badges: [],
      rows: [
        ...(formTypeOf(form) === 'roster' ? [] : [['送信ボタン', settingsQuoted(formSettingValue(form, 'submit_button_label'))]]),
        ['送信後のメッセージ', settingsQuoted(formSettingValue(form, 'completion_message')), { clamp: true }],
      ],
    }),
  },
];

const settingsSection = (key) => SETTINGS_SECTIONS.find((section) => section.key === key) || null;
const visibleSettingsSections = (form) => SETTINGS_SECTIONS.filter((section) => !section.only || section.only === formTypeOf(form));

function settingsTileHtml(section, form, forceWide = false) {
  const summary = section.summary(form);
  const badgesId = `settings-tile-${section.key}-badges`;
  const summaryId = `settings-tile-${section.key}-summary`;
  const rows = (summary.rows || []).map(([label, value, options = {}]) => `
          <div class="fa-tile__row${options.span ? ' is-span' : ''}"><dt>${escapeHtml(label)}</dt><dd${options.clamp ? ' class="is-clamp"' : ''}>${value}</dd></div>`).join('');
  return `
    <article class="fa-tile${section.wide || forceWide ? ' is-wide' : ''}${summary.off ? ' is-off' : ''}" data-settings-tile="${section.key}">
      <span class="fa-tile__icon">${icon(section.icon)}</span>
      <div class="fa-tile__main">
        <div class="fa-tile__head">
          <h3 class="fa-tile__title"><button type="button" class="fa-tile__button" data-open-settings="${section.key}" aria-haspopup="dialog" aria-describedby="${badgesId} ${summaryId}">${escapeHtml(section.title)}</button></h3>
          <span class="fa-tile__badges" id="${badgesId}">${(summary.badges || []).join('')}</span>
        </div>
        <div class="fa-tile__summary" id="${summaryId}">
          ${rows ? `<dl class="fa-tile__rows">${rows}</dl>` : ''}
          ${summary.note ? `<p class="fa-tile__note">${escapeHtml(summary.note)}</p>` : ''}
        </div>
      </div>
      <span class="fa-tile__go" aria-hidden="true">${icon('pen', 'ico--sm')}<span class="fa-tile__go-text">編集</span></span>
    </article>`;
}

function renderSettingsTiles(form = getActiveForm()) {
  const root = document.getElementById('settings-tiles');
  if (!root) return;
  document.getElementById('settings-lead')?.toggleAttribute('hidden', !form);
  document.getElementById('settings-danger-zone')?.toggleAttribute('hidden', !form);
  if (!form) {
    root.innerHTML = `<div class="card"><div class="empty"><span class="empty__icon">${icon('sliders')}</span><span>フォームがありません。左の「新しいフォーム」から作成してください。</span></div></div>`;
    return;
  }
  const sections = visibleSettingsSections(form);
  const halves = sections.filter((section) => !section.wide);
  // 半分幅のボタンが奇数のときは、最後の1つを横いっぱいにする
  const lastHalf = halves.length % 2 === 1 ? halves[halves.length - 1].key : '';
  root.innerHTML = sections.map((section) => settingsTileHtml(section, form, section.key === lastHalf)).join('');
}

function flashSettingsTile(key) {
  const tile = document.querySelector(`[data-settings-tile="${key}"]`);
  if (!tile) return;
  tile.classList.remove('is-saved');
  void tile.offsetWidth;
  tile.classList.add('is-saved');
  window.setTimeout(() => tile.classList.remove('is-saved'), 1200);
}

const settingsDialogOf = (key) => document.getElementById(`settings-dialog-${key}`);
const settingsInputsOf = (dialog) => Array.from(dialog?.querySelector('form')?.elements || []).filter((el) => el.name && !el.disabled);
const serializeSettingsDialog = (dialog) => JSON.stringify(settingsInputsOf(dialog).map((el) => [el.name, el.type === 'checkbox' ? el.checked : el.value]));

function fillSettingsDialog(dialog, section, form) {
  const { elements } = dialog.querySelector('form');
  if (section.key === 'basic') elements.folder_id.innerHTML = buildFolderOptions(form.folder_id || null);
  section.fields.forEach((name) => {
    const el = elements[name];
    if (!el) return;
    const value = formSettingValue(form, name);
    if (el.type === 'checkbox') el.checked = Boolean(value);
    else el.value = value === null || value === undefined ? '' : String(value);
  });
}

function readSettingsDialog(dialog, section) {
  const { elements } = dialog.querySelector('form');
  const changes = {};
  section.fields.forEach((name) => {
    const el = elements[name];
    if (!el || el.disabled) return;
    if (el.type === 'checkbox') {
      changes[name] = el.checked;
    } else if (name === 'folder_id') {
      changes[name] = Number(el.value || 0) || null;
    } else if (name === 'roster_fiscal_year') {
      changes[name] = Number(el.value || 0) || '';
    } else if (Object.prototype.hasOwnProperty.call(SETTING_NUMBER_FALLBACKS, name)) {
      changes[name] = Number(el.value || SETTING_NUMBER_FALLBACKS[name]);
    } else {
      changes[name] = el.value;
    }
  });
  return changes;
}

function showSettingsDialogError(dialog, message) {
  const box = dialog.querySelector('[data-settings-error]');
  if (!box) return;
  box.className = 'alert alert--danger';
  box.innerHTML = `${icon('x-circle')}<div class="alert__body"><strong class="alert__title">保存できませんでした</strong><span></span></div>`;
  box.querySelector('.alert__body > span').textContent = message;
  box.scrollIntoView({ block: 'nearest' });
}

function hideSettingsDialogError(dialog) {
  const box = dialog.querySelector('[data-settings-error]');
  if (!box) return;
  box.className = 'alert hidden';
  box.textContent = '';
}

function setSettingsDialogBusy(dialog, busy) {
  dialog.__busy = busy;
  dialog.querySelectorAll('button').forEach((button) => { button.disabled = busy; });
  dialog.querySelector('button[type="submit"]')?.classList.toggle('is-loading', busy);
}

function openSettingsDialog(key) {
  const form = getActiveForm();
  const section = settingsSection(key);
  const dialog = settingsDialogOf(key);
  if (!form || !section || !dialog || dialog.open) return;
  if (section.only && section.only !== formTypeOf(form)) return;
  fillSettingsDialog(dialog, section, form);
  hideSettingsDialogError(dialog);
  if (key === 'distribution') {
    renderDistributionFileStatus(form);
    setDistributionFilesNote();
    const fileInput = document.getElementById('distribution-file-input');
    if (fileInput) fileInput.value = '';
  }
  dialog.__formId = form.id;
  dialog.__snapshot = serializeSettingsDialog(dialog);
  const first = settingsInputsOf(dialog).find((el) => !el.closest('[hidden]'));
  UI.openModal(dialog, first ? { focus: first } : {});
}

// 変更があれば、破棄してよいか確かめてから閉じる
async function requestCloseSettingsDialog(dialog) {
  if (!dialog.open || dialog.__busy || dialog.__asking) return;
  if (serializeSettingsDialog(dialog) !== dialog.__snapshot) {
    dialog.__asking = true;
    const ok = await UI.confirm({
      title: '変更を破棄しますか？',
      message: 'このダイアログで変えた内容は、まだ保存されていません。',
      okText: '破棄して閉じる',
      cancelText: '編集に戻る',
      tone: 'warning',
    });
    dialog.__asking = false;
    if (!ok) return;
  }
  UI.closeModal(dialog);
}

async function saveSettingsDialog(dialog) {
  if (dialog.__busy) return;
  const key = dialog.dataset.settingsDialog;
  const section = settingsSection(key);
  const form = getActiveForm();
  if (!section || !form || form.id !== dialog.__formId) return;
  hideSettingsDialogError(dialog);
  const changes = readSettingsDialog(dialog, section);
  setSettingsDialogBusy(dialog, true);
  let result;
  try {
    result = await apiPost('api/admin_forms.php', { action: 'update_settings', form_id: form.id, changes });
  } catch (error) {
    result = { ok: false, message: describeApiError(error).message };
  } finally {
    setSettingsDialogBusy(dialog, false);
  }
  if (!result.ok) {
    // ダイアログは閉じずに、その場で理由を出す（入力した内容はそのまま）
    showSettingsDialogError(dialog, result.message || '保存に失敗しました。');
    return;
  }

  if (result.form && Object.prototype.hasOwnProperty.call(changes, 'folder_id')) expandFolderPath(result.form.folder_id);
  mergeUpdatedForm(result);
  await UI.closeModal(dialog);
  flashSettingsTile(key);
  showFlashMessage(`「${section.title}」を保存しました。`, 'success', { duration: 3200 });
}

function bindSettingsDialogs() {
  document.querySelectorAll('dialog[data-settings-dialog]').forEach((dialog) => {
    const key = dialog.dataset.settingsDialog;
    dialog.querySelector('form')?.addEventListener('submit', (event) => {
      event.preventDefault();
      saveSettingsDialog(dialog);
    });
    // data-static で共通 UI の Esc・外側クリックの閉じ方を止め、変更があれば確かめてから閉じる
    dialog.addEventListener('cancel', (event) => {
      event.preventDefault();
      requestCloseSettingsDialog(dialog);
    });
    dialog.addEventListener('click', (event) => {
      const cancel = event.target instanceof Element && event.target.closest('[data-settings-cancel]');
      if (cancel || (event.target === dialog && dialog.__downOnBackdrop)) requestCloseSettingsDialog(dialog);
    });
    // 保存するとボタンを描き直すので、開いたボタンは消えている。描き直したボタンへ戻す
    dialog.addEventListener('ui:close', () => {
      const active = document.activeElement;
      // 閉じた直後は、閉じたダイアログの中にフォーカスが残っていることがある
      if (!active || active === document.body || dialog.contains(active)) {
        document.querySelector(`#settings-tiles [data-open-settings="${key}"]`)?.focus({ preventScroll: true });
      }
    });
  });
  // ブラウザーが Esc の2回押しなどで直接閉じたときも、画面のスクロールの固定を戻す
  document.addEventListener('close', (event) => {
    if (event.target instanceof HTMLDialogElement && !document.querySelector('dialog[open]')) {
      document.documentElement.classList.remove('has-modal');
    }
  }, true);
}

// 選んだフォーム（ない場合は null）を画面全体に出す
function renderActiveForm(form) {
  renderFormList();
  renderWorkspaceHeader(form);
  renderSelectedFormSidebar(form);
  renderOverview(form);
  renderSettingsTiles(form);
  renderDistributionFileStatus(form);
  fillFieldsEditor(form);
  syncFormTypeVisibility(formTypeOf(form));
  // フォームがないときは、開く先のない「編集」や追加項目の操作を押せなくする
  document.querySelectorAll('[data-workspace-panel="overview"] [data-open-settings], #add-field-button, #fields-editor button[type="submit"]')
    .forEach((button) => { button.disabled = !form; });
}

// フォームが1つもないとき（最後のフォームを削除したときなど）
function showNoFormState() {
  adminState.activeFormId = 0;
  adminState.entriesResult = null;
  adminState.activeEntryId = 0;
  adminState.activeEntryHistory = null;
  renderActiveForm(null);
  renderEntrySummaryBlock({ total_count: 0, filtered_count: 0, status_counts: [] });
  renderEntryList([]);
}

function renderStatusSummary(root, statusCounts = []) {
  if (!root) return;
  const normalized = statusCounts.length ? statusCounts : Object.entries(STATUS_DEFINITIONS)
    .filter(([status]) => status !== 'all')
    .map(([status, meta]) => ({ status, label: meta.label, count: 0, class: meta.className }));

  const currentFilter = document.getElementById('entry-status-filter')?.value || 'all';
  root.innerHTML = normalized.map((item) => `
    <button type="button" class="status-summary-card ${escapeHtml(item.class || getStatusMeta(item.status).className)}${currentFilter === item.status ? ' is-active' : ''}"
      data-status-filter="${escapeHtml(item.status)}" title="「${escapeHtml(item.label || getStatusMeta(item.status).label)}」で絞り込む">
      <span>${escapeHtml(item.label || getStatusMeta(item.status).label)}</span>
      <strong>${escapeHtml(String(item.count || 0))}</strong>
    </button>
  `).join('');
}

function renderEntryList(entries = []) {
  const root = document.getElementById('entry-list');
  if (!root) return;

  if (!entries.length) {
    root.innerHTML = `<div class="card"><div class="empty"><span class="empty__icon">${icon('inbox')}</span><span>条件に一致する回答はありません。</span></div></div>`;
    renderEntryDetail(null);
    return;
  }

  root.innerHTML = entries.map((entry) => {
    const isSelected = entry.id === adminState.activeEntryId;
    const preview = (entry.payload_preview || []).slice(0, 3)
      .map((item) => `${item.label}: ${item.value || '—'}`)
      .join(' ／ ');
    const hasFile = (entry.uploaded_file_count || 0) > 0 || entry.uploaded_original_name;
    return `
      <article class="response-card ${isSelected ? 'selected' : ''}" data-entry-card="${entry.id}">
        <button type="button" class="response-card-button" data-select-entry="${entry.id}" aria-pressed="${isSelected ? 'true' : 'false'}">
          <span class="response-card__top">
            <strong>${escapeHtml(entry.organization_name)}</strong>
            ${createStatusBadge(entry.status, entry.status_label)}
          </span>
          <span class="response-card__meta">${escapeHtml(entry.submitter_email)} ・ ${escapeHtml(entry.updated_at)}</span>
          ${preview ? `<span class="response-card__preview">${escapeHtml(preview)}</span>` : ''}
          <span class="response-card__chips">
            ${Number(entry.revision_count) > 1 ? `<span class="chip">${icon('history')}${escapeHtml(String(entry.revision_count))}回提出</span>` : ''}
            ${hasFile ? `<span class="chip">${icon('paperclip')}${(entry.uploaded_file_count || 0) > 0 ? `${escapeHtml(String(entry.uploaded_file_count))}件` : 'あり'}</span>` : ''}
            ${entry.submitted_date ? `<span class="chip">${icon('calendar')}${escapeHtml(entry.submitted_date)}</span>` : ''}
            ${entry.admin_note ? `<span class="chip">${icon('message')}メモ</span>` : ''}
          </span>
        </button>
      </article>
    `;
  }).join('');
}

function renderEntrySummaryBlock(summary) {
  const statusRoot = document.getElementById('entry-status-summary');
  renderStatusSummary(statusRoot, summary?.status_counts || []);
  const message = document.getElementById('entry-summary');
  const total = summary?.total_count || 0;
  const filtered = summary?.filtered_count || 0;
  if (message) message.textContent = total === filtered ? `全 ${total}件` : `全 ${total}件中 ${filtered}件を表示`;
}

function renderHistoryBlocks(history = { revisions: [], status_logs: [] }) {
  const revisions = history.revisions || [];
  const statusLogs = history.status_logs || [];

  const revisionHtml = revisions.length ? revisions.map((item) => `
    <article class="timeline-item">
      <div class="timeline-item-header">
        <strong>第${escapeHtml(String(item.revision_number))}版</strong>
        <span class="small-note">${escapeHtml(item.created_at)}</span>
      </div>
      <div class="small-note">${escapeHtml(item.organization_name)} ・ ${escapeHtml(item.submitter_email)}${item.submitted_date ? ` ・ ${escapeHtml(item.submitted_date)}` : ''}</div>
      <div class="preview-list allow-select">
        ${(item.payload_preview || []).map((payload) => `<div class="preview-item"><strong>${escapeHtml(payload.label)}：</strong>${escapeHtml(payload.value || '—')}</div>`).join('')}
      </div>
      ${item.uploaded_original_name ? `<a class="btn btn--sm mt-2" href="api/download_revision.php?revision_id=${item.id}&csrf_token=${encodeURIComponent(csrfToken)}">${icon('download')}この版の添付</a>` : ''}
    </article>
  `).join('') : '<p class="small-note">更新履歴はまだありません。</p>';

  const statusHtml = statusLogs.length ? statusLogs.map((item) => `
    <article class="timeline-item">
      <div class="timeline-item-header">
        <span class="cluster gap-1">
          ${item.previous_status_label ? `<span class="badge">${escapeHtml(item.previous_status_label)}</span>` : '<span class="badge">初回</span>'}
          ${icon('arrow-right', 'ico--sm')}
          ${createStatusBadge(item.next_status, item.next_status_label)}
        </span>
        <span class="small-note">${escapeHtml(item.created_at)}</span>
      </div>
      <div class="small-note">変更者：${escapeHtml(item.changed_by_name || '不明')}</div>
      ${item.note ? `<div class="timeline-note allow-select">${escapeHtml(item.note)}</div>` : ''}
    </article>
  `).join('') : '<p class="small-note">状態の変更履歴はまだありません。</p>';

  return `
    <div class="segmented" role="tablist" aria-label="履歴の種類">
      <button type="button" class="is-active" data-history-tab="revisions" role="tab" aria-selected="true">${icon('history')}提出履歴 ${revisions.length}</button>
      <button type="button" data-history-tab="status" role="tab" aria-selected="false">${icon('activity')}状態変更 ${statusLogs.length}</button>
    </div>
    <div class="timeline-list tab-panel" data-history-panel="revisions">${revisionHtml}</div>
    <div class="timeline-list tab-panel hidden" data-history-panel="status">${statusHtml}</div>
  `;
}

function renderEntryDetail(entry, history = null) {
  const empty = document.getElementById('entry-detail-empty');
  const root = document.getElementById('entry-detail');
  if (!root || !empty) return;

  if (!entry) {
    empty.classList.remove('hidden');
    root.classList.add('hidden');
    root.innerHTML = '';
    return;
  }

  empty.classList.add('hidden');
  root.classList.remove('hidden');

  const statusChoices = Object.entries(STATUS_DEFINITIONS)
    .filter(([status]) => status !== 'all')
    .map(([status, meta]) => `
      <label>
        <input type="radio" name="entry-detail-status" value="${escapeHtml(status)}" ${status === entry.status ? 'checked' : ''}>
        <span class="status-badge ${escapeHtml(meta.className)}">${escapeHtml(meta.label)}</span>
      </label>`)
    .join('');

  const payloadHtml = (entry.payload_preview || []).length ? (entry.payload_preview || []).map((item) => `
    <div>
      <dt>${escapeHtml(item.label)}</dt>
      <dd class="allow-select pre-line">${escapeHtml(item.value || '—')}</dd>
    </div>
  `).join('') : '<p class="small-note">追加項目のデータはありません。</p>';

  const historyHtml = history
    ? renderHistoryBlocks(history)
    : '<div class="stack stack--sm"><span class="skeleton" style="height:16px;width:50%"></span><span class="skeleton" style="height:60px"></span></div>';

  const hasFile = (entry.uploaded_file_count || 0) > 0 || entry.uploaded_original_name;

  root.innerHTML = `
    <div class="fa-detail-head">
      <div class="stack stack--sm">
        <h3>${escapeHtml(entry.organization_name)}</h3>
        <div class="cluster">
          ${createStatusBadge(entry.status, entry.status_label)}
          <span class="chip allow-select">${icon('mail')}${escapeHtml(entry.submitter_email)}</span>
          ${entry.submitted_date ? `<span class="chip">${icon('calendar')}${escapeHtml(entry.submitted_date)}</span>` : ''}
        </div>
      </div>
      <div class="cluster">
        ${hasFile && entry.latest_revision_id ? `<a class="btn btn--sm" href="api/download_revision.php?revision_id=${entry.latest_revision_id}&csrf_token=${encodeURIComponent(csrfToken)}">${icon('download')}最新の添付</a>` : ''}
        <span class="menu-anchor">
          <button type="button" class="btn btn--ghost btn--icon btn--sm" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="その他の操作">${icon('more')}</button>
          <div class="menu" role="menu">
            <button type="button" class="menu__item" id="reload-entry-history-button" data-entry-id="${entry.id}" role="menuitem">${icon('refresh')}履歴を再読込</button>
            ${hasFile ? `<button type="button" class="menu__item menu__item--danger" id="delete-entry-file-button" data-entry-id="${entry.id}" role="menuitem">${icon('paperclip')}提出ファイルを削除</button>` : ''}
            <div class="menu__sep"></div>
            <button type="button" class="menu__item menu__item--danger" id="delete-entry-button" data-entry-id="${entry.id}" role="menuitem">${icon('trash')}回答を削除</button>
          </div>
        </span>
      </div>
    </div>

    <section class="card card--soft">
      <div class="card__body stack">
        <div class="field">
          <span>対応状況</span>
          <div class="fa-status-pick" role="radiogroup" aria-label="対応状況">${statusChoices}</div>
        </div>
        <label class="field">
          <span>管理メモ <span class="opt">管理者のみ表示</span></span>
          <textarea id="entry-detail-note" rows="3" placeholder="対応内容などを記録">${escapeHtml(entry.admin_note || '')}</textarea>
        </label>
        <div class="cluster cluster--between">
          <span class="small-note">提出 ${escapeHtml(entry.created_at)} ・ 更新 ${escapeHtml(entry.updated_at)}${entry.status_updated_by_name ? ` ・ 状態更新 ${escapeHtml(entry.status_updated_by_name)}` : ''}</span>
          <button type="button" class="btn btn--primary btn--sm" id="save-entry-status-button" data-entry-id="${entry.id}">${icon('save')}保存</button>
        </div>
      </div>
    </section>

    <section class="stack stack--sm">
      <h4 class="section-title">回答内容</h4>
      <dl class="dl">${payloadHtml}</dl>
    </section>

    <section class="stack stack--sm">
      <h4 class="section-title">履歴</h4>
      ${historyHtml}
    </section>
  `;
}

function buildEntriesQuery(formId, filters) {
  const params = new URLSearchParams({ form_id: String(formId) });
  Object.entries(filters).forEach(([key, value]) => {
    if (value !== '' && value !== null && typeof value !== 'undefined') {
      params.set(key, String(value));
    }
  });
  return params.toString();
}

function getEntryFilterValues() {
  const form = document.getElementById('entry-filter-form');
  if (!form) {
    return { query: '', status: 'all', date_from: '', date_to: '', limit: '100' };
  }
  return {
    query: form.elements.query.value.trim(),
    status: form.elements.status.value,
    date_from: form.elements.date_from.value,
    date_to: form.elements.date_to.value,
    limit: form.elements.limit.value,
  };
}

function setEntryFilterValues(filters = {}) {
  const form = document.getElementById('entry-filter-form');
  if (!form) return;
  form.elements.query.value = filters.query || '';
  form.elements.status.value = filters.status || 'all';
  form.elements.date_from.value = filters.date_from || '';
  form.elements.date_to.value = filters.date_to || '';
  form.elements.limit.value = String(filters.limit || 100);
}

function populateStatusFilter() {
  const select = document.getElementById('entry-status-filter');
  if (!select) return;
  select.innerHTML = Object.entries(STATUS_DEFINITIONS)
    .map(([status, meta]) => `<option value="${escapeHtml(status)}">${escapeHtml(meta.label)}</option>`)
    .join('');
  select.value = 'all';
}

async function loadForms(selectId = null) {
  const result = await apiGet('api/admin_forms.php');
  const message = document.getElementById('admin-message');
  if (!result.ok) {
    setMessage(message, result.message || 'フォーム一覧の取得に失敗しました。', 'error');
    return;
  }

  clearMessage(message);
  adminState.forms = result.forms || [];
  adminState.folders = result.folders || [];
  const validFolderIds = new Set(adminState.folders.map((folder) => folder.id));
  adminState.expandedFolderIds = new Set(
    Array.from(adminState.expandedFolderIds).filter((id) => id === 0 || validFolderIds.has(id))
  );
  if (!adminState.folderExpansionInitialized) {
    if (adminState.expandedFolderIds.size === 0) {
      adminState.expandedFolderIds.add(0);
      adminState.folders.filter((folder) => !folder.parent_id).forEach((folder) => {
        adminState.expandedFolderIds.add(folder.id);
      });
    }
    adminState.folderExpansionInitialized = true;
  }
  renderOverallStats();

  if (selectId !== null) {
    adminState.activeFormId = selectId;
  } else if (!adminState.forms.some((form) => form.id === adminState.activeFormId)) {
    adminState.activeFormId = adminState.forms[0]?.id || 0;
  }

  const current = getActiveForm();
  if (current) expandFolderPath(current.folder_id);
  refreshFolderSelects();
  setWorkspaceButtonsDisabled(false);

  if (current) {
    renderActiveForm(current);
    switchWorkspaceTab(adminState.activeWorkspaceTab);
    await loadEntries(current.id, null, true);
  } else {
    showNoFormState();
  }
}

async function selectFormById(formId) {
  const nextId = Number(formId);
  const form = adminState.forms.find((item) => item.id === nextId) || null;
  if (!form) return;

  adminState.activeFormId = nextId;
  adminState.entriesResult = null;
  adminState.activeEntryId = 0;
  adminState.activeEntryHistory = null;
  expandFolderPath(form.folder_id);
  renderActiveForm(form);
  // activeWorkspaceTabは変更せず、フォームだけを差し替える。
  switchWorkspaceTab(adminState.activeWorkspaceTab);
  await loadEntries(form.id, null, false);
}

/* ---- 部員名簿フォーム（提出一覧は表示のみ。承認の正本は kintone管理サイト） ---- */
/** フォームの種類（作成時に決めて変えない）に応じて、使わない設定・タブを隠す */
function syncFormTypeVisibility(formType) {
  const isRoster = formType === 'roster';
  const display = document.getElementById('form-type-display');
  if (display) display.textContent = isRoster ? '部員名簿' : '通常のフォーム';
  document.querySelectorAll('[data-roster-only], [data-standard-only]').forEach((node) => {
    const hidden = node.hasAttribute('data-roster-only') ? !isRoster : isRoster;
    node.hidden = hidden;
    // 隠した入力欄は保存しない（基本設定のダイアログの中）
    if (node.closest('.fa-setting-dialog')) {
      node.querySelectorAll('input, select, textarea').forEach((input) => { input.disabled = hidden; });
    }
  });
  if (isRoster && adminState.activeWorkspaceTab === 'fields') switchWorkspaceTab('settings');
}

function setRosterResponsesMode(isRoster) {
  const panel = document.querySelector('[data-workspace-panel="responses"]');
  if (!panel) return;
  document.getElementById('roster-cases-panel')?.classList.toggle('hidden', !isRoster);
  panel.querySelectorAll(':scope > section.card:not(#roster-cases-panel), :scope > .fa-responses').forEach((node) => node.classList.toggle('hidden', isRoster));
}

async function loadRosterCases(form) {
  setRosterResponsesMode(true);
  const listRoot = document.getElementById('roster-cases-list');
  const summary = document.getElementById('roster-cases-summary');
  listRoot.innerHTML = '<div class="empty"><span class="spinner"></span><span>読み込み中…</span></div>';
  let result;
  try {
    result = await apiGet(`api/admin_roster_cases.php?form_id=${encodeURIComponent(form.id)}`);
  } catch (error) {
    result = { ok: false, message: describeApiError(error).message };
  }
  if (!result.ok) {
    listRoot.innerHTML = `<div class="empty"><span>${escapeHtml(result.message || '取得に失敗しました。')}</span></div>`;
    return;
  }
  const c = result.counts || {};
  adminState.entriesResult = {
    entries: [],
    filters: {},
    summary: { total_count: c.total || 0, filtered_count: c.total || 0, status_counts: [{ status: 'new', label: '確認待ち', class: 'status-new', count: c.submitted || 0 }] },
  };
  summary.textContent = `${result.fiscal_year}年度 ・ 提出 ${c.total || 0}団体（確認待ち ${c.submitted || 0} / 差し戻し ${c.returned || 0} / 承認済み ${c.accepted || 0}${c.attention ? ` / 反映の要確認 ${c.attention}` : ''}）。差し戻し・承認は kintone管理サイトで行います。`;
  const tone = (state) => ({ submitted: 'info', returned: 'warning', accepted: 'accent', queued: 'info', running: 'info', applied: 'success', failed: 'danger', conflict: 'warning', unknown: 'warning' }[state] || '');
  const badge = (label, state) => `<span class="badge badge--dot${tone(state) ? ` badge--${tone(state)}` : ''}">${escapeHtml(label)}</span>`;
  const cases = result.cases || [];
  listRoot.innerHTML = cases.length ? cases.map((item) => `
    <div class="list-item">
      <span class="list-item__icon">${icon('users', 'ico--sm')}</span>
      <span class="list-item__main">
        <span class="list-item__title">${escapeHtml(item.group_name)} <span class="mono text-subtle">${escapeHtml(item.group_code)}</span></span>
        <span class="list-item__meta">提出ID ${item.case_id} ・ 第${item.revision_number}版 ・ 最終提出 ${escapeHtml(item.last_submitted_at || '—')}${item.has_draft ? ' ・ 下書きあり' : ''}</span>
      </span>
      <span class="list-item__side">
        ${badge(item.review_label, item.review_state)}
        ${item.review_state === 'accepted' || item.apply_state !== 'not_applicable' ? badge(item.apply_label, item.apply_state) : ''}
        ${item.detail_url ? `<a class="btn btn--sm" href="${escapeHtml(item.detail_url)}" target="_blank" rel="noopener">${icon('external')}kintone管理サイトで確認</a>` : ''}
      </span>
    </div>`).join('') : `<div class="empty"><span class="empty__icon">${icon('inbox')}</span><span>まだ提出はありません。</span></div>`;
  if (!result.kintone_site_base_url) {
    listRoot.insertAdjacentHTML('beforeend', '<p class="small-note">apps/config.php の roster.kintone_site_base_url を設定すると、kintone管理サイトの提出詳細へ直接移動できます。</p>');
  }
  renderOverview(getActiveForm());
}

async function loadEntries(formId, filters = null, preserveActiveEntry = true) {
  const rosterForm = getActiveForm();
  if (rosterForm && rosterForm.id === formId && rosterForm.settings?.form_type === 'roster') {
    await loadRosterCases(rosterForm);
    return;
  }
  setRosterResponsesMode(false);
  const activeFilters = filters || getEntryFilterValues();
  const queryString = buildEntriesQuery(formId, activeFilters);
  const result = await apiGet(`api/admin_entries.php?${queryString}`);
  if (!result.ok) {
    document.getElementById('entry-summary').textContent = result.message || '回答一覧の取得に失敗しました。';
    renderEntrySummaryBlock({ total_count: 0, filtered_count: 0, status_counts: [] });
    renderEntryList([]);
    return;
  }

  adminState.entriesResult = result;
  setEntryFilterValues(result.filters || activeFilters);
  renderEntrySummaryBlock(result.summary || {});
  renderEntryList(result.entries || []);
  renderSelectedFormSidebar(getActiveForm());
  renderOverview(getActiveForm());

  const entries = result.entries || [];
  if (!entries.length) {
    adminState.activeEntryId = 0;
    adminState.activeEntryHistory = null;
    renderEntryDetail(null);
    return;
  }

  const existingSelection = preserveActiveEntry ? adminState.activeEntryId : 0;
  const nextEntry = entries.find((entry) => entry.id === existingSelection) || entries[0];
  adminState.activeEntryId = nextEntry.id;
  renderEntryList(entries);
  await selectEntry(nextEntry.id, false);
}

async function selectEntry(entryId, scrollIntoView = true) {
  const entries = adminState.entriesResult?.entries || [];
  const entry = entries.find((item) => item.id === entryId) || null;
  adminState.activeEntryId = entryId;
  renderEntryList(entries);
  renderEntryDetail(entry, null);
  adminState.activeEntryHistory = null;

  if (!entry) {
    return;
  }

  if (scrollIntoView) {
    document.querySelector(`[data-entry-card="${entryId}"]`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }

  const result = await apiGet(`api/admin_entry_history.php?submission_id=${entryId}`);
  if (!result.ok) {
    renderEntryDetail(entry, { revisions: [], status_logs: [] });
    return;
  }

  adminState.activeEntryHistory = result.history || { revisions: [], status_logs: [] };
  renderEntryDetail(entry, adminState.activeEntryHistory);
}

async function saveCurrentEntryStatus(entryId) {
  const statusInput = document.querySelector('input[name="entry-detail-status"]:checked');
  const noteInput = document.getElementById('entry-detail-note');
  if (!statusInput || !noteInput) return;
  const button = document.getElementById('save-entry-status-button');
  button?.classList.add('is-loading');

  let result;
  try {
    result = await apiPost('api/admin_entry_status.php', {
      submission_id: Number(entryId),
      status: statusInput.value,
      admin_note: noteInput.value,
    });
  } catch (error) {
    button?.classList.remove('is-loading');
    showFlashMessage(describeApiError(error).message, 'error', { title: '保存できませんでした', duration: 5200 });
    return;
  }

  if (!result.ok) {
    button?.classList.remove('is-loading');
    showFlashMessage(result.message || '状態更新に失敗しました。', 'error', { title: '保存できませんでした', duration: 5200 });
    return;
  }

  showFlashMessage(result.message || '対応状況を保存しました。', 'success', { title: '保存しました', duration: 2600 });
  await loadEntries(adminState.activeFormId, getEntryFilterValues(), true);
  await selectEntry(Number(entryId), false);
}

async function deleteCurrentEntryFile(entryId) {
  const entries = adminState.entriesResult?.entries || [];
  const entry = entries.find((item) => item.id === Number(entryId)) || null;

  if (!entry) {
    showFlashMessage('削除対象の回答が見つかりません。', 'error', { title: '削除できませんでした' });
    return;
  }

  if (!entry.uploaded_original_name) {
    showFlashMessage('この回答には提出ファイルがありません。', 'info', { title: '削除対象なし' });
    return;
  }

  const confirmed = await UI.confirm({
    title: '提出ファイルを削除しますか？',
    message: `「${entry.uploaded_original_name}」を削除します。\n回答内容は残りますが、ファイルは元に戻せません。`,
    okText: '削除する',
    tone: 'danger',
  });
  if (!confirmed) return;

  const result = await apiPost('api/admin_submission_delete.php', {
    action: 'delete_file',
    submission_id: Number(entryId),
  });

  if (!result.ok) {
    showFlashMessage(result.message || '提出ファイルの削除に失敗しました。', 'error', {
      title: '削除できませんでした',
      duration: 5200,
    });
    return;
  }

  showFlashMessage(result.message || '提出ファイルを削除しました。', 'success', {
    title: '提出ファイルを削除しました',
    duration: 3600,
  });

  await loadEntries(adminState.activeFormId, getEntryFilterValues(), true);
  await selectEntry(Number(entryId), false);
}

async function deleteCurrentEntry(entryId) {
  const entries = adminState.entriesResult?.entries || [];
  const entry = entries.find((item) => item.id === Number(entryId)) || null;

  if (!entry) {
    showFlashMessage('削除対象の回答が見つかりません。', 'error', { title: '削除できませんでした' });
    return;
  }

  const confirmed = await UI.confirm({
    title: 'この回答を削除しますか？',
    message: `${entry.organization_name}（${entry.submitter_email}）\n回答内容・更新履歴・状態ログ・提出ファイルを削除します。この操作は元に戻せません。`,
    okText: '削除する',
    tone: 'danger',
  });
  if (!confirmed) return;

  const result = await apiPost('api/admin_submission_delete.php', {
    action: 'delete_submission',
    submission_id: Number(entryId),
  });

  if (!result.ok) {
    showFlashMessage(result.message || '回答の削除に失敗しました。', 'error', {
      title: '削除できませんでした',
      duration: 5200,
    });
    return;
  }

  showFlashMessage(result.message || '回答を削除しました。', 'success', {
    title: '回答を削除しました',
    duration: 3600,
  });

  adminState.activeEntryId = 0;
  adminState.activeEntryHistory = null;
  await loadEntries(adminState.activeFormId, getEntryFilterValues(), false);
}

// 4月始まりの年度（例：2027年3月は 2026年度）
function currentFiscalYear(now = new Date()) {
  return now.getMonth() >= 3 ? now.getFullYear() : now.getFullYear() - 1;
}

// ダイアログは共通 UI のモーション付きモーダルで開閉する
function openAdminDialog(dialogId) {
  return UI.openModal(dialogId, { focus: '[data-autofocus]' });
}

function closeAdminDialog(dialogId) {
  return UI.closeModal(dialogId);
}

function syncNewFormCreationMode() {
  const form = document.getElementById('new-form-dialog-form');
  const copyField = document.getElementById('copy-source-field');
  const submitButton = document.getElementById('create-form-confirm-button');
  if (!form || !copyField || !submitButton) return;
  const mode = form.elements.creation_mode.value;
  copyField.classList.toggle('hidden', mode !== 'copy');
  document.getElementById('new-form-type-field')?.classList.toggle('hidden', mode === 'copy');
  // 空の部員名簿フォームは、対象年度を決めてから作る
  const needsYear = mode === 'blank' && form.elements.form_type.value === 'roster';
  document.getElementById('new-form-roster-year-field')?.classList.toggle('hidden', !needsYear);
  form.elements.roster_fiscal_year.disabled = !needsYear;
  form.elements.roster_fiscal_year.required = needsYear;
  const source = adminState.forms.find((item) => item.id === Number(form.elements.source_form_id.value || 0));
  const hint = document.getElementById('copy-source-type-hint');
  if (hint) {
    const type = source?.settings?.form_type === 'roster' ? '部員名簿' : '通常のフォーム';
    hint.textContent = `回答・履歴・ファイルはコピーされません。コピーは非公開で、コピー元と同じ種類（${type}）で作成されます。`;
  }
  submitButton.textContent = mode === 'copy' ? '非公開でコピー' : '非公開で作成';
}

function openNewFormDialog() {
  const form = document.getElementById('new-form-dialog-form');
  if (!form) return;
  form.reset();
  clearMessage(document.getElementById('new-form-dialog-message'));

  const activeForm = getActiveForm();
  const folderSelect = form.elements.folder_id;
  folderSelect.innerHTML = buildFolderOptions(activeForm?.folder_id || null);
  folderSelect.value = activeForm?.folder_id ? String(activeForm.folder_id) : '';

  const sourceSelect = form.elements.source_form_id;
  sourceSelect.innerHTML = adminState.forms.map((item) => (
    `<option value="${item.id}">${escapeHtml(getFolderPath(item.folder_id) + ' / ' + item.name)}</option>`
  )).join('');
  if (activeForm) sourceSelect.value = String(activeForm.id);

  const copyModeInput = form.querySelector('input[name="creation_mode"][value="copy"]');
  if (copyModeInput) copyModeInput.disabled = adminState.forms.length === 0;
  form.elements.roster_fiscal_year.value = String(currentFiscalYear());
  syncNewFormCreationMode();
  openAdminDialog('new-form-dialog');
  window.setTimeout(() => form.elements.name.focus(), 0);
}

async function submitNewFormDialog(event) {
  event.preventDefault();
  const form = event.currentTarget;
  const message = document.getElementById('new-form-dialog-message');
  const name = form.elements.name.value.trim();
  const folderId = Number(form.elements.folder_id.value || 0) || null;
  if (!name) {
    setMessage(message, 'フォーム名を入力してください。', 'error');
    return;
  }

  // 空のフォームもコピーも、その場で非公開のフォームとして作り、基本設定タブで開く
  const isCopy = form.elements.creation_mode.value === 'copy';
  let payload;
  if (isCopy) {
    const sourceFormId = Number(form.elements.source_form_id.value || 0);
    if (!sourceFormId) {
      setMessage(message, 'コピー元のフォームを選択してください。', 'error');
      return;
    }
    payload = { action: 'copy', source_form_id: sourceFormId, name, folder_id: folderId };
  } else {
    const formType = form.elements.form_type.value === 'roster' ? 'roster' : 'standard';
    payload = {
      action: 'create',
      name,
      folder_id: folderId,
      form_type: formType,
      roster_fiscal_year: formType === 'roster' ? (Number(form.elements.roster_fiscal_year.value || 0) || '') : '',
    };
  }

  const submitButton = document.getElementById('create-form-confirm-button');
  submitButton.disabled = true;
  setMessage(message, isCopy ? 'フォームをコピーしています...' : 'フォームを作成しています...', 'info');
  try {
    const result = await apiPost('api/admin_forms.php', payload);
    if (!result.ok) {
      setMessage(message, result.message || (isCopy ? 'フォームのコピーに失敗しました。' : 'フォームの作成に失敗しました。'), 'error');
      return;
    }
    adminState.forms = result.forms || [];
    adminState.folders = result.folders || adminState.folders;
    refreshFolderSelects();
    closeAdminDialog('new-form-dialog');
    adminState.activeWorkspaceTab = 'settings';
    await selectFormById(result.form.id);
    renderOverallStats();
    showFlashMessage(result.message || (isCopy ? 'フォームをコピーしました。' : 'フォームを作成しました。'), 'success', {
      title: isCopy ? 'コピーを作成しました' : 'フォームを作成しました',
      duration: 4800,
    });
  } catch (error) {
    setMessage(message, error?.message || '通信に失敗しました。時間をおいて再度お試しください。', 'error');
  } finally {
    submitButton.disabled = false;
  }
}

function openFolderDialog(folder = null) {
  const form = document.getElementById('folder-editor');
  if (!form) return;
  form.reset();
  clearMessage(document.getElementById('folder-dialog-message'));
  form.elements.id.value = folder?.id || 0;
  form.elements.name.value = folder?.name || '';
  form.elements.sort_order.value = folder?.sort_order ?? 0;

  const excludedIds = folder ? getFolderDescendantIds(folder.id) : new Set();
  const parentSelect = form.elements.parent_id;
  parentSelect.innerHTML = buildFolderOptions(folder?.parent_id || null, '最上位', excludedIds);
  parentSelect.value = folder?.parent_id ? String(folder.parent_id) : '';

  document.getElementById('folder-dialog-title').textContent = folder ? 'フォルダーを編集' : 'フォルダーを作成';
  document.getElementById('delete-folder-button').classList.toggle('hidden', !folder);
  openAdminDialog('folder-dialog');
  window.setTimeout(() => form.elements.name.focus(), 0);
}

async function submitFolderDialog(event) {
  event.preventDefault();
  const form = event.currentTarget;
  const message = document.getElementById('folder-dialog-message');
  const folder = {
    id: Number(form.elements.id.value || 0),
    name: form.elements.name.value.trim(),
    parent_id: Number(form.elements.parent_id.value || 0) || null,
    sort_order: Number(form.elements.sort_order.value || 0),
  };
  setMessage(message, '保存しています...', 'info');
  try {
    const result = await apiPost('api/admin_form_folders.php', { action: 'save', folder });
    if (!result.ok) {
      setMessage(message, result.message || 'フォルダーを保存できませんでした。', 'error');
      return;
    }
    adminState.folders = result.folders || [];
    adminState.expandedFolderIds.add(result.folder.id);
    if (result.folder.parent_id) adminState.expandedFolderIds.add(result.folder.parent_id);
    persistExpandedFolders();
    refreshFolderSelects();
    renderFormList();
    closeAdminDialog('folder-dialog');
    showFlashMessage(result.message || 'フォルダーを保存しました。', 'success', { title: 'フォルダーを更新しました' });
  } catch (error) {
    setMessage(message, error?.message || '通信に失敗しました。時間をおいて再度お試しください。', 'error');
  }
}

async function deleteFolderFromDialog() {
  const form = document.getElementById('folder-editor');
  const folderId = Number(form?.elements?.id?.value || 0);
  const folder = getFolder(folderId);
  if (!folder) return;
  const ok = await UI.confirm({
    title: 'フォルダーを削除しますか？',
    message: `空のフォルダー「${folder.name}」を削除します。`,
    okText: '削除する',
    tone: 'danger',
  });
  if (!ok) return;

  const message = document.getElementById('folder-dialog-message');
  setMessage(message, '削除しています...', 'info');
  try {
    const result = await apiPost('api/admin_form_folders.php', { action: 'delete', folder_id: folderId });
    if (!result.ok) {
      setMessage(message, result.message || 'フォルダーを削除できませんでした。', 'error');
      return;
    }
    adminState.folders = result.folders || [];
    adminState.expandedFolderIds.delete(folderId);
    persistExpandedFolders();
    refreshFolderSelects();
    renderFormList();
    closeAdminDialog('folder-dialog');
    showFlashMessage(result.message || 'フォルダーを削除しました。', 'success', { title: 'フォルダーを削除しました' });
  } catch (error) {
    setMessage(message, error?.message || '通信に失敗しました。時間をおいて再度お試しください。', 'error');
  }
}

function buildCsvUrl() {
  if (!adminState.activeFormId) return '';
  const query = buildEntriesQuery(adminState.activeFormId, getEntryFilterValues());
  const params = new URLSearchParams(query);
  params.set('csrf_token', csrfToken);
  return `api/export_csv.php?${params.toString()}`;
}

function buildLatestAttachmentsUrl() {
  if (!adminState.activeFormId) return '';
  const filters = getEntryFilterValues();
  const query = buildEntriesQuery(adminState.activeFormId, {
    query: filters.query,
    status: filters.status,
    date_from: filters.date_from,
    date_to: filters.date_to,
  });
  const params = new URLSearchParams(query);
  params.set('csrf_token', csrfToken);
  return `api/download_latest_attachments.php?${params.toString()}`;
}

// 配布資料のダイアログの中の案内（ファイルの追加・削除は「保存」とは別に、その場で反映する）
function setDistributionFilesNote(text = '', tone = '') {
  const note = document.getElementById('distribution-files-note');
  if (!note) return;
  note.textContent = text || 'ファイルの追加・削除は「保存」を押さなくても、その場で反映されます。';
  note.classList.toggle('is-done', tone === 'success');
  note.classList.toggle('is-error', tone === 'error');
}

// 配布ファイルのアップロード（複数可）。結果はダイアログの中に出す（トーストはダイアログの後ろに隠れるため）
async function uploadDistributionFile() {
  const activeForm = getActiveForm();
  const fileInput = document.getElementById('distribution-file-input');
  if (!activeForm?.id) return;
  if (!fileInput?.files?.length) {
    setDistributionFilesNote('アップロードするファイルを選んでください。', 'error');
    return;
  }

  const button = document.getElementById('upload-distribution-files-button');
  const formData = new FormData();
  formData.set('form_id', String(activeForm.id));
  Array.from(fileInput.files).forEach((file) => formData.append('distribution_files[]', file));
  if (button) { button.disabled = true; button.classList.add('is-loading'); }
  try {
    const result = await apiPostForm('api/admin_upload_distribution_files.php', formData, { timeoutMs: 180000 });
    if (!result.ok) {
      setDistributionFilesNote(result.message || '配布ファイルの保存に失敗しました。', 'error');
      return;
    }
    fileInput.value = '';
    mergeUpdatedForm(result);
    setDistributionFilesNote(`${result.message || '配布ファイルを追加しました。'}「保存」を押さなくても、すでに反映されています。`, 'success');
  } catch (error) {
    setDistributionFilesNote(describeApiError(error).message, 'error');
  } finally {
    if (button) { button.disabled = false; button.classList.remove('is-loading'); }
  }
}

async function deleteDistributionFile(fileId) {
  const activeForm = getActiveForm();
  if (!activeForm?.id || !fileId) return;
  const ok = await UI.confirm({
    title: '配布ファイルを削除しますか？',
    message: '利用者画面からもダウンロードできなくなります。「保存」を押さなくても、すぐに削除されます。',
    okText: '削除する',
    tone: 'danger',
  });
  if (!ok) return;

  const formData = new FormData();
  formData.set('form_id', String(activeForm.id));
  formData.set('file_id', String(fileId));
  try {
    const result = await apiPostForm('api/admin_delete_distribution_file.php', formData);
    if (!result.ok) {
      setDistributionFilesNote(result.message || '配布ファイルの削除に失敗しました。', 'error');
      return;
    }
    mergeUpdatedForm(result);
    setDistributionFilesNote(`${result.message || '配布ファイルを削除しました。'}「保存」を押さなくても、すでに反映されています。`, 'success');
    // 押した削除ボタンは一覧の描き直しで消えるので、ダイアログの中のファイル選択へ移す
    if (!document.activeElement || document.activeElement === document.body) {
      document.getElementById('distribution-file-input')?.focus({ preventScroll: true });
    }
  } catch (error) {
    setDistributionFilesNote(describeApiError(error).message, 'error');
  }
}

function bindEvents() {
  document.querySelectorAll('[data-workspace-tab]').forEach((button) => {
    button.addEventListener('click', () => {
      switchWorkspaceTab(button.dataset.workspaceTab);
    });
  });

  document.querySelectorAll('[data-switch-workspace]').forEach((button) => {
    button.addEventListener('click', () => {
      switchWorkspaceTab(button.dataset.switchWorkspace);
    });
  });

  // 基本設定のボタン（描き直すので委譲で受ける）と、概要の「編集」から設定のダイアログを開く
  document.addEventListener('click', (event) => {
    const opener = event.target instanceof Element ? event.target.closest('[data-open-settings]') : null;
    if (opener) openSettingsDialog(opener.dataset.openSettings);
  });
  bindSettingsDialogs();

  document.getElementById('form-search')?.addEventListener('input', (event) => {
    adminState.formSearch = event.target.value;
    if (formOrganizationSearchController) {
      formOrganizationSearchController.update(adminState.formSearch);
    } else {
      renderFormList();
    }
  });

  document.getElementById('new-form-button')?.addEventListener('click', openNewFormDialog);
  document.getElementById('new-folder-button')?.addEventListener('click', () => openFolderDialog());
  document.getElementById('expand-all-folders-button')?.addEventListener('click', () => {
    const allFolderIds = [0, ...adminState.folders.map((folder) => folder.id)];
    const allExpanded = allFolderIds.every((id) => adminState.expandedFolderIds.has(id));
    adminState.expandedFolderIds = allExpanded ? new Set() : new Set(allFolderIds);
    persistExpandedFolders();
    renderFormList();
  });

  document.querySelectorAll('[data-close-dialog]').forEach((button) => {
    button.addEventListener('click', () => closeAdminDialog(button.dataset.closeDialog));
  });
  document.getElementById('new-form-dialog-form')?.addEventListener('change', (event) => {
    if (['creation_mode', 'source_form_id', 'form_type'].includes(event.target.name)) syncNewFormCreationMode();
  });
  document.getElementById('new-form-dialog-form')?.addEventListener('submit', submitNewFormDialog);
  document.getElementById('folder-editor')?.addEventListener('submit', submitFolderDialog);
  document.getElementById('delete-folder-button')?.addEventListener('click', deleteFolderFromDialog);

  document.getElementById('delete-form-button')?.addEventListener('click', async () => {
    const form = getActiveForm();
    const message = document.getElementById('admin-message');
    if (!form || !form.id) {
      showFlashMessage('削除するフォームを選択してください。', 'info', { title: 'フォーム未選択' });
      return;
    }
    const confirmed = await UI.confirm({
      title: 'フォームを削除しますか？',
      message: `「${form.name}」と、その回答一覧・履歴・状態ログを削除します。この操作は元に戻せません。`,
      okText: '削除する',
      tone: 'danger',
    });
    if (!confirmed) return;

    clearMessage(message);
    const deleteButton = document.getElementById('delete-form-button');
    deleteButton?.classList.add('is-loading');
    const result = await apiPost('api/admin_forms.php', {
      action: 'delete',
      form_id: form.id,
    }).catch((error) => ({ ok: false, message: describeApiError(error).message }));
    deleteButton?.classList.remove('is-loading');
    if (!result.ok) {
      showFlashMessage(result.message || '削除に失敗しました。', 'error', { title: '削除できませんでした' });
      return;
    }

    adminState.forms = result.forms || [];
    adminState.folders = result.folders || adminState.folders;
    adminState.activeFormId = adminState.forms[0]?.id || 0;
    renderOverallStats();
    refreshFolderSelects();

    if (adminState.activeFormId > 0) {
      await selectFormById(adminState.activeFormId);
    } else {
      showNoFormState();
    }

    showFlashMessage(result.message || 'フォームを削除しました。', 'success', { title: 'フォームを削除しました', duration: 3600 });
  });

  document.getElementById('add-field-button')?.addEventListener('click', () => {
    const list = document.getElementById('field-builder-list');
    list.appendChild(fieldRowDataToHtml());
    const added = list.lastElementChild;
    added?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    window.setTimeout(() => added?.querySelector('[data-field="field_label"]')?.focus({ preventScroll: true }), 260);
  });

  const fieldList = document.getElementById('field-builder-list');
  fieldList?.addEventListener('click', async (event) => {
    const removeButton = event.target.closest('[data-remove-field]');
    if (removeButton) {
      const card = removeButton.closest('[data-field-row]');
      const label = card?.querySelector('[data-field="field_label"]')?.value.trim();
      const ok = await UI.confirm({
        title: 'この項目を削除しますか？',
        message: `「${label || '新しい項目'}」を一覧から外します。「項目を保存」を押すまで確定しません。`,
        okText: '削除する',
        tone: 'danger',
      });
      if (!ok || !card) return;
      card.classList.add('is-removing');
      window.setTimeout(() => card.remove(), 260);
      return;
    }
    const moveButton = event.target.closest('[data-move-field]');
    if (moveButton) {
      const card = moveButton.closest('[data-field-row]');
      if (!card) return;
      const up = moveButton.dataset.moveField === 'up';
      const sibling = up ? card.previousElementSibling : card.nextElementSibling;
      if (!sibling) return;
      if (up) sibling.before(card); else sibling.after(card);
      card.animate?.([{ transform: 'scale(.98)', opacity: 0.6 }, { transform: 'none', opacity: 1 }], { duration: 260, easing: 'cubic-bezier(.16,1,.3,1)' });
      moveButton.focus();
    }
  });
  fieldList?.addEventListener('input', (event) => syncFieldCard(event.target.closest('[data-field-row]')));
  fieldList?.addEventListener('change', (event) => syncFieldCard(event.target.closest('[data-field-row]')));

  document.getElementById('form-list')?.addEventListener('click', async (event) => {
    const editButton = event.target.closest('[data-edit-folder]');
    if (editButton) {
      openFolderDialog(getFolder(Number(editButton.dataset.editFolder)));
      return;
    }
    const toggleButton = event.target.closest('[data-toggle-folder]');
    if (toggleButton) {
      const folderId = Number(toggleButton.dataset.toggleFolder);
      if (adminState.expandedFolderIds.has(folderId)) {
        adminState.expandedFolderIds.delete(folderId);
      } else {
        adminState.expandedFolderIds.add(folderId);
      }
      persistExpandedFolders();
      renderFormList();
      return;
    }
    const button = event.target.closest('[data-select-form]');
    if (!button) return;
    await selectFormById(button.dataset.selectForm);
  });

  document.getElementById('refresh-entries-button')?.addEventListener('click', async () => {
    if (!adminState.activeFormId) return;
    await loadEntries(adminState.activeFormId, null, true);
  });

  document.getElementById('refresh-roster-cases-button')?.addEventListener('click', async () => {
    if (!adminState.activeFormId) return;
    await loadEntries(adminState.activeFormId, null, true);
  });

  document.getElementById('entry-filter-form')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!adminState.activeFormId) return;
    await loadEntries(adminState.activeFormId, getEntryFilterValues(), false);
  });

  document.getElementById('reset-filter-button')?.addEventListener('click', async () => {
    setEntryFilterValues({ query: '', status: 'all', date_from: '', date_to: '', limit: 100 });
    if (!adminState.activeFormId) return;
    await loadEntries(adminState.activeFormId, getEntryFilterValues(), false);
  });

  document.getElementById('export-csv-button')?.addEventListener('click', () => {
    const url = buildCsvUrl();
    if (!url) {
      showFlashMessage('フォームを選択してください。', 'info', { title: 'フォーム未選択' });
      return;
    }
    window.location.href = url;
  });

  document.getElementById('download-latest-attachments-button')?.addEventListener('click', async (event) => {
    const url = buildLatestAttachmentsUrl();
    if (!url) {
      showFlashMessage('フォームを選択してください。', 'info', { title: 'フォーム未選択' });
      return;
    }
    const button = event.currentTarget;
    button.disabled = true;
    try {
      const filename = await downloadBinaryFile(url, 'latest_attachments.zip');
      showFlashMessage(`${filename} のダウンロードを開始しました。`, 'success', {
        title: '最新添付をまとめて取得',
        duration: 3800,
      });
    } catch (error) {
      showFlashMessage(error.message || '一括ダウンロードに失敗しました。', 'error', {
        title: 'ZIPを作成できませんでした',
        duration: 6200,
      });
    } finally {
      button.disabled = false;
    }
  });

  const applyStatusFilter = async (status) => {
    const select = document.getElementById('entry-status-filter');
    if (!select || !adminState.activeFormId) return;
    select.value = select.value === status ? 'all' : status;
    switchWorkspaceTab('responses');
    await loadEntries(adminState.activeFormId, getEntryFilterValues(), false);
  };
  ['entry-status-summary', 'overview-status-summary'].forEach((id) => {
    document.getElementById(id)?.addEventListener('click', (event) => {
      const card = event.target.closest('[data-status-filter]');
      if (card) applyStatusFilter(card.dataset.statusFilter);
    });
  });

  document.getElementById('entry-list')?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-select-entry]');
    if (!button) return;
    await selectEntry(Number(button.dataset.selectEntry));
  });

  document.getElementById('entry-detail')?.addEventListener('click', async (event) => {
    const historyTab = event.target.closest('[data-history-tab]');
    if (historyTab) {
      const detailRoot = document.getElementById('entry-detail');
      detailRoot.querySelectorAll('[data-history-tab]').forEach((b) => {
        const on = b === historyTab;
        b.classList.toggle('is-active', on);
        b.setAttribute('aria-selected', on ? 'true' : 'false');
      });
      detailRoot.querySelectorAll('[data-history-panel]').forEach((panel) => {
        panel.classList.toggle('hidden', panel.dataset.historyPanel !== historyTab.dataset.historyTab);
      });
      return;
    }
    const saveButton = event.target.closest('#save-entry-status-button');
    if (saveButton) {
      await saveCurrentEntryStatus(Number(saveButton.dataset.entryId));
      return;
    }
    const reloadButton = event.target.closest('#reload-entry-history-button');
    if (reloadButton) {
      await selectEntry(Number(reloadButton.dataset.entryId), false);
    }
    const deleteFileButton = event.target.closest('#delete-entry-file-button');
    if (deleteFileButton) {
      await deleteCurrentEntryFile(Number(deleteFileButton.dataset.entryId));
      return;
    }

    const deleteEntryButton = event.target.closest('#delete-entry-button');
    if (deleteEntryButton) {
      await deleteCurrentEntry(Number(deleteEntryButton.dataset.entryId));
      return;
    }
  });

  document.getElementById('upload-distribution-files-button')?.addEventListener('click', uploadDistributionFile);
  document.getElementById('distribution-file-status')?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-delete-distribution-file]');
    if (button) await deleteDistributionFile(button.dataset.deleteDistributionFile || '');
  });

  // Ctrl+K / "/" でフォーム検索を開く
  document.addEventListener('keydown', (event) => {
    const active = document.activeElement;
    const typing = active && (['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName) || active.isContentEditable);
    const isShortcut = ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') || (event.key === '/' && !typing);
    if (!isShortcut) return;
    // ダイアログを開いている間は、後ろの検索欄を開かない
    if (document.querySelector('dialog[open]')) return;
    event.preventDefault();
    const shell = document.querySelector('.app-shell');
    if (window.matchMedia('(max-width: 1023px)').matches) shell?.classList.add('is-nav-open');
    const wrap = document.getElementById('form-search-toggle');
    if (wrap && typeof wrap.__open === 'function') wrap.__open(true);
    else document.getElementById('form-search')?.focus();
  });

  // 追加項目タブの保存。追加項目だけを保存し、基本設定には触れない
  document.getElementById('fields-editor')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = getActiveForm();
    const message = document.getElementById('admin-message');
    if (!form?.id) {
      showFlashMessage('追加項目を保存するフォームを選択してください。', 'info', { title: 'フォーム未選択' });
      return;
    }

    const submitButtons = Array.from(event.currentTarget.querySelectorAll('button[type="submit"]'));
    const submitter = event.submitter || submitButtons[0];
    submitter?.classList.add('is-loading');
    submitButtons.forEach((b) => { b.disabled = true; });
    clearMessage(message);
    let result;
    try {
      result = await apiPost('api/admin_forms.php', { action: 'save_fields', form_id: form.id, fields: collectFields() });
    } catch (error) {
      result = { ok: false, message: describeApiError(error).message };
    } finally {
      submitter?.classList.remove('is-loading');
      submitButtons.forEach((b) => { b.disabled = false; });
    }
    if (!result.ok) {
      setMessage(message, result.message || '保存に失敗しました。', 'error');
      showFlashMessage(result.message || '保存に失敗しました。', 'error', { title: '保存できませんでした' });
      return;
    }

    showFlashMessage(result.message || '追加項目を保存しました。', 'success', { title: '追加項目を更新しました', duration: 3200 });
    mergeUpdatedForm(result);
    fillFieldsEditor(getActiveForm());
    await loadEntries(form.id, null, false);
  });
}

function initAdminPage() {
  try {
    window.localStorage.removeItem(RETIRED_RECENT_FORMS_STORAGE_KEY);
  } catch (error) {
    // 保存領域を使えない環境では何もしない
  }
  populateStatusFilter();
  formOrganizationSearchController = createFormOrganizationSearchController();
  bindEvents();
  bindFormHoverTooltips();
  bindFormContextMenu();
  switchWorkspaceTab(adminState.activeWorkspaceTab);
  loadForms();
}

initAdminPage();
