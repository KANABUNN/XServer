<?php

declare(strict_types=1);

/**
 * 幹部の抽出（Teams）。部員名簿を accept した団体の幹部（入部・在籍で役職のある部員）を年度ごとに一覧し、
 * Teams の団体幹部用チームへ追加するための CSV をダウンロードする（ダウンロードは担当者以上・api/officer_export.php）。
 * 抽出のルールは apps/roster_core/officer_export.php、Teams への追加は tools/teams/officer_team.ps1（docs/roster/teams.md）。
 */

require_once __DIR__ . '/_roster.php';
$user = kintone_auth_require_view_access();
$canOperate = kintone_user_can_operate($user);

$fiscalYear = (int)($_GET['fiscal_year'] ?? 0);
$years = [];
$list = null;
$loadError = '';
try {
    $pdo = roster_db();
    $years = roster_officer_export_years($pdo);
    if (!in_array($fiscalYear, $years, true)) {
        $fiscalYear = $years[0] ?? 0;
    }
    $list = $fiscalYear > 0 ? roster_officer_export_list($pdo, $fiscalYear) : null;
} catch (Throwable $e) {
    error_log('[kintone officers] ' . $e->getMessage());
    $loadError = '名簿の提出情報を読み込めませんでした（fitsc_forms への接続・テーブルを確認してください）。';
}

$stat = static function (string $label, string $icon, string $tone, int $count, string $href = ''): string {
    $tag = $href !== '' ? 'a' : 'div';
    return '<' . $tag . ' class="stat stat--compact' . ($count > 0 && $tone !== '' ? ' stat--' . $tone : '') . ($href !== '' ? ' kt-stat-link' : '') . '"' . ($href !== '' ? ' href="' . kintone_h($href) . '"' : '') . '>'
        . '<span class="stat__label"><span class="stat__icon">' . fitsc_icon($icon) . '</span>' . kintone_h($label) . '</span>'
        . '<span class="stat__value">' . $count . '</span></' . $tag . '>';
};

kintone_page_header('幹部の抽出（Teams）', $user, ['subtitle' => '部員名簿を accept した団体の幹部（入部・在籍で役職のある部員）を取り出し、Teams の団体幹部用チームに追加するための CSV をダウンロードします。']);
kintone_render_flash();
?>
<?php if ($loadError !== ''): ?>
  <div class="alert alert--danger"><?= fitsc_icon('alert-circle') ?><div class="alert__body"><?= kintone_h($loadError) ?></div></div>
<?php elseif ($list === null): ?>
  <section class="card"><div class="empty"><span class="empty__icon"><?= fitsc_icon('users') ?></span><span>まだ部員名簿の提出がありません。</span></div></section>
<?php else: ?>
  <?php $totals = $list['totals']; ?>
  <div class="stat-grid kt-roster-stats">
    <?= $stat('受理済みの団体', 'check-circle', 'success', $totals['groups']) ?>
    <?= $stat('幹部（重複を除く）', 'users', 'info', $totals['people']) ?>
    <?= $stat('アドレスを決められない', 'alert-triangle', 'warning', $totals['missing_mail']) ?>
    <?= $stat('未受理の団体', 'inbox', 'info', $totals['pending'], $totals['pending'] > 0 ? '#pending' : '') ?>
  </div>

  <?php if ($totals['missing_mail'] > 0): ?>
    <div class="alert alert--warning"><?= fitsc_icon('alert-triangle') ?><div class="alert__body"><strong>学籍番号からアドレスを決められない幹部が <?= (int)$totals['missing_mail'] ?> 人います。</strong>CSV ではメールアドレスが空になり、ps1 は追加せずに飛ばします。一覧の「<?= fitsc_icon('alert-triangle', 'ico--sm') ?>」の人は、学籍番号を確かめて Teams に手作業で追加してください。</div></div>
  <?php endif; ?>

  <section class="card">
    <div class="card__header">
      <div>
        <div class="card__title"><?= fitsc_icon('users') ?>受理済みの団体 <small><?= (int)$totals['groups'] ?>団体 ・ 幹部 <?= (int)$totals['rows'] ?>行</small></div>
        <p class="card__subtitle">団体ごとに、最後に accept した版の幹部を使います。accept の後に再提出があっても、確認が済むまでは受理済みの版のままです。</p>
      </div>
      <form class="cluster" method="get" action="officers.php">
        <select name="fiscal_year" aria-label="年度" data-autosubmit>
          <?php foreach ($years as $y): ?><option value="<?= $y ?>"<?= $y === $fiscalYear ? ' selected' : '' ?>><?= $y ?>年度</option><?php endforeach; ?>
        </select>
      </form>
    </div>
    <?php if ($list['groups'] === []): ?>
      <div class="empty"><span class="empty__icon"><?= fitsc_icon('inbox') ?></span><span><?= (int)$fiscalYear ?>年度に accept した名簿はまだありません。</span></div>
    <?php else: ?>
      <form method="post" action="api/officer_export.php" data-officer-export>
        <?= kintone_auth_csrf_field() ?>
        <input type="hidden" name="fiscal_year" value="<?= (int)$fiscalYear ?>">
        <div class="kt-officer-toolbar">
          <?php if ($canOperate): ?>
            <div class="cluster">
              <button type="submit" name="scope" value="all" class="btn btn--primary"><?= fitsc_icon('download') ?>全団体の CSV<span class="hide-mobile">（<?= (int)$totals['groups'] ?>団体・<?= (int)$totals['rows'] ?>行）</span></button>
              <button type="submit" name="scope" value="selected" class="btn" data-officer-selected><?= fitsc_icon('download') ?>選んだ団体の CSV</button>
              <span class="text-sm text-muted" data-selected-count></span>
            </div>
          <?php else: ?>
            <p class="small-note"><?= fitsc_icon('lock', 'ico--sm') ?>CSV のダウンロードは担当者（operator）以上が行えます。</p>
          <?php endif; ?>
          <span class="input-icon kt-officer-filter"><?= fitsc_icon('search') ?><input type="search" data-table-filter placeholder="団体名・識別記号" aria-label="団体を絞り込む" autocomplete="off" spellcheck="false"></span>
        </div>
        <div class="table-wrap is-stacked kt-table-flat">
          <table class="table">
            <thead><tr>
              <?php if ($canOperate): ?><th class="kt-col-check"><label class="kt-check-all" aria-label="表示中をすべて選択"><input type="checkbox" data-check-all="group_codes[]"></label></th><?php endif; ?>
              <th>団体</th><th>受理した版</th><th>反映</th><th>幹部</th>
              <?php if ($canOperate): ?><th><span class="sr-only">ダウンロード</span></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($list['groups'] as $g): ?>
              <tr data-filter-text="<?= kintone_h($g['group_code'] . ' ' . $g['group_name']) ?>">
                <?php if ($canOperate): ?><td class="kt-col-check"><input type="checkbox" name="group_codes[]" value="<?= kintone_h($g['group_code']) ?>" aria-label="<?= kintone_h($g['group_name']) ?> を選択"></td><?php endif; ?>
                <td>
                  <a class="cell-main" href="roster_detail.php?case_id=<?= (int)$g['case_id'] ?>&amp;rev=<?= (int)$g['revision_number'] ?>"><?= kintone_h($g['group_name']) ?></a>
                  <span class="cell-sub mono"><?= kintone_h($g['group_code']) ?></span>
                  <?php foreach ($g['newer'] as $n): ?>
                    <span class="cell-sub text-warning"><?= fitsc_icon('alert-triangle', 'ico--sm') ?>第<?= (int)$n['revision_number'] ?>版が<?= $n['review_state'] === ROSTER_REVIEW_RETURNED ? '差し戻し中' : '確認待ち' ?>（受理されるまでは第<?= (int)$g['revision_number'] ?>版を使います）</span>
                  <?php endforeach; ?>
                </td>
                <td>第<?= (int)$g['revision_number'] ?>版<span class="cell-sub"><?= kintone_h($g['accepted_at']) ?><?= $g['accepted_by_name'] !== '' ? ' ・ ' . kintone_h($g['accepted_by_name']) : '' ?></span><span class="cell-sub"><?= kintone_h($g['form_name']) ?></span></td>
                <td><?= $g['job_status'] !== '' ? kt_roster_apply_badge($g['job_status']) : '<span class="text-subtle">—</span>' ?></td>
                <td>
                  <?php if ($g['officers'] === []): ?>
                    <span class="text-subtle">幹部なし</span>
                  <?php else: ?>
                    <details class="kt-officers">
                      <summary><?= count($g['officers']) ?>人<?php if ($g['missing_mail'] > 0): ?> <span class="text-warning"><?= fitsc_icon('alert-triangle', 'ico--sm') ?>アドレス不明 <?= (int)$g['missing_mail'] ?></span><?php endif; ?></summary>
                      <ul class="kt-officers__list">
                        <?php foreach ($g['officers'] as $p): ?>
                          <li>
                            <span class="mono allow-select"><?= kintone_h($p['student_id']) ?></span>
                            <span class="allow-select"><?= kintone_h($p['name']) ?></span>
                            <span class="text-muted"><?= kintone_h($p['roles_label']) ?></span>
                            <?php if ($p['mail'] === ''): ?><span class="text-warning"><?= fitsc_icon('alert-triangle', 'ico--sm') ?>学籍番号からアドレスを決められません</span><?php endif; ?>
                          </li>
                        <?php endforeach; ?>
                      </ul>
                    </details>
                  <?php endif; ?>
                </td>
                <?php if ($canOperate): ?><td class="nowrap"><button type="submit" name="only" value="<?= kintone_h($g['group_code']) ?>" class="btn btn--sm btn--ghost"<?= $g['officers'] === [] ? ' disabled' : '' ?> title="<?= kintone_h($g['group_name']) ?> の幹部だけの CSV"><?= fitsc_icon('download') ?>CSV</button></td><?php endif; ?>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </form>
    <?php endif; ?>
  </section>

  <?php if ($list['pending'] !== []): ?>
    <section class="card" id="pending">
      <div class="card__header">
        <div>
          <div class="card__title"><?= fitsc_icon('inbox') ?>まだ受理されていない団体 <small><?= count($list['pending']) ?>件</small></div>
          <p class="card__subtitle">確認待ち・差し戻し中の名簿です。accept すると上の一覧に入ります。</p>
        </div>
        <a class="btn btn--sm btn--ghost" href="roster.php?<?= kintone_h(http_build_query(['fiscal_year' => $fiscalYear, 'state' => 'submitted'])) ?>"><?= fitsc_icon('arrow-right') ?>名簿の提出・承認へ</a>
      </div>
      <div class="table-wrap is-stacked kt-table-flat">
        <table class="table table--compact">
          <thead><tr><th>団体</th><th>状態</th><th>最新の提出</th></tr></thead>
          <tbody>
          <?php foreach ($list['pending'] as $p): ?>
            <tr class="kt-row-link" data-href="roster_detail.php?case_id=<?= (int)$p['case_id'] ?>">
              <td><a class="cell-main" href="roster_detail.php?case_id=<?= (int)$p['case_id'] ?>"><?= kintone_h($p['group_name']) ?></a><span class="cell-sub mono"><?= kintone_h($p['group_code']) ?></span></td>
              <td><?= kt_roster_review_badge($p['review_state']) ?></td>
              <td>第<?= (int)$p['revision_number'] ?>版<span class="cell-sub"><?= kintone_h($p['submitted_at']) ?> ・ <?= kintone_h($p['form_name']) ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  <?php endif; ?>

  <section class="card">
    <div class="card__header"><div class="card__title"><?= fitsc_icon('info') ?>Teams への追加</div></div>
    <div class="card__body stack">
      <ol class="kt-officer-steps">
        <li>この画面で CSV をダウンロードします（年度替わりは全団体、途中で受理した団体の分は団体ごと）。</li>
        <li>ps1（<span class="mono">officer_team.ps1</span>）を PowerShell で実行し、サインインして団体幹部用のチームを選びます。</li>
        <li>メニューの画面に CSV をドラッグ＆ドロップして Enter を押し、追加する人数を確かめて <span class="mono">y</span> で追加します。チームにいる人は飛ばします。</li>
      </ol>
      <p class="small-note">年度替わりは、ps1 の「所有者以外を全員削除」をしてから全団体の CSV で追加します。同じ人が複数の団体の幹部なら CSV には団体ごとに1行ずつ出ますが、ps1 が重複を除いて1回だけ追加します。アドレスは学籍番号から作ります（学部・短大は s＋学籍番号、大学院は m＋学籍番号、@bene.fit.ac.jp）。</p>
    </div>
  </section>
<?php endif; ?>
<?php kintone_page_footer(); ?>
