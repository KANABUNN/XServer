// kintone管理（確認ダイアログ・トースト・タブなどは共通 UI が担当）
(function () {
  'use strict';

  // 行クリックで詳細へ
  document.querySelectorAll('tr[data-href]').forEach(function (row) {
    row.addEventListener('click', function (event) {
      if (event.target.closest('a, button, input, select, label, form, .menu')) return;
      window.location.href = row.dataset.href;
    });
  });

  // 「すべて選択」と選択件数
  var updateCount = function (form) {
    var out = form && form.querySelector('[data-selected-count]');
    if (!out) return;
    var all = form.querySelectorAll('tbody input[type="checkbox"]:not(:disabled)');
    var checked = Array.prototype.filter.call(all, function (c) { return c.checked; }).length;
    out.textContent = all.length ? '（' + checked + '件選択中）' : '';
  };
  document.querySelectorAll('[data-check-all]').forEach(function (master) {
    var form = master.closest('form');
    var name = master.dataset.checkAll;
    var boxes = function (visibleOnly) {
      return Array.prototype.filter.call(form.querySelectorAll('input[type="checkbox"][name="' + name + '"]'), function (c) {
        return !c.disabled && (!visibleOnly || !c.closest('tr').hidden);
      });
    };
    var sync = function () {
      var list = boxes(true);
      var checked = list.filter(function (c) { return c.checked; }).length;
      master.checked = list.length > 0 && checked === list.length;
      master.indeterminate = checked > 0 && checked < list.length;
      updateCount(form);
    };
    master.addEventListener('change', function () {
      boxes(true).forEach(function (c) { c.checked = master.checked; });
      sync();
    });
    form.addEventListener('change', function (event) { if (event.target !== master) sync(); });
    form.addEventListener('kt:filtered', sync);
    sync();
  });

  // 一覧の文字での絞り込み（行の data-filter-text に含まれるか）
  document.querySelectorAll('input[data-table-filter]').forEach(function (input) {
    var scope = input.closest('form') || document;
    var apply = function () {
      var q = input.value.trim().toLowerCase();
      scope.querySelectorAll('tbody tr[data-filter-text]').forEach(function (tr) {
        tr.hidden = q !== '' && tr.dataset.filterText.toLowerCase().indexOf(q) === -1;
      });
      scope.dispatchEvent(new CustomEvent('kt:filtered'));
    };
    input.addEventListener('input', apply);
    // 絞り込み欄での Enter はフォームを送信しない
    input.addEventListener('keydown', function (event) { if (event.key === 'Enter') event.preventDefault(); });
  });

  // 役員の書込み対象のまとめて指定：フォーム・範囲・選択に合わせて件数を数え直し、確認ダイアログの文面にも入れる
  document.querySelectorAll('form[data-bulk-target]').forEach(function (form) {
    var select = form.querySelector('select[name="form_id"]');
    var list = form.querySelector('[data-bulk-list]');
    var submit = form.querySelector('[type="submit"]');
    var selectedOut = form.querySelector('[data-bulk-selected]');
    var rows = Array.prototype.slice.call(form.querySelectorAll('tbody tr[data-code]'));
    var setCount = function (key, n) {
      var el = form.querySelector('[data-bulk-count="' + key + '"]');
      if (el) el.textContent = String(n);
    };
    var update = function () {
      var checkedScope = form.querySelector('input[name="scope"]:checked');
      var scope = checkedScope ? checkedScope.value : 'all';
      var option = select.options[select.selectedIndex];
      var formId = Number(select.value || 0);
      var year = Number(option ? option.dataset.year : 0);
      var counts = { 'new': 0, 'switch': 0, same: 0, pending: 0, total: 0 };
      if (list) list.hidden = scope !== 'selected';
      rows.forEach(function (tr) {
        var box = tr.querySelector('input[type="checkbox"]');
        if (scope !== 'all' && !(box && box.checked)) return;
        var curForm = Number(tr.dataset.form || 0);
        var curYear = Number(tr.dataset.year || 0);
        var kind = curForm <= 0 ? 'new' : (curForm === formId && curYear === year ? 'same' : 'switch');
        counts.total++;
        counts[kind]++;
        if (kind !== 'same' && tr.dataset.pending === '1') counts.pending++;
      });
      ['new', 'switch', 'same', 'pending'].forEach(function (key) { setCount(key, counts[key]); });
      var changes = counts['new'] + counts['switch'];
      if (submit) submit.disabled = changes === 0;
      if (selectedOut) {
        selectedOut.textContent = scope === 'selected'
          ? (counts.total ? counts.total + '団体を選択中' : '団体を選んでください')
          : (changes === 0 ? 'すべて指定済みです' : '');
      }
      var target = scope === 'all' ? '団体一覧の全団体（' + counts.total + '団体）' : '選んだ ' + counts.total + '団体';
      var name = option ? (option.dataset.name || '') : '';
      var message = '「' + name + '」（' + year + '年度）の役員の書込み対象に、' + target + 'を指定します。\n'
        + '・新しく指定：' + counts['new'] + '団体\n'
        + '・別のフォーム・年度から切り替え：' + counts['switch'] + '団体\n'
        + '・変更なし（指定済み）：' + counts.same + '団体（何もしません）\n';
      if (counts.pending > 0) message += '・処理待ちの役員の反映が止まる：' + counts.pending + '団体（accept し直しが必要）\n';
      message += '指定した団体の accept で、ID22（登録者）と ID21（役員台帳）へ書き込むようになります。';
      form.setAttribute('data-confirm', message);
    };
    form.addEventListener('change', update);
    update();
  });

  // 差分のリスク絞り込み
  document.querySelectorAll('[data-risk-filter]').forEach(function (group) {
    var form = group.closest('form') || document;
    group.addEventListener('click', function (event) {
      var button = event.target.closest('button[data-risk]');
      if (!button) return;
      var risk = button.dataset.risk;
      group.querySelectorAll('button').forEach(function (b) {
        var on = b === button;
        b.classList.toggle('is-active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      form.querySelectorAll('tbody tr[data-risk]').forEach(function (tr) {
        tr.hidden = risk !== 'all' && tr.dataset.risk !== risk;
      });
      form.dispatchEvent(new CustomEvent('kt:filtered'));
    });
  });

  // 幹部の抽出：団体を選んでいないときは「選んだ団体の CSV」を押せないようにする
  document.querySelectorAll('form[data-officer-export]').forEach(function (form) {
    var button = form.querySelector('[data-officer-selected]');
    if (!button) return;
    var update = function () {
      button.disabled = !form.querySelector('input[name="group_codes[]"]:checked');
    };
    form.addEventListener('change', update);
    form.addEventListener('kt:filtered', update);
    update();
  });

  // 接続テスト（API は JSON を返すので画面遷移せずに結果を表示）
  document.querySelectorAll('form[data-kt-test-connection]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (!window.fetch || !window.UI) return;
      event.preventDefault();
      var button = form.querySelector('[type="submit"]');
      if (button) button.disabled = true;
      var pending = UI.toast('kintone に接続しています…', { type: 'info', duration: 0 });
      fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (res) {
          return res.text().then(function (text) {
            var data = null;
            try { data = JSON.parse(text); } catch (e) { data = { ok: false, message: text || '接続テストに失敗しました。' }; }
            return data;
          });
        })
        .then(function (data) {
          if (pending && pending.close) pending.close();
          if (data && data.ok) {
            var name = data.app && data.app.name ? '（' + data.app.name + '）' : '';
            UI.toast('kintoneアプリに接続できました' + name + '。', { type: 'success', title: '接続テスト成功' });
            window.setTimeout(function () { window.location.reload(); }, 1400);
          } else {
            UI.toast((data && data.message) || '接続テストに失敗しました。', { type: 'error', title: '接続テスト失敗', duration: 0 });
            window.setTimeout(function () { window.location.reload(); }, 2600);
          }
        })
        .catch(function () {
          if (pending && pending.close) pending.close();
          UI.toast('通信に失敗しました。', { type: 'error' });
        })
        .then(function () { if (button) button.disabled = false; });
    });
  });

  // アプリ設定: 追加ボタンはページ遷移せずにダイアログを開く（新規用のとき）
  var appDialog = document.getElementById('appDialog');
  if (appDialog && window.UI) {
    var originalKey = appDialog.querySelector('input[name="original_app_key"]');
    document.querySelectorAll('[data-new-app]').forEach(function (link) {
      link.addEventListener('click', function (event) {
        if (!originalKey || originalKey.value !== '') return;
        event.preventDefault();
        UI.openModal(appDialog);
      });
    });
    appDialog.addEventListener('ui:close', function () {
      var url = new URL(window.location.href);
      if (!url.searchParams.has('app_key')) return;
      url.searchParams.delete('app_key');
      window.history.replaceState(null, '', url.pathname + url.search);
    });
  }
})();
