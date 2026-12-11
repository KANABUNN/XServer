<?php

declare(strict_types=1);

/**
 * 幹部の抽出（Teams の団体幹部用チームへ追加する一覧・CSV）
 * 使う版の選び方（最後の accept・取り消しは除く・年度ごと）、幹部の決め方（入部・在籍で役職あり・兼務）、
 * アドレスの作り方（学部・短大 s、大学院 m、規則に合わなければ空）、CSV の形を確かめる。
 *
 * kintone は FakeKintone（メモリ上の模擬）、DB はローカルの MariaDB を使う（roster_workflow_test.php と同じ準備）。
 *   php -d extension=pdo_mysql -d extension=mbstring tests/roster_officer_export_test.php
 * テストは fitsc_forms の roster_* テーブルを空にするため、本番・共有のDBでは絶対に実行しないこと。
 */

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/roster_officer_export_test_' . getmypid();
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
    'db' => $db + ['dbname' => 'fitsc_book', 'pass' => $db['password']],
    'forms_db' => $db + ['dbname' => 'fitsc_forms', 'pass' => $db['password']],
    'kintone' => ['storage_root' => $tmp . '/kintone_storage'],
    'roster' => [
        'worker' => ['lock_file' => $tmp . '/worker.lock'],
        'verification' => ['mail_transport' => 'log'],
    ],
];
file_put_contents($tmp . '/config.php', '<?php return ' . var_export($config, true) . ';');
putenv('FITSC_CONFIG_FILE=' . $tmp . '/config.php');
putenv('FITSC_ROSTER_DEV_MAIL=1');

require_once dirname(__DIR__) . '/apps/roster_core/bootstrap.php';

$GLOBALS['failures'] = 0;
$GLOBALS['passes'] = 0;
function check(bool $condition, string $label, mixed $detail = null): void
{
    if ($condition) {
        $GLOBALS['passes']++;
        echo "  ok  - {$label}\n";
        return;
    }
    $GLOBALS['failures']++;
    echo "  NG  - {$label}" . ($detail !== null ? ' :: ' . (is_scalar($detail) ? (string)$detail : json_encode($detail, JSON_UNESCAPED_UNICODE)) : '') . "\n";
}
function section(string $title): void
{
    echo "\n# {$title}\n";
}

require_once __DIR__ . '/support/fake_kintone.php';
$fake = new FakeKintone();
$fake->groups[] = ['id' => 'CA200', 'name' => '書道部', 'name_kana' => 'しょどうぶ', 'rank' => '部', 'status' => '活動中', 'mail' => 'shodo@example.jp', 'belong' => ['B_CULTURE']];
roster_kintone_test_transport(fn(string $m, string $p, array $payload, int $t): array => $fake->handle($m, $p, $payload, $t), true);

$pdo = roster_db();
$tables = ['roster_apply_steps', 'roster_group_apply_guards', 'roster_officer_history', 'roster_apply_attempts', 'roster_apply_jobs', 'roster_acceptances', 'roster_reviews', 'roster_revisions', 'roster_row_links', 'roster_cases', 'roster_group_verifications', 'roster_group_directory', 'roster_worker_heartbeats'];
$truncate = static function (PDO $pdo) use ($tables): void {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $table) {
        $pdo->exec('TRUNCATE TABLE ' . $table);
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
};
$truncate($pdo);
$pdo->exec("DELETE FROM managed_forms WHERE slug LIKE 'roster-officer-export-test-%'");
$newForm = static function (PDO $pdo, string $suffix, string $name): array {
    $pdo->prepare('INSERT INTO managed_forms (slug, name, is_active, settings_json) VALUES (:slug, :name, 1, :settings)')->execute([
        ':slug' => 'roster-officer-export-test-' . $suffix . '-' . getmypid(),
        ':name' => $name,
        ':settings' => json_encode(['form_type' => 'roster', 'roster_fiscal_year' => 2026, 'roster_phone_required_scope' => 'officers', 'roster_review_notify' => false], JSON_UNESCAPED_UNICODE),
    ]);
    return roster_form_row($pdo, (int)$pdo->lastInsertId());
};
$formA = $newForm($pdo, 'a', '2026年度 部員名簿（抽出テスト）');
$formB = $newForm($pdo, 'b', '2026年度 部員名簿（抽出テスト・追加分）');
$staff = ['id' => 9001, 'login_id' => 'staff01', 'display_name' => '担当 花子'];
roster_directory_refresh($pdo);

function member(string $family, string $personal, string $sid, string $status, array $roles): array
{
    return ['family_name' => $family, 'personal_name' => $personal, 'student_id' => $sid, 'membership_status' => $status, 'roles' => $roles, 'phone_number' => $roles !== [] ? '090-1234-5678' : '', 'uses_group_email' => false, 'is_website_editor' => false];
}
function submit_rows(array $form, string $groupCode, array $rows): array
{
    $pdo = roster_db();
    $case = roster_case_find($pdo, (int)$form['id'], 2026, $groupCode);
    foreach ($rows as $i => &$row) {
        $row += ['key' => 'k' . $i, 'kintone_row_id' => null];
    }
    unset($row);
    return roster_group_submit($form, roster_directory_get($groupCode, $pdo), ['verification_id' => 0], $rows, (int)($case['draft_version'] ?? 0), '福岡 太郎', '127.0.0.1');
}
function accept_submitted(array $submitted, array $staff): array
{
    $case = roster_case_by_id(roster_db(), (int)$submitted['case_id']);
    $found = roster_kintone_find_group_records((string)$case['group_code']);
    return roster_staff_accept((int)$submitted['case_id'], (int)$submitted['revision_id'], roster_compare_token($found), $staff);
}
function group_of(array $list, string $code): ?array
{
    foreach ($list['groups'] as $group) {
        if ($group['group_code'] === $code) {
            return $group;
        }
    }
    return null;
}

/* ================================================================== */
section('提出原本から幹部を取り出す（旧形式の行を含む）');
$people = roster_officer_export_people([
    'rows' => [
        ['name' => '旧 一郎', 'student_id' => '22a1001', 'membership_status' => '在籍', 'role' => '代表者'],
        ['name' => '旧 二郎', 'student_id' => '22A1002', 'membership_status' => '退部', 'role' => '会計長'],
        ['name' => '旧 三郎', 'student_id' => '２２Ａ１００３', 'membership_status' => '入部', 'roles' => ['マネージャー']],
        ['name' => '旧 三郎', 'student_id' => '22A1003', 'membership_status' => '在籍', 'roles' => ['総務']],
        ['name' => '旧 四郎', 'student_id' => '22A1004', 'membership_status' => '在籍', 'role' => '-'],
        ['name' => '旧 五郎', 'student_id' => '22A1005', 'membership_status' => '在籍', 'role' => '-'],
        'broken',
    ],
    'officers' => ['slots' => ['accountant' => '22A1004'], 'people' => []],
]);
check(array_column($people, 'student_id') === ['22A1001', '22A1004', '22A1003'], '入部・在籍で役職のある人だけを、役職の順に出す（退部・役職なしは出さない）', $people);
check(($people[0]['mail'] ?? '') === 's22a1001@bene.fit.ac.jp' && ($people[0]['roles_label'] ?? '') === '部長・主将', '旧形式の役職（role）も読み、学部生のアドレスは s＋学籍番号（小文字）', $people[0] ?? null);
check(($people[1]['roles'] ?? null) === ['会計長'], '旧形式の役員の枠（officers）にいる人は、その役職の幹部にする', $people[1] ?? null);
check(($people[2]['roles'] ?? null) === ['総務', 'マネージャー'] && ($people[2]['roles_label'] ?? '') === '総務、マネージャー', '同じ学籍番号（全角を含む）の行は1人にまとめて役職を並べる', $people[2] ?? null);
check(roster_officer_export_people([]) === [] && roster_officer_export_people(['rows' => 'x']) === [], '行がなければ空');

/* ================================================================== */
section('受理した版の幹部');
$v1 = submit_rows($formA, 'CA056', [
    member('福岡', '太郎', 'BM23001', '在籍', ['代表者']),
    member('工大', '花子', '23F1001', '在籍', ['会計長', '総務']),
    member('博多', '次郎', '2381001', '入部', ['マネージャー']),
    member('天神', '三郎', 'T12345', '在籍', ['副代表者']),
    member('中洲', '四郎', '23A2002', '在籍', []),
    member('小倉', '五郎', '22B3003', '卒部', []),
]);
$list = roster_officer_export_list($pdo, 2026);
check($list['groups'] === [] && array_column($list['pending'], 'group_code') === ['CA056'] && $list['pending'][0]['review_state'] === ROSTER_REVIEW_SUBMITTED, '受理前の団体は対象にせず、未受理の団体として返す', $list);

$a1 = accept_submitted($v1, $staff);
$list = roster_officer_export_list($pdo, 2026);
$g = group_of($list, 'CA056');
check($g !== null && $g['revision_number'] === 1 && $g['acceptance_id'] === (int)$a1['acceptance_id'] && $g['job_status'] === ROSTER_JOB_QUEUED && $g['form_name'] === $formA['name'], '受理すると対象になる（受理した版・反映の状態・フォーム名つき）', $g);
check(array_column($g['officers'] ?? [], 'student_id') === ['BM23001', '23F1001', 'T12345', '2381001'], '入部・在籍で役職のある部員を役職の順に出す（役職なし・卒部は出さない）', $g['officers'] ?? null);
check(array_column($g['officers'] ?? [], 'mail') === ['mbm23001@bene.fit.ac.jp', 's23f1001@bene.fit.ac.jp', '', 's2381001@bene.fit.ac.jp'], 'アドレスは大学院 m・学部 s・短大 s＋学籍番号、規則に合わない学籍番号は推測せず空', $g['officers'] ?? null);
check(($g['officers'][0]['name'] ?? '') !== '' && str_contains((string)$g['officers'][0]['name'], '福岡') && ($g['officers'][1]['roles_label'] ?? '') === '会計長、総務', '氏名と役職（兼務は並べる）を持つ', $g['officers'] ?? null);
check($g['missing_mail'] === 1 && $list['totals'] === ['groups' => 1, 'rows' => 4, 'people' => 4, 'missing_mail' => 1, 'pending' => 0] && $list['pending'] === [], '件数（団体・行・人・アドレスなし・未受理）を数え、受理した団体は未受理に出さない', $list['totals']);

$run = roster_worker_run(['skip_directory' => true, 'worker_name' => 'test']);
$g = group_of(roster_officer_export_list($pdo, 2026), 'CA056');
check($g !== null && $g['job_status'] === ROSTER_JOB_APPLIED && $g['applied_at'] !== '', 'kintone への反映が済むと反映の状態が applied になる', [$run, $g['job_status'] ?? null]);

section('受理の後の再提出・次の受理');
$v2 = submit_rows($formA, 'CA056', [
    member('西新', '六子', 'BM24009', '在籍', ['代表者']),
    member('工大', '花子', '23F1001', '在籍', ['会計長', '総務']),
    member('博多', '次郎', '2381001', '在籍', ['マネージャー']),
]);
$list = roster_officer_export_list($pdo, 2026);
$g = group_of($list, 'CA056');
check($g !== null && $g['revision_number'] === 1 && in_array('BM23001', array_column($g['officers'], 'student_id'), true), '再提出が確認待ちの間は、受理済みの版（第1版）を使う', $g);
check(count($g['newer'] ?? []) === 1 && $g['newer'][0]['revision_number'] === 2 && $g['newer'][0]['review_state'] === ROSTER_REVIEW_SUBMITTED && $list['pending'] === [], '確認待ちの新しい版は団体に添え、未受理の団体には出さない', $g['newer'] ?? null);
accept_submitted($v2, $staff);
$g = group_of(roster_officer_export_list($pdo, 2026), 'CA056');
check($g !== null && $g['revision_number'] === 2 && array_column($g['officers'], 'student_id') === ['BM24009', '23F1001', '2381001'] && $g['newer'] === [], '新しい版を受理すると、その版の幹部に替わる', $g);

section('取り消し・別のフォーム・年度');
$c1 = submit_rows($formA, 'CA001', [member('香椎', '七子', '24E1005', '在籍', ['代表者']), member('和白', '八郎', '24E1006', '在籍', ['会計長'])]);
$ca = accept_submitted($c1, $staff);
check(group_of(roster_officer_export_list($pdo, 2026), 'CA001') !== null, '受理した CA001 は対象になる');
roster_staff_revoke((int)$c1['case_id'], (int)$ca['job_id'], '確認し直すため', $staff);
$list = roster_officer_export_list($pdo, 2026);
check(group_of($list, 'CA001') === null && array_column($list['pending'], 'group_code') === ['CA001'], '受理を取り消すと対象から外れ、未受理の団体に戻る', [$list['pending']]);

$s1 = submit_rows($formA, 'CA200', [member('箱崎', '九郎', '25K1001', '在籍', ['代表者']), member('工大', '花子', '23F1001', '在籍', ['総務'])]);
accept_submitted($s1, $staff);
roster_worker_run(['skip_directory' => true, 'worker_name' => 'test']); // 別のフォームの受理は、同じ団体の反映が済んでから
$s2 = submit_rows($formB, 'CA200', [member('姪浜', '十子', '25H2002', '在籍', ['代表者']), member('工大', '花子', '23F1001', '在籍', ['総務'])]);
accept_submitted($s2, $staff);
$list = roster_officer_export_list($pdo, 2026);
$g = group_of($list, 'CA200');
check($g !== null && $g['form_name'] === $formB['name'] && $g['case_id'] === (int)$s2['case_id'] && array_column($g['officers'], 'student_id') === ['25H2002', '23F1001'], '同じ年度の別のフォームでも、団体ごとに最後に受理した版を使う', $g);
check(array_column($list['groups'], 'group_code') === ['CA056', 'CA200'], '団体は識別記号の順', array_column($list['groups'], 'group_code'));
check($list['totals']['rows'] === 5 && $list['totals']['people'] === 4 && $list['totals']['missing_mail'] === 0, '複数の団体の幹部を兼ねる人は、行には団体ごとに出し、人数では1人と数える', $list['totals']);

$pdo->prepare('UPDATE roster_apply_jobs SET status = :s WHERE acceptance_id = (SELECT current_acceptance_id FROM roster_cases WHERE id = :c)')->execute([':s' => ROSTER_JOB_CANCELLED, ':c' => (int)$s2['case_id']]);
$g = group_of(roster_officer_export_list($pdo, 2026), 'CA200');
check($g !== null && $g['job_status'] === ROSTER_JOB_CANCELLED, '受理が取り消されていなければ、反映が中止されても対象のまま（反映の状態を添える）', $g['job_status'] ?? null);

$o1 = submit_rows($formA, 'OR001', [member('赤坂', '一子', '24M1001', '在籍', ['代表者'])]);
accept_submitted($o1, $staff);
$pdo->prepare('UPDATE roster_cases SET fiscal_year = 2025 WHERE id = :id')->execute([':id' => (int)$o1['case_id']]);
$list2026 = roster_officer_export_list($pdo, 2026);
$list2025 = roster_officer_export_list($pdo, 2025);
check(group_of($list2026, 'OR001') === null && array_column($list2025['groups'], 'group_code') === ['OR001'] && $list2025['fiscal_year'] === 2025, '年度ごとに分ける（別の年度の受理は出さない）', [array_column($list2026['groups'], 'group_code'), array_column($list2025['groups'], 'group_code')]);
check(roster_officer_export_years($pdo) === [2026, 2025], '名簿の提出がある年度を新しい順に返す', roster_officer_export_years($pdo));
check(roster_officer_export_list($pdo, 2030)['groups'] === [] && roster_officer_export_list($pdo, 2030)['totals']['rows'] === 0, '提出のない年度は空');

section('団体の絞り込み');
$only = roster_officer_export_list($pdo, 2026, ['ca056', ' CA001 ', '', '../x', ['CA200']]);
check(array_column($only['groups'], 'group_code') === ['CA056'] && array_column($only['pending'], 'group_code') === ['CA001'], '指定した団体だけを返す（小文字・空白は直し、形の正しくない値は無視）', [array_column($only['groups'], 'group_code'), array_column($only['pending'], 'group_code')]);
check($only['totals']['groups'] === 1 && $only['totals']['rows'] === 3, '件数も絞り込んだ団体だけで数える', $only['totals']);
$none = roster_officer_export_list($pdo, 2026, ['ZZ999']);
check($none['groups'] === [] && $none['pending'] === [] && $none['totals']['rows'] === 0, '受理していない団体だけを指定すると空');

/* ================================================================== */
section('CSV');
$list = roster_officer_export_list($pdo, 2026);
$csv = roster_officer_export_csv($list);
check(str_starts_with($csv, "\xEF\xBB\xBF" . "学籍番号,メールアドレス,氏名,役職,団体識別記号,団体名,年度,版,受理日時\r\n"), 'UTF-8 の BOM と見出しの行で始まり、改行は CRLF', substr($csv, 0, 120));
$lines = explode("\r\n", rtrim(substr($csv, 3), "\r\n"));
check(count($lines) === 1 + $list['totals']['rows'] && !str_contains(str_replace("\r\n", '', $csv), "\n"), '幹部1人・1団体につき1行（LF だけの改行はない）', count($lines));
$parsed = array_map(static fn(string $line): array => str_getcsv($line, ',', '"', ''), $lines);
$g56 = group_of($list, 'CA056');
check($parsed[1] === ['BM24009', 'mbm24009@bene.fit.ac.jp', (string)$g56['officers'][0]['name'], '部長・主将', 'CA056', (string)$g56['group_name'], '2026', '2', (string)$g56['accepted_at']], '1行目の幹部（学籍番号・アドレス・氏名・役職・団体・年度・版・受理日時）', $parsed[1]);
check(count(array_filter($parsed, static fn(array $row): bool => ($row[0] ?? '') === '23F1001')) === 2, '2団体の幹部を兼ねる人は団体ごとに1行ずつ出す');

$crafted = ['fiscal_year' => 2026, 'groups' => [[
    'group_code' => 'CA056', 'group_name' => '=HYPERLINK("http://x")', 'revision_number' => 3, 'accepted_at' => '2026-12-03 10:00:00',
    'officers' => [['student_id' => '-1', 'mail' => '@x', 'name' => '+福岡, "太郎"', 'roles_label' => "\t部長・主将"]],
]]];
$rows = roster_officer_export_csv_rows($crafted);
check($rows[1] === ["'-1", "'@x", "'+福岡, \"太郎\"", "'\t部長・主将", 'CA056', "'=HYPERLINK(\"http://x\")", '2026', '3', '2026-12-03 10:00:00'], 'Excel で式になる文字（= + - @ タブ）で始まるセルは先頭に \' を付ける', $rows[1]);
$crafted_csv = roster_officer_export_csv($crafted);
check(str_contains($crafted_csv, "\"'+福岡, \"\"太郎\"\"\""), 'カンマ・引用符を含むセルは引用符で囲み、引用符を重ねる', $crafted_csv);
check(roster_officer_export_csv(['fiscal_year' => 2026, 'groups' => []]) === "\xEF\xBB\xBF学籍番号,メールアドレス,氏名,役職,団体識別記号,団体名,年度,版,受理日時\r\n", '幹部がいなければ見出しの行だけ');

$at = new DateTimeImmutable('2026-12-11 09:05:03', new DateTimeZone('Asia/Tokyo'));
check(roster_officer_export_filename(2026, 'all', $at) === 'officers_2026_all_20261211_090503.csv', 'ファイル名は officers_年度_範囲_日時.csv');
check(roster_officer_export_filename(2026, '../CA056"', $at) === 'officers_2026_CA056_20261211_090503.csv' && roster_officer_export_filename(2026, '団体', $at) === 'officers_2026_all_20261211_090503.csv', 'ファイル名の範囲から記号・全角を除く（残らなければ all）');

// 後片付け（名簿の提出がフォームを参照しているので、先に名簿のテーブルを空にする）
$truncate($pdo);
$pdo->exec("DELETE FROM managed_forms WHERE slug LIKE 'roster-officer-export-test-%'");
echo "\n" . $GLOBALS['passes'] . ' passed, ' . $GLOBALS['failures'] . " failed\n";
exit($GLOBALS['failures'] > 0 ? 1 : 0);
