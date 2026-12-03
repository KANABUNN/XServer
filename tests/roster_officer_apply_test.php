<?php

declare(strict_types=1);

/**
 * 部員名簿 第2段階（承認計画の固定と、ID20 → ID22 → ID21 のステップ実行）の検証
 *
 * 実レコードは使わず、kintone は FakeKintone で置き換える。fitsc_forms の roster_* テーブルを空にするため、
 * ローカルの使い捨てDB以外では実行しないこと（接続先は tests/roster_workflow_test.php と同じ）。
 *
 *   php -d extension=pdo_mysql -d extension=mbstring tests/roster_officer_apply_test.php
 */

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/roster_officer_apply_test_' . getmypid();
@mkdir($tmp, 0700, true);
$db = [
    'driver' => 'mysql',
    'host' => getenv('ROSTER_TEST_DB_HOST') ?: '127.0.0.1',
    'port' => (int)(getenv('ROSTER_TEST_DB_PORT') ?: 33306),
    'charset' => 'utf8mb4',
    'user' => getenv('ROSTER_TEST_DB_USER') ?: 'root',
    'password' => getenv('ROSTER_TEST_DB_PASS') ?: 'roster-test-root',
];
$config = [
    'timezone' => 'Asia/Tokyo',
    'db_connections' => [
        'forms' => $db + ['dbname' => 'fitsc_forms'],
        'org' => $db + ['dbname' => 'fitsc_org'],
        'account' => $db + ['dbname' => 'fitsc_account'],
    ],
    'kintone' => ['storage_root' => $tmp . '/kintone_storage'],
    'roster' => [
        'worker' => ['lock_file' => $tmp . '/worker.lock'],
        // このテストでは書込みと空席の自動解除を有効にする（既定はどちらも無効）
        'officers' => ['write_enabled' => true, 'clear_enabled' => true],
    ],
];
file_put_contents($tmp . '/config.php', '<?php return ' . var_export($config, true) . ';');
putenv('FITSC_CONFIG_FILE=' . $tmp . '/config.php');

require_once dirname(__DIR__) . '/apps/roster_core/bootstrap.php';
require_once __DIR__ . '/support/fake_kintone.php';

$GLOBALS['failures'] = 0;
$GLOBALS['passes'] = 0;
function check(bool $condition, string $label, mixed $detail = null): void
{
    $GLOBALS[$condition ? 'passes' : 'failures']++;
    echo ($condition ? '  ok  - ' : '  NG  - ') . $label . ($condition || $detail === null ? '' : ' :: ' . (is_scalar($detail) ? (string)$detail : json_encode($detail, JSON_UNESCAPED_UNICODE))) . "\n";
}
function section(string $title): void
{
    echo "\n# {$title}\n";
}
function member(string $sid, string $name, array $roles, string $status = '在籍'): array
{
    [$family, $given] = explode(' ', $name);
    return ['key' => 'k' . $sid, 'kintone_row_id' => null, 'membership_status' => $status, 'family_name' => $family, 'personal_name' => $given, 'student_id' => $sid, 'roles' => $roles, 'phone_number' => '090-0000-0000', 'uses_group_email' => false, 'is_website_editor' => false];
}
function person(int $id, string $sid, string $family, string $given, array $over = []): array
{
    return $over + ['id' => $id, 'revision' => 3, 'student_id' => $sid, 'family_name' => $family, 'personal_name' => $given, 'mail' => roster_student_profile($sid)['mail'] ?? '', 'depend' => '大学院', 'type' => '大学院 学生', 'org_depend_state' => '無'];
}
/**
 * 名簿の行を作る。役職のチェックは役員枠の割り当て（$slots）から作り、枠を持たない人は名簿の役職（$role）をチェックする。
 * 画面と同じく、チェックから決まる枠が $slots と一致することを確かめる（テストの前提の誤りを早く見つける）。
 */
function roster_input(array $members, array $slots): array
{
    $slotRoles = array_column(roster_officer_slot_definitions(), 'role', 'key');
    $rows = [];
    foreach ($members as [$sid, $name, $role, $status]) {
        $roles = [];
        foreach ($slots as $key => $holder) {
            if ($holder === $sid) {
                $roles[] = $slotRoles[$key];
            }
        }
        if ($roles === [] && $role !== '-') {
            $roles[] = $role;
        }
        $rows[] = member($sid, $name, $roles, $status);
    }
    $derived = array_filter(roster_officers_from_rows(roster_normalize_rows($rows))['slots'], static fn(string $v): bool => $v !== '');
    if ($derived != $slots) {
        throw new LogicException('役職のチェックから決まる枠が想定と違います: ' . json_encode($derived));
    }
    return $rows;
}
function ledger_slots(FakeKintone $fake, array $map): array
{
    $slots = [];
    foreach ($map as $prefix => $sid) {
        $p = array_values(array_filter($fake->people, static fn(array $x): bool => $x['student_id'] === $sid))[0] ?? null;
        $slots[$prefix . '_stundet_id'] = $sid;
        $slots[$prefix . '_name'] = $p ? $p['family_name'] . $p['personal_name'] : '';
        $slots[$prefix . '_mail'] = $p ? $p['mail'] : '';
    }
    return $slots;
}
function clock(string $at): void
{
    roster_test_clock(new DateTimeImmutable($at, new DateTimeZone('Asia/Tokyo')), true);
}

$fake = new FakeKintone();
$fake->officerFieldsMigrated = true;
roster_kintone_test_transport(fn(string $m, string $p, array $payload, int $t): array => $fake->handle($m, $p, $payload, $t), true);

$pdo = roster_db();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['roster_apply_steps', 'roster_group_apply_guards', 'roster_officer_history', 'roster_apply_attempts', 'roster_apply_jobs', 'roster_acceptances', 'roster_reviews', 'roster_revisions', 'roster_row_links', 'roster_cases', 'roster_group_verifications', 'roster_group_directory', 'roster_worker_heartbeats'] as $table) {
    $pdo->exec('TRUNCATE TABLE ' . $table);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("DELETE FROM managed_forms WHERE slug LIKE 'roster-apply-test-%'");
$makeForm = static function (string $suffix, array $settings) use ($pdo): array {
    $pdo->prepare('INSERT INTO managed_forms (slug, name, is_active, settings_json) VALUES (:s, :n, 1, :j)')->execute([
        ':s' => 'roster-apply-test-' . $suffix . '-' . getmypid(),
        ':n' => '役員反映テスト ' . $suffix,
        ':j' => json_encode($settings + ['form_type' => 'roster', 'roster_fiscal_year' => 2026], JSON_UNESCAPED_UNICODE),
    ]);
    return roster_form_row($pdo, (int)$pdo->lastInsertId());
};
$form = $makeForm('on', ['roster_officer_sync' => true]);
$formOff = $makeForm('off', []);
roster_directory_refresh($pdo);
$staff = ['id' => 9001, 'login_id' => 'staff01', 'display_name' => '担当 花子'];
$admin = ['id' => 9002, 'login_id' => 'admin01', 'display_name' => '管理 太郎'];
$tenant = roster_kintone_tenant();

$submit = static function (array $form, array $rows, string $code) use ($pdo): array {
    $case = roster_case_find($pdo, $form['id'], 2026, $code);
    return roster_group_submit($form, roster_directory_get($code, $pdo), ['verification_id' => 0], $rows, (int)($case['draft_version'] ?? 0), '提出 者', '127.0.0.1');
};
$planFor = static function (array $saved) use ($pdo): ?array {
    return roster_officer_build_plan(roster_case_by_id($pdo, $saved['case_id']), roster_revision_by_id($pdo, $saved['revision_id']));
};
$accept = static function (array $saved, ?string $fingerprint = null) use ($pdo, $staff, $planFor): array {
    $case = roster_case_by_id($pdo, $saved['case_id']);
    $found = roster_kintone_find_group_records((string)$case['group_code']);
    $fingerprint ??= (string)($planFor($saved)['fingerprint'] ?? '');
    return roster_staff_accept($saved['case_id'], $saved['revision_id'], roster_compare_token($found), $staff, $fingerprint);
};
$run = static function (int $jobId): ?array {
    return roster_worker_run(['only_job_id' => $jobId, 'skip_directory' => true, 'worker_name' => 'test'])['processed'][0] ?? null;
};
$steps = static fn(int $jobId): array => array_column(roster_steps_for_job($pdo, $jobId), null, 'step_key');
$history = static fn(string $code): array => roster_officer_history_for_group($pdo, $tenant, $code);
$events = static fn(string $code, string $type): array => array_values(array_filter($history($code), static fn(array $h): bool => $h['event_type'] === $type));
$ledgerOf = static fn(string $code): array => array_values(array_filter($fake->officerRecords, static fn(array $r): bool => $r['group_id'] === $code));
$peopleWith = static fn(string $sid): array => array_values(array_filter($fake->people, static fn(array $p): bool => $p['student_id'] === $sid));
$job = static fn(int $id): array => roster_job_by_id($pdo, $id);
$caseOf = static fn(array $saved): array => roster_case_by_id($pdo, $saved['case_id']);

// CA056 の現状: ID22 に4名、ID21 に現行1件（団体キー移行済み）
$fake->people = [person(1, 'BM24001', '代表', '一郎'), person(2, 'BM24002', '会計', '二郎'), person(3, 'BM24003', '総務', '三郎'), person(4, 'BM24004', '副代', '四郎')];
$fake->officerRecords = [[
    'id' => 500, 'revision' => 7, 'group_id' => 'CA056', 'group_name' => '福工大謎解きサークル', 'group_org' => ['CA056'], 'register_date' => '2025-04-01', 'group_key' => 'CA056',
    'slots' => ledger_slots($fake, ['representative' => 'BM24001', 'deputy_representative_1' => 'BM24004', 'accountant' => 'BM24002', 'general_affairs_1' => 'BM24003']),
]];
$sameMembers = [['BM24001', '代表 一郎', '代表者', '在籍'], ['BM24004', '副代 四郎', '副代表者', '在籍'], ['BM24002', '会計 二郎', '会計長', '在籍'], ['BM24003', '総務 三郎', '総務', '在籍'], ['BM24006', '部員 六郎', '-', '在籍']];
$sameSlots = ['representative' => 'BM24001', 'deputy_representative_1' => 'BM24004', 'accountant' => 'BM24002', 'general_affairs_1' => 'BM24003'];

section('書込み対象でない団体（第1段階との互換）');
$rows = roster_input($sameMembers, $sameSlots);
$s0 = $submit($form, $rows, 'CA056');
$plan0 = $planFor($s0);
check($plan0['gate']['enabled'] === false && str_contains($plan0['gate']['reason'], '書込み対象に指定されていません'), '団体を指定するまでは書込み対象にならない', $plan0['gate']);
$a0 = $accept($s0, '');
$snap0 = json_decode((string)roster_acceptance_by_id($pdo, $a0['acceptance_id'])['snapshot_json'], true);
check(!isset($snap0['snapshot_version']) && empty($a0['officers']) && roster_steps_for_job($pdo, $a0['job_id']) === [], '版2の提出でも書込み対象外なら、ID20 だけの承認（第1段階と同じ形）', array_keys($snap0));
$fake->appCalls = [];
$r = $run($a0['job_id']);
check(($r['status'] ?? '') === 'applied' && $fake->officerWrites() === 0 && count($fake->records) === 1, 'ID20 だけが反映され、ID21・ID22 への書込みは0回', $r);

section('書込み対象の指定（admin）');
try {
    roster_officer_target_set('CA056', $formOff['id'], $admin);
    check(false, '役員情報を受け付けないフォームは指定できない');
} catch (RosterException $e) {
    check(str_contains($e->getMessage(), '役員情報を受け付ける'), '役員情報を受け付けないフォームは指定できない', $e->getMessage());
}
$t = roster_officer_target_set('CA056', $form['id'], $admin);
$guard = roster_guard_get($pdo, $tenant, 'CA056');
check($t['fiscal_year'] === 2026 && (int)$guard['officer_form_id'] === $form['id'] && (int)$guard['generation'] === 1, '団体・フォーム・年度を指定し、設定の世代を進める', $guard);
check($planFor($s0)['gate']['enabled'] === true, '指定後は書込み対象になる');

section('幹部交代なし：登録日と代表者履歴を保持');
clock('2026-02-01 10:00:00');
$s1 = $submit($form, $rows, 'CA056');
$plan1 = $planFor($s1);
check($plan1['writable'] === true && $plan1['ledger']['register_date_mode'] === 'keep' && $plan1['representative']['changed'] === false, '構成が同じなら書込み可能な計画で、登録日は維持', ['wb' => $plan1['write_blockers'], 'b' => $plan1['blockers']]);
$e = null;
try {
    $accept($s1, str_repeat('0', 64));
} catch (RosterException $e) {
}
check($e instanceof RosterException && $e->reason === 'stale', '比較後に計画が変わった（指紋が違う）accept は拒否', $e?->getMessage());
$a1 = $accept($s1);
$snap1 = json_decode((string)roster_acceptance_by_id($pdo, $a1['acceptance_id'])['snapshot_json'], true);
check(($snap1['snapshot_version'] ?? 0) === 2 && $snap1['officers']['ledger']['register_date'] === '2025-04-01' && $snap1['target']['guard_generation'] === 1, 'accept で計画（対象・比較元・登録日・設定の世代）を版2のスナップショットに固定', $snap1['officers']['ledger']);
check(roster_acceptance_by_id($pdo, $a1['acceptance_id'])['snapshot_hash'] === roster_officer_snapshot_hash($snap1), '承認スナップショットのハッシュは計画全体から計算');
check(array_keys($steps($a1['job_id'])) === ['roster', 'person_1', 'person_2', 'person_3', 'person_4', 'ledger'], 'ステップの初期行を accept と同時に作る（ID20 → 人物 → ID21）', array_keys($steps($a1['job_id'])));
$fake->appCalls = [];
$r = $run($a1['job_id']);
$st = $steps($a1['job_id']);
check(($r['status'] ?? '') === 'applied', '全ステップを確認して反映済み', $r);
check($st['person_1']['write_kind'] === 'none' && $st['ledger']['write_kind'] === 'none' && $fake->officerWrites() === 0, '既存参照と変更のない台帳は書き込まずに照合済み', array_column($st, 'write_kind', 'step_key'));
check($ledgerOf('CA056')[0]['register_date'] === '2025-04-01' && $ledgerOf('CA056')[0]['revision'] === 7, 'ID21 の登録日とリビジョンは変わらない');
check(count($events('CA056', 'baseline')) === 1 && $events('CA056', 'change') === [] && $events('CA056', 'baseline')[0]['new_student_id'] === 'BM24001', '初回の書込み前に現任代表者を履歴の基準にし、交代は記録しない', $history('CA056'));

section('幹部の変更：日付をまたいで反映・再試行しても accept 日を使う');
$changeMembers = [['BM24005', '新代 五郎', '代表者', '入部'], ['BM24001', '代表 一郎', '副代表者', '在籍'], ['BM24002', '会計 二郎', '会計長', '在籍'], ['BM24003', '総務 三郎', '総務', '在籍'], ['BM24006', '部員 六郎', '-', '在籍'], ['BM24004', '副代 四郎', '副代表者', '卒部']];
$rows2 = roster_input($changeMembers, ['representative' => 'BM24005', 'deputy_representative_1' => 'BM24001', 'accountant' => 'BM24002', 'general_affairs_1' => 'BM24003']);
clock('2026-02-10 23:30:00');
$s2 = $submit($form, $rows2, 'CA056');
$plan2 = $planFor($s2);
check($plan2['writable'] === true && $plan2['ledger']['register_date_mode'] === 'accept_date' && $plan2['representative']['changed'] === true, '代表者の交代を含む計画（登録日は accept 日）', ['wb' => $plan2['write_blockers'], 'b' => $plan2['blockers']]);
clock('2026-02-10 23:59:30');
$a2 = $accept($s2);
$snap2 = json_decode((string)roster_acceptance_by_id($pdo, $a2['acceptance_id'])['snapshot_json'], true);
check($snap2['accepted_date'] === '2026-02-10' && $snap2['officers']['ledger']['register_date'] === '2026-02-10', 'accept した時点の日本日付を登録日として固定', $snap2['accepted_date']);
clock('2026-02-11 00:05:00');
$fake->inject = static fn($m, $p, $payload) => ($m === 'PUT' && (int)($payload['app'] ?? 0) === 21) ? 'apply_then_timeout' : null;
$r = $run($a2['job_id']);
$fake->inject = null;
$st = $steps($a2['job_id']);
check(($r['status'] ?? '') === 'unknown' && $st['ledger']['status'] === 'unknown' && $st['roster']['status'] === 'verified', '台帳の送信後に通信が切れたら、そのステップだけ結果確認待ち（ID20 は確認済みのまま）', array_column($st, 'status', 'step_key'));
check(count($peopleWith('BM24005')) === 1 && $st[array_search('BM24005', array_column($snap2['officers']['people'], 'student_id', 'step_key'), true)]['status'] === 'verified', '未登録の新代表者を ID22 に1件登録して読み戻した');
check($events('CA056', 'change') === [], '交代の確定前（読戻し前）は履歴に記録しない');
clock('2026-02-11 00:20:00');
$fake->appCalls = [];
$r = $run($a2['job_id']);
$ledger = $ledgerOf('CA056')[0];
check(($r['status'] ?? '') === 'applied' && $fake->officerWrites() === 0, '照合で反映済みと確認でき、同じ書込みを繰り返さない', $r);
check($ledger['register_date'] === '2026-02-10' && $ledger['slots']['representative_stundet_id'] === 'BM24005' && $ledger['slots']['representative_name'] === '新代五郎', '日付をまたいでも登録日は accept 日（2月10日）。代表者は交代', $ledger);
$changes = $events('CA056', 'change');
check(count($changes) === 1 && $changes[0]['previous_student_id'] === 'BM24001' && $changes[0]['new_student_id'] === 'BM24005' && $changes[0]['appointed_on'] === null, '交代を一度だけ履歴に記録（前任・後任、就任日は不明なら空欄）', $changes);
check(count($ledgerOf('CA056')) === 1 && count($peopleWith('BM24005')) === 1, 'ID21 は1件のまま、ID22 の新規登録も1件のまま');
check((int)$caseOf($s2)['last_applied_revision_number'] === (int)$s2['revision_number'], 'ID20 の最終反映版は ID20 の読戻し時に更新');

section('代表者交代後、履歴確定前に処理が中断した場合');
$fake->people[] = person(6, 'BM24006', '部員', '六郎');
$rows3 = roster_input(
    [['BM24006', '部員 六郎', '代表者', '在籍'], ['BM24001', '代表 一郎', '副代表者', '在籍'], ['BM24002', '会計 二郎', '会計長', '在籍'], ['BM24003', '総務 三郎', '総務', '在籍'], ['BM24005', '新代 五郎', '-', '在籍']],
    ['representative' => 'BM24006', 'deputy_representative_1' => 'BM24001', 'accountant' => 'BM24002', 'general_affairs_1' => 'BM24003']
);
clock('2026-03-01 09:00:00');
$s3 = $submit($form, $rows3, 'CA056');
$a3 = $accept($s3);
// ID21 の書込み後、読戻しの前にプロセスが止まった（リースを失ったまま）ことを再現する
$fake->inject = static function ($m, $p, $payload) {
    if ($m === 'GET' && $p === '/k/v1/record.json' && (int)($payload['app'] ?? 0) === 21) {
        throw new RosterLeaseLost('simulated stop');
    }
    return null;
};
$r = $run($a3['job_id']);
$fake->inject = null;
check(($r['status'] ?? '') === 'lease_lost' && $job($a3['job_id'])['status'] === 'running' && $steps($a3['job_id'])['ledger']['phase'] === 'written', '書込み後に停止すると、ジョブは実行中・台帳ステップは送信済みのまま残る', $r);
check($ledgerOf('CA056')[0]['slots']['representative_stundet_id'] === 'BM24006' && count($events('CA056', 'change')) === 1, 'kintone では交代済みだが、履歴はまだ確定していない');
$pdo->prepare('UPDATE roster_apply_jobs SET lease_expires_at = :past WHERE id = :id')->execute([':past' => roster_now_sql(-60), ':id' => $a3['job_id']]);
$recovered = roster_worker_recover_leases($pdo);
check($recovered === 1 && $job($a3['job_id'])['status'] === 'unknown' && $steps($a3['job_id'])['ledger']['status'] === 'unknown', '期限切れのリースを復旧すると、送信済みのステップは結果確認待ちになる');
$fake->appCalls = [];
$r = $run($a3['job_id']);
$changes = $events('CA056', 'change');
check(($r['status'] ?? '') === 'applied' && $fake->officerWrites() === 0, '保存済みの計画から照合を再開し、書込みは繰り返さない', $r);
check(count($changes) === 2 && $changes[1]['previous_student_id'] === 'BM24005' && $changes[1]['new_student_id'] === 'BM24006', '同じ交代を重複登録せず、一度だけ確定する', $changes);
$pdo->prepare('UPDATE roster_apply_jobs SET status = "unknown", next_run_at = :now WHERE id = :id')->execute([':now' => roster_now_sql(), ':id' => $a3['job_id']]);
$r = $run($a3['job_id']);
check(count($events('CA056', 'change')) === 2, '確定後に照合をもう一度実行しても、履歴は増えない', $events('CA056', 'change'));

section('総務の空席と、任意枠の退任者の解除');
$rows4 = roster_input(
    [['BM24006', '部員 六郎', '代表者', '在籍'], ['BM24001', '代表 一郎', '副代表者', '在籍'], ['BM24002', '会計 二郎', '会計長', '在籍'], ['BM24003', '総務 三郎', '-', '退部'], ['BM24005', '新代 五郎', '-', '在籍'], ['BM24007', '平 七郎', '-', '入部']],
    ['representative' => 'BM24006', 'deputy_representative_1' => 'BM24001', 'accountant' => 'BM24002']
);
$s4 = $submit($form, $rows4, 'CA056');
$plan4 = $planFor($s4);
$ga1 = array_column($plan4['slots'], null, 'key')['general_affairs_1'];
check($plan4['writable'] === true && $ga1['operation'] === 'clear', '総務1を空席として受け付け、退部した担当者の解除を計画する', $ga1);
check($plan4['ledger']['register_date_mode'] === 'accept_date', '解除も幹部構成の変更として登録日を更新する');
clock('2026-03-05 12:00:00');
$a4 = $accept($s4);
$r = $run($a4['job_id']);
$ledger = $ledgerOf('CA056')[0];
check(($r['status'] ?? '') === 'applied' && $ledger['slots']['general_affairs_1_stundet_id'] === '' && $ledger['slots']['general_affairs_1_name'] === '' && $ledger['slots']['general_affairs_1_mail'] === '', '総務1の学籍番号・氏名・メールの3項目が空になったことを読み戻して確認', $ledger['slots']);
check($ledger['register_date'] === '2026-03-05', '解除を含む変更の登録日は accept 日');

section('総務1が必須の旧設定では書き込まない');
$fake->officerFieldsMigrated = false;
$rows5 = roster_input(
    [['BM24006', '部員 六郎', '代表者', '在籍'], ['BM24001', '代表 一郎', '副代表者', '在籍'], ['BM24002', '会計 二郎', '会計長', '在籍'], ['BM24005', '新代 五郎', '総務', '在籍'], ['BM24007', '平 七郎', '-', '入部']],
    ['representative' => 'BM24006', 'deputy_representative_1' => 'BM24001', 'accountant' => 'BM24002', 'general_affairs_1' => 'BM24005']
);
$s5 = $submit($form, $rows5, 'CA056');
$plan5 = $planFor($s5);
check($plan5['writable'] === false && (bool)array_filter($plan5['write_blockers'], static fn($m) => str_contains($m, 'general_affairs_1_stundet_id')), '旧設定（総務1が必須・一意キーなし）は書き込む前に解消が必要', $plan5['write_blockers']);
$e = null;
try {
    $accept($s5);
} catch (RosterException $e) {
}
check($e instanceof RosterException && $e->reason === 'officer_blocked', '移行前の設定では役員を含む accept をしない', $e?->getMessage());
$fake->officerFieldsMigrated = true;

section('ID22 の照合：未登録者・氏名不一致・メールの衝突');
$fake->people[1]['family_name'] = '別人';
$plan5 = $planFor($s5);
check($plan5['writable'] === false && (bool)array_filter($plan5['blockers'], static fn($m) => str_contains($m, '氏名が登録者と一致しない')), '既存の登録者と氏名が一致しなければ役員反映を保留', $plan5['blockers']);
$fake->people[1]['family_name'] = '会計';
$fake->people[] = person(8, 'ZZ999', '他', '人', ['mail' => 'mbm24007@bene.fit.ac.jp']);
$rows6 = roster_input(
    [['BM24006', '部員 六郎', '代表者', '在籍'], ['BM24001', '代表 一郎', '副代表者', '在籍'], ['BM24002', '会計 二郎', '会計長', '在籍'], ['BM24007', '平 七郎', '総務', '入部'], ['BM24005', '新代 五郎', '-', '在籍']],
    ['representative' => 'BM24006', 'deputy_representative_1' => 'BM24001', 'accountant' => 'BM24002', 'general_affairs_1' => 'BM24007']
);
$s6 = $submit($form, $rows6, 'CA056');
$plan6 = $planFor($s6);
check($plan6['writable'] === false && (bool)array_filter($plan6['blockers'], static fn($m) => str_contains($m, 'メールアドレスが別の学籍番号')), '未登録者のメールが他人の登録と衝突すれば保留（推測で紐付けない）', $plan6['blockers']);
array_pop($fake->people);
$plan6 = $planFor($s6);
$a6 = $accept($s6);
// accept 後、ワーカーが動く前に別経路で同じ人物が申告どおりに登録された → 一意制約に当たっても同じ人物として確定する
$fake->inject = static function ($m, $p, $payload, $f) {
    if ($m === 'POST' && (int)($payload['app'] ?? 0) === 22 && ($payload['record']['student_id']['value'] ?? '') === 'BM24007') {
        $f->people[] = person(9, 'BM24007', '平', '七郎');
    }
    return null;
};
$r = $run($a6['job_id']);
$fake->inject = null;
$st = $steps($a6['job_id']);
$personStep = array_values(array_filter($st, static fn($s) => (string)$s['target_app'] === 'people' && (int)$s['target_record_id'] === 9));
check(($r['status'] ?? '') === 'applied' && count($peopleWith('BM24007')) === 1 && $personStep !== [], '一意制約に当たったら学籍番号で照合し直し、申告どおりの人物だけを参照する', ['r' => $r, 'st' => array_column($st, 'status', 'step_key')]);

section('一部反映：ID20 の確認後に ID22 が変わった場合');
$rows7 = roster_input(
    [['BM24006', '部員 六郎', '代表者', '在籍'], ['BM24001', '代表 一郎', '副代表者', '在籍'], ['BM24002', '会計 二郎', '会計長', '在籍'], ['BM24007', '平 七郎', '総務', '在籍'], ['BM24005', '新代 五郎', '-', '在籍'], ['BM24008', '入部 八郎', '-', '入部']],
    ['representative' => 'BM24006', 'deputy_representative_1' => 'BM24001', 'accountant' => 'BM24002', 'general_affairs_1' => 'BM24007']
);
clock('2026-04-01 10:00:00');
$s7 = $submit($form, $rows7, 'CA056');
$a7 = $accept($s7);
$fake->people[0]['family_name'] = '改姓';  // accept 後に BM24001 の氏名が登録者アプリで変わった
$r = $run($a7['job_id']);
$st = $steps($a7['job_id']);
$case7 = $caseOf($s7);
check(($r['status'] ?? '') === 'conflict' && $st['roster']['status'] === 'verified' && $st['ledger']['status'] === 'pending', 'ID20 は確認済み、ID22 の参照先の変化で役員の反映は競合として停止', array_column($st, 'status', 'step_key'));
check((int)$case7['last_applied_revision_number'] === (int)$s7['revision_number'] && $case7['apply_state'] === 'conflict', '名簿の反映済み版と、役員の未完了（競合）を区別して記録', [$case7['last_applied_revision_number'], $case7['apply_state']]);
$fake->people[0]['family_name'] = '代表';  // 担当者が登録者アプリで確認・訂正した
roster_staff_revoke($s7['case_id'], $a7['job_id'], '登録者の確認後に再承認', $staff);
$a7b = $accept($s7);
$r = $run($a7b['job_id']);
$st = $steps($a7b['job_id']);
check(($r['status'] ?? '') === 'applied', '取り消して最新の差分で再承認すると、残りを反映できる', ['r' => $r, 'w' => array_column($st, 'write_kind', 'step_key')]);
check($st['roster']['write_kind'] === 'none' && (int)$job($a7b['job_id'])['before_revision'] === (int)$job($a7b['job_id'])['after_revision'], '再承認では ID20 は変更なし（書き込まずに照合済み）', $st['roster']);

section('5人全員が幹部、代表者が会計長も兼務（新設団体）');
roster_officer_target_set('CA001', $form['id'], $admin);
$fake->groups[1]['revision'] = 1;
$rows8 = roster_input(
    [['BM24101', '兼務 太郎', '会計長', '在籍'], ['BM24102', '副部 次郎', '副代表者', '在籍'], ['BM24103', '総務 三子', '総務', '在籍'], ['BM24104', '副会 四子', '副会計長', '在籍'], ['BM24105', '支援 五子', 'マネージャー', '入部']],
    ['representative' => 'BM24101', 'accountant' => 'BM24101', 'deputy_representative_1' => 'BM24102', 'general_affairs_1' => 'BM24103', 'deputy_accountant_1' => 'BM24104', 'general_affairs_2' => 'BM24105']
);
clock('2026-04-10 15:00:00');
$s8 = $submit($form, $rows8, 'CA001');
$plan8 = $planFor($s8);
check($plan8['writable'] === true && $plan8['ledger']['operation'] === 'create' && count($plan8['people']) === 5, '兼務する人の照合は1人分。台帳は新規作成', ['wb' => $plan8['write_blockers'], 'b' => $plan8['blockers']]);
$a8 = $accept($s8);
// 新規作成の送信後に通信が切れても、団体キーで照合して1件のまま確定する
$fake->inject = static fn($m, $p, $payload) => ($m === 'POST' && (int)($payload['app'] ?? 0) === 21) ? 'apply_then_timeout' : null;
$r = $run($a8['job_id']);
$fake->inject = null;
check(($r['status'] ?? '') === 'unknown' && count($ledgerOf('CA001')) === 1, '新規作成の成否不明は結果確認待ち', $r);
$r = $run($a8['job_id']);
$created = $ledgerOf('CA001');
check(($r['status'] ?? '') === 'applied' && count($created) === 1 && $created[0]['group_key'] === 'CA001' && $created[0]['register_date'] === '2026-04-10', '照合で確定し、ID21 は1件・団体キーと登録日（accept 日）付き', $created);
check($created[0]['slots']['representative_stundet_id'] === 'BM24101' && $created[0]['slots']['accountant_stundet_id'] === 'BM24101' && $created[0]['slots']['accountant_name'] === '兼務太郎', 'ID21 の異なる枠に同じ人物を設定', $created[0]['slots']);
check(count($peopleWith('BM24101')) === 1 && count($peopleWith('BM24105')) === 1, '兼務する人の ID22 は1件');
$base = $events('CA001', 'baseline');
check(count($base) === 1 && $base[0]['new_student_id'] === 'BM24101' && $events('CA001', 'change') === [], '新設団体は初回登録した代表者を履歴の起点にする', $history('CA001'));

section('同じ団体の並行追加と、別フォームとの競合');
roster_officer_target_set('OR001', $form['id'], $admin);
$rows9 = roster_input(
    [['BM24201', '自治 一郎', '代表者', '在籍'], ['BM24202', '自治 二郎', '副代表者', '在籍'], ['BM24203', '自治 三郎', '会計長', '在籍'], ['BM24204', '自治 四郎', '-', '在籍'], ['BM24205', '自治 五郎', '-', '在籍']],
    ['representative' => 'BM24201', 'deputy_representative_1' => 'BM24202', 'accountant' => 'BM24203']
);
$s9 = $submit($form, $rows9, 'OR001');
$a9 = $accept($s9);
$sOther = $submit($formOff, $rows9, 'OR001');
$e = null;
try {
    $accept($sOther, '');
} catch (RosterException $e) {
}
check($e instanceof RosterException && $e->reason === 'busy' && str_contains($e->getMessage(), '別の名簿'), '同じ団体の別フォームの accept は、未完了の反映がある間は拒否', $e?->getMessage());
// accept 後、標準画面から同じ団体の台帳が作られた
$fake->people[] = person(20, 'BM24201', '自治', '一郎');
$fake->officerRecords[] = ['id' => 900, 'revision' => 1, 'group_id' => 'OR001', 'group_name' => '学生自治会', 'register_date' => '2026-04-01', 'group_key' => 'OR001', 'slots' => ledger_slots($fake, ['representative' => 'BM24201'])];
array_pop($fake->people);
$r = $run($a9['job_id']);
$st = $steps($a9['job_id']);
check(($r['status'] ?? '') === 'conflict' && $st['ledger']['error_code'] === 'LEDGER_CREATED' && count($ledgerOf('OR001')) === 1, '計画にない台帳が作られていれば追加せずに競合（ID21 は1件のまま）', ['r' => $r, 'st' => $st['ledger']['error_code']]);

section('書込み対象の設定を変えたら、変更前の accept は書き込まない');
$rows10 = roster_input([['BM24006', '部員 六郎', '代表者', '在籍'], ['BM24001', '代表 一郎', '副代表者', '在籍'], ['BM24002', '会計 二郎', '会計長', '在籍'], ['BM24007', '平 七郎', '総務', '在籍'], ['BM24005', '新代 五郎', '-', '在籍']],
    ['representative' => 'BM24006', 'deputy_representative_1' => 'BM24001', 'accountant' => 'BM24002', 'general_affairs_1' => 'BM24007']);
$s10 = $submit($form, $rows10, 'CA056');
$a10 = $accept($s10);
roster_officer_target_set('CA056', $form['id'], $admin);  // 世代が進む
$writesBefore = $fake->writes;
$r = $run($a10['job_id']);
check(($r['status'] ?? '') === 'failed' && $steps($a10['job_id'])['roster']['error_code'] === 'OFFICER_WRITE_BLOCKED' && $fake->writes === $writesBefore, '設定の世代が変わった accept は、ID20 も含めて書き込まずに停止', ['r' => $r, 'w' => $fake->writes - $writesBefore]);

section('学籍番号の末尾に空白がある登録者（本番 ID22 にある形）');
// 実機の kintone は末尾の半角空白を無視して照合し、ルックアップ先（ID21）にも参照元の値を空白付きでコピーする（2026-12 試作アプリで確認）
$i = array_search('BM24006', array_column($fake->people, 'student_id'), true);
$fake->people[$i]['student_id'] = 'BM24006 ';
foreach ($fake->officerRecords as &$rec) {
    if ($rec['group_id'] === 'CA056') {
        $rec['slots']['representative_stundet_id'] = 'BM24006 ';
        $rec['slots']['representative_name'] = '旧姓六郎';  // コピーが古い（keep 枠で取り直す）
    }
}
unset($rec);
$changesBefore = count($events('CA056', 'change'));
$s11 = $submit($form, $rows10, 'CA056');
$plan11 = $planFor($s11);
$rep11 = array_column($plan11['people'], null, 'student_id')['BM24006'] ?? [];
check($plan11['writable'] === true && ($rep11['operation'] ?? '') === 'reference' && $plan11['representative']['changed'] === false,
    '末尾の空白だけが違う学籍番号は同じ人として参照し、代表者の交代にしない', ['wb' => $plan11['write_blockers'], 'b' => $plan11['blockers'], 'op' => $rep11['operation'] ?? null]);
$a11 = $accept($s11);
$r = $run($a11['job_id']);
$led11 = $ledgerOf('CA056')[0];
check(($r['status'] ?? '') === 'applied' && $steps($a11['job_id'])['ledger']['status'] === 'verified' && $led11['slots']['representative_stundet_id'] === 'BM24006 ',
    'ルックアップ先に空白付きの値がコピーされても、読戻しで確認済みになる', ['r' => $r, 'ledger' => $steps($a11['job_id'])['ledger']['error_code']]);
check($led11['slots']['representative_name'] === '部員六郎' && count($events('CA056', 'change')) === $changesBefore, 'コピーは取り直すが、交代の履歴は増えない', ['name' => $led11['slots']['representative_name'], 'history' => $history('CA056')]);

section('記録に個人情報を残さない');
// 実機の GAIA_LO04 は送った値をメッセージに含める（2026-12 試作アプリで確認）。記録するメッセージでは値を伏せる
$fake->inject = static fn($m, $p, $payload) => ($m === 'PUT' && (int)($payload['app'] ?? 0) === 21)
    ? ['status' => 400, 'body' => ['code' => 'GAIA_LO04', 'message' => 'フィールド「representative_stundet_id」の値「BM24001」が、ルックアップの参照先のフィールドにないか、またはアプリやフィールドの閲覧権限がありません。']]
    : null;
$e = null;
try {
    roster_kintone_request('PUT', '/k/v1/record.json', ['app' => 21, 'id' => 1, 'record' => []], [roster_kintone_app_context('officers')]);
} catch (RosterKintoneError $e) {
}
$fake->inject = null;
check($e instanceof RosterKintoneError && $e->kintoneCode === 'GAIA_LO04' && roster_kintone_classify($e, true) === 'validation'
    && !str_contains($e->getMessage(), 'BM24001') && str_contains($e->getMessage(), 'representative_stundet_id'),
    'ルックアップ失敗のメッセージから送った学籍番号を伏せる（フィールドコードは残し、入力エラーとして扱う）', $e?->getMessage());
$texts = implode("\n", array_merge(
    array_map('strval', $pdo->query('SELECT CONCAT_WS(" ", step_key, error_code, error_message) FROM roster_apply_steps')->fetchAll(PDO::FETCH_COLUMN) ?: []),
    array_map('strval', $pdo->query('SELECT CONCAT_WS(" ", step_key, message, detail_json) FROM roster_apply_attempts')->fetchAll(PDO::FETCH_COLUMN) ?: [])
));
$leaks = array_values(array_filter(['BM24001', 'BM24005', 'BM24006', 'BM24007', 'BM24101', 'BM24201', '代表 一郎', '代表　一郎', '新代', '兼務 太郎', '兼務　太郎', '@bene.fit.ac.jp'], static fn(string $needle): bool => str_contains($texts, $needle)));
check($leaks === [], 'ステップ・試行の記録に学籍番号・氏名・メールを含めない', $leaks);

section('まとめて指定（admin）');
// いま: CA056・CA001 は $form（2026年度）を指定済み、OR001 は外しておく（未指定）。CA099 は解散で提出対象外
roster_officer_target_clear('OR001', $admin);
$gen = static fn(string $code): int => (int)(roster_guard_get($pdo, $tenant, $code)['generation'] ?? -1);
$s12 = $submit($form, $rows10, 'CA056');
$a12 = $accept($s12);  // 役員を含む処理待ちの反映（まだ実行しない）
$cand = roster_officer_target_candidates($pdo);
check(array_keys($cand) === ['CA001', 'CA056', 'OR001'] && $cand['CA056']['officer_pending'] === true && $cand['CA001']['officer_pending'] === false && $cand['OR001']['form_id'] === 0,
    '候補は団体一覧の提出対象団体（解散は除く）で、今の指定と役員を含む処理待ちの有無が分かる', $cand);
$form27 = $makeForm('2027', ['roster_officer_sync' => true, 'roster_fiscal_year' => 2027]);
$pv = roster_officer_target_bulk_preview(null, $form27['id'], $pdo);
check($pv['fiscal_year'] === 2027 && $pv['new'] === ['OR001'] && $pv['switch'] === ['CA001', 'CA056'] && $pv['same'] === [] && $pv['pending'] === ['CA056'],
    '下見：全団体を2027年度へ指定すると、未指定は新規・指定済みは切り替え、処理待ちのある団体は止まる側に数える', $pv);
$pv = roster_officer_target_bulk_preview(['ca056 ', 'CA056', 'CA099', 'ZZ999'], $form['id'], $pdo);
check($pv['same'] === ['CA056'] && $pv['skipped'] === ['CA099', 'ZZ999'] && $pv['pending'] === [] && $pv['new'] === [],
    '下見：選んだ団体は正規化して重複を除き、同じ指定は変更なし（処理待ちは止まらない）、対象外は飛ばす', $pv);
$genBefore = $gen('CA056');
$res = roster_officer_target_set_many(['CA056', 'CA099'], $form['id'], $admin);
check($res['unchanged'] === ['CA056'] && $res['skipped'] === ['CA099'] && $res['set'] === [] && $res['switched'] === [] && $gen('CA056') === $genBefore,
    '同じフォーム・年度を指定済みの団体は世代を進めない', ['res' => $res, 'gen' => [$genBefore, $gen('CA056')]]);
$r = $run($a12['job_id']);
check(($r['status'] ?? '') === 'applied', '世代を進めないので、処理待ちの accept はそのまま反映される', $r);
$s13 = $submit($form, $rows10, 'CA056');
$a13 = $accept($s13);  // 切り替えで止まる側の処理待ち
$gens = ['CA001' => $gen('CA001'), 'CA056' => $gen('CA056'), 'OR001' => $gen('OR001')];
$res = roster_officer_target_set_many(null, $form27['id'], $admin);
$g56 = roster_guard_get($pdo, $tenant, 'CA056');
check($res['scope'] === 'all' && $res['set'] === ['OR001'] && $res['switched'] === ['CA001', 'CA056'] && $res['unchanged'] === [] && $res['failed'] === []
    && (int)$g56['officer_form_id'] === $form27['id'] && (int)$g56['officer_fiscal_year'] === 2027,
    '全団体をまとめて指定：新規と切り替えを数え、フォーム・年度を書き換える', $res);
check($gen('CA001') === $gens['CA001'] + 1 && $gen('CA056') === $gens['CA056'] + 1 && $gen('OR001') === $gens['OR001'] + 1, '指定が変わった団体は世代を1つ進める', [$gens, $gen('CA001'), $gen('CA056'), $gen('OR001')]);
$writesBefore = $fake->writes;
$r = $run($a13['job_id']);
check(($r['status'] ?? '') === 'failed' && $steps($a13['job_id'])['roster']['error_code'] === 'OFFICER_WRITE_BLOCKED' && $fake->writes === $writesBefore,
    '切り替えた団体の、切替前の accept は実行時に止まる', $r);
$res = roster_officer_target_set_many(null, $form27['id'], $admin);
check($res['unchanged'] === ['CA001', 'CA056', 'OR001'] && $res['set'] === [] && $res['switched'] === [] && $gen('CA056') === $gens['CA056'] + 1,
    'もう一度実行しても変更なし（世代は進まない）', $res);
// 1団体の失敗で全体を止めない：別の接続が OR001 の予約行をロックしている間に実行する
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
$other = new PDO('mysql:host=' . $db['host'] . ';port=' . $db['port'] . ';dbname=fitsc_forms;charset=utf8mb4', $db['user'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$other->beginTransaction();
$other->prepare('SELECT * FROM roster_group_apply_guards WHERE tenant = :t AND group_code = :g FOR UPDATE')->execute([':t' => $tenant, ':g' => 'OR001']);
$res = roster_officer_target_set_many(null, $form['id'], $admin);
$other->rollBack();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
check($res['failed'] === ['OR001'] && $res['switched'] === ['CA001', 'CA056'] && (int)roster_guard_get($pdo, $tenant, 'OR001')['officer_form_id'] === $form27['id'],
    'ロック待ちで指定できなかった団体だけを失敗として返し、他の団体は指定する', $res);
$res = roster_officer_target_set_many(null, $form['id'], $admin);
check($res['switched'] === ['OR001'] && $res['unchanged'] === ['CA001', 'CA056'] && $res['failed'] === [], 'もう一度実行すると、失敗した団体だけを指定する', $res);
foreach ([[[], '団体を選んでください'], [['CA099'], null]] as [$codes, $needle]) {
    $e = null;
    try {
        $res = roster_officer_target_set_many($codes, $form['id'], $admin);
    } catch (RosterException $e) {
    }
    if ($needle !== null) {
        check($e instanceof RosterException && str_contains($e->getMessage(), $needle), '選んだ団体が空なら指定しない', $e?->getMessage());
    } else {
        check($e === null && $res['skipped'] === ['CA099'] && $res['set'] === [] && $res['switched'] === [], '対象外の団体だけを選んだときは、飛ばしたことだけを返す', $res);
    }
}
$e = null;
try {
    roster_officer_target_set_many(null, $formOff['id'], $admin);
} catch (RosterException $e) {
}
check($e instanceof RosterException && str_contains($e->getMessage(), '役員情報を受け付ける'), '役員情報を受け付けないフォームへはまとめて指定できない', $e?->getMessage());
roster_test_clock(null, true);

echo "\n" . $GLOBALS['passes'] . ' passed, ' . $GLOBALS['failures'] . " failed\n";
exit($GLOBALS['failures'] > 0 ? 1 : 0);
