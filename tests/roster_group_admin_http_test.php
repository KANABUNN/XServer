<?php

declare(strict_types=1);

/**
 * 団体管理（第3段階・初版）の HTTP 経由の確認（ローカルの PHP 組み込みサーバー + FakeKintone）
 * 閲覧者は見るだけ、担当者（operator）は Forms の団体一覧の更新と代表者の交代の手動記録・取り消しができることを確かめる。
 *
 *   php tests/support/roster_dev_seed.php ... を実行し、tests/support/roster_dev_router.php でサーバーを起動したうえで:
 *   php -d extension=curl tests/roster_group_admin_http_test.php http://127.0.0.1:8090 <accounts.txt> <kintone_storage_dir>
 */

[$script, $base, $accountsFile, $storageDir] = $argv + [null, null, null, null];
if (!$base || !$accountsFile || !$storageDir) {
    fwrite(STDERR, "usage: php tests/roster_group_admin_http_test.php <base_url> <accounts.txt> <kintone_storage_dir>\n");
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

$viewer = new Client($base);
ok($viewer->kintoneLogin('roster_viewer', $passwords['roster_viewer']), '閲覧者でログイン');
$page = $viewer->request('GET', '/kintone/groups.php');
ok($page['status'] === 200 && str_contains($page['body'], '団体一覧') && str_contains($page['body'], 'group_detail.php?code=CA056'), '閲覧者も団体一覧を見られ、団体詳細へのリンクがある', $page['status']);
ok(str_contains($page['body'], 'href="groups.php"') && str_contains($page['body'], '団体管理'), 'メニューに「団体管理」がある');
ok(!str_contains($page['body'], 'value="refresh_cache"'), '閲覧者には「Forms の団体一覧を更新」を出さない');
$filtered = $viewer->request('GET', '/kintone/groups.php?' . http_build_query(['status' => '解散']))['body'];
ok(str_contains($filtered, 'CA099') && !str_contains($filtered, 'group_detail.php?code=CA056'), '活動状況で絞り込める');
$detail = $viewer->request('GET', '/kintone/group_detail.php?code=ca056');
ok($detail['status'] === 200 && str_contains($detail['body'], '基本情報（ID7）') && str_contains($detail['body'], 'Forms の団体選択') && str_contains($detail['body'], '代表者の履歴') && str_contains($detail['body'], 'nazo@example.jp'), '団体詳細（小文字の識別記号でも開ける）に基本情報・Forms の団体選択・代表者の履歴が出る', $detail['status']);
ok(!str_contains($detail['body'], 'value="history_add"'), '閲覧者には手動記録の入力欄を出さない');
ok($viewer->request('GET', '/kintone/group_detail.php?code=ZZ999')['status'] === 404, 'ない団体は 404');
preg_match('/name="_csrf" value="([^"]+)"/', $viewer->request('GET', '/kintone/roster_settings.php')['body'], $vm);
foreach (['refresh_cache', 'history_add', 'history_delete'] as $action) {
    $r = $viewer->request('POST', '/kintone/api/group_action.php', ['_csrf' => $vm[1] ?? '', 'action' => $action, 'code' => 'CA056', 'new_student_id' => 'BM24002', 'new_name' => '工大 次郎', 'history_id' => 1]);
    ok($r['status'] === 403, '閲覧者が ' . $action . ' を直接呼んでも拒否（403）', $r['status']);
}
$anon = new Client($base);
$r = $anon->request('GET', '/kintone/groups.php');
ok($r['status'] === 302 && str_contains($r['location'], 'login.php'), '未ログインではログイン画面へ', $r);

$operator = new Client($base);
ok($operator->kintoneLogin('roster_operator', $passwords['roster_operator']), '担当者（operator）でログイン');
$detail = $operator->request('GET', '/kintone/group_detail.php?code=CA056')['body'];
preg_match('/name="_csrf" value="([^"]+)"/', $detail, $cm);
ok(str_contains($detail, 'value="history_add"') && str_contains($detail, 'value="refresh_cache"'), '担当者には手動記録と団体一覧の更新を出す');
$r = $operator->request('POST', '/kintone/api/group_action.php', ['action' => 'history_add', 'code' => 'CA056', 'new_student_id' => 'BM24002', 'new_name' => '工大 次郎']);
ok($r['status'] === 403, 'CSRF トークンなしの記録は拒否', $r['status']);
$r = $operator->request('GET', '/kintone/api/group_action.php?action=refresh_cache');
ok($r['status'] === 405, 'GET では操作できない', $r['status']);
$r = $operator->request('POST', '/kintone/api/group_action.php', ['_csrf' => $cm[1] ?? '', 'action' => 'history_add', 'code' => 'CA056', 'new_student_id' => 'X1', 'new_name' => '工大 次郎']);
ok(str_contains(flash_after($operator, $r), '形式が正しくありません'), '学籍番号の形式が正しくない記録は、理由を出して拒否');
$r = $operator->request('POST', '/kintone/api/group_action.php', ['_csrf' => $cm[1] ?? '', 'action' => 'history_add', 'code' => 'CA056', 'previous_student_id' => 'BM23001', 'previous_name' => '福岡 太郎', 'new_student_id' => 'bm24002', 'new_name' => '工大 次郎', 'appointed_on' => '2026-10-01']);
$after = flash_after($operator, $r);
ok(str_contains($after, '代表者の交代を記録しました（BM23001 → BM24002）') && str_contains($after, '交代（手動の記録）') && str_contains($after, '2026-10-01'), '交代を手動で記録すると、メッセージと履歴に出る');
preg_match('/name="action" value="history_delete"><input type="hidden" name="code" value="CA056"><input type="hidden" name="history_id" value="(\d+)"/', $after, $hm);
$r = $operator->request('POST', '/kintone/api/group_action.php', ['_csrf' => $cm[1] ?? '', 'action' => 'history_delete', 'code' => 'CA056', 'history_id' => $hm[1] ?? 0]);
$after = flash_after($operator, $r);
ok(($hm[1] ?? '') !== '' && str_contains($after, '手動の記録を取り消しました') && !str_contains($after, '交代（手動の記録）'), '手動の記録を取り消せる', $hm[1] ?? null);
$r = $operator->request('POST', '/kintone/api/group_action.php', ['_csrf' => $cm[1] ?? '', 'action' => 'refresh_cache']);
$after = flash_after($operator, $r);
ok(str_contains((string)$r['location'], 'groups.php') && str_contains($after, 'Forms の団体一覧を ID7 から更新しました'), '団体一覧から「Forms の団体一覧を更新」できる', $r['location']);

echo "\n{$passes} passed, {$fails} failed\n";
exit($fails > 0 ? 1 : 0);
