<?php

declare(strict_types=1);

/**
 * 幹部の CSV のダウンロード（POST のみ・operator 以上・CSRF 必須）
 * - only=団体識別記号: その団体だけ（一覧の行のボタン）
 * - scope=selected: group_codes[] で選んだ団体だけ
 * - scope=all（既定）: 年度の受理済みの全団体
 * 学籍番号・氏名を含むため、出力のたびに監査ログへ年度・団体・人数を残す。
 */

require_once dirname(__DIR__) . '/_roster.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'POST only';
    exit;
}
$user = kintone_auth_require_operator_access();
kintone_auth_require_csrf();

$fiscalYear = (int)($_POST['fiscal_year'] ?? 0);
$back = '../officers.php' . ($fiscalYear > 0 ? '?fiscal_year=' . $fiscalYear : '');
if ($fiscalYear < 2000 || $fiscalYear > 2100) {
    kt_roster_flash_redirect('../officers.php', 'error', '年度を選んでください。');
}

$only = roster_normalize_group_code((string)($_POST['only'] ?? ''));
$scope = (string)($_POST['scope'] ?? 'all');
$codes = [];
if ($only !== '') {
    $scope = $only;
    $codes = [$only];
} elseif ($scope === 'selected') {
    foreach ((array)($_POST['group_codes'] ?? []) as $code) {
        $code = roster_normalize_group_code(is_scalar($code) ? (string)$code : '');
        if ($code !== '') {
            $codes[$code] = $code;
        }
    }
    $codes = array_values($codes);
    if ($codes === []) {
        kt_roster_flash_redirect($back, 'warn', 'ダウンロードする団体を一覧で選んでください。');
    }
} else {
    $scope = 'all';
}

$ref = kintone_reference_id('OFX');
try {
    $list = roster_officer_export_list(roster_db(), $fiscalYear, $codes);
    if ($list['totals']['rows'] === 0) {
        kt_roster_flash_redirect($back, 'warn', $list['groups'] === []
            ? $fiscalYear . '年度に accept した名簿がある団体は、選んだ中にありません。'
            : '選んだ団体の名簿には、入部・在籍で役職のある部員がいません。');
    }
    $csv = roster_officer_export_csv($list);
} catch (Throwable $e) {
    error_log('[kintone officer export][' . $ref . '] ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    kt_roster_flash_redirect($back, 'error', '幹部の一覧を作れませんでした（参照ID: ' . $ref . '）。');
}

kintone_write_audit_log('kintone.roster.officer_export', 'roster_officers', (string)$fiscalYear, [
    'scope' => $only !== '' ? 'group' : $scope,
    'groups' => array_column($list['groups'], 'group_code'),
    'rows' => $list['totals']['rows'],
    'people' => $list['totals']['people'],
    'missing_mail' => $list['totals']['missing_mail'],
], $user);

$filename = roster_officer_export_filename($fiscalYear, $scope);
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($csv));
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
echo $csv;
