<?php
require_once __DIR__ . '/../../../apps/forms_core/bootstrap.php';
forms_bootstrap();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    api_require_admin();

    if ((string)($_GET['search_scope'] ?? '') === 'submission_organization') {
        $query = mb_substr(trim((string)($_GET['query'] ?? '')), 0, 200, 'UTF-8');
        try {
            $matchingFormIds = forms_find_form_ids_by_submission_organization($query);
        } catch (Throwable $e) {
            error_log('[forms admin_forms submission_organization search] ' . (string)$e);
            json_response([
                'ok' => false,
                'message' => '提出団体からフォームを検索できませんでした。時間をおいて再試行してください。',
            ], 500);
        }

        json_response([
            'ok' => true,
            'search_scope' => 'submission_organization',
            'query' => $query,
            'matching_form_ids' => $matchingFormIds,
        ]);
    }

    json_response([
        'ok' => true,
        'forms' => forms_fetch_forms(false),
        'folders' => forms_fetch_folders(),
    ]);
}

require_post();
$actor = api_require_admin();
$data = request_json();
if (!verify_csrf($data['csrf_token'] ?? '')) {
    json_response(['ok' => false, 'message' => 'CSRF トークンが不正です。'], 419);
}

$action = (string)($data['action'] ?? 'save');

if ($action === 'delete') {
    $formId = (int)($data['form_id'] ?? 0);
    if ($formId < 1) {
        json_response(['ok' => false, 'message' => '削除対象のフォームが不正です。'], 422);
    }

    try {
        forms_delete_form($formId);
        forms_admin_audit_log('form.delete', 'managed_form', $formId, [], $actor);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'message' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log('[forms admin_forms delete] ' . (string)$e);
        json_response(['ok' => false, 'message' => 'フォーム削除に失敗しました。時間をおいて再試行してください。'], 500);
    }

    json_response([
        'ok' => true,
        'message' => 'フォームを削除しました。',
        'deleted_form_id' => $formId,
        'forms' => forms_fetch_forms(false),
        'folders' => forms_fetch_folders(),
    ]);
}

if ($action === 'quick_update') {
    $formId = (int)($data['form_id'] ?? 0);
    $changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];

    try {
        $before = forms_load_form($formId);
        if (!$before) {
            throw new InvalidArgumentException('更新対象のフォームが見つかりません。');
        }
        $form = forms_quick_update_form($formId, $changes);

        $auditChanges = [];
        foreach (['name', 'folder_id', 'is_active'] as $key) {
            if (!array_key_exists($key, $changes)) {
                continue;
            }
            $auditChanges[$key] = [
                'before' => $before[$key] ?? null,
                'after' => $form[$key] ?? null,
            ];
        }
        forms_admin_audit_log('form.quick_update', 'managed_form', $formId, [
            'changes' => $auditChanges,
        ], $actor);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'message' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log('[forms admin_forms quick_update] ' . (string)$e);
        json_response(['ok' => false, 'message' => '簡易操作の保存に失敗しました。時間をおいて再試行してください。'], 500);
    }

    json_response([
        'ok' => true,
        'message' => 'フォームを更新しました。',
        'form' => $form,
        'forms' => forms_fetch_forms(false),
        'folders' => forms_fetch_folders(),
    ]);
}

if ($action === 'copy') {
    $sourceFormId = (int)($data['source_form_id'] ?? 0);
    if ($sourceFormId < 1) {
        json_response(['ok' => false, 'message' => 'コピー元のフォームを選択してください。'], 422);
    }

    try {
        $form = forms_duplicate_form($sourceFormId, [
            'name' => (string)($data['name'] ?? ''),
            'slug' => (string)($data['slug'] ?? ''),
            'folder_id' => $data['folder_id'] ?? null,
        ]);
        forms_admin_audit_log('form.copy', 'managed_form', (int)($form['id'] ?? 0), [
            'source_form_id' => $sourceFormId,
            'slug' => (string)($form['slug'] ?? ''),
            'name' => (string)($form['name'] ?? ''),
        ], $actor);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'message' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log('[forms admin_forms copy] ' . (string)$e);
        json_response(['ok' => false, 'message' => 'フォームのコピーに失敗しました。時間をおいて再試行してください。'], 500);
    }

    json_response([
        'ok' => true,
        'message' => 'フォームを非公開でコピーしました。内容を確認してから公開してください。',
        'form' => $form,
        'forms' => forms_fetch_forms(false),
        'folders' => forms_fetch_folders(),
    ]);
}

if ($action === 'create') {
    // 空のフォームを非公開で作る（設定は作成後に基本設定のダイアログで1つずつ保存する）
    try {
        $form = forms_create_form([
            'name' => (string)($data['name'] ?? ''),
            'folder_id' => $data['folder_id'] ?? null,
            'form_type' => (string)($data['form_type'] ?? 'standard'),
            'roster_fiscal_year' => $data['roster_fiscal_year'] ?? '',
        ]);
        forms_admin_audit_log('form.create', 'managed_form', (int)($form['id'] ?? 0), [
            'slug' => (string)($form['slug'] ?? ''),
            'name' => (string)($form['name'] ?? ''),
            'form_type' => (string)($form['settings']['form_type'] ?? 'standard'),
        ], $actor);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'message' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log('[forms admin_forms create] ' . (string)$e);
        json_response(['ok' => false, 'message' => 'フォームの作成に失敗しました。時間をおいて再試行してください。'], 500);
    }

    json_response([
        'ok' => true,
        'message' => 'フォームを非公開で作成しました。設定を確認してから公開してください。',
        'form' => $form,
        'forms' => forms_fetch_forms(false),
        'folders' => forms_fetch_folders(),
    ]);
}

if ($action === 'update_settings') {
    // 基本設定のダイアログごとの保存。送った設定だけを変え、追加項目には触れない
    $formId = (int)($data['form_id'] ?? 0);
    $changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];

    try {
        $before = forms_load_form($formId);
        if (!$before) {
            throw new InvalidArgumentException('更新対象のフォームが見つかりません。');
        }
        $form = forms_save_settings_changes($formId, $changes);
        forms_admin_audit_log('form.update_settings', 'managed_form', $formId, [
            'changes' => forms_settings_audit_changes($before, $form, array_keys($changes)),
        ], $actor);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'message' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log('[forms admin_forms update_settings] ' . (string)$e);
        json_response(['ok' => false, 'message' => '設定の保存に失敗しました。時間をおいて再試行してください。'], 500);
    }

    json_response([
        'ok' => true,
        'message' => '設定を保存しました。',
        'form' => $form,
        'forms' => forms_fetch_forms(false),
        'folders' => forms_fetch_folders(),
    ]);
}

if ($action === 'save_fields') {
    // 追加項目タブの保存。基本設定には触れない
    $formId = (int)($data['form_id'] ?? 0);

    try {
        $form = forms_save_form_fields($formId, is_array($data['fields'] ?? null) ? $data['fields'] : []);
        forms_admin_audit_log('form.save_fields', 'managed_form', $formId, [
            'field_count' => count((array)($form['fields'] ?? [])),
        ], $actor);
    } catch (InvalidArgumentException $e) {
        json_response(['ok' => false, 'message' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log('[forms admin_forms save_fields] ' . (string)$e);
        json_response(['ok' => false, 'message' => '追加項目の保存に失敗しました。時間をおいて再試行してください。'], 500);
    }

    json_response([
        'ok' => true,
        'message' => '追加項目を保存しました。',
        'form' => $form,
        'forms' => forms_fetch_forms(false),
        'folders' => forms_fetch_folders(),
    ]);
}

// 以前の画面（基本設定と追加項目をまとめて保存）との互換のために残す
if ($action !== 'save') {
    json_response(['ok' => false, 'message' => '未対応の操作です。'], 422);
}

$form = [];
try {
    $form = forms_save_form((array)($data['form'] ?? []), (array)($data['fields'] ?? []));
    forms_admin_audit_log('form.save', 'managed_form', (int)($form['id'] ?? 0), [
        'slug' => (string)($form['slug'] ?? ''),
        'name' => (string)($form['name'] ?? ''),
    ], $actor);
} catch (InvalidArgumentException $e) {
    json_response(['ok' => false, 'message' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('[forms admin_forms save] ' . (string)$e);
    json_response(['ok' => false, 'message' => 'フォーム保存に失敗しました。時間をおいて再試行してください。'], 500);
}

json_response([
    'ok' => true,
    'message' => 'フォームを保存しました。',
    'form' => $form,
    'forms' => forms_fetch_forms(false),
    'folders' => forms_fetch_folders(),
]);
