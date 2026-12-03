<?php

declare(strict_types=1);

/**
 * 差し戻し・承認の団体メールへの通知（フォームの設定・メールの中身・送れなかったときの扱い）
 *
 * kintone は FakeKintone（メモリ上の模擬）、DB はローカルの MariaDB を使う（roster_workflow_test.php と同じ準備）。
 *   php -d extension=pdo_mysql -d extension=mbstring tests/roster_review_notify_test.php
 * テストは fitsc_forms の roster_* テーブルを空にするため、本番・共有のDBでは絶対に実行しないこと。
 */

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/roster_notify_test_' . getmypid();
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
roster_kintone_test_transport(fn(string $m, string $p, array $payload, int $t): array => $fake->handle($m, $p, $payload, $t), true);

$pdo = roster_db();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['roster_apply_steps', 'roster_group_apply_guards', 'roster_officer_history', 'roster_apply_attempts', 'roster_apply_jobs', 'roster_acceptances', 'roster_reviews', 'roster_revisions', 'roster_row_links', 'roster_cases', 'roster_group_verifications', 'roster_group_directory', 'roster_worker_heartbeats'] as $table) {
    $pdo->exec('TRUNCATE TABLE ' . $table);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("DELETE FROM managed_forms WHERE slug LIKE 'roster-notify-test-%'");
$slug = 'roster-notify-test-' . getmypid();
// ④より前に作ったフォーム（通知の設定を持たない）
$pdo->prepare('INSERT INTO managed_forms (slug, name, is_active, settings_json) VALUES (:slug, :name, 1, :settings)')->execute([
    ':slug' => $slug,
    ':name' => '2026年度 部員名簿（通知テスト）',
    ':settings' => json_encode(['form_type' => 'roster', 'roster_fiscal_year' => 2026, 'roster_phone_required_scope' => 'officers'], JSON_UNESCAPED_UNICODE),
]);
$formId = (int)$pdo->lastInsertId();
$form = roster_form_row($pdo, $formId);
$staff = ['id' => 9001, 'login_id' => 'staff01', 'display_name' => '担当 花子'];
roster_directory_refresh($pdo);
$mailLog = kintone_storage_root() . '/roster_dev_mail.log';
@unlink($mailLog);

function new_mail(string $path, int &$offset): string
{
    clearstatcache();
    $all = (string)@file_get_contents($path);
    $new = substr($all, $offset);
    $offset = strlen($all);
    return $new;
}
function submit_v(array $form, string $groupCode = 'CA056'): array
{
    $pdo = roster_db();
    $case = roster_case_find($pdo, $form['id'], 2026, $groupCode);
    $rows = [
        ['key' => 'k1', 'kintone_row_id' => null, 'family_name' => '福岡', 'personal_name' => '太郎', 'student_id' => 'BM23001', 'membership_status' => '在籍', 'roles' => ['代表者'], 'phone_number' => '090-1234-5678', 'uses_group_email' => false, 'is_website_editor' => false],
        ['key' => 'k2', 'kintone_row_id' => null, 'family_name' => '工大', 'personal_name' => '花子', 'student_id' => 'BM23002', 'membership_status' => '入部', 'roles' => [], 'phone_number' => '', 'uses_group_email' => false, 'is_website_editor' => false],
        ['key' => 'k3', 'kintone_row_id' => null, 'family_name' => '博多', 'personal_name' => '次郎', 'student_id' => 'BM22003', 'membership_status' => '卒部', 'roles' => [], 'phone_number' => '', 'uses_group_email' => false, 'is_website_editor' => false],
    ];
    return roster_group_submit($form, roster_directory_get($groupCode, $pdo), ['verification_id' => 0], $rows, (int)($case['draft_version'] ?? 0), '福岡 太郎', '127.0.0.1');
}
function reviews_of(PDO $pdo, int $caseId, string $action): array
{
    $stmt = $pdo->prepare('SELECT * FROM roster_reviews WHERE case_id = :c AND action = :a ORDER BY id');
    $stmt->execute([':c' => $caseId, ':a' => $action]);
    return $stmt->fetchAll() ?: [];
}
function set_notify(PDO $pdo, int $formId, ?bool $on): void
{
    $settings = json_decode((string)$pdo->query('SELECT settings_json FROM managed_forms WHERE id = ' . $formId)->fetchColumn(), true);
    if ($on === null) {
        unset($settings['roster_review_notify']);
    } else {
        $settings['roster_review_notify'] = $on;
    }
    $pdo->prepare('UPDATE managed_forms SET settings_json = :s WHERE id = :id')->execute([':s' => json_encode($settings, JSON_UNESCAPED_UNICODE), ':id' => $formId]);
}

section('フォームの設定');
check($form['roster']['review_notify'] === true, '通知の設定を持たない（④より前の）フォームは通知する');
check(roster_form_settings(['form_type' => 'roster', 'roster_review_notify' => false])['review_notify'] === false, 'オフにしたフォームは通知しない');
check(roster_form_settings(['form_type' => 'roster', 'roster_review_notify' => true])['review_notify'] === true, 'オンにしたフォームは通知する');

section('差し戻しのメール');
$offset = 0;
$s1 = submit_v($form);
$caseId = (int)$s1['case_id'];
check(new_mail($mailLog, $offset) === '', '提出だけではメールを送らない');
$reason = "博多さんの学籍番号を確認してください。\n電話番号も見直してください。";
roster_staff_return($caseId, (int)$s1['revision_id'], $reason, $staff);
$n = roster_review_notify($caseId, (int)$s1['revision_id'], 'return', $staff);
$mail = new_mail($mailLog, $offset);
check($n['status'] === ROSTER_NOTIFY_SENT && $n['email_masked'] !== '' && $n['email_masked'] !== 'nazo@example.jp', '差し戻しを団体メールへ送り、マスクしたアドレスを返す', $n);
check(str_contains($mail, 'To: nazo@example.jp') && str_contains($mail, 'Subject: 【部員名簿】差し戻しのお知らせ'), '宛先は ID7 の団体メール、件名は差し戻しのお知らせ', $mail);
check(str_contains($mail, '福工大謎解きサークル 御中') && str_contains($mail, '2026年度・第1版') && str_contains($mail, '「2026年度 部員名簿（通知テスト）」'), '団体名・フォーム名・年度・版を載せる', $mail);
check(str_contains($mail, $reason), '差し戻しの理由をそのまま載せる（改行を含む）', $mail);
check(str_contains($mail, 'https://forms.fit-sc.jp/#' . $slug), '提出フォームへのリンク（既定のURL + #URL用の名前）を載せる', $mail);
check(str_contains($mail, '提出者：福岡 太郎'), '提出日時と提出者を載せる', $mail);
$notified = reviews_of($pdo, $caseId, 'notify');
check(count($notified) === 1 && str_contains((string)$notified[0]['reason'], '差し戻し') && (string)$notified[0]['actor_login_id'] === 'staff01', '審査の履歴に「団体メールへ通知」を残す（操作した担当者つき）', $notified);
$state = roster_group_state($form, 'CA056');
check(!str_contains(json_encode($state, JSON_UNESCAPED_UNICODE), '知らせました'), '通知の履歴は団体の画面には出さない');

section('承認のメール');
$s2 = submit_v($form);
$found = roster_kintone_find_group_records('CA056');
$a = roster_staff_accept($caseId, (int)$s2['revision_id'], roster_compare_token($found), $staff);
$n = roster_review_notify($caseId, (int)$s2['revision_id'], 'accept', $staff);
$mail = new_mail($mailLog, $offset);
check(!$a['already'] && $n['status'] === ROSTER_NOTIFY_SENT, '承認を団体メールへ送る', [$a, $n]);
check(str_contains($mail, 'Subject: 【部員名簿】承認のお知らせ') && str_contains($mail, '2026年度・第2版）を承認しました'), '件名は承認のお知らせ、本文に版と「承認しました」', $mail);
check(str_contains($mail, '登録人数：3名（在籍・入部 2名／卒部・退部 1名）'), '登録人数（在籍・入部と卒部・退部の内訳）を載せる', $mail);
check(!str_contains($mail, 'kintone') && !str_contains($mail, '反映') && !str_contains($mail, 'accept'), '承認のメールに kintone・反映・accept の語を出さない', $mail);
check(!str_contains($mail, '差し戻しの理由'), '承認のメールには差し戻しの理由の欄を出さない');

section('オフのフォーム・団体メールなし・送信エラー');
set_notify($pdo, $formId, false);
$caseB = submit_v($form, 'CA001');
roster_staff_return((int)$caseB['case_id'], (int)$caseB['revision_id'], '確認してください。', $staff);
$n = roster_review_notify((int)$caseB['case_id'], (int)$caseB['revision_id'], 'return', $staff);
check($n['status'] === ROSTER_NOTIFY_OFF && new_mail($mailLog, $offset) === '' && reviews_of($pdo, (int)$caseB['case_id'], 'notify') === [] && reviews_of($pdo, (int)$caseB['case_id'], 'notify_failed') === [], '設定がオフなら送らず、履歴にも残さない', $n);
set_notify($pdo, $formId, null);

$caseC = submit_v($form, 'OR001');
$pdo->prepare('UPDATE roster_group_directory SET group_email = :e WHERE group_code = :c')->execute([':e' => '', ':c' => 'OR001']);
roster_staff_return((int)$caseC['case_id'], (int)$caseC['revision_id'], '確認してください。', $staff);
$n = roster_review_notify((int)$caseC['case_id'], (int)$caseC['revision_id'], 'return', $staff);
$failed = reviews_of($pdo, (int)$caseC['case_id'], 'notify_failed');
check($n['status'] === ROSTER_NOTIFY_NO_EMAIL && new_mail($mailLog, $offset) === '' && count($failed) === 1 && str_contains((string)$failed[0]['reason'], '団体メールが登録されていない'), '団体メールがなければ送らず、履歴に「通知に失敗」を残す', [$n, $failed]);
check((string)roster_case_by_id($pdo, (int)$caseC['case_id'])['review_state'] === ROSTER_REVIEW_RETURNED, '送れなくても差し戻しはそのまま');

$caseD = submit_v($form, 'CA001');
putenv('FITSC_ROSTER_DEV_MAIL');
$found = roster_kintone_find_group_records('CA001');
$a = roster_staff_accept((int)$caseD['case_id'], (int)$caseD['revision_id'], roster_compare_token($found), $staff);
$n = roster_review_notify((int)$caseD['case_id'], (int)$caseD['revision_id'], 'accept', $staff);
putenv('FITSC_ROSTER_DEV_MAIL=1');
$failed = reviews_of($pdo, (int)$caseD['case_id'], 'notify_failed');
check($n['status'] === ROSTER_NOTIFY_FAILED && count($failed) === 1 && str_contains((string)$failed[0]['reason'], '承認を知らせるメールを送れませんでした'), '送信エラーは例外にせず、履歴に「通知に失敗」を残す', [$n, $failed]);
check((string)roster_case_by_id($pdo, (int)$caseD['case_id'])['review_state'] === ROSTER_REVIEW_ACCEPTED && (int)$a['job_id'] > 0, '送れなくても承認と反映の予約はそのまま');

$n = roster_review_notify($caseId, (int)$s2['revision_id'], 'revoke', $staff);
check($n['status'] === ROSTER_NOTIFY_FAILED && new_mail($mailLog, $offset) === '', '差し戻し・承認以外では送らない（例外にもしない）', $n);
$n = roster_review_notify(999999, 1, 'return', $staff);
check($n['status'] === ROSTER_NOTIFY_FAILED, '存在しない提出でも例外にしない');

// 後片付け（名簿の提出がフォームを参照しているので、先に名簿のテーブルを空にする）
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['roster_apply_steps', 'roster_group_apply_guards', 'roster_officer_history', 'roster_apply_attempts', 'roster_apply_jobs', 'roster_acceptances', 'roster_reviews', 'roster_revisions', 'roster_row_links', 'roster_cases', 'roster_group_verifications', 'roster_group_directory', 'roster_worker_heartbeats'] as $table) {
    $pdo->exec('TRUNCATE TABLE ' . $table);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->prepare('DELETE FROM managed_forms WHERE id = :id')->execute([':id' => $formId]);
echo "\n" . $GLOBALS['passes'] . ' passed, ' . $GLOBALS['failures'] . " failed\n";
exit($GLOBALS['failures'] > 0 ? 1 : 0);
