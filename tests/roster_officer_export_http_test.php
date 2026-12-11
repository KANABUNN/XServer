<?php

declare(strict_types=1);

/**
 * 幹部の抽出（Teams）の HTTP 経由の確認（ローカルの PHP 組み込みサーバー + FakeKintone）
 * 閲覧者は一覧を見るだけ、担当者（operator）は CSV（全団体・団体ごと・選んだ団体）をダウンロードでき、
 * ダウンロードを監査ログに残すことを確かめる。
 *
 *   php tests/support/roster_dev_seed.php ... を実行し、tests/support/roster_dev_router.php でサーバーを起動したうえで:
 *   php -d extension=curl -d extension=pdo_mysql tests/roster_officer_export_http_test.php http://127.0.0.1:8090 <accounts.txt> <kintone_storage_dir> [<保存する CSV のパス>]
 * 最後の引数を付けると、ダウンロードした全団体の CSV を保存する（ps1 の確認に使う）。
 */

[$script, $base, $accountsFile, $storageDir, $saveCsv] = $argv + [null, null, null, null, null];
if (!$base || !$accountsFile || !$storageDir) {
    fwrite(STDERR, "usage: php tests/roster_officer_export_http_test.php <base_url> <accounts.txt> <kintone_storage_dir> [<csv_out>]\n");
    exit(1);
}
$passwords = [];
foreach (file($accountsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    [$login, , $password] = explode(' ', $line);
    $passwords[$login] = $password;
}
$fails = 0;
$passes = 0;
function ok(bool $cond, string $label, mixed $detail = null): void
{
    global $fails, $passes;
    $cond ? $passes++ : $fails++;
    echo ($cond ? '  ok  - ' : '  NG  - ') . $label . ($cond || $detail === null ? '' : ' :: ' . (is_scalar($detail) ? (string)$detail : json_encode($detail, JSON_UNESCAPED_UNICODE))) . "\n";
}

final class Client
{
    private string $jar;
    public function __construct(private string $base)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'rcj');
    }
    public function request(string $method, string $path, array|string|null $body = null, array $headers = []): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => false]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
        }
        if ($headers) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $headerSize);
        $text = substr($raw, $headerSize);
        preg_match('/^Location:\s*(.+)$/mi', $head, $m);
        return ['status' => $status, 'body' => $text, 'head' => $head, 'json' => json_decode($text, true), 'location' => trim($m[1] ?? '')];
    }
    public function json(string $path, array $payload): array
    {
        return $this->request('POST', $path, json_encode($payload, JSON_UNESCAPED_UNICODE), ['Content-Type: application/json']);
    }
    public function csrfFrom(string $path, string $pattern): string
    {
        $page = $this->request('GET', $path);
        preg_match($pattern, $page['body'], $m);
        return html_entity_decode($m[1] ?? '');
    }
    public function kintoneLogin(string $login, string $password): bool
    {
        $csrf = $this->csrfFrom('/kintone/login.php', '/name="_csrf" value="([^"]+)"/');
        $r = $this->request('POST', '/kintone/login.php', ['_csrf' => $csrf, 'login_id' => $login, 'password' => $password, 'return_to' => 'index.php']);
        return $r['status'] === 302 && !str_contains($r['location'], 'login.php');
    }
}

function latest_code(string $storageDir): string
{
    preg_match_all('/確認コード：(\d{6})/u', (string)@file_get_contents($storageDir . '/roster_dev_mail.log'), $m);
    return (string)end($m[1]);
}
function flash_after(Client $client, array $response): string
{
    return $client->request('GET', '/kintone/' . ltrim(str_replace('../', '', (string)$response['location']), '/'))['body'];
}
function header_value(array $response, string $name): string
{
    preg_match('/^' . preg_quote($name, '/') . ':\s*(.+)$/mi', (string)$response['head'], $m);
    return trim($m[1] ?? '');
}

$formsDb = new PDO('mysql:host=127.0.0.1;port=33306;dbname=fitsc_forms;charset=utf8mb4', 'root', 'roster-test-root');
$orgDb = new PDO('mysql:host=127.0.0.1;port=33306;dbname=fitsc_org;charset=utf8mb4', 'root', 'roster-test-root');
$auditRows = static fn(): array => $orgDb->query("SELECT * FROM kintone_audit_logs WHERE action = 'kintone.roster.officer_export' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$header = "\xEF\xBB\xBF学籍番号,メールアドレス,氏名,役職,団体識別記号,団体名,年度,版,受理日時\r\n";

echo "\n# 団体（Forms）が名簿を提出\n";
$forms = (new Client($base))->request('GET', '/forms/api/public_forms_with_closed.php')['json']['forms'] ?? [];
$form = array_values(array_filter($forms, static fn($f) => ($f['slug'] ?? '') === 'roster-2026'))[0] ?? null;
ok(is_array($form), '2026年度の部員名簿フォームがある');
$formId = (int)($form['id'] ?? 0);
$group = new Client($base);
$csrf = $group->csrfFrom('/forms/', '/name="csrf-token" content="([^"]+)"/');
$group->json('/forms/api/roster.php', ['action' => 'request_code', 'form_id' => $formId, 'group_code' => 'CA056', 'csrf_token' => $csrf]);
$group->json('/forms/api/roster.php', ['action' => 'verify_code', 'form_id' => $formId, 'code' => latest_code($storageDir), 'csrf_token' => $csrf]);
$state = $group->request('GET', '/forms/api/roster.php?action=state&form_id=' . $formId)['json'];
$loaded = $group->json('/forms/api/roster.php', ['action' => 'load_kintone', 'form_id' => $formId, 'draft_version' => (int)($state['draft']['draft_version'] ?? 0), 'csrf_token' => $csrf])['json'];
$rows = (array)($loaded['rows'] ?? []);
ok(count($rows) === 3, 'kintone の現在名簿（3行）を読み込む', $loaded['message'] ?? null);
$rows[1]['membership_status'] = '在籍';
$rows[2]['membership_status'] = '在籍';
$rows[] = ['key' => 'n1', 'kintone_row_id' => null, 'membership_status' => '入部', 'family_name' => '新入', 'personal_name' => '一郎', 'student_id' => 'X9999', 'roles' => ['マネージャー'], 'phone_number' => '080-0000-0000', 'uses_group_email' => false, 'is_website_editor' => false];
$r = $group->json('/forms/api/roster.php', ['action' => 'submit', 'form_id' => $formId, 'rows' => $rows, 'draft_version' => (int)($loaded['draft_version'] ?? 0), 'submitter_name' => '福岡 太郎', 'csrf_token' => $csrf]);
ok(($r['json']['ok'] ?? false) === true, 'CA056 が第1版を提出（代表者・会計長・役職なし・マネージャー）', $r['json']);
$caseId = (int)$formsDb->query("SELECT id FROM roster_cases WHERE group_code = 'CA056' AND form_id = " . $formId)->fetchColumn();

echo "\n# ログインとメニュー\n";
$anon = new Client($base);
$r = $anon->request('GET', '/kintone/officers.php');
ok($r['status'] === 302 && str_contains($r['location'], 'login.php'), '未ログインではログイン画面へ', [$r['status'], $r['location']]);
$r = $anon->request('POST', '/kintone/api/officer_export.php', ['fiscal_year' => 2026, 'scope' => 'all']);
ok($r['status'] !== 200 && !str_contains($r['body'], '学籍番号,メールアドレス'), '未ログインでは CSV を返さない', $r['status']);

$operator = new Client($base);
ok($operator->kintoneLogin('roster_operator', $passwords['roster_operator']), '担当者（operator）でログイン');
$page = $operator->request('GET', '/kintone/officers.php');
ok($page['status'] === 200 && str_contains($page['body'], 'href="officers.php"') && str_contains($page['body'], '幹部の抽出（Teams）'), 'メニューに「幹部の抽出（Teams）」がある', $page['status']);
ok(str_contains($page['body'], '2026年度に accept した名簿はまだありません') && str_contains($page['body'], 'id="pending"') && str_contains($page['body'], 'roster_detail.php?case_id=' . $caseId), '受理前は一覧が空で、未受理の団体に提出が出る');

echo "\n# 受理した後の一覧\n";
$detail = $operator->request('GET', '/kintone/roster_detail.php?case_id=' . $caseId)['body'];
preg_match('/name="compare_token" value="([^"]*)"/', $detail, $tm);
preg_match('/name="revision_id" value="(\d+)"/', $detail, $rm);
preg_match('/name="_csrf" value="([^"]+)"/', $detail, $cm);
$r = $operator->request('POST', '/kintone/api/roster_action.php', ['_csrf' => $cm[1] ?? '', 'action' => 'accept', 'case_id' => $caseId, 'revision_id' => $rm[1] ?? 0, 'compare_token' => $tm[1] ?? '', 'confirm_overwrite' => 1]);
ok(str_contains(flash_after($operator, $r), 'accept しました'), 'CA056 の第1版を accept');
$page = $operator->request('GET', '/kintone/officers.php')['body'];
ok(str_contains($page, 'BM23001') && str_contains($page, 'BM23002') && str_contains($page, 'X9999') && !str_contains($page, 'BM22003'), '受理した版の幹部（役職のある3人）を出し、役職のない部員は出さない');
ok(str_contains($page, 'アドレスを決められない幹部が 1 人') && str_contains($page, '学籍番号からアドレスを決められません'), 'アドレスを決められない幹部を知らせる');
ok(!str_contains($page, 'id="pending"'), '受理した団体は未受理の一覧から消える');
ok(str_contains($page, 'name="scope" value="all"') && str_contains($page, 'name="only" value="CA056"') && str_contains($page, 'data-officer-selected') && str_contains($page, 'name="group_codes[]" value="CA056"'), '担当者には全団体・選んだ団体・団体ごとのダウンロードを出す');
preg_match('/name="_csrf" value="([^"]+)"/', $page, $om);
$opCsrf = html_entity_decode($om[1] ?? '');

echo "\n# 閲覧者\n";
$viewer = new Client($base);
ok($viewer->kintoneLogin('roster_viewer', $passwords['roster_viewer']), '閲覧者でログイン');
$vpage = $viewer->request('GET', '/kintone/officers.php');
ok($vpage['status'] === 200 && str_contains($vpage['body'], 'BM23001') && str_contains($vpage['body'], 'CSV のダウンロードは担当者（operator）以上'), '閲覧者も一覧は見られる', $vpage['status']);
ok(!str_contains($vpage['body'], 'name="scope" value="all"') && !str_contains($vpage['body'], 'name="only"') && !str_contains($vpage['body'], 'name="group_codes[]"'), '閲覧者にはダウンロードの操作を出さない');
preg_match('/name="_csrf" value="([^"]+)"/', $vpage['body'], $vm);
$r = $viewer->request('POST', '/kintone/api/officer_export.php', ['_csrf' => html_entity_decode($vm[1] ?? ''), 'fiscal_year' => 2026, 'scope' => 'all']);
ok($r['status'] === 403 && !str_contains($r['body'], 'BM23001'), '閲覧者が直接呼んでも拒否（403）し、CSV を返さない', $r['status']);

echo "\n# CSV のダウンロード（担当者）\n";
$auditBefore = count($auditRows());
$r = $operator->request('GET', '/kintone/api/officer_export.php?fiscal_year=2026');
ok($r['status'] === 405, 'GET ではダウンロードできない', $r['status']);
$r = $operator->request('POST', '/kintone/api/officer_export.php', ['fiscal_year' => 2026, 'scope' => 'all']);
ok($r['status'] === 403 && !str_contains($r['body'], 'BM23001'), 'CSRF トークンなしは拒否', $r['status']);

$r = $operator->request('POST', '/kintone/api/officer_export.php', ['_csrf' => $opCsrf, 'fiscal_year' => 2026, 'scope' => 'all']);
ok($r['status'] === 200 && str_starts_with(header_value($r, 'Content-Type'), 'text/csv') && preg_match('/attachment; filename="officers_2026_all_\d{8}_\d{6}\.csv"/', header_value($r, 'Content-Disposition')) === 1, '全団体の CSV をファイル（officers_2026_all_日時.csv）としてダウンロード', [$r['status'], header_value($r, 'Content-Type'), header_value($r, 'Content-Disposition')]);
ok(str_contains(header_value($r, 'Cache-Control'), 'no-store') && header_value($r, 'X-Content-Type-Options') === 'nosniff' && (int)header_value($r, 'Content-Length') === strlen($r['body']), 'キャッシュさせず、長さを付ける');
$lines = explode("\r\n", rtrim($r['body'], "\r\n"));
ok(str_starts_with($r['body'], $header) && count($lines) === 4, 'BOM 付きの見出しと幹部3行', $lines);
ok(str_starts_with($lines[1] ?? '', 'BM23001,mbm23001@bene.fit.ac.jp,') && str_starts_with($lines[2] ?? '', 'BM23002,mbm23002@bene.fit.ac.jp,') && str_starts_with($lines[3] ?? '', 'X9999,,'), '役職の順に、学籍番号から作ったアドレス（作れない人は空）を出す', $lines);
ok(str_contains($lines[1] ?? '', ',部長・主将,CA056,') && str_contains($lines[3] ?? '', ',マネージャー,CA056,') && str_contains($lines[1] ?? '', ',2026,1,'), '役職・団体・年度・版を出す', $lines[1] ?? null);
if ($saveCsv) {
    file_put_contents($saveCsv, $r['body']);
}

$r = $operator->request('POST', '/kintone/api/officer_export.php', ['_csrf' => $opCsrf, 'fiscal_year' => 2026, 'only' => 'ca056']);
ok($r['status'] === 200 && preg_match('/filename="officers_2026_CA056_\d{8}_\d{6}\.csv"/', header_value($r, 'Content-Disposition')) === 1 && substr_count($r['body'], "\r\n") === 4, '団体ごとの CSV（ファイル名に識別記号）', header_value($r, 'Content-Disposition'));
$r = $operator->request('POST', '/kintone/api/officer_export.php', ['_csrf' => $opCsrf, 'fiscal_year' => 2026, 'scope' => 'selected', 'group_codes' => ['CA056', 'CA001', '<x>']]);
ok($r['status'] === 200 && preg_match('/filename="officers_2026_selected_\d{8}_\d{6}\.csv"/', header_value($r, 'Content-Disposition')) === 1 && substr_count($r['body'], "\r\n") === 4, '選んだ団体の CSV（受理していない団体・形の正しくない値は含めない）', header_value($r, 'Content-Disposition'));

$r = $operator->request('POST', '/kintone/api/officer_export.php', ['_csrf' => $opCsrf, 'fiscal_year' => 2026, 'scope' => 'selected']);
ok($r['status'] === 302 && str_contains($r['location'], 'officers.php?fiscal_year=2026') && str_contains(flash_after($operator, $r), 'ダウンロードする団体を一覧で選んでください'), '団体を選ばずに「選んだ団体の CSV」を押すと、一覧に戻して知らせる', $r['location']);
$r = $operator->request('POST', '/kintone/api/officer_export.php', ['_csrf' => $opCsrf, 'fiscal_year' => 2026, 'only' => 'CA001']);
ok($r['status'] === 302 && str_contains(flash_after($operator, $r), '2026年度に accept した名簿がある団体は、選んだ中にありません'), '受理していない団体を指定すると、CSV を返さずに知らせる', $r['status']);
$r = $operator->request('POST', '/kintone/api/officer_export.php', ['_csrf' => $opCsrf, 'fiscal_year' => 1999, 'scope' => 'all']);
ok($r['status'] === 302 && str_contains(flash_after($operator, $r), '年度を選んでください'), '年度が正しくなければ、CSV を返さずに知らせる', $r['status']);

$audit = array_slice($auditRows(), $auditBefore);
$summaries = array_map(static fn(array $row): array => (array)json_decode((string)$row['summary_json'], true), $audit);
ok(count($audit) === 3, 'ダウンロードした3回だけを監査ログに残す（拒否・空の指定は残さない）', count($audit));
ok(($audit[0]['actor_login_id'] ?? '') === 'roster_operator' && ($audit[0]['target_id'] ?? '') === '2026' && array_column($summaries, 'scope') === ['all', 'group', 'selected'], '監査ログに操作した人・年度・範囲を残す', $summaries);
ok(($summaries[0]['groups'] ?? null) === ['CA056'] && ($summaries[0]['rows'] ?? 0) === 3 && ($summaries[0]['people'] ?? 0) === 3 && ($summaries[0]['missing_mail'] ?? 0) === 1, '監査ログに団体と人数を残す', $summaries[0] ?? null);
ok(!str_contains(json_encode($audit, JSON_UNESCAPED_UNICODE), 'BM23001') && !str_contains(json_encode($audit, JSON_UNESCAPED_UNICODE), '福岡'), '監査ログに学籍番号・氏名は残さない');

echo "\n{$passes} passed, {$fails} failed\n";
exit($fails > 0 ? 1 : 0);
