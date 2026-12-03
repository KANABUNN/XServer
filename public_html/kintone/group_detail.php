<?php

declare(strict_types=1);

/**
 * 団体管理（詳細）。ID7 の基本情報、Forms の団体選択での表示、部員名簿の提出、代表者の履歴、変更履歴を表示する。
 * 担当者（operator）以上は、手動で処理した代表者の交代を記録できる（ID21 は変えない）。
 * roster.groups.write_enabled が true なら、基本情報の変更（ID7 へ保存）と部室（ID28）の団体名の取り直しもできる。
 */

require_once __DIR__ . '/_roster.php';
$user = kintone_auth_require_view_access();
$canOperate = kintone_user_can_operate($user);
$code = roster_normalize_group_code((string)($_GET['code'] ?? ''));

$detail = null;
$loadError = '';
try {
    $detail = $code !== '' ? roster_group_admin_detail($code) : null;
} catch (Throwable $e) {
    error_log('[kintone group detail] ' . $e->getMessage());
    $loadError = '団体の情報を読み込めませんでした（fitsc_forms への接続・テーブルを確認してください）。';
}
if ($loadError === '' && !is_array($detail)) {
    http_response_code(404);
    kintone_page_header('団体が見つかりません', $user, ['actions' => '<a class="btn btn--ghost" href="groups.php">' . fitsc_icon('arrow-left') . '<span class="hide-mobile">団体一覧</span></a>']);
    echo '<section class="card"><div class="empty"><span class="empty__icon">' . fitsc_icon('building') . '</span><span>識別記号「' . kintone_h((string)($_GET['code'] ?? '')) . '」の団体は ID7 にも団体一覧（キャッシュ）にもありません。</span></div></section>';
    kintone_page_footer();
    exit;
}
if ($loadError !== '') {
    kintone_page_header('団体管理', $user);
    echo '<div class="alert alert--danger">' . fitsc_icon('alert-circle') . '<div class="alert__body">' . kintone_h($loadError) . '</div></div>';
    kintone_page_footer();
    exit;
}

$g = $detail['group'];
$f = $detail['forms'];
$cache = $detail['cache'];
$kintoneUrl = $detail['in_kintone'] ? roster_group_kintone_url($detail['kintone'], (int)$g['record_id']) : '';
$orgList = static fn(array $entities): string => $entities === [] ? '<span class="text-subtle">—</span>' : implode('<br>', array_map(static fn(array $e): string => kintone_h($e['name'] !== '' ? $e['name'] : $e['code']) . ' <span class="mono text-xs text-subtle">' . kintone_h($e['code']) . '</span>', $entities));
$value = static fn(string $text): string => $text !== '' ? kintone_h($text) : '<span class="text-subtle">—</span>';
$csrf = kintone_auth_csrf_field();
$current = $detail['current_representative'];
$writable = roster_group_write_enabled();
$canEdit = $canOperate && $writable && $detail['in_kintone'] && $detail['source'] === 'kintone';
$clubroom = $detail['in_kintone'] && $detail['source'] === 'kintone' ? roster_group_clubroom_state($g) : null;
$changes = roster_group_changes(roster_db(), $g['code']);

$actions = '<a class="btn btn--ghost" href="groups.php">' . fitsc_icon('arrow-left') . '<span class="hide-mobile">団体一覧</span></a>';
if ($kintoneUrl !== '') {
    $actions .= '<a class="btn btn--ghost" href="' . kintone_h($kintoneUrl) . '" target="_blank" rel="noopener">' . fitsc_icon('external') . '<span class="hide-mobile">kintone で開く</span></a>';
}
if ($canEdit) {
    $actions .= '<a class="btn btn--primary" href="group_edit.php?code=' . rawurlencode($g['code']) . '">' . fitsc_icon('edit') . '<span class="hide-mobile">基本情報を変更</span></a>';
}
kintone_page_header($g['name'] !== '' ? $g['name'] : $g['code'], $user, [
    'subtitle' => $g['code'] . ($g['rank'] !== '' ? ' ・ ' . $g['rank'] : '') . ($g['status'] !== '' ? ' ・ ' . $g['status'] : ''),
    'actions' => $actions,
]);
kintone_render_flash();
?>
<?php if ($detail['source'] === 'cache'): ?>
  <div class="alert alert--warning"><?= fitsc_icon('alert-triangle') ?><div class="alert__body"><strong>ID7 に接続できないため、団体一覧（キャッシュ）の内容を表示しています。</strong>（<?= kintone_h($detail['error']) ?>）</div></div>
<?php elseif (!$detail['in_kintone']): ?>
  <div class="alert alert--danger"><?= fitsc_icon('alert-circle') ?><div class="alert__body"><strong>この団体は ID7 にありません。</strong>団体一覧（キャッシュ）には残っています。次の更新で Forms の団体選択から外れます。</div></div>
<?php endif; ?>

<section class="card">
  <div class="card__header">
    <div><div class="card__title"><?= fitsc_icon('building') ?>基本情報（ID7）</div><p class="card__subtitle">kintone の「公認団体・組織」の内容です。<?= $canEdit ? '「基本情報を変更」から ID7 に保存できます（識別記号・組織は変えられません）。' : '変更は kintone で行ってください。' ?></p></div>
  </div>
  <div class="card__body">
    <dl class="dl dl--grid">
      <div><dt>識別記号</dt><dd class="mono"><?= $value($g['raw_code']) ?></dd></div>
      <div><dt>団体名</dt><dd><?= $value($g['name']) ?></dd></div>
      <div><dt>団体名かな</dt><dd><?= $value($g['name_kana']) ?></dd></div>
      <div><dt>格</dt><dd><?= $value($g['rank']) ?></dd></div>
      <div><dt>活動状況</dt><dd><?= $value($g['status']) ?></dd></div>
      <div><dt>結成日</dt><dd><?= $value($g['founding_day']) ?></dd></div>
      <div><dt>所属</dt><dd><?= $orgList($g['belong']) ?></dd></div>
      <div><dt>組織</dt><dd><?= $orgList($g['org']) ?></dd></div>
      <div><dt>団体メール</dt><dd class="allow-select"><?= $value($g['mail']) ?></dd></div>
      <div><dt>結成者</dt><dd><?= $value($g['founder_name']) ?><?= $g['founder_student_id'] !== '' ? ' <span class="mono text-xs text-subtle">' . kintone_h($g['founder_student_id']) . '</span>' : '' ?></dd></div>
      <div><dt>ID7 のレコード</dt><dd><?= (int)$g['record_id'] > 0 ? '#' . (int)$g['record_id'] . ' ・ リビジョン ' . (int)$g['revision'] : '<span class="text-subtle">—</span>' ?></dd></div>
      <div><dt>ID7 の更新</dt><dd><?= $value($g['updated_at']) ?></dd></div>
    </dl>
    <?php if (is_array($clubroom)): ?>
      <div class="kt-clubroom">
        <span class="text-subtle"><?= fitsc_icon('door', 'ico--sm') ?> 部室（ID28）：</span>
        <?php if (!$clubroom['configured']): ?>
          <span class="text-subtle">kintone管理サイトに未登録のため確認できません</span>
        <?php elseif ($clubroom['error'] !== ''): ?>
          <span class="text-warning">読み込めませんでした（<?= kintone_h($clubroom['error']) ?>）</span>
        <?php elseif ($clubroom['records'] === []): ?>
          <span class="text-subtle">この団体のレコードはありません</span>
        <?php else: ?>
          <span><?= count($clubroom['records']) ?>件</span>
          <?php if ($clubroom['out_of_sync'] === 0): ?>
            <?= kt_roster_badge('団体名・組織は ID7 と同じ', 'success') ?>
          <?php else: ?>
            <?= kt_roster_badge($clubroom['out_of_sync'] . '件の団体名・組織が ID7 と違う', 'warning') ?>
            <?php if ($canEdit): ?>
              <form method="post" action="api/group_action.php" class="inline" data-confirm="部室（ID28）の <?= (int)$clubroom['out_of_sync'] ?>件に識別記号を送り直して、団体名・組織を ID7 から取り直します。" data-confirm-title="部室を ID7 に合わせますか？" data-confirm-ok="合わせる" data-confirm-tone="primary">
                <?= $csrf ?><input type="hidden" name="action" value="clubroom_sync"><input type="hidden" name="code" value="<?= kintone_h($g['code']) ?>">
                <button type="submit" class="btn btn--sm" data-busy><?= fitsc_icon('refresh') ?>部室を合わせる</button>
              </form>
            <?php endif; ?>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<section class="card">
  <div class="card__header">
    <div><div class="card__title"><?= fitsc_icon('list-checks') ?>Forms の団体選択</div><p class="card__subtitle">Forms の部員名簿で団体を選ぶ一覧と、確認コードの送り先には、ID7 から取得した団体一覧（キャッシュ）を使います。最終更新: <?= kintone_h($detail['directory']['refreshed_at'] ?: '未取得') ?></p></div>
    <?php if ($canOperate): ?>
      <form method="post" action="api/group_action.php"><?= $csrf ?><input type="hidden" name="action" value="refresh_cache"><input type="hidden" name="code" value="<?= kintone_h($g['code']) ?>"><button type="submit" class="btn btn--sm" data-busy><?= fitsc_icon('refresh') ?>団体一覧を更新</button></form>
    <?php endif; ?>
  </div>
  <div class="card__body stack">
    <div class="cluster">
      <?= $f['now'] ? kt_roster_badge('Forms に表示中', 'success') : kt_roster_badge('Forms に出ない', '') ?>
      <?php if (!$f['now'] && $f['now_reason'] !== ''): ?><span class="text-subtle"><?= kintone_h($f['now_reason']) ?></span><?php endif; ?>
    </div>
    <?php if ($f['now'] !== $f['next']): ?>
      <div class="alert alert--warning"><?= fitsc_icon('refresh') ?><div class="alert__body">ID7 の内容では、次の団体一覧の更新で<?= $f['next'] ? '<strong>Forms に表示されます</strong>' : '<strong>Forms に出なくなります</strong>（' . kintone_h($f['next_reason']) . '）' ?>。</div></div>
    <?php elseif (!$f['next'] && $f['next_reason'] !== '' && $f['next_reason'] !== $f['now_reason']): ?>
      <p class="small-note"><?= kintone_h($f['next_reason']) ?></p>
    <?php endif; ?>
    <?php foreach ($f['warnings'] as $w): ?>
      <div class="alert alert--warning"><?= fitsc_icon('alert-triangle') ?><div class="alert__body"><?= kintone_h($w) ?></div></div>
    <?php endforeach; ?>
    <?php if ($f['cache_diff'] !== []): ?>
      <div class="table-wrap kt-table-flat">
        <table class="table table--compact">
          <thead><tr><th>項目</th><th>ID7（正本）</th><th>Forms の団体一覧（キャッシュ）</th></tr></thead>
          <tbody>
          <?php foreach ($f['cache_diff'] as $d): ?>
            <tr><td><?= kintone_h($d['label']) ?></td><td class="allow-select"><?= $value($d['kintone']) ?></td><td class="allow-select"><?= $value($d['cache']) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="small-note">団体一覧を更新すると、Forms は ID7 の値を使うようになります。</p>
    <?php elseif ($detail['source'] === 'kintone' && is_array($cache)): ?>
      <p class="small-note"><?= fitsc_icon('check', 'ico--sm') ?> 団体名・格・活動状況・団体メールは ID7 と同じです。</p>
    <?php endif; ?>
  </div>
</section>

<section class="card">
  <div class="card__header">
    <div><div class="card__title"><?= fitsc_icon('users') ?>部員名簿の提出</div>
      <p class="card__subtitle"><?php if (is_array($detail['officer_target'])): ?>役員の書込み対象: <?= (int)$detail['officer_target']['officer_fiscal_year'] ?>年度 ・ <?= kintone_h((string)($detail['officer_target']['form_name'] ?? 'フォーム #' . (int)$detail['officer_target']['officer_form_id'])) ?><?php else: ?>役員の書込み対象には指定されていません。<?php endif; ?></p>
    </div>
  </div>
  <?php if ($detail['cases'] === []): ?>
    <div class="empty"><span class="empty__icon"><?= fitsc_icon('inbox') ?></span><span>この団体の名簿の提出・下書きはありません。</span></div>
  <?php else: ?>
    <div class="table-wrap is-stacked kt-table-flat">
      <table class="table">
        <thead><tr><th>年度・フォーム</th><th>最新の提出</th><th>審査</th><th>反映</th><th>更新</th></tr></thead>
        <tbody>
        <?php foreach ($detail['cases'] as $c): ?>
          <tr class="kt-row-link" data-href="roster_detail.php?case_id=<?= (int)$c['id'] ?>">
            <td><a class="cell-main" href="roster_detail.php?case_id=<?= (int)$c['id'] ?>"><?= (int)$c['fiscal_year'] ?>年度</a><span class="cell-sub"><?= kintone_h((string)($c['form_name'] ?? '')) ?> ・ 提出ID <?= (int)$c['id'] ?></span></td>
            <td><?= (int)$c['latest_revision_number'] > 0 ? '第' . (int)$c['latest_revision_number'] . '版' : '<span class="text-subtle">未提出</span>' ?></td>
            <td><?= kt_roster_review_badge((string)$c['review_state']) ?></td>
            <td><?= ((string)$c['apply_state'] !== ROSTER_APPLY_NONE || (string)$c['review_state'] === ROSTER_REVIEW_ACCEPTED) ? kt_roster_apply_badge((string)$c['apply_state']) : '<span class="text-subtle">—</span>' ?><?php if (!empty($c['last_applied_at'])): ?><span class="cell-sub">反映 <?= kintone_h((string)$c['last_applied_at']) ?></span><?php endif; ?></td>
            <td class="text-xs nowrap"><?= kintone_h((string)$c['updated_at']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card__header">
    <div><div class="card__title"><?= fitsc_icon('file-text') ?>変更履歴</div><p class="card__subtitle">この画面から ID7 に保存した変更・登録と、部室（ID28）の取り直しの記録です（kintone で直接変更した内容は含みません）。</p></div>
  </div>
  <?php if ($changes === []): ?>
    <div class="empty"><span class="empty__icon"><?= fitsc_icon('file-text') ?></span><span>記録はまだありません。</span></div>
  <?php else: ?>
    <div class="table-wrap is-stacked kt-table-flat">
      <table class="table table--compact">
        <thead><tr><th>日時</th><th>内容</th><th>変更</th><th>結果</th><th>担当者</th></tr></thead>
        <tbody>
        <?php foreach ($changes as $ch): ?>
          <tr>
            <td class="text-xs nowrap"><?= kintone_h((string)$ch['created_at']) ?></td>
            <td class="nowrap"><?= kintone_h(roster_group_change_action_label((string)$ch['action'])) ?><?php if ($ch['revision_after'] !== null): ?><span class="cell-sub">リビジョン <?= $ch['revision_before'] !== null ? (int)$ch['revision_before'] . ' → ' : '' ?><?= (int)$ch['revision_after'] ?></span><?php endif; ?></td>
            <td>
              <ul class="kt-change-list">
                <?php foreach ($ch['changes'] as $c): ?>
                  <li><span class="text-subtle"><?= kintone_h((string)($c['label'] ?? '')) ?>：</span><?php if ((string)($c['before'] ?? '') !== ''): ?><span class="kt-old"><span><?= kintone_h((string)$c['before']) ?></span></span> → <?php endif; ?><span class="kt-new"><?= kintone_h((string)($c['after'] ?? '')) ?></span></li>
                <?php endforeach; ?>
              </ul>
            </td>
            <td class="text-xs">
              <?php foreach (roster_group_effect_lines($ch['effects']) as [$tone, $line]): ?>
                <div class="<?= $tone === 'warn' ? 'text-warning' : 'text-subtle' ?>"><?= kintone_h($line) ?></div>
              <?php endforeach; ?>
            </td>
            <td class="text-xs"><?= kintone_h((string)($ch['actor_name'] ?? '')) ?><?= (string)($ch['actor_login'] ?? '') !== '' ? '<span class="cell-sub mono">' . kintone_h((string)$ch['actor_login']) . '</span>' : '' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card__header">
    <div><div class="card__title"><?= fitsc_icon('history') ?>代表者の履歴</div>
      <p class="card__subtitle">名簿の反映で役員台帳（ID21）の代表者が変わったときに自動で記録します。名簿を通さずに処理した交代は、下で手動で記録できます。<?= is_array($current) ? 'いまの代表者（履歴より）: ' . kintone_h($current['name']) . '（' . kintone_h($current['student_id']) . '）' : '' ?></p>
    </div>
  </div>
  <?php if ($detail['history'] === []): ?>
    <div class="empty"><span class="empty__icon"><?= fitsc_icon('history') ?></span><span>記録はまだありません。</span></div>
  <?php else: ?>
    <div class="table-wrap is-stacked kt-table-flat">
      <table class="table table--compact">
        <thead><tr><th>日時</th><th>種類</th><th>前の代表者</th><th>新しい代表者</th><th>就任日</th><th>参照・記録者</th><?php if ($canOperate): ?><th><span class="sr-only">操作</span></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach (array_reverse($detail['history']) as $h): $type = (string)$h['event_type']; ?>
          <tr>
            <td class="text-xs nowrap"><?= kintone_h((string)($h['applied_at'] ?? '') !== '' ? (string)$h['applied_at'] : (string)$h['created_at']) ?></td>
            <td class="nowrap"><?= kt_roster_badge(roster_officer_history_type_label($type), ['baseline' => '', 'change' => 'info', 'manual' => 'warning'][$type] ?? '') ?></td>
            <td class="nowrap"><?= (string)($h['previous_student_id'] ?? '') !== '' ? kintone_h((string)$h['previous_name']) . '<span class="cell-sub mono">' . kintone_h((string)$h['previous_student_id']) . '</span>' : '<span class="text-subtle">—</span>' ?></td>
            <td class="nowrap"><?= (string)($h['new_student_id'] ?? '') !== '' ? kintone_h((string)$h['new_name']) . '<span class="cell-sub mono">' . kintone_h((string)$h['new_student_id']) . '</span>' : '<span class="text-subtle">—</span>' ?></td>
            <td class="text-xs nowrap"><?= $value((string)($h['appointed_on'] ?? '')) ?></td>
            <td class="text-xs">
              <?php if ((int)($h['acceptance_id'] ?? 0) > 0): ?>accept #<?= (int)$h['acceptance_id'] ?><?= (int)($h['ledger_record_id'] ?? 0) > 0 ? ' ・ 役員台帳 #' . (int)$h['ledger_record_id'] : '' ?><br><?php endif; ?>
              <?= kintone_h((string)($h['recorded_by'] ?? '')) ?>
            </td>
            <?php if ($canOperate): ?>
              <td>
                <?php if ($type === 'manual'): ?>
                  <form method="post" action="api/group_action.php" data-confirm="この手動の記録を取り消します（履歴から削除します）。役員台帳（ID21）は変わりません。" data-confirm-title="記録を取り消しますか？" data-confirm-ok="取り消す" data-confirm-tone="danger">
                    <?= $csrf ?><input type="hidden" name="action" value="history_delete"><input type="hidden" name="code" value="<?= kintone_h($g['code']) ?>"><input type="hidden" name="history_id" value="<?= (int)$h['id'] ?>">
                    <button type="submit" class="btn btn--sm btn--danger-ghost"><?= fitsc_icon('trash') ?>取り消す</button>
                  </form>
                <?php endif; ?>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
  <?php if ($canOperate): ?>
    <div class="card__body">
      <details class="disclosure kt-disclosure">
        <summary><?= fitsc_icon('plus') ?><span>代表者の交代を手動で記録する</span><small class="text-subtle">役員台帳（ID21）は変わりません</small></summary>
        <form method="post" action="api/group_action.php" class="stack disclosure__body" data-confirm="代表者の交代を履歴に記録します。役員台帳（ID21）は変わりません。" data-confirm-title="交代を記録しますか？" data-confirm-ok="記録する" data-confirm-tone="primary">
          <?= $csrf ?><input type="hidden" name="action" value="history_add"><input type="hidden" name="code" value="<?= kintone_h($g['code']) ?>">
          <p class="small-note">名簿の提出を通さずに処理した代表者の交代（年度途中の交代など）を記録します。この記録は役員台帳（ID21）を変えません。台帳は kintone で直すか、次の名簿の提出で反映してください。</p>
          <div class="form-grid">
            <label class="field"><span class="field__label">前の代表者の学籍番号</span><input type="text" name="previous_student_id" maxlength="40" value="<?= kintone_h((string)($current['student_id'] ?? '')) ?>" autocomplete="off"></label>
            <label class="field"><span class="field__label">前の代表者の氏名</span><input type="text" name="previous_name" maxlength="100" value="<?= kintone_h((string)($current['name'] ?? '')) ?>" autocomplete="off"></label>
            <label class="field"><span class="field__label">新しい代表者の学籍番号 <span class="req">必須</span></span><input type="text" name="new_student_id" maxlength="40" required autocomplete="off" placeholder="例：BM24001"></label>
            <label class="field"><span class="field__label">新しい代表者の氏名 <span class="req">必須</span></span><input type="text" name="new_name" maxlength="100" required autocomplete="off" placeholder="例：福岡　太郎"></label>
            <label class="field"><span class="field__label">就任日</span><input type="date" name="appointed_on" max="<?= kintone_h(roster_now()->format('Y-m-d')) ?>"><span class="field__hint">分からなければ空欄</span></label>
          </div>
          <div><button type="submit" class="btn btn--primary"><?= fitsc_icon('check') ?>記録する</button></div>
        </form>
      </details>
    </div>
  <?php endif; ?>
</section>
<?php kintone_page_footer(); ?>
