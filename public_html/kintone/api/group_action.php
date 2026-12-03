<?php

declare(strict_types=1);

/**
 * 団体管理の操作（POST のみ・operator 以上・CSRF 必須）
 * action: refresh_cache（Forms の団体一覧を ID7 から取り直す）/ history_add（代表者の交代の手動記録）/ history_delete（手動の記録の取り消し）
 * この版では ID7 へ書き込まない。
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
$actor = kt_roster_actor($user);
$action = (string)($_POST['action'] ?? '');
$code = roster_normalize_group_code((string)($_POST['code'] ?? ''));
$back = $code !== '' ? '../group_detail.php?code=' . rawurlencode($code) : '../groups.php';
$ref = kintone_reference_id('GRP');

try {
    switch ($action) {
        case 'refresh_cache':
            $result = roster_directory_refresh();
            kintone_write_audit_log('kintone.groups.refresh_cache', 'roster_group_directory', $code !== '' ? $code : null, ['count' => $result['count']], $user);
            kt_roster_flash_redirect($back, 'success', 'Forms の団体一覧を ID7 から更新しました（' . $result['count'] . '団体）。');

        case 'history_add':
            $result = roster_officer_history_record_manual($code, $_POST, $actor);
            kintone_write_audit_log('kintone.groups.officer_history_add', 'roster_group', $result['group_code'], $result, $user);
            kt_roster_flash_redirect($back, 'success', '代表者の交代を記録しました（' . ($result['previous_student_id'] !== '' ? $result['previous_student_id'] . ' → ' : '') . $result['new_student_id'] . '）。役員台帳（ID21）は変わっていません。');

        case 'history_delete':
            $row = roster_officer_history_delete_manual($code, (int)($_POST['history_id'] ?? 0));
            kintone_write_audit_log('kintone.groups.officer_history_delete', 'roster_group', $code, [
                'history_id' => (int)$row['id'],
                'previous_student_id' => (string)($row['previous_student_id'] ?? ''),
                'new_student_id' => (string)($row['new_student_id'] ?? ''),
                'appointed_on' => (string)($row['appointed_on'] ?? ''),
                'recorded_by' => (string)($row['recorded_by'] ?? ''),
                'created_at' => (string)($row['created_at'] ?? ''),
            ], $user);
            kt_roster_flash_redirect($back, 'success', '手動の記録を取り消しました。');

        default:
            kt_roster_flash_redirect($back, 'error', '不明な操作です。');
    }
} catch (RosterException $e) {
    kt_roster_flash_redirect($back, $e->httpStatus >= 500 ? 'error' : 'warn', $e->getMessage());
} catch (RosterKintoneError $e) {
    error_log('[kintone group action][' . $ref . '][' . $action . '] ' . $e->getMessage());
    kt_roster_flash_redirect($back, 'error', 'kintone との通信に失敗しました：' . mb_substr($e->getMessage(), 0, 200, 'UTF-8') . '（参照ID: ' . $ref . '）');
} catch (Throwable $e) {
    error_log('[kintone group action][' . $ref . '][' . $action . '] ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    kt_roster_flash_redirect($back, 'error', '処理に失敗しました（参照ID: ' . $ref . '）。');
}
