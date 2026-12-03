<?php

declare(strict_types=1);

/* =====================================================================
   差し戻し・承認の団体メールへの通知
   フォームの設定「差し戻し・承認を団体メールで知らせる」（既定はオン）のとき、担当者の操作を保存した後に
   団体メール（確認コードの送り先と同じ kintone ID7 の mail）へ知らせる。
   - 送信に失敗しても差し戻し・承認は取り消さない。結果は審査の履歴（roster_reviews）に残し、呼び出し元へ返す。
   - 団体には kintone への反映の状況を知らせない（団体の画面と同じく、差し戻し・承認だけ）。
   ===================================================================== */

const ROSTER_NOTIFY_SENT = 'sent';
const ROSTER_NOTIFY_OFF = 'off';
const ROSTER_NOTIFY_NO_EMAIL = 'no_email';
const ROSTER_NOTIFY_FAILED = 'failed';

/**
 * 差し戻し（return）・承認（accept）を団体メールで知らせる。例外は投げない。
 * @return array{status: string, email_masked: string}
 */
function roster_review_notify(int $caseId, int $revisionId, string $action, array $actor = []): array
{
    $pdo = null;
    try {
        if (!in_array($action, ['return', 'accept'], true)) {
            throw new InvalidArgumentException('通知の種類が不正です: ' . $action);
        }
        $pdo = roster_db();
        $case = roster_case_by_id($pdo, $caseId);
        $revision = roster_revision_by_id($pdo, $revisionId);
        if (!is_array($case) || !is_array($revision) || (int)$revision['case_id'] !== $caseId) {
            throw new RuntimeException('名簿の提出が見つかりません。');
        }
        $form = roster_require_roster_form(roster_form_row($pdo, (int)$case['form_id']));
        if (!$form['roster']['review_notify']) {
            return ['status' => ROSTER_NOTIFY_OFF, 'email_masked' => ''];
        }
        $group = roster_directory_get((string)$case['group_code'], $pdo);
        $email = trim((string)($group['group_email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            roster_insert_review($pdo, $caseId, $revisionId, 'notify_failed', '団体メールが登録されていないため、' . roster_notify_action_label($action) . 'を知らせるメールを送れませんでした。', 'staff', $actor);
            return ['status' => ROSTER_NOTIFY_NO_EMAIL, 'email_masked' => ''];
        }
        $masked = roster_mask_email($email);
        $mail = roster_review_mail($action, $form, $case, $revision, is_array($group) ? $group : [], roster_notify_return_reason($pdo, $caseId, $revisionId), roster_notify_form_url($pdo, (int)$form['id']));
        roster_send_mail($email, $mail['subject'], $mail['body']);
        roster_insert_review($pdo, $caseId, $revisionId, 'notify', roster_notify_action_label($action) . 'を ' . $masked . ' へ知らせました。', 'staff', $actor);
        return ['status' => ROSTER_NOTIFY_SENT, 'email_masked' => $masked];
    } catch (Throwable $e) {
        roster_log('error', 'review notify failed', ['case' => $caseId, 'revision' => $revisionId, 'action' => $action, 'error' => mb_substr($e->getMessage(), 0, 300, 'UTF-8')]);
        try {
            if ($pdo instanceof PDO) {
                roster_insert_review($pdo, $caseId, $revisionId, 'notify_failed', roster_notify_action_label($action) . 'を知らせるメールを送れませんでした（' . mb_substr($e->getMessage(), 0, 200, 'UTF-8') . '）。', 'staff', $actor);
            }
        } catch (Throwable) {
            // 履歴に残せなくても、差し戻し・承認の結果の表示は続ける
        }
        return ['status' => ROSTER_NOTIFY_FAILED, 'email_masked' => ''];
    }
}

function roster_notify_action_label(string $action): string
{
    return $action === 'accept' ? '承認' : '差し戻し';
}

/** この版の差し戻し理由（保存されたもの） */
function roster_notify_return_reason(PDO $pdo, int $caseId, int $revisionId): string
{
    $stmt = $pdo->prepare('SELECT reason FROM roster_reviews WHERE case_id = :case AND revision_id = :rev AND action = :action ORDER BY id DESC LIMIT 1');
    $stmt->execute([':case' => $caseId, ':rev' => $revisionId, ':action' => 'return']);
    return trim((string)($stmt->fetchColumn() ?: ''));
}

/** 団体が提出フォームを開くURL（設定 roster.notify.form_base_url が空ならリンクを入れない） */
function roster_notify_form_url(PDO $pdo, int $formId): string
{
    $base = trim((string)roster_config('notify.form_base_url', ''));
    if ($base === '' || !preg_match('#^https?://#i', $base)) {
        return '';
    }
    $stmt = $pdo->prepare('SELECT slug FROM managed_forms WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $formId]);
    $slug = trim((string)($stmt->fetchColumn() ?: ''));
    return rtrim($base, '/') . '/#' . rawurlencode($slug !== '' ? $slug : 'form-' . $formId);
}

/**
 * 通知メールの件名と本文。
 * @return array{subject: string, body: string}
 */
function roster_review_mail(string $action, array $form, array $case, array $revision, array $group, string $reason, string $formUrl): array
{
    $groupName = trim((string)($group['group_name'] ?? '')) !== '' ? (string)$group['group_name'] : (string)$case['group_name'];
    $target = '提出フォーム「' . $form['name'] . '」で提出された部員名簿（' . (int)$case['fiscal_year'] . '年度・第' . (int)$revision['revision_number'] . '版）';
    $submitted = '提出日時：' . substr((string)$revision['submitted_at'], 0, 16)
        . (trim((string)$revision['submitter_name']) !== '' ? '（提出者：' . trim((string)$revision['submitter_name']) . '）' : '') . "\n";
    $link = $formUrl !== '' ? $formUrl . "\n" : '';
    $footer = "\nご不明な点は総合管理事務局へお問い合わせください。\n\n福岡工業大学 学生自治会 総合管理事務局\n";
    if ($action === 'accept') {
        $body = $groupName . " 御中\n\n"
            . $target . "を承認しました。\n\n"
            . $submitted
            . '登録人数：' . (int)$revision['row_count'] . '名（在籍・入部 ' . (int)$revision['active_count'] . '名／卒部・退部 ' . (int)$revision['inactive_count'] . "名）\n\n"
            . "名簿を変更するときは、提出フォームの画面で確認コードを入力し、名簿を直して提出し直してください。\n"
            . $link
            . $footer;
        return ['subject' => (string)roster_config('notify.accept_subject', '【部員名簿】承認のお知らせ'), 'body' => $body];
    }
    $body = $groupName . " 御中\n\n"
        . $target . "を差し戻しました。\n\n"
        . $submitted . "\n"
        . "■ 差し戻しの理由\n"
        . ($reason !== '' ? $reason : '（理由の記載はありません）') . "\n\n"
        . "提出フォームの画面で確認コードを入力すると、差し戻された名簿を直して提出し直せます。\n"
        . $link
        . $footer;
    return ['subject' => (string)roster_config('notify.return_subject', '【部員名簿】差し戻しのお知らせ'), 'body' => $body];
}
