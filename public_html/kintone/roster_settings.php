<?php

declare(strict_types=1);

require_once __DIR__ . '/_roster.php';
$user = kintone_auth_require_view_access();
$canOperate = kintone_user_can_operate($user);
$isAdmin = kintone_auth_user_has_role($user, 'admin');

$rosterKey = (string)roster_config('kintone.roster_app_key');
$groupKey = (string)roster_config('kintone.group_app_key');
$peopleKey = (string)roster_config('kintone.people_app_key');
$officerKey = (string)roster_config('kintone.officer_app_key');
$clubroomKey = (string)roster_config('kintone.clubroom_app_key', '');
$groupWritable = roster_group_write_enabled();
$apps = [];
try {
    $stmt = kintone_pdo('org')->prepare('SELECT a.app_key, a.display_name, a.kintone_app_id, a.app_role, a.is_active, a.status, a.last_tested_at, c.api_token_encrypted IS NOT NULL AND c.api_token_encrypted <> "" AS has_token FROM kintone_apps a LEFT JOIN kintone_credentials c ON c.connection_key = a.app_key WHERE a.app_key IN (:r, :g, :p, :o, :c)');
    $stmt->execute([':r' => $rosterKey, ':g' => $groupKey, ':p' => $peopleKey, ':o' => $officerKey, ':c' => $clubroomKey]);
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $apps[(string)$row['app_key']] = $row;
    }
} catch (Throwable $e) {
    error_log('[kintone roster settings apps] ' . $e->getMessage());
}

$preflight = null;
$preflightError = '';
$checkFields = isset($_GET['check']);
if ($checkFields) {
    try {
        $preflight = roster_kintone_preflight();
    } catch (Throwable $e) {
        $preflightError = mb_substr($e->getMessage(), 0, 300, 'UTF-8');
    }
}
$officerPreflight = null;
$officerPreflightError = '';
if ($checkFields) {
    try {
        $officerPreflight = roster_kintone_officer_preflight();
    } catch (Throwable $e) {
        $officerPreflightError = mb_substr($e->getMessage(), 0, 300, 'UTF-8');
    }
}
$heartbeat = null;
$directory = null;
$ledgerRefresh = null;
$jobCounts = [];
$dbError = '';
try {
    $pdo = roster_db();
    $heartbeat = roster_worker_heartbeat_status($pdo);
    $ledgerRefresh = roster_ledger_refresh_status($pdo);
    $directory = roster_directory_status($pdo);
    $jobCounts = $pdo->query('SELECT status, COUNT(*) AS n FROM roster_apply_jobs GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
} catch (Throwable $e) {
    error_log('[kintone roster settings db] ' . $e->getMessage());
    $dbError = 'fitsc_forms の名簿テーブルに接続できません。DB接続設定（db_connections.forms）と移行SQLの適用を確認してください。';
}
$projectRoot = dirname(__DIR__, 2);
// 第2段階: 役員の書込み対象（admin が団体・フォーム・年度を指定する）
$officerTargets = [];
$officerForms = [];
$formNames = [];
$bulkCandidates = [];
if ($dbError === '') {
    try {
        $officerTargets = roster_officer_targets($pdo);
        foreach ($pdo->query('SELECT id, name, settings_json FROM managed_forms ORDER BY id DESC')->fetchAll() ?: [] as $f) {
            $formNames[(int)$f['id']] = (string)$f['name'];
            $rs = roster_form_settings((array)(json_decode((string)$f['settings_json'], true) ?: []));
            if ($rs['is_roster'] && $rs['officer_sync'] && $rs['fiscal_year'] > 0) {
                $officerForms[] = ['id' => (int)$f['id'], 'name' => (string)$f['name'], 'fiscal_year' => $rs['fiscal_year']];
            }
        }
        if ($isAdmin && $officerForms !== []) {
            $bulkCandidates = roster_officer_target_candidates($pdo);
        }
    } catch (Throwable $e) {
        error_log('[kintone roster settings officer targets] ' . $e->getMessage());
    }
}
// 指定済みの団体をフォーム・年度ごとに数える（一覧は折りたたんで表示する）
$targetSummary = [];
foreach ($officerTargets as $t) {
    $key = (int)$t['officer_form_id'] . ':' . (int)$t['officer_fiscal_year'];
    $targetSummary[$key] ??= ['form_id' => (int)$t['officer_form_id'], 'fiscal_year' => (int)$t['officer_fiscal_year'], 'name' => (string)($t['form_name'] ?? ''), 'groups' => 0, 'active' => 0];
    $targetSummary[$key]['groups']++;
    $targetSummary[$key]['active'] += $t['active_job_id'] ? 1 : 0;
}
uasort($targetSummary, static fn(array $a, array $b): int => [$b['fiscal_year'], $b['form_id']] <=> [$a['fiscal_year'], $a['form_id']]);
$formLabel = static fn(int $formId, string $name = ''): string => ($name !== '' ? $name : ($formNames[$formId] ?? ('フォーム #' . $formId)));
// まとめて指定の初期表示（最初のフォーム・全団体）。画面上の件数は app.js が選択に合わせて数え直す。
$bulkInitial = ['new' => 0, 'switch' => 0, 'same' => 0, 'pending' => 0];
if ($officerForms !== []) {
    foreach ($bulkCandidates as $c) {
        $kind = roster_officer_target_kind($c['form_id'], $c['fiscal_year'], $officerForms[0]['id'], $officerForms[0]['fiscal_year']);
        $bulkInitial[$kind]++;
        $bulkInitial['pending'] += $kind !== 'same' && $c['officer_pending'] ? 1 : 0;
    }
}

kintone_page_header('反映・接続の確認', $user, ['subtitle' => '部員名簿の反映に必要な kintone の接続・フィールド・定期実行の状態を確認します。']);
kintone_render_flash();
?>
<?php if ($dbError !== ''): ?><div class="alert alert--danger"><?= fitsc_icon('alert-circle') ?><div class="alert__body"><?= kintone_h($dbError) ?></div></div><?php endif; ?>

<div class="split">
  <section class="card">
    <div class="card__header"><div class="card__title"><?= fitsc_icon('cloud') ?>kintone 接続</div><?php if ($isAdmin): ?><a class="btn btn--ghost btn--sm" href="settings.php"><?= fitsc_icon('settings') ?>アプリ設定</a><?php endif; ?></div>
    <div class="card__body stack">
      <?php $appRows = [[$rosterKey, 'ID20 部員名簿（反映先）', '閲覧・追加・編集'], [$groupKey, 'ID7 公認団体・組織（団体一覧・ルックアップ参照・団体管理での保存）', $groupWritable ? '閲覧・追加・編集' : '閲覧（団体管理で保存するときは追加・編集も）'], [$peopleKey, 'ID22 登録者（第2段階・役員の照合と追加）', '閲覧・追加'], [$officerKey, 'ID21 役員台帳（第2段階・役職の反映）', '閲覧・追加・編集']];
      if ($clubroomKey !== '') {
          $appRows[] = [$clubroomKey, 'ID28 部室（団体名を変えたときの取り直し）', '閲覧・編集'];
      } ?>
      <?php foreach ($appRows as [$key, $label, $perm]): $app = $apps[$key] ?? null; ?>
        <div class="list-item">
          <span class="list-item__icon"><?= fitsc_icon('database', 'ico--sm') ?></span>
          <span class="list-item__main">
            <span class="list-item__title"><?= kintone_h($label) ?></span>
            <span class="list-item__meta">app_key <span class="mono"><?= kintone_h($key) ?></span><?= is_array($app) ? ' ・ アプリID ' . (int)$app['kintone_app_id'] . ' ・ 同期ロール ' . kintone_h((string)$app['app_role']) : '' ?> ・ 必要なトークン権限: <?= kintone_h($perm) ?></span>
          </span>
          <span class="list-item__side">
            <?php if (!is_array($app)): ?><?= kt_roster_badge('未登録', 'danger') ?>
            <?php elseif ((int)$app['is_active'] !== 1): ?><?= kt_roster_badge('無効', 'danger') ?>
            <?php elseif ((int)$app['has_token'] !== 1): ?><?= kt_roster_badge('トークン未登録', 'danger') ?>
            <?php else: ?><?= kt_roster_badge('登録済み', 'success') ?><?php endif; ?>
            <?php if (is_array($app) && $key === $rosterKey && (string)$app['app_role'] !== 'manual'): ?><?= kt_roster_badge('同期ロールは manual にしてください', 'warning') ?><?php endif; ?>
          </span>
        </div>
      <?php endforeach; ?>
      <p class="small-note">ID21 へ書き込むときは、ルックアップの参照先として ID7・ID22 のトークンも一緒に送ります（欠けるとルックアップを含む書込みが失敗します）。部室（ID28）も同じく ID7 のトークンを一緒に送ります。団体管理からの ID7 への保存は<?= $groupWritable ? '<strong>有効</strong>' : '<strong>無効</strong>（roster.groups.write_enabled = false）' ?>です。部員名簿・登録者・役員台帳のアプリ（<?= kintone_h($rosterKey) ?>・<?= kintone_h($peopleKey) ?>・<?= kintone_h($officerKey) ?>）は、汎用の同期（push/pull）からは更新・取得できないようにしています。APIトークンはアプリ設定画面で登録してください（この画面には表示しません）。</p>
    </div>
  </section>

  <section class="card">
    <div class="card__header"><div class="card__title"><?= fitsc_icon('activity') ?>反映ワーカー（定期実行）</div></div>
    <div class="card__body stack">
      <?php $row = is_array($heartbeat) ? $heartbeat['row'] : null; ?>
      <div class="cluster">
        <?= is_array($heartbeat) && !$heartbeat['is_stale'] ? kt_roster_badge('稼働中', 'success') : kt_roster_badge('最近の実行なし', 'danger') ?>
        <span class="text-sm">最終実行: <?= kintone_h((string)($row['last_finished_at'] ?? $row['last_started_at'] ?? '記録なし')) ?><?= isset($heartbeat['age_minutes']) && $heartbeat['age_minutes'] !== null ? '（' . (int)$heartbeat['age_minutes'] . '分前）' : '' ?></span>
        <?php if ($row): ?><?= kt_roster_badge((string)$row['last_status'], (string)$row['last_status'] === 'ok' ? 'success' : ((string)$row['last_status'] === 'running' ? 'info' : 'danger')) ?><?php endif; ?>
      </div>
      <?php if ($row && (string)($row['last_summary'] ?? '') !== ''): ?><code class="code-block allow-select"><?= kintone_h((string)$row['last_summary']) ?></code><?php endif; ?>
      <dl class="dl dl--grid">
        <?php foreach ([ROSTER_JOB_QUEUED, ROSTER_JOB_RUNNING, ROSTER_JOB_UNKNOWN, ROSTER_JOB_FAILED, ROSTER_JOB_CONFLICT, ROSTER_JOB_APPLIED] as $s): ?>
          <div><dt><?= kintone_h(roster_apply_state_label($s)) ?></dt><dd class="num"><?= (int)($jobCounts[$s] ?? 0) ?></dd></div>
        <?php endforeach; ?>
      </dl>
      <?php if (is_array($ledgerRefresh)): ?>
        <?php
          $lr = $ledgerRefresh;
          $lrSummary = is_array($lr['summary']) ? $lr['summary'] : [];
          $lrTone = match ($lr['status']) { 'ok' => 'success', 'retry' => 'warning', 'running' => 'info', '' => '', default => 'danger' };
          $lrLabel = match ($lr['status']) { 'ok' => '正常', 'retry' => '一部は次回に再試行', 'running' => '実行中', '' => '未実行', default => 'エラー' };
          if ($lr['status'] === 'ok' && (!empty($lrSummary['failed']) || !empty($lrSummary['missing_group']))) {
              // 再試行しても直らない失敗（必須項目が空など）や ID7 にない団体は、kintone 側での確認が必要
              [$lrTone, $lrLabel] = ['warning', '完了（要確認あり）'];
          }
          $lrReasons = [
              'validation' => '入力チェックで保存できない（必須項目が空など）',
              'lookup' => 'ルックアップの参照先が見つからない',
              'revision_changed' => '読込み後に別の更新があった（次回に再試行）',
              'permission' => 'APIトークンの権限不足',
              'server' => 'kintone 側の一時的な失敗（次回に再試行）',
              'transport' => '通信エラー（次回に再試行）',
          ];
        ?>
        <div class="stack">
          <div class="cluster">
            <span class="text-sm"><strong>役員台帳（ID21）の団体情報の取り直し</strong></span>
            <?php if (!$lr['enabled']): ?><?= kt_roster_badge('無効', '') ?><?php else: ?><?= kt_roster_badge($lrLabel, $lrTone) ?><?php endif; ?>
            <span class="text-sm">最終実行: <?= kintone_h((string)($lr['row']['last_finished_at'] ?? $lr['row']['last_started_at'] ?? '記録なし')) ?></span>
          </div>
          <?php if ($lrSummary !== []): ?>
            <dl class="dl dl--grid">
              <div><dt>確認したレコード</dt><dd class="num"><?= (int)($lrSummary['checked'] ?? 0) ?></dd></div>
              <div><dt>ID7 と違った</dt><dd class="num"><?= (int)($lrSummary['outdated'] ?? 0) ?></dd></div>
              <div><dt>送り直した</dt><dd class="num"><?= (int)($lrSummary['updated'] ?? 0) ?></dd></div>
              <div><dt>反映待ちで次回へ</dt><dd class="num"><?= count((array)($lrSummary['busy'] ?? [])) ?></dd></div>
            </dl>
            <?php foreach ((array)($lrSummary['failed'] ?? []) as $f): ?>
              <p class="text-sm"><?= kt_roster_badge('保存できない', !empty($f['retryable']) ? 'warning' : 'danger') ?> <?= kintone_h((string)($f['group'] ?? '')) ?>：<?= kintone_h(($lrReasons[(string)($f['reason'] ?? '')] ?? 'エラー') . ' ' . (string)($f['code'] ?? '')) ?><?= !empty($f['fields']) ? '（' . kintone_h(implode('・', array_map('strval', (array)$f['fields']))) . '）' : '' ?></p>
            <?php endforeach; ?>
            <?php if (!empty($lrSummary['missing_group'])): ?><p class="text-sm"><?= kt_roster_badge('ID7 にない団体', 'warning') ?> <?= kintone_h(implode('・', array_map('strval', (array)$lrSummary['missing_group']))) ?></p><?php endif; ?>
            <?php if (!empty($lrSummary['error'])): ?><div class="alert alert--danger"><?= fitsc_icon('alert-circle') ?><div class="alert__body"><?= kintone_h((string)$lrSummary['error']) ?></div></div><?php endif; ?>
          <?php endif; ?>
          <p class="small-note">ID7 の団体名・組織・活動状況が変わった団体について、ID21 の団体識別記号を送り直してコピーを更新します（反映ワーカーの中で <?= (int)$lr['interval_minutes'] ?> 分ごと。反映待ちの団体は飛ばして次回に回します）。必須項目が空のレコードは kintone が保存を断るため、上に「保存できない」と表示します。設定 roster.officers.ledger_refresh.enabled で有効にします。今すぐ実行するとき：</p>
          <code class="code-block allow-select">/usr/bin/php <?= kintone_h($projectRoot) ?>/apps/jobs/roster_kintone_apply.php --refresh-ledger</code>
        </div>
      <?php endif; ?>
      <p class="small-note">cron（5分ごとの例）：</p>
      <code class="code-block allow-select">*/5 * * * * /usr/bin/php <?= kintone_h($projectRoot) ?>/apps/jobs/roster_kintone_apply.php &gt;&gt; <?= kintone_h($projectRoot) ?>/apps/kintone_core/storage/roster_worker_cron.log 2&gt;&amp;1</code>
    </div>
  </section>
</div>

<section class="card">
  <div class="card__header">
    <div><div class="card__title"><?= fitsc_icon('list-checks') ?>ID20 のフィールド設定</div><p class="card__subtitle">反映前にも毎回自動で確認します。不足・選択肢の不一致があると反映を「設定エラー」で止め、accept 済みの内容は保持します。</p></div>
    <a class="btn btn--sm" href="roster_settings.php?check=1"><?= fitsc_icon('search') ?>いま確認する</a>
  </div>
  <div class="card__body stack">
    <?php if (!$checkFields): ?>
      <p class="text-subtle">「いま確認する」を押すと kintone からフィールド設定を取得して確認します。</p>
    <?php elseif ($preflightError !== ''): ?>
      <div class="alert alert--danger"><?= fitsc_icon('alert-circle') ?><div class="alert__body"><?= kintone_h($preflightError) ?></div></div>
    <?php elseif (is_array($preflight)): ?>
      <?php if ($preflight['ok']): ?>
        <div class="alert alert--success"><?= fitsc_icon('check-circle') ?><div class="alert__body">必要なフィールドと選択肢がそろっています（アプリID <?= (int)$preflight['app_id'] ?>）。</div></div>
      <?php else: ?>
        <div class="alert alert--danger"><?= fitsc_icon('alert-circle') ?><div class="alert__body"><strong>反映できません</strong><ul class="kt-plain-list"><?php foreach ($preflight['errors'] as $msg): ?><li><?= kintone_h($msg) ?></li><?php endforeach; ?></ul></div></div>
      <?php endif; ?>
      <?php if ($preflight['warnings'] !== []): ?>
        <div class="alert alert--warning"><?= fitsc_icon('alert-triangle') ?><div class="alert__body"><ul class="kt-plain-list"><?php foreach ($preflight['warnings'] as $msg): ?><li><?= kintone_h($msg) ?></li><?php endforeach; ?></ul></div></div>
      <?php endif; ?>
    <?php endif; ?>
    <div class="table-wrap is-stacked kt-table-flat">
      <table class="table table--compact">
        <thead><tr><th>項目</th><th>フィールドコード</th><th>型</th><th>選択肢</th></tr></thead>
        <tbody>
          <tr><td>状態</td><td class="mono"><?= kintone_h(roster_kintone_field_code('table')) ?>.<?= kintone_h(roster_kintone_field_code('membership_status')) ?></td><td>ドロップダウン</td><td><?= kintone_h(implode(' / ', roster_status_options())) ?>（初期値なし・必須にしない）</td></tr>
          <tr><td>団体メール使用者</td><td class="mono"><?= kintone_h(roster_kintone_field_code('table')) ?>.<?= kintone_h(roster_kintone_field_code('uses_group_email')) ?></td><td>チェックボックス</td><td><?= kintone_h((string)roster_config('kintone.checkbox_options.uses_group_email')) ?></td></tr>
          <tr><td>HP更新担当者</td><td class="mono"><?= kintone_h(roster_kintone_field_code('table')) ?>.<?= kintone_h(roster_kintone_field_code('is_website_editor')) ?></td><td>チェックボックス</td><td><?= kintone_h((string)roster_config('kintone.checkbox_options.is_website_editor')) ?></td></tr>
          <tr><td>役職</td><td class="mono"><?= kintone_h(roster_kintone_field_code('table')) ?>.<?= kintone_h(roster_kintone_field_code('role')) ?></td><td>ドロップダウン（既存）</td><td><?= kintone_h(implode(' / ', roster_role_values())) ?></td></tr>
        </tbody>
      </table>
    </div>
  </div>
</section>

<section class="card">
  <div class="card__header">
    <div><div class="card__title"><?= fitsc_icon('shield') ?>第2段階：ID22 / ID21 のフィールド設定</div><p class="card__subtitle">役員の照合・比較と、書込みの前提になる設定を確認します。ID22・ID21 への書込みのサーバー設定は <?= roster_config('officers.write_enabled', false) ? '有効' : '無効' ?>、空席の自動解除は <?= roster_config('officers.clear_enabled', false) ? '有効' : '無効' ?> です。</p></div>
    <a class="btn btn--sm" href="roster_settings.php?check=1"><?= fitsc_icon('search') ?>いま確認する</a>
  </div>
  <div class="card__body stack">
    <?php if (!$checkFields): ?>
      <p class="text-subtle">「いま確認する」を押すと kintone からフィールド設定を取得して確認します。</p>
    <?php elseif ($officerPreflightError !== ''): ?>
      <div class="alert alert--danger"><?= fitsc_icon('alert-circle') ?><div class="alert__body"><?= kintone_h($officerPreflightError) ?></div></div>
    <?php elseif (is_array($officerPreflight)): ?>
      <?php if ($officerPreflight['ok']): ?>
        <div class="alert alert--success"><?= fitsc_icon('check-circle') ?><div class="alert__body">必要なフィールドと選択肢がそろっています（ID22: アプリ <?= (int)$officerPreflight['people_app_id'] ?> ／ ID21: アプリ <?= (int)$officerPreflight['officers_app_id'] ?>）。</div></div>
      <?php else: ?>
        <div class="alert alert--danger"><?= fitsc_icon('alert-circle') ?><div class="alert__body"><ul class="kt-plain-list"><?php foreach ($officerPreflight['errors'] as $msg): ?><li><?= kintone_h($msg) ?></li><?php endforeach; ?></ul></div></div>
      <?php endif; ?>
      <?php if ($officerPreflight['warnings'] !== []): ?>
        <div class="alert alert--warning"><?= fitsc_icon('alert-triangle') ?><div class="alert__body"><ul class="kt-plain-list"><?php foreach ($officerPreflight['warnings'] as $msg): ?><li><?= kintone_h($msg) ?></li><?php endforeach; ?></ul></div></div>
      <?php endif; ?>
      <?php if ($officerPreflight['write_blockers'] !== []): ?>
        <div class="alert alert--warning"><?= fitsc_icon('lock') ?><div class="alert__body"><strong>書込みを有効にする前に必要な設定</strong><ul class="kt-plain-list"><?php foreach ($officerPreflight['write_blockers'] as $msg): ?><li><?= kintone_h($msg) ?></li><?php endforeach; ?></ul></div></div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

<section class="card">
  <div class="card__header">
    <div><div class="card__title"><?= fitsc_icon('key') ?>第2段階：役員の書込み対象</div><p class="card__subtitle">ID22・ID21 へ書き込むのは、サーバー設定（roster.officers.write_enabled = <?= roster_config('officers.write_enabled', false) ? 'true' : 'false' ?>）が有効で、ここで指定した団体・フォーム・年度の accept だけです。指定を変えると、変更前の accept は実行時に止まります。</p></div>
  </div>
  <div class="card__body stack">
    <?php if ($officerTargets === []): ?>
      <p class="text-subtle">書込み対象の団体はありません（すべての団体で比較のみ）。</p>
    <?php else: ?>
      <div class="stack kt-target-summary">
        <?php foreach ($targetSummary as $s): ?>
          <div class="list-item">
            <span class="list-item__icon"><?= fitsc_icon('key', 'ico--sm') ?></span>
            <span class="list-item__main">
              <span class="list-item__title"><?= kintone_h($formLabel($s['form_id'], $s['name'])) ?>（<?= (int)$s['fiscal_year'] ?>年度）</span>
              <span class="list-item__meta">フォーム #<?= (int)$s['form_id'] ?><?= $s['active'] > 0 ? ' ・ 処理中のジョブがある団体 ' . (int)$s['active'] : '' ?></span>
            </span>
            <span class="list-item__side"><?= kt_roster_badge((int)$s['groups'] . '団体', 'info') ?></span>
          </div>
        <?php endforeach; ?>
      </div>
      <details class="disclosure kt-disclosure">
        <summary><?= fitsc_icon('list') ?><span>指定済みの団体（<?= count($officerTargets) ?>団体）</span><small class="text-subtle">設定の世代・処理中のジョブ<?= $isAdmin ? '・1団体ずつ外す' : '' ?></small></summary>
      <div class="table-wrap is-stacked kt-table-flat">
        <table class="table table--compact">
          <thead><tr><th>団体</th><th>フォーム・年度</th><th>設定の世代</th><th>処理中のジョブ</th><th>更新</th><?php if ($isAdmin): ?><th><span class="sr-only">操作</span></th><?php endif; ?></tr></thead>
          <tbody>
          <?php foreach ($officerTargets as $t): ?>
            <tr>
              <td><span class="cell-main"><?= kintone_h((string)($t['group_name'] ?? '')) ?></span><span class="cell-sub mono"><?= kintone_h((string)$t['group_code']) ?></span></td>
              <td><?= kintone_h((string)($t['form_name'] ?? ('フォーム #' . (int)$t['officer_form_id']))) ?><span class="cell-sub"><?= (int)$t['officer_fiscal_year'] ?>年度</span></td>
              <td class="num"><?= (int)$t['generation'] ?></td>
              <td class="mono"><?= $t['active_job_id'] ? '#' . (int)$t['active_job_id'] : '—' ?></td>
              <td class="text-xs"><?= kintone_h((string)($t['updated_by'] ?? '')) ?><span class="cell-sub"><?= kintone_h((string)$t['updated_at']) ?></span></td>
              <?php if ($isAdmin): ?><td>
                <form method="post" action="api/roster_action.php" data-confirm="<?= kintone_h((string)$t['group_code']) ?> を役員の書込み対象から外します。処理待ちの役員の反映は実行時に止まります。" data-confirm-title="書込み対象から外しますか？" data-confirm-ok="外す"><?= kintone_auth_csrf_field() ?>
                  <input type="hidden" name="action" value="officer_target_clear"><input type="hidden" name="group_code" value="<?= kintone_h((string)$t['group_code']) ?>">
                  <button type="submit" class="btn btn--sm btn--danger-ghost"><?= fitsc_icon('x-circle') ?>外す</button></form>
              </td><?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      </details>
    <?php endif; ?>
    <?php if ($isAdmin): ?>
      <?php if ($officerForms === []): ?>
        <p class="small-note">役員情報を受け付ける名簿フォーム（対象年度あり）がないため、書込み対象を指定できません。</p>
      <?php else: ?>
        <?php $formOptions = static function () use ($officerForms): void { foreach ($officerForms as $f): ?><option value="<?= (int)$f['id'] ?>" data-year="<?= (int)$f['fiscal_year'] ?>" data-name="<?= kintone_h($f['name']) ?>"><?= kintone_h($f['name']) ?>（<?= (int)$f['fiscal_year'] ?>年度）</option><?php endforeach; }; ?>
        <details class="disclosure kt-disclosure"<?= $officerTargets === [] ? ' open' : '' ?>>
          <summary><?= fitsc_icon('list-checks') ?><span>まとめて指定</span><small class="text-subtle">団体一覧の全団体、または選んだ団体を一度に指定</small></summary>
          <form method="post" action="api/roster_action.php" data-busy data-bulk-target data-total="<?= count($bulkCandidates) ?>" data-confirm="選んだ団体の accept で、ID22（登録者）と ID21（役員台帳）へ書き込むようになります。" data-confirm-title="役員の書込み対象をまとめて指定しますか？" data-confirm-ok="まとめて指定する" data-confirm-tone="warning"><?= kintone_auth_csrf_field() ?>
            <input type="hidden" name="action" value="officer_target_bulk">
            <div class="kt-disclosure__body stack">
              <label class="field"><span class="field__label">フォーム（年度）</span><select name="form_id" required><?php $formOptions(); ?></select></label>
              <fieldset class="stack">
                <legend class="field__label">指定する団体</legend>
                <div class="kt-bulk-scope">
                  <label class="check-card"><input type="radio" name="scope" value="<?= ROSTER_BULK_SCOPE_ALL ?>" checked><span><strong>団体一覧の全団体（<?= count($bulkCandidates) ?>団体）</strong><small>実行した時点の団体一覧で、名簿の提出対象になっている団体すべて</small></span></label>
                  <label class="check-card"><input type="radio" name="scope" value="<?= ROSTER_BULK_SCOPE_SELECTED ?>"><span><strong>選んだ団体だけ</strong><small>下の一覧で選んだ団体</small></span></label>
                </div>
              </fieldset>
              <dl class="dl dl--grid kt-bulk-counts" aria-live="polite">
                <div><dt>新しく指定</dt><dd class="num" data-bulk-count="new"><?= (int)$bulkInitial['new'] ?></dd></div>
                <div><dt>切り替え</dt><dd class="num" data-bulk-count="switch"><?= (int)$bulkInitial['switch'] ?></dd></div>
                <div><dt>変更なし</dt><dd class="num" data-bulk-count="same"><?= (int)$bulkInitial['same'] ?></dd></div>
                <div><dt>処理待ちが止まる</dt><dd class="num" data-bulk-count="pending"><?= (int)$bulkInitial['pending'] ?></dd></div>
              </dl>
              <p class="small-note">「切り替え」は別のフォーム・年度を指定済みの団体です。「変更なし」の団体は何もしない（設定の世代を進めない）ので、処理待ちの accept は止まりません。「処理待ちが止まる」は、指定が変わる団体のうち役員を含む反映が処理待ちの団体で、その反映は実行時に止まります（accept し直しが必要）。</p>
            </div>
            <div data-bulk-list hidden>
              <div class="kt-disclosure__body">
                <label class="field"><span class="field__label">団体を絞り込む</span><input type="search" data-table-filter placeholder="団体名・識別記号" autocomplete="off" spellcheck="false"></label>
              </div>
              <div class="table-wrap kt-table-flat kt-scroll-table">
                <table class="table table--compact">
                  <thead><tr><th class="kt-col-check"><label class="kt-check-all" aria-label="表示中をすべて選択"><input type="checkbox" data-check-all="group_codes[]"></label></th><th>団体</th><th>今の指定</th></tr></thead>
                  <tbody>
                  <?php foreach ($bulkCandidates as $c): ?>
                    <tr data-code="<?= kintone_h($c['code']) ?>" data-form="<?= (int)$c['form_id'] ?>" data-year="<?= (int)$c['fiscal_year'] ?>" data-pending="<?= $c['officer_pending'] ? '1' : '0' ?>" data-filter-text="<?= kintone_h($c['code'] . ' ' . $c['name'] . ' ' . $c['rank']) ?>">
                      <td class="kt-col-check"><input type="checkbox" name="group_codes[]" value="<?= kintone_h($c['code']) ?>" aria-label="<?= kintone_h($c['name']) ?> を選択"></td>
                      <td><span class="cell-main"><?= kintone_h($c['name']) ?></span><span class="cell-sub"><span class="mono"><?= kintone_h($c['code']) ?></span> ・ <?= kintone_h($c['rank']) ?></span></td>
                      <td class="text-sm"><?php if ($c['form_id'] > 0): ?><?= kintone_h($formLabel($c['form_id'])) ?><span class="cell-sub"><?= (int)$c['fiscal_year'] ?>年度</span><?php else: ?><span class="text-subtle">—</span><?php endif; ?><?php if ($c['officer_pending']): ?> <?= kt_roster_badge('処理待ちあり', 'warning') ?><?php endif; ?></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
            <div class="form-actions form-actions--end kt-disclosure__foot">
              <span class="text-sm text-muted" data-bulk-selected></span>
              <button type="submit" class="btn btn--primary"><?= fitsc_icon('check') ?>まとめて指定する</button>
            </div>
          </form>
        </details>
        <details class="disclosure kt-disclosure">
          <summary><?= fitsc_icon('plus') ?><span>1団体ずつ指定</span><small class="text-subtle">団体識別記号を入力して指定</small></summary>
          <form method="post" action="api/roster_action.php" class="cluster kt-disclosure__body" data-confirm="指定した団体の accept で、ID22（登録者）と ID21（役員台帳）へ書き込むようになります。試作アプリでの確認と ID21 の移行が済んでいることを確認してください。" data-confirm-title="役員の書込み対象に指定しますか？" data-confirm-ok="指定する" data-confirm-tone="warning"><?= kintone_auth_csrf_field() ?>
            <input type="hidden" name="action" value="officer_target_set">
            <label class="field"><span class="field__label">団体識別記号</span><input type="text" name="group_code" required maxlength="32" placeholder="例：CA056" spellcheck="false" autocapitalize="characters"></label>
            <label class="field"><span class="field__label">フォーム（年度）</span><select name="form_id" required><?php $formOptions(); ?></select></label>
            <div><button type="submit" class="btn"><?= fitsc_icon('plus') ?>書込み対象に指定</button></div>
          </form>
        </details>
      <?php endif; ?>
    <?php else: ?>
      <p class="small-note">書込み対象の変更は admin が行います。</p>
    <?php endif; ?>
  </div>
</section>

<section class="card">
  <div class="card__header">
    <div><div class="card__title"><?= fitsc_icon('building') ?>団体一覧（ID7 のキャッシュ）</div><p class="card__subtitle">Forms の団体選択と、確認コードの送信先（ID7 の団体メール）に使います。ワーカーが <?= (int)roster_config('groups.directory_max_age_minutes', 360) ?> 分ごとに自動更新します。</p></div>
    <?php if ($canOperate): ?>
      <form method="post" action="api/roster_action.php"><?= kintone_auth_csrf_field() ?><input type="hidden" name="action" value="refresh_groups"><button type="submit" class="btn btn--sm" data-busy><?= fitsc_icon('refresh') ?>いま更新する</button></form>
    <?php endif; ?>
  </div>
  <div class="card__body">
    <?php if (is_array($directory)): ?>
      <dl class="dl dl--grid">
        <div><dt>登録団体</dt><dd class="num"><?= (int)$directory['present'] ?></dd></div>
        <div><dt>最終更新</dt><dd><?= kintone_h($directory['refreshed_at'] ?: '未取得') ?></dd></div>
        <div><dt>対象の格</dt><dd><?= kintone_h(implode('・', (array)roster_config('groups.allowed_ranks', []))) ?></dd></div>
        <div><dt>対象の活動状況</dt><dd><?= kintone_h(implode('・', (array)roster_config('groups.allowed_statuses', []))) ?></dd></div>
      </dl>
      <?php if ($directory['is_stale']): ?><p class="small-note text-warning"><?= fitsc_icon('alert-triangle', 'ico--sm') ?>団体一覧が古いか未取得です。</p><?php endif; ?>
    <?php endif; ?>
  </div>
</section>
<?php kintone_page_footer(); ?>
