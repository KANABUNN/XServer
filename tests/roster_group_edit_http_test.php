<?php

declare(strict_types=1);

/**
 * 団体管理（第3段階・PR2：ID7 への保存）の HTTP 経由の確認（ローカルの PHP 組み込みサーバー + FakeKintone）
 * 閲覧者は変更できないこと、担当者（operator）が基本情報の変更・団体の登録・部室の取り直しをできること、
 * 団体メールを変えると Forms で確認済みの団体がやり直しになることを確かめる。
 * サーバーの設定で roster.groups.write_enabled を true にしておくこと。
 *
 *   php tests/support/roster_dev_seed.php ... を実行し、tests/support/roster_dev_router.php でサーバーを起動したうえで:
 *   php -d extension=curl tests/roster_group_edit_http_test.php http://127.0.0.1:8090 <accounts.txt> <kintone_storage_dir> <fake_kintone.json>
 */

[$script, $base, $accountsFile, $storageDir, $fakeState] = $argv + [null, null, null, null, null];
if (!$base || !$accountsFile || !$storageDir || !$fakeState) {
    fwrite(STDERR, "usage: php tests/roster_group_edit_http_test.php <base_url> <accounts.txt> <kintone_storage_dir> <fake_kintone.json>\n");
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
        return ['status' => $status, 'body' => $text, 'json' => json_decode($text, true), 'location' => trim($m[1] ?? '')];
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

function flash_after(Client $client, array $response): string
{
    $location = (string)$response['location'];
    return $client->request('GET', '/kintone/' . ltrim(str_replace('../', '', $location), '/'))['body'];
}
function fake_state(string $path): array
{
    clearstatcache();
    return (array)json_decode((string)file_get_contents($path), true);
}
function fake_group(string $path, string $code): array
{
    foreach ((array)(fake_state($path)['groups'] ?? []) as $g) {
        if (($g['id'] ?? '') === $code) {
            return $g;
        }
    }
    return [];
}
function latest_code(string $storageDir): string
{
    $log = (string)@file_get_contents($storageDir . '/roster_dev_mail.log');
    preg_match_all('/確認コード：(\d{6})/u', $log, $m);
    return (string)end($m[1]);
}
/** 変更画面の入力の初期値（hidden の revision を含む） */
function edit_form(Client $client, string $code): array
{
    $page = $client->request('GET', '/kintone/group_edit.php?code=' . rawurlencode($code))['body'];
    $fields = ['_csrf' => '', 'revision' => '', 'name' => '', 'name_kana' => '', 'founding_day' => '', 'mail' => ''];
    foreach (array_keys($fields) as $name) {
        preg_match('/name="' . $name . '" value="([^"]*)"/', $page, $m);
        $fields[$name] = html_entity_decode($m[1] ?? '');
    }
    foreach (['status', 'rank', 'belong'] as $name) {
        preg_match('/<select name="' . $name . '"[^>]*>.*?<option value="([^"]*)" selected>/s', $page, $m);
        $fields[$name] = html_entity_decode($m[1] ?? '');
    }
    return $fields + ['action' => 'update', 'code' => $code];
}

echo "\n# 閲覧者\n";
$viewer = new Client($base);
ok($viewer->kintoneLogin('roster_viewer', $passwords['roster_viewer']), '閲覧者でログイン');
$detail = $viewer->request('GET', '/kintone/group_detail.php?code=CA056')['body'];
ok(!str_contains($detail, 'group_edit.php') && str_contains($detail, '変更履歴') && str_contains($detail, '部室（ID28）'), '閲覧者には「基本情報を変更」を出さない（変更履歴と部室の状態は見られる）');
ok(!str_contains($viewer->request('GET', '/kintone/groups.php')['body'], 'group_edit.php'), '閲覧者には「団体を登録」を出さない');
ok($viewer->request('GET', '/kintone/group_edit.php?code=CA056')['status'] === 403, '閲覧者は変更画面を開けない（403）');
preg_match('/name="_csrf" value="([^"]+)"/', $viewer->request('GET', '/kintone/roster_settings.php')['body'], $vm);
foreach (['update', 'create', 'clubroom_sync'] as $action) {
    $r = $viewer->request('POST', '/kintone/api/group_action.php', ['_csrf' => $vm[1] ?? '', 'action' => $action, 'code' => 'CA056', 'revision' => 1, 'name' => 'x']);
    ok($r['status'] === 403, '閲覧者が ' . $action . ' を直接呼んでも拒否（403）', $r['status']);
}
ok(fake_group($fakeState, 'CA056')['name'] === '福工大謎解きサークル', '閲覧者の操作で ID7 は変わらない');

echo "\n# Forms で団体を確認しておく（団体メールの変更で無効になることを後で確かめる）\n";
$formsPage = (new Client($base))->request('GET', '/forms/api/public_forms_with_closed.php');
$formId = 0;
foreach ((array)($formsPage['json']['forms'] ?? []) as $f) {
    if (($f['slug'] ?? '') === 'roster-2026') {
        $formId = (int)$f['id'];
    }
}
$group = new Client($base);
$formsCsrf = $group->csrfFrom('/forms/', '/name="csrf-token" content="([^"]+)"/');
$group->json('/forms/api/roster.php', ['action' => 'request_code', 'form_id' => $formId, 'group_code' => 'CA056', 'csrf_token' => $formsCsrf]);
$r = $group->json('/forms/api/roster.php', ['action' => 'verify_code', 'form_id' => $formId, 'code' => latest_code($storageDir), 'csrf_token' => $formsCsrf]);
ok(($r['json']['ok'] ?? false) === true, '団体（CA056）が確認コードで確認済みになる', $r['json']);
$pendingClient = new Client($base);
$pendingCsrf = $pendingClient->csrfFrom('/forms/', '/name="csrf-token" content="([^"]+)"/');
$pendingClient->json('/forms/api/roster.php', ['action' => 'request_code', 'form_id' => $formId, 'group_code' => 'CA056', 'csrf_token' => $pendingCsrf]);
$pendingCode = latest_code($storageDir);

echo "\n# 担当者：画面\n";
$operator = new Client($base);
ok($operator->kintoneLogin('roster_operator', $passwords['roster_operator']), '担当者（operator）でログイン');
ok(str_contains($operator->request('GET', '/kintone/group_detail.php?code=CA056')['body'], 'group_edit.php?code=CA056'), '団体詳細に「基本情報を変更」がある');
ok(str_contains($operator->request('GET', '/kintone/groups.php')['body'], 'href="group_edit.php"'), '団体一覧に「団体を登録」がある');
$edit = $operator->request('GET', '/kintone/group_edit.php?code=ca056');
ok($edit['status'] === 200 && str_contains($edit['body'], 'name="revision" value="1"') && str_contains($edit['body'], '<option value="休止">休止</option>') && str_contains($edit['body'], 'B_CULTUREの所属（B_CULTURE）') && !str_contains($edit['body'], 'name="org"'), '変更画面：リビジョン・ID7 の選択肢・所属の一覧を出し、組織は入力させない', $edit['status']);
$create = $operator->request('GET', '/kintone/group_edit.php');
ok($create['status'] === 200 && str_contains($create['body'], 'name="code"') && str_contains($create['body'], 'name="org"') && str_contains($create['body'], '<option value="結成登録中" selected>'), '登録画面：識別記号と組織を入力させ、活動状況の初期値は結成登録中', $create['status']);
ok($operator->request('GET', '/kintone/group_edit.php?code=ZZ999')['status'] === 404, 'ない団体の変更画面は 404');

echo "\n# 担当者：変更\n";
$f = edit_form($operator, 'CA056');
ok($f['revision'] === '1' && $f['status'] === '活動中' && $f['belong'] === 'B_CULTURE' && $f['mail'] === 'nazo@example.jp', '変更画面の初期値は ID7 の値', $f);
$r = $operator->request('POST', '/kintone/api/group_action.php', ['_csrf' => ''] + $f);
ok($r['status'] === 403, 'CSRF トークンなしの変更は拒否', $r['status']);
$r = $operator->request('POST', '/kintone/api/group_action.php', ['mail' => 'not-a-mail', 'name' => '入力し直す団体名'] + $f);
$page = flash_after($operator, $r);
ok(str_contains($r['location'], 'group_edit.php?code=CA056') && str_contains($page, '団体メールの形式が正しくありません') && str_contains($page, 'value="入力し直す団体名"'), '入力に誤りがあれば、理由を出して入力を残したまま変更画面に戻る', $r['location']);
ok(fake_group($fakeState, 'CA056')['name'] === '福工大謎解きサークル', '誤りがあれば ID7 は変わらない');
$r = $operator->request('POST', '/kintone/api/group_action.php', ['name' => '福工大謎解き同好会', 'mail' => 'nazo-new@example.jp'] + $f);
$page = flash_after($operator, $r);
ok(str_contains($r['location'], 'group_detail.php?code=CA056') && str_contains($page, 'ID7 に保存しました（団体名・団体メール）') && str_contains($page, '部室（ID28）の 1件の団体名を取り直しました') && str_contains($page, '件を無効にしました'), '保存すると団体詳細に戻り、部室の取り直しと確認コードの無効化を知らせる', $r['location']);
$g = fake_group($fakeState, 'CA056');
ok($g['name'] === '福工大謎解き同好会' && $g['mail'] === 'nazo-new@example.jp' && (int)$g['revision'] === 2, 'ID7 に保存される', $g);
ok((fake_state($fakeState)['clubRooms'][0]['group_name'] ?? '') === '福工大謎解き同好会', '部室（ID28）の団体名も変わる');
ok(str_contains($page, '基本情報の変更') && str_contains($page, 'nazo@example.jp') && str_contains($page, 'nazo-new@example.jp') && str_contains($page, 'roster_operator'), '変更履歴に変更前後と担当者が出る');
$r = $operator->request('POST', '/kintone/api/group_action.php', ['name_kana' => 'ふるいがめん'] + $f);
$page = flash_after($operator, $r);
ok(str_contains($r['location'], 'group_edit.php') && str_contains($page, 'kintone で更新されています') && !str_contains($page, 'value="ふるいがめん"') && str_contains($page, 'name="revision" value="2"'), '古い画面から保存すると拒否し、入力を捨てて最新の ID7 の値で開き直す');

echo "\n# Forms：団体メールの変更で確認がやり直しになる\n";
$state = $group->request('GET', '/forms/api/roster.php?action=state&form_id=' . $formId)['json'];
ok(($state['authenticated'] ?? null) === false, '確認済みだった団体も、もう一度確認コードが必要になる', $state);
$r = $pendingClient->json('/forms/api/roster.php', ['action' => 'verify_code', 'form_id' => $formId, 'code' => $pendingCode, 'csrf_token' => $pendingCsrf]);
ok(($r['json']['ok'] ?? true) === false && str_contains((string)($r['json']['error'] ?? $r['json']['message'] ?? ''), '変わったため'), '変更前に送った確認コードは使えない', $r['json']);
$r = $group->json('/forms/api/roster.php', ['action' => 'request_code', 'form_id' => $formId, 'group_code' => 'CA056', 'csrf_token' => $formsCsrf]);
$log = (string)@file_get_contents($storageDir . '/roster_dev_mail.log');
ok(($r['json']['ok'] ?? false) && str_contains($log, 'nazo-new@example.jp'), '新しい確認コードは新しい団体メールへ送る', $r['json']);

echo "\n# 担当者：部室を合わせる\n";
$st = fake_state($fakeState);
foreach ($st['groups'] as &$gg) {
    if ($gg['id'] === 'CA001') {
        $gg['name'] = 'アイスホッケー部'; // kintone の画面以外で団体名が変わった
    }
}
unset($gg);
file_put_contents($fakeState, json_encode($st, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
$page = $operator->request('GET', '/kintone/group_detail.php?code=CA001')['body'];
preg_match('/name="_csrf" value="([^"]+)"/', $page, $cm);
ok(str_contains($page, '2件の団体名・組織が ID7 と違う') && str_contains($page, 'value="clubroom_sync"'), '部室の団体名が ID7 と違えば、件数と「部室を合わせる」を出す');
$r = $operator->request('POST', '/kintone/api/group_action.php', ['_csrf' => $cm[1] ?? '', 'action' => 'clubroom_sync', 'code' => 'CA001']);
$page = flash_after($operator, $r);
ok(str_contains($page, '部室（ID28）の 2件の団体名を取り直しました') && str_contains($page, '団体名・組織は ID7 と同じ') && str_contains($page, '部室の団体名の取り直し'), '「部室を合わせる」で取り直し、変更履歴にも残す');

echo "\n# 担当者：登録\n";
$csrf = $cm[1] ?? '';
$new = ['_csrf' => $csrf, 'action' => 'create', 'code' => 'ca100', 'org' => 'CA100', 'name' => '新しい同好会', 'name_kana' => 'あたらしいどうこうかい', 'status' => '結成登録中', 'rank' => '手続き中', 'founding_day' => '2026-12-01', 'mail' => 'new@example.jp', 'belong' => 'B_CULTURE'];
$r = $operator->request('POST', '/kintone/api/group_action.php', ['code' => 'CA001'] + $new);
$page = flash_after($operator, $r);
ok(str_contains($r['location'], 'group_edit.php') && str_contains($page, 'すでに ID7 にあります') && str_contains($page, 'value="新しい同好会"'), '既にある識別記号は、理由を出して登録画面に戻す');
$r = $operator->request('POST', '/kintone/api/group_action.php', $new);
$page = flash_after($operator, $r);
ok(str_contains($r['location'], 'group_detail.php?code=CA100') && str_contains($page, '団体「CA100」を ID7 に登録しました') && str_contains($page, '団体の登録'), '登録すると新しい団体の詳細を開く', $r['location']);
$added = fake_group($fakeState, 'CA100');
ok(($added['org'] ?? []) === ['CA100'] && ($added['founding_day'] ?? '') === '2026-12-01', 'ID7 に組織・結成日つきで登録される', $added);

echo "\n{$passes} passed, {$fails} failed\n";
exit($fails > 0 ? 1 : 0);
