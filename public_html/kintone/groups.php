<?php

declare(strict_types=1);

/**
 * 団体管理（一覧）。ID7「公認団体・組織」を正本として表示し、Forms の団体選択に出ているかを確かめる。
 * roster.groups.write_enabled が true なら、担当者（operator）以上は「団体を登録」で ID7 に団体を追加できる。
 */

require_once __DIR__ . '/_roster.php';
$user = kintone_auth_require_view_access();
$canOperate = kintone_user_can_operate($user);

$filters = [
    'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100, 'UTF-8'),
    'rank' => mb_substr(trim((string)($_GET['rank'] ?? '')), 0, 50, 'UTF-8'),
    'status' => mb_substr(trim((string)($_GET['status'] ?? '')), 0, 50, 'UTF-8'),
    'forms' => in_array((string)($_GET['forms'] ?? ''), ROSTER_GROUP_FORMS_FILTERS, true) ? (string)$_GET['forms'] : '',
];
$loadError = '';
$list = null;
try {
    $list = roster_group_admin_list($filters);
} catch (Throwable $e) {
    error_log('[kintone groups] ' . $e->getMessage());
    $loadError = '団体の情報を読み込めませんでした（fitsc_forms への接続・テーブルを確認してください）。';
}
$ranks = ['組織', '部', '同好会', '愛好会', '手続き中'];
$statuses = ['結成登録中', '活動中', '停止', '休止', '解散'];

$stat = static function (string $forms, string $label, string $icon, string $tone, int $count) use ($filters): string {
    $active = $filters['forms'] === $forms;
    $href = 'groups.php?' . http_build_query(['forms' => $active ? null : ($forms !== '' ? $forms : null)]);
    return '<a class="stat stat--compact ' . ($count > 0 && $tone !== '' ? 'stat--' . $tone : '') . ' kt-stat-link' . ($active && $forms !== '' ? ' is-active' : '') . '" href="' . kintone_h($href) . '">'
        . '<span class="stat__label"><span class="stat__icon">' . fitsc_icon($icon) . '</span>' . kintone_h($label) . '</span>'
        . '<span class="stat__value">' . $count . '</span></a>';
};
$orgNames = static fn(array $entities): string => implode('、', array_map(static fn(array $e): string => $e['name'] !== '' ? $e['name'] : $e['code'], $entities));

$headerActions = $canOperate
    ? '<form method="post" action="api/group_action.php">' . kintone_auth_csrf_field() . '<input type="hidden" name="action" value="refresh_cache"><button type="submit" class="btn btn--ghost" data-busy title="ID7 から団体一覧を取り直し、Forms の団体選択に反映します">' . fitsc_icon('refresh') . '<span class="hide-mobile">Forms の団体一覧を更新</span></button></form>'
    : '';
if ($canOperate && roster_group_write_enabled()) {
    $headerActions .= '<a class="btn btn--primary" href="group_edit.php">' . fitsc_icon('plus') . '<span class="hide-mobile">団体を登録</span></a>';
}
kintone_page_header('団体管理', $user, ['subtitle' => 'kintone の「公認団体・組織」（ID7）を正本として団体を確認します。Forms の団体選択には、ID7 から取得した団体一覧（キャッシュ）が使われます。', 'actions' => $headerActions]);
kintone_render_flash();
?>
<?php if ($loadError !== ''): ?>
  <div class="alert alert--danger"><?= fitsc_icon('alert-circle') ?><div class="alert__body"><?= kintone_h($loadError) ?></div></div>
<?php else: ?>
  <?php if ($list['source'] === 'cache'): ?>
    <div class="alert alert--warning"><?= fitsc_icon('alert-triangle') ?><div class="alert__body"><strong>ID7 に接続できないため、団体一覧（キャッシュ）の内容を表示しています。</strong>所属・組織・かなは表示できません（<?= kintone_h($list['error']) ?>）。</div></div>
  <?php endif; ?>

  <div class="stat-grid kt-roster-stats">
    <?= $stat('', '団体', 'building', '', $list['counts']['total']) ?>
    <?= $stat('shown', 'Forms に表示中', 'check-circle', 'success', $list['counts']['shown']) ?>
    <?= $stat('hidden', 'Forms に出ない', 'x-circle', '', $list['counts']['hidden']) ?>
    <?= $stat('pending', '次の更新で変わる', 'refresh', 'warning', $list['counts']['pending']) ?>
  </div>

  <section class="card">
    <div class="card__header">
      <div>
        <div class="card__title"><?= fitsc_icon('building') ?>団体一覧 <small><?= count($list['items']) ?>件</small></div>
        <p class="card__subtitle">Forms の団体一覧の最終更新: <?= kintone_h($list['directory']['refreshed_at'] ?: '未取得') ?>（ワーカーが <?= (int)roster_config('groups.directory_max_age_minutes', 360) ?> 分ごとに自動更新）<?= $list['counts']['no_mail'] > 0 ? ' ・ 団体メールのない団体 ' . (int)$list['counts']['no_mail'] . '件' : '' ?></p>
      </div>
      <form class="cluster" method="get" action="groups.php">
        <select name="rank" aria-label="格" data-autosubmit>
          <option value="">格（すべて）</option>
          <?php foreach ($ranks as $r): ?><option value="<?= kintone_h($r) ?>"<?= $filters['rank'] === $r ? ' selected' : '' ?>><?= kintone_h($r) ?></option><?php endforeach; ?>
        </select>
        <select name="status" aria-label="活動状況" data-autosubmit>
          <option value="">活動状況（すべて）</option>
          <?php foreach ($statuses as $st): ?><option value="<?= kintone_h($st) ?>"<?= $filters['status'] === $st ? ' selected' : '' ?>><?= kintone_h($st) ?></option><?php endforeach; ?>
        </select>
        <select name="forms" aria-label="Forms への表示" data-autosubmit>
          <?php foreach (['' => 'Forms（すべて）', 'shown' => 'Forms に表示中', 'hidden' => 'Forms に出ない', 'pending' => '次の更新で変わる'] as $value => $label): ?>
            <option value="<?= kintone_h($value) ?>"<?= $filters['forms'] === $value ? ' selected' : '' ?>><?= kintone_h($label) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="input-icon"><?= fitsc_icon('search') ?><input type="search" name="q" value="<?= kintone_h($filters['q']) ?>" placeholder="識別記号・団体名・かな"></span>
        <button type="submit" class="btn btn--sm"><?= fitsc_icon('filter') ?>絞り込む</button>
      </form>
    </div>
    <?php if ($list['items'] === []): ?>
      <div class="empty"><span class="empty__icon"><?= fitsc_icon('building') ?></span><span>該当する団体はありません。</span></div>
    <?php else: ?>
      <div class="table-wrap is-stacked kt-table-flat">
        <table class="table">
          <thead><tr><th>団体</th><th>格・活動状況</th><th>所属・組織</th><th>Forms の団体選択</th><th>団体メール</th><th>ID7 の更新</th></tr></thead>
          <tbody>
          <?php foreach ($list['items'] as $item): $g = $item['group']; $f = $item['forms']; $href = $g['code'] !== '' ? 'group_detail.php?code=' . rawurlencode($g['code']) : ''; ?>
            <tr<?= $href !== '' ? ' class="kt-row-link" data-href="' . kintone_h($href) . '"' : '' ?>>
              <td>
                <?php if ($href !== ''): ?><a class="cell-main" href="<?= kintone_h($href) ?>"><?= kintone_h($g['name'] !== '' ? $g['name'] : '（団体名なし）') ?></a><?php else: ?><span class="cell-main"><?= kintone_h($g['name']) ?></span><?php endif; ?>
                <span class="cell-sub"><span class="mono"><?= kintone_h($g['raw_code'] !== '' ? $g['raw_code'] : '（識別記号なし）') ?></span><?= $g['name_kana'] !== '' ? ' ・ ' . kintone_h($g['name_kana']) : '' ?></span>
              </td>
              <td><?= kintone_h($g['rank'] ?: '—') ?><span class="cell-sub"><?= kintone_h($g['status'] ?: '—') ?></span></td>
              <td><?= kintone_h($orgNames($g['belong']) ?: '—') ?><span class="cell-sub"><?= kintone_h($orgNames($g['org']) ?: '—') ?></span></td>
              <td>
                <?= $f['now'] ? kt_roster_badge('表示中', 'success') : kt_roster_badge('出ない', '') ?>
                <?php if (!$f['now'] && $f['now_reason'] !== ''): ?><span class="cell-sub"><?= kintone_h($f['now_reason']) ?></span><?php endif; ?>
                <?php if ($f['pending']): ?><span class="cell-sub text-warning"><?= fitsc_icon('refresh', 'ico--sm') ?>次の更新で<?= $f['now'] !== $f['next'] ? ($f['next'] ? '表示される' : '出なくなる（' . kintone_h($f['next_reason']) . '）') : kintone_h(implode('・', array_column($f['cache_diff'], 'label'))) . 'が変わる' ?></span><?php endif; ?>
                <?php foreach ($f['warnings'] as $w): ?><span class="cell-sub text-warning"><?= fitsc_icon('alert-triangle', 'ico--sm') ?><?= kintone_h($w) ?></span><?php endforeach; ?>
                <?php if (!$item['in_kintone'] && $list['source'] === 'kintone'): ?><span class="cell-sub text-danger"><?= fitsc_icon('alert-circle', 'ico--sm') ?>ID7 にない</span><?php endif; ?>
              </td>
              <td><?= $g['mail'] !== '' ? '<span class="mono text-xs">' . kintone_h(roster_mask_email($g['mail'])) . '</span>' : '<span class="text-subtle">なし</span>' ?></td>
              <td class="text-xs nowrap"><?= kintone_h($g['updated_at'] ?: '—') ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php kintone_page_footer(); ?>
