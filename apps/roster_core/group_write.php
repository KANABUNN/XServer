<?php

declare(strict_types=1);

/* =====================================================================
   団体管理（第3段階・PR2）：ID7「公認団体・組織」への保存
   - 基本情報の変更（団体名・かな・活動状況・格・結成日・団体メール・所属）と団体の登録。
     識別記号・組織は変更しない（各台帳との対応に関わるため）。
   - 変更は画面を開いたときのリビジョンを付けて送り、保存後に読み戻して確かめる。
   - 保存の後に、変更履歴（roster_group_changes）、確認コード・確認済みセッションの無効化（団体メール・
     活動状況を変えたとき）、Forms の団体一覧（キャッシュ）のその団体の更新、部室（ID28）の団体名の
     取り直し（団体名を変えたとき）を行う。後ろの処理が失敗しても ID7 の保存は取り消さず、結果で知らせる。
   - roster.groups.write_enabled が false の間は保存しない。
   ===================================================================== */

/** 変更できる項目（論理キー） */
const ROSTER_GROUP_EDITABLE = ['name', 'name_kana', 'status', 'rank', 'founding_day', 'mail', 'belong'];
/** 所属の選択で「いまの値のまま」を表す値（所属が複数あるレコードで使う） */
const ROSTER_GROUP_KEEP = '__keep__';

function roster_group_write_enabled(): bool
{
    return (bool)roster_config('groups.write_enabled', false);
}

function roster_group_require_writable(): void
{
    if (!roster_group_write_enabled()) {
        throw new RosterException('団体の変更・登録は、サーバー設定（roster.groups.write_enabled）が無効のため使えません。', 'disabled', 403);
    }
}

function roster_group_field_labels(): array
{
    return [
        'code' => '識別記号', 'name' => '団体名', 'name_kana' => '団体名かな', 'status' => '活動状況', 'rank' => '格',
        'founding_day' => '結成日', 'mail' => '団体メール', 'belong' => '所属', 'org' => '組織',
    ];
}

/* ---------------- ID7 の読み取り ---------------- */

/**
 * ID7 のフォーム設定（項目の種類・必須・選択肢）。選択肢は kintone の並び順。
 * @return array<string, array{type: string, required: bool, options: list<string>}|null>
 */
function roster_kintone_group_form(): array
{
    $ctx = roster_kintone_app_context('group');
    $res = roster_kintone_request('GET', '/k/v1/app/form/fields.json', ['app' => $ctx['app_id']], [$ctx]);
    $props = is_array($res['properties'] ?? null) ? $res['properties'] : [];
    $out = [];
    foreach (array_keys(roster_group_field_labels()) as $key) {
        $prop = $props[roster_group_field($key)] ?? null;
        if (!is_array($prop)) {
            $out[$key] = null;
            continue;
        }
        $options = [];
        foreach ((array)($prop['options'] ?? []) as $label => $option) {
            $options[] = ['label' => (string)($option['label'] ?? $label), 'index' => (int)($option['index'] ?? count($options))];
        }
        usort($options, static fn(array $a, array $b): int => $a['index'] <=> $b['index']);
        $out[$key] = [
            'type' => (string)($prop['type'] ?? ''),
            'required' => !empty($prop['required']),
            'options' => array_column($options, 'label'),
        ];
    }
    return $out;
}

/** 識別記号で ID7 のレコードを読む（全項目）。なければ null、同じ識別記号が2件以上あれば例外。 */
function roster_kintone_find_group_record(string $groupCode): ?array
{
    $ctx = roster_kintone_app_context('group');
    $res = roster_kintone_request('GET', '/k/v1/records.json', [
        'app' => $ctx['app_id'],
        'query' => roster_group_field('code') . ' = ' . roster_kintone_query_string($groupCode) . ' limit 2',
    ], [$ctx]);
    $records = is_array($res['records'] ?? null) ? $res['records'] : [];
    if (count($records) > 1) {
        throw new RosterException('ID7 に識別記号「' . $groupCode . '」のレコードが2件以上あります。kintone で重複を直してください。', 'state', 409);
    }
    return isset($records[0]) && is_array($records[0]) ? roster_group_from_record($records[0]) : null;
}

function roster_kintone_get_group_record(int $recordId): array
{
    $ctx = roster_kintone_app_context('group');
    $res = roster_kintone_request('GET', '/k/v1/record.json', ['app' => $ctx['app_id'], 'id' => $recordId], [$ctx]);
    if (!is_array($res['record'] ?? null)) {
        throw new RosterKintoneError('ID7 のレコードを取得できませんでした。', 0, 'ROSTER_EMPTY_RECORD');
    }
    return roster_group_from_record($res['record']);
}

/**
 * 所属の選択肢（ID7 のレコードで使われている所属）。
 * @return list<array{code: string, name: string}>
 */
function roster_group_belong_choices(array $groups): array
{
    $choices = [];
    foreach ($groups as $group) {
        foreach ((array)($group['belong'] ?? []) as $entity) {
            $choices[$entity['code']] ??= ['code' => $entity['code'], 'name' => $entity['name']];
        }
    }
    uasort($choices, static fn(array $a, array $b): int => [$a['name'], $a['code']] <=> [$b['name'], $b['code']]);
    return array_values($choices);
}

/**
 * 変更・登録の画面に出す内容。
 * @return array{group: ?array, form: array, belong_choices: list<array>, kintone: array}
 */
function roster_group_edit_context(?string $groupCode): array
{
    $fetched = roster_kintone_fetch_group_records();
    $group = null;
    if ($groupCode !== null) {
        $code = roster_normalize_group_code($groupCode);
        $group = $code !== '' ? roster_kintone_find_group_record($code) : null;
        if ($group === null) {
            throw new RosterException('識別記号「' . $groupCode . '」の団体は ID7 にありません。', 'not_found', 404);
        }
    }
    return [
        'group' => $group,
        'form' => roster_kintone_group_form(),
        'belong_choices' => roster_group_belong_choices($fetched['groups']),
        'kintone' => ['app_id' => $fetched['app_id'], 'base_url' => $fetched['base_url']],
    ];
}

/* ---------------- 入力の確認 ---------------- */

/**
 * 画面の入力を ID7 に送る値へ整える（論理キー => 値。所属・組織はコードの配列）。
 * 変更のときは識別記号・組織を読まない。所属が ROSTER_GROUP_KEEP なら所属を変えない。
 */
function roster_group_validate_input(array $input, array $form, bool $create, array $belongChoices = []): array
{
    $labels = roster_group_field_labels();
    $errors = [];
    $values = [];
    $required = static fn(string $key): bool => in_array($key, ['name', 'status', 'rank', 'mail', 'belong'], true) || !empty($form[$key]['required']);

    if ($create) {
        $rawCode = trim((string)($input['code'] ?? ''));
        $code = roster_normalize_group_code($rawCode);
        if ($rawCode === '') {
            $errors[] = '識別記号を入力してください';
        } elseif ($code === '') {
            $errors[] = '識別記号は半角英数字・ハイフン・下線で入力してください（32文字まで）';
        } else {
            $values['code'] = $code;
        }
        $org = trim((string)($input['org'] ?? ''));
        if ($org === '') {
            $errors[] = '組織（cybozu の組織コード）を入力してください';
        } elseif (preg_match('/\A[^\x00-\x1F\x7F,]{1,100}\z/u', $org) !== 1) {
            $errors[] = '組織コードに使えない文字が含まれています';
        } else {
            $values['org'] = [$org];
        }
    }

    foreach (['name' => 100, 'name_kana' => 100] as $key => $max) {
        $text = roster_clean_text($input[$key] ?? '', $max + 1);
        if (mb_strlen($text, 'UTF-8') > $max) {
            $errors[] = $labels[$key] . 'は' . $max . '文字までです';
        } elseif ($text === '' && $required($key)) {
            $errors[] = $labels[$key] . 'を入力してください';
        } else {
            $values[$key] = $text;
        }
    }

    foreach (['status', 'rank'] as $key) {
        $choice = trim((string)($input[$key] ?? ''));
        $options = (array)($form[$key]['options'] ?? []);
        if ($choice === '') {
            $errors[] = $labels[$key] . 'を選んでください';
        } elseif ($options !== [] && !in_array($choice, $options, true)) {
            $errors[] = $labels[$key] . '「' . mb_substr($choice, 0, 30, 'UTF-8') . '」は ID7 の選択肢にありません';
        } else {
            $values[$key] = $choice;
        }
    }

    $date = trim((string)($input['founding_day'] ?? ''));
    if ($date === '') {
        if ($required('founding_day')) {
            $errors[] = '結成日を入力してください';
        } else {
            $values['founding_day'] = '';
        }
    } else {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, kintone_timezone());
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < '1900-01-01' || $date > '2100-12-31') {
            $errors[] = '結成日の日付が正しくありません';
        } else {
            $values['founding_day'] = $date;
        }
    }

    $mail = trim(mb_convert_kana((string)($input['mail'] ?? ''), 'as', 'UTF-8'));
    if ($mail === '') {
        $errors[] = '団体メールを入力してください';
    } elseif (strlen($mail) > 255 || !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
        $errors[] = '団体メールの形式が正しくありません';
    } else {
        $values['mail'] = $mail;
    }

    $belong = trim((string)($input['belong'] ?? ''));
    if (!$create && $belong === ROSTER_GROUP_KEEP) {
        // 所属が複数ある団体で、所属を変えない
    } elseif ($belong === '') {
        $errors[] = '所属を選んでください';
    } elseif ($belongChoices !== [] && !in_array($belong, array_column($belongChoices, 'code'), true)) {
        $errors[] = '所属は一覧から選んでください';
    } else {
        $values['belong'] = [$belong];
    }

    if ($errors !== []) {
        throw new RosterException(implode('。', $errors) . '。', 'invalid', 422, ['errors' => $errors]);
    }
    return $values;
}

/** 比べるための値（所属・組織はコードの並び、それ以外は文字列） */
function roster_group_compare_value(array $group, string $key): string
{
    if ($key === 'belong' || $key === 'org') {
        $codes = array_map(static fn(array $e): string => (string)$e['code'], (array)($group[$key] ?? []));
        sort($codes, SORT_STRING);
        return implode(',', $codes);
    }
    return (string)($group[$key] ?? '');
}

/** 表示用の値（所属・組織は「名前（コード）」） */
function roster_group_display_value(array $group, string $key): string
{
    if ($key === 'belong' || $key === 'org') {
        return implode('、', array_map(static fn(array $e): string => ($e['name'] !== '' && $e['name'] !== $e['code'] ? $e['name'] . '（' . $e['code'] . '）' : $e['code']), (array)($group[$key] ?? [])));
    }
    return (string)($group[$key] ?? '');
}

/** 入力値を ID7 の団体の形（roster_group_from_record と同じキー）に重ねる */
function roster_group_apply_values(array $group, array $values): array
{
    foreach ($values as $key => $value) {
        $group[$key] = ($key === 'belong' || $key === 'org')
            ? array_map(static fn(string $c): array => ['code' => $c, 'name' => ''], (array)$value)
            : (string)$value;
    }
    return $group;
}

/**
 * 変わる項目。
 * @return array<string, array{label: string, before: string, after: string}>
 */
function roster_group_diff(array $current, array $values): array
{
    $labels = roster_group_field_labels();
    $next = roster_group_apply_values($current, $values);
    $diff = [];
    foreach (array_keys($values) as $key) {
        if (roster_group_compare_value($current, $key) !== roster_group_compare_value($next, $key)) {
            $diff[$key] = ['label' => $labels[$key] ?? $key, 'before' => roster_group_display_value($current, $key), 'after' => roster_group_display_value($next, $key)];
        }
    }
    return $diff;
}

/** ID7 へ送るレコード（フィールドコード => 値） */
function roster_group_kintone_values(array $values): array
{
    $out = [];
    foreach ($values as $key => $value) {
        $out[roster_group_field($key)] = ($key === 'belong' || $key === 'org')
            ? array_map(static fn(string $c): array => ['code' => $c], (array)$value)
            : (string)$value;
    }
    return $out;
}

/** 読み戻した値が送った値と違う項目のラベル */
function roster_group_verify(array $after, array $values): array
{
    $labels = roster_group_field_labels();
    $expected = roster_group_apply_values($after, $values);
    $bad = [];
    foreach (array_keys($values) as $key) {
        if (roster_group_compare_value($after, $key) !== roster_group_compare_value($expected, $key)) {
            $bad[] = $labels[$key] ?? $key;
        }
    }
    return $bad;
}

/** kintone のエラーを画面に出すメッセージへ */
function roster_group_kintone_exception(RosterKintoneError $e, string $what = '保存'): RosterException
{
    if ($e->kintoneCode === 'GAIA_CO02') {
        return new RosterException('この団体は、画面を開いた後に kintone で更新されています。画面を読み直してから、もう一度変更してください。', 'conflict', 409);
    }
    if ($e->httpStatus === 401 || $e->httpStatus === 403) {
        return new RosterException('ID7 の API トークンに' . ($what === '登録' ? '追加' : '編集') . 'の権限がありません。kintone管理サイトのアプリ設定で、ID7（app_key: ' . (string)roster_config('kintone.group_app_key') . '）のトークンを、閲覧・追加・編集の権限があるものに替えてください。', 'permission', 403);
    }
    if ($e->kintoneCode === 'CB_VA01' && $e->errors !== []) {
        $labels = roster_group_field_labels();
        $byCode = [];
        foreach (array_keys($labels) as $key) {
            $byCode[roster_group_field($key)] = $key;
        }
        $messages = [];
        foreach ($e->errors as $path => $info) {
            $field = preg_match('/^record\.([^.\[]+)/', (string)$path, $m) === 1 ? $m[1] : (string)$path;
            $label = isset($byCode[$field]) ? ($labels[$byCode[$field]] ?? $field) : $field;
            foreach ((array)($info['messages'] ?? []) as $message) {
                $messages[] = $label . '：' . mb_substr((string)$message, 0, 100, 'UTF-8');
            }
        }
        return new RosterException('kintone が値を受け付けませんでした（' . implode('／', array_unique($messages)) . '）。', 'invalid', 422);
    }
    return new RosterException('ID7 への' . $what . 'に失敗しました：' . mb_substr($e->getMessage(), 0, 200, 'UTF-8'), 'kintone', 502);
}

/* ---------------- 変更・登録 ---------------- */

/**
 * 基本情報を変更する。
 * @return array{status: string, code: string, record_id: int, diff: array, revision_before: int, revision_after: int, effects: array, history_id: ?int}
 */
function roster_group_update(string $groupCode, int $expectedRevision, array $input, array $actor): array
{
    roster_group_require_writable();
    $code = roster_normalize_group_code($groupCode);
    $current = $code !== '' ? roster_kintone_find_group_record($code) : null;
    if ($current === null) {
        throw new RosterException('識別記号「' . $groupCode . '」の団体は ID7 にありません。', 'not_found', 404);
    }
    if ($expectedRevision < 1 || $current['revision'] !== $expectedRevision) {
        throw new RosterException('この団体は、画面を開いた後に kintone で更新されています（リビジョン ' . $expectedRevision . ' → ' . $current['revision'] . '）。画面を読み直してから、もう一度変更してください。', 'conflict', 409);
    }
    $all = roster_kintone_fetch_group_records();
    $values = roster_group_validate_input($input, roster_kintone_group_form(), false, roster_group_belong_choices($all['groups']));
    $diff = roster_group_diff($current, $values);
    $result = ['status' => 'unchanged', 'code' => $code, 'record_id' => $current['record_id'], 'diff' => $diff, 'revision_before' => $current['revision'], 'revision_after' => $current['revision'], 'effects' => [], 'history_id' => null];
    if ($diff === []) {
        return $result;
    }
    $changed = array_intersect_key($values, $diff);
    $ctx = roster_kintone_app_context('group');
    try {
        roster_kintone_request('PUT', '/k/v1/record.json', [
            'app' => $ctx['app_id'],
            'id' => $current['record_id'],
            'revision' => $expectedRevision,
            'record' => roster_kintone_record_values(roster_group_kintone_values($changed)),
        ], [$ctx]);
    } catch (RosterKintoneError $e) {
        if (!roster_group_maybe_applied($e)) {
            throw roster_group_kintone_exception($e);
        }
        // 応答が届かなかった。読み戻して、保存されていれば続ける
        $check = roster_group_read_back($current['record_id']);
        if ($check === null || $check['revision'] <= $expectedRevision || roster_group_verify($check, $changed) !== []) {
            throw new RosterException('kintone からの応答がなく、保存できたか確認できませんでした。団体の詳細を開き直して、ID7 の内容を確かめてください。', 'unknown', 502);
        }
    }
    $after = roster_kintone_get_group_record($current['record_id']);
    $bad = roster_group_verify($after, $changed);
    if ($bad !== []) {
        throw new RosterException('ID7 に保存した後に読み戻すと、' . implode('・', $bad) . 'が送った値と違います。kintone で内容を確かめてください。', 'verify', 502);
    }
    $diff = roster_group_diff($current, $changed);
    foreach ($diff as $key => $d) {
        $diff[$key]['after'] = roster_group_display_value($after, $key);
    }
    $effects = roster_group_after_save($code, $after, array_keys($diff));
    $result = array_merge($result, ['status' => 'saved', 'diff' => $diff, 'revision_after' => $after['revision'], 'effects' => $effects]);
    $result['history_id'] = roster_group_record_change('update', $code, (int)$ctx['app_id'], $current['record_id'], $current['revision'], $after['revision'], $diff, $effects, $actor);
    return $result;
}

/**
 * 団体を登録する。
 * @return array{status: string, code: string, record_id: int, diff: array, revision_after: int, effects: array, history_id: ?int}
 */
function roster_group_create(array $input, array $actor): array
{
    roster_group_require_writable();
    $all = roster_kintone_fetch_group_records();
    $values = roster_group_validate_input($input, roster_kintone_group_form(), true, roster_group_belong_choices($all['groups']));
    $code = (string)$values['code'];
    foreach ($all['groups'] as $g) {
        if ($g['code'] === $code) {
            throw new RosterException('識別記号「' . $code . '」の団体はすでに ID7 にあります（レコード #' . (int)$g['record_id'] . '）。', 'duplicate', 409);
        }
    }
    if ($values['founding_day'] === '') {
        unset($values['founding_day']);
    }
    $ctx = roster_kintone_app_context('group');
    try {
        $res = roster_kintone_request('POST', '/k/v1/record.json', ['app' => $ctx['app_id'], 'record' => roster_kintone_record_values(roster_group_kintone_values($values))], [$ctx]);
        $recordId = (int)($res['id'] ?? 0);
    } catch (RosterKintoneError $e) {
        if (!roster_group_maybe_applied($e)) {
            throw roster_group_kintone_exception($e, '登録');
        }
        $found = roster_kintone_find_group_record($code);
        if ($found === null || roster_group_verify($found, $values) !== []) {
            throw new RosterException('kintone からの応答がなく、登録できたか確認できませんでした。団体一覧で「' . $code . '」があるか確かめてから、もう一度登録してください。', 'unknown', 502);
        }
        $recordId = $found['record_id'];
    }
    $after = roster_kintone_get_group_record($recordId);
    $bad = roster_group_verify($after, $values);
    if ($bad !== []) {
        throw new RosterException('ID7 に登録した後に読み戻すと、' . implode('・', $bad) . 'が送った値と違います。kintone で内容を確かめてください。', 'verify', 502);
    }
    $labels = roster_group_field_labels();
    $diff = [];
    foreach (array_keys($values) as $key) {
        $diff[$key] = ['label' => $labels[$key] ?? $key, 'before' => '', 'after' => roster_group_display_value($after, $key)];
    }
    $effects = roster_group_after_save($code, $after, []);
    return [
        'status' => 'created',
        'code' => $code,
        'record_id' => $recordId,
        'diff' => $diff,
        'revision_after' => $after['revision'],
        'effects' => $effects,
        'history_id' => roster_group_record_change('create', $code, (int)$ctx['app_id'], $recordId, null, $after['revision'], $diff, $effects, $actor),
    ];
}

/** 書込みの応答が届かず、kintone 側で保存された可能性があるか */
function roster_group_maybe_applied(RosterKintoneError $e): bool
{
    return ($e->transport && !$e->surelyNotSent()) || $e->httpStatus >= 500;
}

function roster_group_read_back(int $recordId): ?array
{
    try {
        return roster_kintone_get_group_record($recordId);
    } catch (Throwable) {
        return null;
    }
}

/**
 * ID7 に保存した後の処理。それぞれ失敗しても ID7 の保存は取り消さない。
 * @param list<string> $changedKeys
 * @return array{revoked?: int|string, cache: string, clubroom?: array}
 */
function roster_group_after_save(string $code, array $after, array $changedKeys): array
{
    $effects = [];
    $pdo = null;
    try {
        $pdo = roster_db();
    } catch (Throwable $e) {
        error_log('[roster group after save db] ' . $e->getMessage());
    }
    if (in_array('mail', $changedKeys, true) || in_array('status', $changedKeys, true)) {
        try {
            $effects['revoked'] = $pdo instanceof PDO ? roster_group_revoke_verifications($pdo, $code) : 'failed';
        } catch (Throwable $e) {
            error_log('[roster group revoke] ' . $e->getMessage());
            $effects['revoked'] = 'failed';
        }
    }
    try {
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('no db');
        }
        roster_directory_upsert($pdo, roster_group_directory_row($after));
        $effects['cache'] = 'ok';
    } catch (Throwable $e) {
        error_log('[roster group cache] ' . $e->getMessage());
        $effects['cache'] = 'failed';
    }
    if (in_array('name', $changedKeys, true) && (bool)roster_config('groups.clubroom_sync', true)) {
        $effects['clubroom'] = roster_group_clubroom_sync($after);
    }
    return $effects;
}

/** ID7 の団体を、Forms の団体一覧（キャッシュ）の行の形へ */
function roster_group_directory_row(array $group): array
{
    return [
        'group_code' => $group['code'],
        'group_name' => $group['name'],
        'group_rank' => $group['rank'],
        'activity_status' => $group['status'],
        'group_email' => $group['mail'],
        'kintone_record_id' => $group['record_id'],
        'kintone_revision' => $group['revision'],
    ];
}

/**
 * 団体の、いま有効な確認コード（未使用・期限内）と確認済みのセッション（有効時間内）を無効にする。
 * Forms は確認済みのセッションを使うたびに無効化を確かめるので、団体は確認コードの送信からやり直しになる。
 */
function roster_group_revoke_verifications(PDO $pdo, string $code): int
{
    $now = roster_now_sql();
    $since = roster_now_sql(-max(10, (int)roster_config('verification.session_ttl_minutes', 240)) * 60);
    $stmt = $pdo->prepare(
        'UPDATE roster_group_verifications SET revoked_at = :now WHERE group_code = :g AND revoked_at IS NULL '
        . 'AND ((verified_at IS NULL AND expires_at >= :now2) OR (verified_at IS NOT NULL AND verified_at >= :since))'
    );
    $stmt->execute([':now' => $now, ':g' => $code, ':now2' => $now, ':since' => $since]);
    return $stmt->rowCount();
}

/** 変更履歴に1件記録する（失敗しても保存は取り消さないので、記録できなければ null） */
function roster_group_record_change(string $action, string $code, int $appId, ?int $recordId, ?int $revisionBefore, ?int $revisionAfter, array $changes, array $effects, array $actor): ?int
{
    try {
        $pdo = roster_db();
        $pdo->prepare(
            'INSERT INTO roster_group_changes (group_code, action, kintone_app_id, kintone_record_id, revision_before, revision_after, changes_json, effects_json, actor_login, actor_name, created_at) '
            . 'VALUES (:g, :action, :app, :record, :before, :after, :changes, :effects, :login, :name, :now)'
        )->execute([
            ':g' => $code,
            ':action' => $action,
            ':app' => $appId > 0 ? $appId : null,
            ':record' => $recordId,
            ':before' => $revisionBefore,
            ':after' => $revisionAfter,
            ':changes' => roster_json($changes),
            ':effects' => $effects !== [] ? roster_json($effects) : null,
            ':login' => mb_substr((string)($actor['login_id'] ?? ''), 0, 190, 'UTF-8') ?: null,
            ':name' => mb_substr((string)($actor['display_name'] ?? ''), 0, 190, 'UTF-8') ?: null,
            ':now' => roster_now_sql(),
        ]);
        return (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log('[roster group change history] ' . $e->getMessage());
        return null;
    }
}

/** 団体の変更履歴（新しい順） */
function roster_group_changes(PDO $pdo, string $code, int $limit = 30): array
{
    try {
        $stmt = $pdo->prepare('SELECT * FROM roster_group_changes WHERE group_code = :g ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        $stmt->execute([':g' => $code]);
        $rows = $stmt->fetchAll() ?: [];
    } catch (Throwable) {
        // 003 を未適用の環境
        return [];
    }
    foreach ($rows as &$row) {
        $row['changes'] = (array)roster_json_decode((string)$row['changes_json'], []);
        $row['effects'] = (array)roster_json_decode((string)($row['effects_json'] ?? ''), []);
    }
    return $rows;
}

function roster_group_change_action_label(string $action): string
{
    return match ($action) {
        'update' => '基本情報の変更',
        'create' => '団体の登録',
        'clubroom' => '部室の団体名の取り直し',
        default => $action,
    };
}

/** 保存の後の処理の結果を、画面に出す文にする */
function roster_group_effect_lines(array $effects): array
{
    $lines = [];
    if (array_key_exists('revoked', $effects)) {
        $lines[] = $effects['revoked'] === 'failed'
            ? ['warn', '確認コード・確認済みのセッションを無効にできませんでした。']
            : ['ok', '確認コード・確認済みのセッション ' . (int)$effects['revoked'] . '件を無効にしました（団体はコードの送信からやり直します）。'];
    }
    if (($effects['cache'] ?? '') === 'failed') {
        $lines[] = ['warn', 'ID7 保存済み・Forms 更新待ち：Forms の団体一覧（キャッシュ）を更新できませんでした。「団体一覧を更新」を押してください。'];
    }
    if (isset($effects['clubroom']) && is_array($effects['clubroom'])) {
        $c = $effects['clubroom'];
        $lines[] = match ((string)($c['status'] ?? '')) {
            'synced' => ['ok', '部室（ID28）の ' . (int)$c['updated'] . '件の団体名を取り直しました。'],
            'none' => ['ok', '部室（ID28）にこの団体のレコードはありません。'],
            'in_sync' => ['ok', '部室（ID28）の団体名はすでに ID7 と同じです。'],
            'not_configured' => ['warn', '部室（ID28）が kintone管理サイトに登録されていないため、部室の団体名は変わっていません。'],
            default => ['warn', '部室（ID28）の団体名を取り直せませんでした' . ((string)($c['error'] ?? '') !== '' ? '（' . (string)$c['error'] . '）' : '') . '。団体の詳細の「部室を合わせる」でやり直してください。'],
        };
    }
    return $lines;
}

/* ---------------- 部室（ID28） ---------------- */

function roster_group_clubroom_field(string $key): string
{
    return (string)roster_config('kintone.clubroom_fields.' . $key, ['group_code' => 'group_id', 'group_name' => 'group_name', 'org' => 'group_org'][$key] ?? $key);
}

/** 部室の接続情報。kintone管理サイトに登録されていなければ null */
function roster_group_clubroom_context(): ?array
{
    if ((string)roster_config('kintone.clubroom_app_key', '') === '') {
        return null;
    }
    try {
        return roster_kintone_app_context('clubroom');
    } catch (RosterKintoneError) {
        return null;
    }
}

/**
 * 部室（ID28）のその団体のレコード。
 * @return list<array{record_id: int, revision: int, group_code_raw: string, group_name: string, org: list<string>}>
 */
function roster_kintone_clubroom_records(array $ctx, string $code): array
{
    $res = roster_kintone_request('GET', '/k/v1/records.json', [
        'app' => $ctx['app_id'],
        'fields' => ['$id', '$revision', roster_group_clubroom_field('group_code'), roster_group_clubroom_field('group_name'), roster_group_clubroom_field('org')],
        'query' => roster_group_clubroom_field('group_code') . ' = ' . roster_kintone_query_string($code) . ' order by $id asc limit 100',
    ], [$ctx]);
    $out = [];
    foreach ((array)($res['records'] ?? []) as $record) {
        $out[] = [
            'record_id' => (int)($record['$id']['value'] ?? 0),
            'revision' => (int)($record['$revision']['value'] ?? 0),
            'group_code_raw' => (string)($record[roster_group_clubroom_field('group_code')]['value'] ?? ''),
            'group_name' => (string)($record[roster_group_clubroom_field('group_name')]['value'] ?? ''),
            'org' => roster_kintone_organization_codes($record[roster_group_clubroom_field('org')]['value'] ?? []),
        ];
    }
    return $out;
}

function roster_group_clubroom_in_sync(array $record, array $group): bool
{
    $org = array_map(static fn(array $e): string => (string)$e['code'], $group['org']);
    sort($org, SORT_STRING);
    return $record['group_name'] === $group['name'] && $record['org'] === $org;
}

/**
 * 団体詳細に出す部室の状態。
 * @return array{configured: bool, records: list<array>, out_of_sync: int, error: string}
 */
function roster_group_clubroom_state(array $group): array
{
    $ctx = roster_group_clubroom_context();
    if ($ctx === null) {
        return ['configured' => false, 'records' => [], 'out_of_sync' => 0, 'error' => ''];
    }
    try {
        $records = roster_kintone_clubroom_records($ctx, $group['code']);
    } catch (Throwable $e) {
        return ['configured' => true, 'records' => [], 'out_of_sync' => 0, 'error' => mb_substr($e->getMessage(), 0, 200, 'UTF-8')];
    }
    $out = 0;
    foreach ($records as &$record) {
        $record['in_sync'] = roster_group_clubroom_in_sync($record, $group);
        $out += $record['in_sync'] ? 0 : 1;
    }
    return ['configured' => true, 'records' => $records, 'out_of_sync' => $out, 'error' => ''];
}

/**
 * 部室（ID28）の、団体名・組織が ID7 と違うレコードへ group_id を再送し、ルックアップで取り直させる。
 * 部室の書込みには、ルックアップの参照先 ID7 のトークンも一緒に送る。
 * @return array{status: string, total: int, updated: int, failed: int, error?: string}
 */
function roster_group_clubroom_sync(array $group): array
{
    $ctx = roster_group_clubroom_context();
    if ($ctx === null) {
        return ['status' => 'not_configured', 'total' => 0, 'updated' => 0, 'failed' => 0];
    }
    try {
        $groupCtx = roster_kintone_app_context('group');
        $records = roster_kintone_clubroom_records($ctx, $group['code']);
    } catch (Throwable $e) {
        return ['status' => 'failed', 'total' => 0, 'updated' => 0, 'failed' => 0, 'error' => roster_group_clubroom_error($e)];
    }
    if ($records === []) {
        return ['status' => 'none', 'total' => 0, 'updated' => 0, 'failed' => 0];
    }
    $targets = array_values(array_filter($records, static fn(array $r): bool => !roster_group_clubroom_in_sync($r, $group)));
    if ($targets === []) {
        return ['status' => 'in_sync', 'total' => count($records), 'updated' => 0, 'failed' => 0];
    }
    $updated = 0;
    $errors = [];
    foreach ($targets as $record) {
        try {
            roster_kintone_request('PUT', '/k/v1/record.json', [
                'app' => $ctx['app_id'],
                'id' => $record['record_id'],
                'revision' => $record['revision'],
                'record' => roster_kintone_record_values([roster_group_clubroom_field('group_code') => $record['group_code_raw']]),
            ], [$ctx, $groupCtx]);
            $updated++;
        } catch (Throwable $e) {
            $errors[] = '#' . $record['record_id'] . ' ' . roster_group_clubroom_error($e);
        }
    }
    // 取り直した値を確かめる
    try {
        $mismatch = count(array_filter(roster_kintone_clubroom_records($ctx, $group['code']), static fn(array $r): bool => !roster_group_clubroom_in_sync($r, $group)));
    } catch (Throwable $e) {
        $mismatch = count($targets) - $updated;
    }
    $out = ['status' => $errors === [] && $mismatch === 0 ? 'synced' : 'failed', 'total' => count($records), 'updated' => $updated, 'failed' => count($errors)];
    if ($errors !== []) {
        $out['error'] = mb_substr(implode('／', $errors), 0, 300, 'UTF-8');
    } elseif ($mismatch > 0) {
        $out['error'] = '再送した後も ' . $mismatch . '件の団体名・組織が ID7 と違います';
    }
    return $out;
}

function roster_group_clubroom_error(Throwable $e): string
{
    if ($e instanceof RosterKintoneError) {
        return match (true) {
            $e->kintoneCode === 'GAIA_CO02' => 'kintone で同時に更新されました',
            $e->httpStatus === 401 || $e->httpStatus === 403 => '部室または ID7 のトークンの権限が足りません',
            $e->kintoneCode === 'CB_VA01' => '部室のレコードの入力内容が kintone の検査を通りません',
            $e->transport => 'kintone に接続できません',
            default => mb_substr($e->getMessage(), 0, 120, 'UTF-8'),
        };
    }
    return mb_substr($e->getMessage(), 0, 120, 'UTF-8');
}

/** 団体詳細の「部室を合わせる」 */
function roster_group_clubroom_sync_now(string $groupCode, array $actor): array
{
    roster_group_require_writable();
    $code = roster_normalize_group_code($groupCode);
    $group = $code !== '' ? roster_kintone_find_group_record($code) : null;
    if ($group === null) {
        throw new RosterException('識別記号「' . $groupCode . '」の団体は ID7 にありません。', 'not_found', 404);
    }
    $result = roster_group_clubroom_sync($group);
    if (in_array($result['status'], ['synced', 'failed'], true) && $result['updated'] > 0) {
        $ctx = roster_group_clubroom_context();
        roster_group_record_change('clubroom', $code, (int)($ctx['app_id'] ?? 0), null, null, null, ['group_name' => ['label' => '団体名', 'before' => '', 'after' => $group['name']]], ['clubroom' => $result], $actor);
    }
    return $result;
}
