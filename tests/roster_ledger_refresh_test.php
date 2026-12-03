<?php

declare(strict_types=1);

/**
 * 役員台帳（ID21）の団体情報（ID7 からのコピー）の取り直しの検証
 *
 * 実レコードは使わず、kintone は FakeKintone で置き換える。fitsc_forms の roster_* テーブルを空にするため、
 * ローカルの使い捨てDB以外では実行しないこと（接続先は tests/roster_workflow_test.php と同じ）。
 *
 *   php -d extension=pdo_mysql -d extension=mbstring tests/roster_ledger_refresh_test.php
 */

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/roster_ledger_refresh_test_' . getmypid();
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
        'officers' => [
            'write_enabled' => true,
            // このテストでは取り直しを有効にする（既定は無効）。1回の上限は件数の繰越しを確かめるため小さくする
            'ledger_refresh' => ['enabled' => true, 'interval_minutes' => 1440, 'retry_minutes' => 60, 'max_updates' => 3],
        ],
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
function clock(string $at): void
{
    roster_test_clock(new DateTimeImmutable($at, new DateTimeZone('Asia/Tokyo')), true);
}
function person(int $id, string $sid, string $family, string $given): array
{
    return ['id' => $id, 'revision' => 3, 'student_id' => $sid, 'family_name' => $family, 'personal_name' => $given, 'mail' => strtolower($sid) . '@bene.fit.ac.jp', 'depend' => '情報工学科', 'type' => '大学 学生', 'org_depend_state' => '無'];
}
function slots(FakeKintone $fake, array $map): array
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

$fake = new FakeKintone();
$fake->officerFieldsMigrated = true;
$fake->officerStatusCopy = true;
roster_kintone_test_transport(fn(string $m, string $p, array $payload, int $t): array => $fake->handle($m, $p, $payload, $t), true);

$pdo = roster_db();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['roster_apply_steps', 'roster_group_apply_guards', 'roster_officer_history', 'roster_apply_attempts', 'roster_apply_jobs', 'roster_acceptances', 'roster_reviews', 'roster_revisions', 'roster_row_links', 'roster_cases', 'roster_group_verifications', 'roster_group_directory', 'roster_worker_heartbeats'] as $table) {
    $pdo->exec('TRUNCATE TABLE ' . $table);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("DELETE FROM managed_forms WHERE slug LIKE 'roster-ledger-test-%'");
$pdo->prepare('INSERT INTO managed_forms (slug, name, is_active, settings_json) VALUES (:s, :n, 1, :j)')->execute([
    ':s' => 'roster-ledger-test-' . getmypid(),
    ':n' => '団体情報の取り直しテスト',
    ':j' => json_encode(['form_type' => 'roster', 'roster_fiscal_year' => 2026, 'roster_officer_sync' => true], JSON_UNESCAPED_UNICODE),
]);
$form = roster_form_row($pdo, (int)$pdo->lastInsertId());
roster_directory_refresh($pdo);
$staff = ['id' => 9001, 'login_id' => 'staff01', 'display_name' => '担当 花子'];
$admin = ['id' => 9002, 'login_id' => 'admin01', 'display_name' => '管理 太郎'];
$settings = roster_ledger_refresh_settings();
$ledger = static function (string $code) use ($fake): ?array {
    foreach ($fake->officerRecords as $r) {
        if ($r['group_id'] === $code) {
            return $r;
        }
    }
    return null;
};
$puts = static fn(): array => array_values(array_filter($fake->appCalls, static fn(array $c): bool => $c[0] === 'PUT' && $c[1] === 21));
$full = ['representative' => 'BM24001', 'deputy_representative_1' => 'BM24004', 'accountant' => 'BM24002', 'general_affairs_1' => 'BM24003'];

$fake->people = [person(1, 'BM24001', '代表', '一郎'), person(2, 'BM24002', '会計', '二郎'), person(3, 'BM24003', '総務', '三郎'), person(4, 'BM24004', '副代', '四郎')];
// ID7: CA056・CA001・OR001 は活動中、CA099 は解散（FakeKintone の既定）
$fake->officerRecords = [
    // コピーが ID7 と一致（送らない）
    ['id' => 500, 'revision' => 7, 'group_id' => 'CA056', 'group_name' => '福工大謎解きサークル', 'group_org' => ['CA056'], 'group_status' => '活動中', 'register_date' => '2025-04-01', 'group_key' => 'CA056', 'slots' => slots($fake, $full)],
    // 活動状況のコピーが空（項目を追加した直後の形）
    ['id' => 501, 'revision' => 2, 'group_id' => 'CA001', 'group_name' => 'アイスホッケー', 'group_org' => ['CA001'], 'group_status' => '', 'register_date' => '2025-04-01', 'group_key' => 'CA001', 'slots' => slots($fake, $full)],
    // ID7 で解散になったが、コピーは活動中のまま
    ['id' => 502, 'revision' => 4, 'group_id' => 'CA099', 'group_name' => '解散した部', 'group_org' => ['CA099'], 'group_status' => '活動中', 'register_date' => '2024-11-09', 'group_key' => 'CA099', 'slots' => slots($fake, $full)],
    // 必須の副代表者1が空の旧レコード（kintone が保存を断る）
    ['id' => 503, 'revision' => 2, 'group_id' => 'OR001', 'group_name' => '学生自治会', 'group_org' => ['OR001'], 'group_status' => '', 'register_date' => '2024-11-09', 'group_key' => 'OR001', 'slots' => slots($fake, ['representative' => 'BM24001', 'accountant' => 'BM24002'])],
    // ID7 にない団体（送るとルックアップが失敗する）
    ['id' => 504, 'revision' => 1, 'group_id' => 'CA777', 'group_name' => '消えた団体', 'group_org' => ['CA777'], 'group_status' => '活動中', 'register_date' => '2024-11-09', 'group_key' => 'CA777', 'slots' => slots($fake, $full)],
];

section('設定と実行の時期');
check(roster_ledger_refresh_settings() === ['enabled' => true, 'interval_minutes' => 1440, 'retry_minutes' => 60, 'max_updates' => 3], '設定を読み込む', roster_ledger_refresh_settings());
$bootDefaults = roster_default_config()['officers']['ledger_refresh'];
check($bootDefaults['enabled'] === false && $bootDefaults['interval_minutes'] === 1440, '既定は無効・1日1回', $bootDefaults);
check(roster_ledger_refresh_status($pdo, ['enabled' => false] + $settings)['is_due'] === false, '無効のときは実行しない');
clock('2026-12-03 03:00:00');
check(roster_ledger_refresh_status($pdo, $settings)['is_due'] === true, '一度も実行していなければ実行する');

section('ID7 と違うレコードだけ group_id を送り直す');
$fake->appCalls = [];
$sum = roster_ledger_refresh_run($pdo, $settings);
check($sum['status'] === 'ok' && $sum['checked'] === 5 && $sum['outdated'] === 3, '5件を確認し、ID7 と違う3件（CA001・CA099・OR001）を見つける', $sum);
check($sum['fields'] === ['group_name', 'group_org', 'group_status'], '比べる項目はルックアップの設定から読む', $sum['fields']);
check($sum['updated'] === 2 && $sum['verified'] === 2 && $ledger('CA001')['group_status'] === '活動中' && $ledger('CA099')['group_status'] === '解散', '送り直した2件は、読み戻しで ID7 の値になったことを確かめる', $sum);
check(count($puts()) === 3 && $ledger('CA056')['revision'] === 7, '一致しているレコード（CA056）は送らず、リビジョンも変えない', $puts());
check($sum['missing_group'] === ['CA777'] && $ledger('CA777')['group_status'] === '活動中', 'ID7 にない団体は送らずに記録する', $sum['missing_group']);
$f = $sum['failed'][0] ?? [];
check(count($sum['failed']) === 1 && $f['group'] === 'OR001' && $f['reason'] === 'validation' && $f['retryable'] === false && in_array('deputy_representative_1_stundet_id', $f['fields'] ?? [], true),
    '必須が空の旧レコードは保存できないことを、団体コードと項目コードで記録して続ける', $sum['failed']);
check(($ledger('CA001')['slots']['representative_stundet_id'] ?? '') === 'BM24001' && $ledger('CA001')['register_date'] === '2025-04-01', '役員の枠と登録日は変えない');
$stored = roster_ledger_refresh_status($pdo, $settings);
check($stored['status'] === 'ok' && $stored['is_due'] === false && ($stored['summary']['updated'] ?? null) === 2, '結果を記録し、正常に終わった直後は実行しない', $stored);
$json = (string)$stored['row']['last_summary'];
$leaks = array_values(array_filter(['BM240', '代表', '一郎', '@bene', 'アイスホッケー'], static fn(string $n): bool => str_contains($json, $n)));
check($leaks === [], '記録には団体コード・件数・項目コードだけを残し、氏名・学籍番号・団体名を含めない', $leaks);

section('間隔と再試行');
clock('2026-12-03 20:00:00');
check(roster_ledger_refresh_status($pdo, $settings)['is_due'] === false, '1日たつまでは実行しない');
clock('2026-12-04 03:01:00');
check(roster_ledger_refresh_status($pdo, $settings)['is_due'] === true, '1日たったら実行する');
$fake->appCalls = [];
$sum2 = roster_ledger_refresh_run($pdo, $settings);
check($sum2['outdated'] === 1 && $sum2['updated'] === 0 && count($puts()) === 1 && $sum2['status'] === 'ok', '2回目は保存できない旧レコードだけが残り、ほかは送らない', $sum2);

section('反映待ちのジョブがある団体は飛ばす');
// CA056 の名簿を accept して、ワーカーが動く前に ID7 の団体名が変わった
roster_officer_target_set('CA056', $form['id'], $admin);
$members = [['BM24001', '代表 一郎', '代表者'], ['BM24004', '副代 四郎', '副代表者'], ['BM24002', '会計 二郎', '会計長'], ['BM24003', '総務 三郎', '総務'], ['BM24006', '部員 六郎', '-']];
$rows = [];
foreach ($members as [$sid, $name, $role]) {
    $rows[] = ['key' => 'k' . $sid, 'kintone_row_id' => null, 'membership_status' => '在籍', 'name' => $name, 'student_id' => $sid, 'role' => $role, 'phone_number' => '090-0000-0000', 'uses_group_email' => false, 'is_website_editor' => false];
}
$people = [];
foreach (array_slice($members, 0, 4) as [$sid, $name]) {
    [$family, $given] = explode(' ', $name);
    $people[] = ['student_id' => $sid, 'family_name' => $family, 'personal_name' => $given, 'mail' => strtolower($sid) . '@bene.fit.ac.jp', 'depend' => '情報工学科', 'type' => '大学 学生', 'org_depend_state' => '無'];
}
$saved = roster_group_submit($form, roster_directory_get('CA056', $pdo), ['verification_id' => 0], $rows, 0, '提出 者', '127.0.0.1', ['slots' => $full, 'people' => $people]);
$plan = roster_officer_build_plan(roster_case_by_id($pdo, $saved['case_id']), roster_revision_by_id($pdo, $saved['revision_id']));
$accepted = roster_staff_accept($saved['case_id'], $saved['revision_id'], roster_compare_token(roster_kintone_find_group_records('CA056')), $staff, (string)$plan['fingerprint']);
$fake->groups[0]['name'] = '謎解きサークル';
clock('2026-12-05 03:02:00');
$fake->appCalls = [];
$sum3 = roster_ledger_refresh_run($pdo, $settings);
check($sum3['busy'] === ['CA056'] && $sum3['status'] === 'retry' && $ledger('CA056')['revision'] === 7 && count($puts()) === 1, '反映待ちの団体は送らず、次回に回す', $sum3);
check(roster_ledger_refresh_status($pdo, $settings)['is_due'] === false, '飛ばした後も、再試行の間隔（60分）までは実行しない');
$r = roster_worker_run(['only_job_id' => $accepted['job_id'], 'skip_directory' => true, 'worker_name' => 'test'])['processed'][0] ?? null;
check(($r['status'] ?? '') === 'applied', 'accept 済みの反映は、取り直しに邪魔されず完了する（リビジョンの変化で止まらない）', $r);
clock('2026-12-05 04:03:00');
check(roster_ledger_refresh_status($pdo, $settings)['is_due'] === true, '60分たったら再試行する');
$sum4 = roster_ledger_refresh_run($pdo, $settings);
check(in_array('CA056', array_column($sum4['failed'], 'group'), true) === false && $sum4['busy'] === [] && $ledger('CA056')['group_name'] === '謎解きサークル', '反映が終わった団体は次の実行で取り直す', $sum4);

section('リビジョンの競合・件数の上限・読めない設定');
$fake->groups[1]['status'] = '休止';
$fake->groups[2]['name'] = '学生自治会（改）';
$fake->groups[3]['name'] = '解散した部（旧）';
$fake->inject = static fn($m, $p, $payload) => ($m === 'PUT' && (int)($payload['app'] ?? 0) === 21 && (int)($payload['id'] ?? 0) === 501)
    ? ['status' => 409, 'body' => ['code' => 'GAIA_CO02', 'message' => 'revision mismatch']]
    : null;
clock('2026-12-06 04:04:00');
$sum5 = roster_ledger_refresh_run($pdo, $settings);
$fake->inject = null;
$conflict = array_values(array_filter($sum5['failed'], static fn(array $x): bool => $x['group'] === 'CA001'))[0] ?? [];
check(($conflict['reason'] ?? '') === 'revision_changed' && ($conflict['retryable'] ?? false) === true && $sum5['status'] === 'retry', '読んだ後に別の更新があったレコードは上書きせず、再試行にする', $sum5['failed']);
check($sum5['outdated'] === 3 && $sum5['deferred'] === 0 && $ledger('CA099')['group_name'] === '解散した部（旧）', '上限（3件）以内なら全件を処理する', $sum5);
$fake->groups[0]['name'] = 'A';
$fake->groups[1]['name'] = 'B';
$fake->groups[3]['name'] = 'C';
$fake->groups[2]['name'] = 'D';
clock('2026-12-06 05:05:00');
$sum6 = roster_ledger_refresh_run($pdo, $settings);
check($sum6['outdated'] === 4 && $sum6['deferred'] === 1 && $sum6['status'] === 'retry', '上限を超えた分は次回に回す', $sum6);
$fake->lookupSourcesReadable = false;
$fake->appCalls = [];
clock('2026-12-06 06:06:00');
$sum7 = roster_ledger_refresh_run($pdo, $settings);
$fake->lookupSourcesReadable = true;
check($sum7['status'] === 'error' && str_contains((string)$sum7['error'], 'ROSTER_LEDGER_LOOKUP') && $puts() === [], '参照先のトークンがなくルックアップ設定を読めないときは、何も送らずエラーにする', $sum7);

section('反映ワーカーからの実行');
clock('2026-12-06 07:07:00');
$w = roster_worker_run(['skip_directory' => true, 'worker_name' => 'test']);
check(is_array($w['ledger']) && ($w['ledger']['status'] ?? '') !== '' && !isset($w['ledger']['error']), '期限が来ていれば、定期実行の中で取り直す', $w['ledger']);
$w2 = roster_worker_run(['skip_directory' => true, 'worker_name' => 'test']);
check($w2['ledger'] === null, '期限が来ていなければ取り直さない', $w2['ledger']);
clock('2026-12-08 07:07:00');
$w3 = roster_worker_run(['only_job_id' => 999999, 'skip_directory' => true, 'worker_name' => 'test']);
check($w3['ledger'] === null, 'ジョブ指定の実行（画面の「今すぐ反映」）では取り直さない', $w3['ledger']);
$w4 = roster_worker_run(['skip_directory' => true, 'skip_ledger' => true, 'worker_name' => 'test']);
check($w4['ledger'] === null, '--skip-ledger では取り直さない', $w4['ledger']);
$beat = roster_worker_heartbeat_status($pdo);
check(str_contains((string)$beat['row']['last_summary'], '"ledger"'), '反映ワーカーの記録に取り直しの要約の欄がある', $beat['row']['last_summary']);

section('手動実行（--refresh-ledger）');
$lock = roster_worker_acquire_lock();
$busyNow = roster_ledger_refresh_now();
roster_worker_release_lock($lock);
check(($busyNow['status'] ?? '') === 'locked', '反映ワーカーの実行中は待つように返す', $busyNow);
$now = roster_ledger_refresh_now();
check(in_array($now['status'] ?? '', ['ok', 'retry'], true), '間隔を待たずにすぐ実行する', $now);
roster_test_clock(null, true);

echo "\n" . $GLOBALS['passes'] . ' passed, ' . $GLOBALS['failures'] . " failed\n";
exit($GLOBALS['failures'] > 0 ? 1 : 0);
