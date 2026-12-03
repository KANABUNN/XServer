<?php

declare(strict_types=1);

/* =====================================================================
   団体管理（第3段階・初版）
   - ID7「公認団体・組織」を正本として、団体の一覧・詳細を表示する（この版では ID7 へ書き込まない）。
   - Forms の団体選択は roster_group_directory（ID7 のキャッシュ）を使うので、「いま Forms に出ているか」は
     キャッシュで、「次のキャッシュ更新後に出るか」は ID7 の値で判定し、両方を見せる。
   - 代表者の履歴（roster_officer_history）を閲覧し、担当者が手動で処理した交代を記録する。
     手動の記録は kintone の役員台帳（ID21）を変えない。
   ===================================================================== */

const ROSTER_GROUP_FORMS_FILTERS = ['shown', 'hidden', 'pending'];

function roster_group_field(string $key): string
{
    return (string)roster_config('kintone.group_fields.' . $key, $key);
}

/**
 * ID7 の団体を全件読む（団体管理用。キャッシュ更新用の roster_kintone_fetch_groups より項目が多い）。
 * 識別記号が正しくないレコードも、直してもらうために一覧へ含める。
 * @return array{groups: list<array>, app_id: int, base_url: string}
 */
function roster_kintone_fetch_group_records(): array
{
    $ctx = roster_kintone_app_context('group');
    $keys = ['code', 'name', 'name_kana', 'rank', 'status', 'mail', 'belong', 'org', 'founding_day', 'founder_name', 'founder_student_id'];
    $fields = array_merge(['$id', '$revision', 'updated_at'], array_map('roster_group_field', $keys));
    $groups = [];
    $offset = 0;
    while (true) {
        $res = roster_kintone_request('GET', '/k/v1/records.json', [
            'app' => $ctx['app_id'],
            'fields' => $fields,
            'query' => 'order by $id asc limit 500 offset ' . $offset,
        ], [$ctx]);
        $records = is_array($res['records'] ?? null) ? $res['records'] : [];
        foreach ($records as $record) {
            $groups[] = roster_group_from_record($record);
        }
        if (count($records) < 500 || $offset >= 9500) {
            break;
        }
        $offset += 500;
    }
    return ['groups' => $groups, 'app_id' => (int)$ctx['app_id'], 'base_url' => (string)$ctx['base_url']];
}

function roster_group_from_record(array $record): array
{
    $value = static fn(string $key): mixed => $record[roster_group_field($key)]['value'] ?? null;
    $text = static fn(string $key): string => trim(is_scalar($value($key)) ? (string)$value($key) : '');
    $rawCode = $text('code');
    return [
        'code' => roster_normalize_group_code($rawCode),
        'raw_code' => $rawCode,
        'name' => $text('name'),
        'name_kana' => $text('name_kana'),
        'rank' => $text('rank'),
        'status' => $text('status'),
        'mail' => $text('mail'),
        'belong' => roster_group_entities($value('belong')),
        'org' => roster_group_entities($value('org')),
        'founding_day' => $text('founding_day'),
        'founder_name' => $text('founder_name'),
        'founder_student_id' => $text('founder_student_id'),
        'record_id' => (int)($record['$id']['value'] ?? 0),
        'revision' => (int)($record['$revision']['value'] ?? 0),
        'updated_at' => roster_group_kintone_time((string)($record['updated_at']['value'] ?? '')),
    ];
}

/** 組織選択の値（[{code, name}]） */
function roster_group_entities(mixed $value): array
{
    $out = [];
    foreach (is_array($value) ? $value : [] as $entity) {
        if (is_array($entity) && trim((string)($entity['code'] ?? '')) !== '') {
            $out[] = ['code' => trim((string)$entity['code']), 'name' => trim((string)($entity['name'] ?? ''))];
        }
    }
    return $out;
}

/** kintone の日時（UTC の ISO 8601）を日本時間の「Y-m-d H:i」にする */
function roster_group_kintone_time(string $value): string
{
    if (trim($value) === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($value))->setTimezone(kintone_timezone())->format('Y-m-d H:i');
    } catch (Throwable) {
        return '';
    }
}

/** キャッシュの行を、ID7 の団体と同じ形にする（kintone に接続できないときの表示用） */
function roster_group_from_cache(array $row): array
{
    return [
        'code' => (string)$row['group_code'],
        'raw_code' => (string)$row['group_code'],
        'name' => (string)$row['group_name'],
        'name_kana' => '',
        'rank' => (string)($row['group_rank'] ?? ''),
        'status' => (string)($row['activity_status'] ?? ''),
        'mail' => (string)($row['group_email'] ?? ''),
        'belong' => [],
        'org' => [],
        'founding_day' => '',
        'founder_name' => '',
        'founder_student_id' => '',
        'record_id' => (int)($row['kintone_record_id'] ?? 0),
        'revision' => (int)($row['kintone_revision'] ?? 0),
        'updated_at' => '',
    ];
}

/** Forms の対象外になる理由（対象なら空文字） */
function roster_group_ineligible_reason(string $rank, string $status): string
{
    $ranks = (array)roster_config('groups.allowed_ranks', []);
    $statuses = (array)roster_config('groups.allowed_statuses', []);
    if ($ranks !== [] && !in_array($rank, $ranks, true)) {
        return '格「' . ($rank !== '' ? $rank : '未設定') . '」は対象外';
    }
    if ($statuses !== [] && !in_array($status, $statuses, true)) {
        return '活動状況「' . ($status !== '' ? $status : '未設定') . '」は対象外';
    }
    return '';
}

/**
 * Forms の団体選択に出るかどうか。
 * now: いまの表示（キャッシュ）、next: 次のキャッシュ更新後（ID7 の値。ID7 を読めないときは now と同じ）。
 * @return array{now: bool, now_reason: string, next: bool, next_reason: string, cache_diff: list<array{label: string, kintone: string, cache: string}>, warnings: list<string>, pending: bool}
 */
function roster_group_forms_visibility(?array $group, ?array $cacheRow, bool $kintoneRead): array
{
    if (!is_array($cacheRow)) {
        $now = false;
        $nowReason = '団体一覧（キャッシュ）にまだない';
    } elseif ((int)($cacheRow['is_present'] ?? 1) !== 1) {
        $now = false;
        $nowReason = '前回の団体一覧の更新で ID7 に見つからなかった';
    } else {
        $nowReason = roster_group_ineligible_reason((string)($cacheRow['group_rank'] ?? ''), (string)($cacheRow['activity_status'] ?? ''));
        $now = $nowReason === '';
    }
    if (!$kintoneRead) {
        $next = $now;
        $nextReason = $nowReason;
    } elseif (!is_array($group)) {
        $next = false;
        $nextReason = 'ID7 にない';
    } elseif ($group['code'] === '') {
        $next = false;
        $nextReason = '識別記号「' . $group['raw_code'] . '」が正しくない（半角英数字・ハイフン・下線のみ）';
    } else {
        $nextReason = roster_group_ineligible_reason($group['rank'], $group['status']);
        $next = $nextReason === '';
    }
    $diff = [];
    if ($kintoneRead && is_array($group) && is_array($cacheRow)) {
        foreach ([['団体名', 'name', 'group_name'], ['格', 'rank', 'group_rank'], ['活動状況', 'status', 'activity_status'], ['団体メール', 'mail', 'group_email']] as [$label, $key, $column]) {
            $live = (string)$group[$key];
            $cached = trim((string)($cacheRow[$column] ?? ''));
            if ($live !== $cached) {
                $diff[] = ['label' => $label, 'kintone' => $live, 'cache' => $cached];
            }
        }
    }
    $warnings = [];
    $mail = is_array($group) ? (string)$group['mail'] : (string)($cacheRow['group_email'] ?? '');
    if (($now || $next) && ($mail === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL))) {
        $warnings[] = '団体メールがないため、確認コードを送れません（Forms で名簿を開けません）';
    }
    return [
        'now' => $now,
        'now_reason' => $nowReason,
        'next' => $next,
        'next_reason' => $nextReason,
        'cache_diff' => $diff,
        'warnings' => $warnings,
        'pending' => $now !== $next || $diff !== [],
    ];
}

/** 識別記号ごとのキャッシュの行 */
function roster_group_cache_rows(PDO $pdo): array
{
    $rows = [];
    foreach ($pdo->query('SELECT * FROM roster_group_directory ORDER BY group_code ASC')->fetchAll() ?: [] as $row) {
        $rows[(string)$row['group_code']] = $row;
    }
    return $rows;
}

/**
 * 団体一覧。ID7 を読めないときはキャッシュで表示する（source = cache）。
 * ID7 から消えた団体（キャッシュにだけある団体）も、Forms の表示を確かめられるように含める。
 * @return array{source: string, error: string, items: list<array>, counts: array<string, int>, kintone: array{app_id: int, base_url: string}|null, directory: array}
 */
function roster_group_admin_list(array $filters = []): array
{
    $pdo = roster_db();
    $cache = roster_group_cache_rows($pdo);
    $source = 'kintone';
    $error = '';
    $kintone = null;
    try {
        $fetched = roster_kintone_fetch_group_records();
        $groups = $fetched['groups'];
        $kintone = ['app_id' => $fetched['app_id'], 'base_url' => $fetched['base_url']];
    } catch (Throwable $e) {
        $source = 'cache';
        $error = mb_substr($e->getMessage(), 0, 300, 'UTF-8');
        $groups = array_map('roster_group_from_cache', array_values($cache));
    }
    $items = [];
    $seen = [];
    foreach ($groups as $group) {
        $row = $group['code'] !== '' ? ($cache[$group['code']] ?? null) : null;
        if ($group['code'] !== '') {
            $seen[$group['code']] = true;
        }
        $items[] = ['group' => $group, 'in_kintone' => $source === 'kintone', 'cache' => $row, 'forms' => roster_group_forms_visibility($group, $row, $source === 'kintone')];
    }
    if ($source === 'kintone') {
        foreach ($cache as $code => $row) {
            if (!isset($seen[$code]) && (int)$row['is_present'] === 1) {
                $items[] = ['group' => roster_group_from_cache($row), 'in_kintone' => false, 'cache' => $row, 'forms' => roster_group_forms_visibility(null, $row, true)];
            }
        }
    }
    usort($items, static fn(array $a, array $b): int => [$a['group']['code'] === '' ? 1 : 0, $a['group']['code'], $a['group']['raw_code']] <=> [$b['group']['code'] === '' ? 1 : 0, $b['group']['code'], $b['group']['raw_code']]);
    $counts = ['total' => count($items), 'shown' => 0, 'hidden' => 0, 'pending' => 0, 'no_mail' => 0];
    foreach ($items as $item) {
        $counts[$item['forms']['now'] ? 'shown' : 'hidden']++;
        $counts['pending'] += $item['forms']['pending'] ? 1 : 0;
        $counts['no_mail'] += $item['forms']['warnings'] !== [] ? 1 : 0;
    }
    return [
        'source' => $source,
        'error' => $error,
        'items' => array_values(array_filter($items, static fn(array $item): bool => roster_group_matches($item, $filters))),
        'counts' => $counts,
        'kintone' => $kintone,
        'directory' => roster_directory_status($pdo),
    ];
}

function roster_group_matches(array $item, array $filters): bool
{
    $g = $item['group'];
    $q = mb_strtolower(trim((string)($filters['q'] ?? '')), 'UTF-8');
    if ($q !== '') {
        $haystack = mb_strtolower(implode(' ', [$g['code'], $g['raw_code'], $g['name'], $g['name_kana']]), 'UTF-8');
        if (!str_contains($haystack, $q)) {
            return false;
        }
    }
    if ((string)($filters['rank'] ?? '') !== '' && $g['rank'] !== (string)$filters['rank']) {
        return false;
    }
    if ((string)($filters['status'] ?? '') !== '' && $g['status'] !== (string)$filters['status']) {
        return false;
    }
    return match ((string)($filters['forms'] ?? '')) {
        'shown' => $item['forms']['now'],
        'hidden' => !$item['forms']['now'],
        'pending' => $item['forms']['pending'],
        default => true,
    };
}

/** kintone で ID7 のレコードを開く URL */
function roster_group_kintone_url(?array $kintone, int $recordId): string
{
    if (!is_array($kintone) || $recordId < 1 || !preg_match('#^https://#', (string)$kintone['base_url'])) {
        return '';
    }
    return rtrim((string)$kintone['base_url'], '/') . '/k/' . (int)$kintone['app_id'] . '/show#record=' . $recordId;
}

/**
 * 団体の詳細。ID7 にもキャッシュにもない識別記号は null。
 * @return array{group: array, in_kintone: bool, cache: ?array, forms: array, source: string, error: string, kintone: ?array, cases: list<array>, history: list<array>, current_representative: ?array, officer_target: ?array, directory: array}|null
 */
function roster_group_admin_detail(string $groupCode): ?array
{
    $code = roster_normalize_group_code($groupCode);
    if ($code === '') {
        return null;
    }
    $list = roster_group_admin_list(['q' => '']);
    $found = null;
    foreach ($list['items'] as $item) {
        if ($item['group']['code'] === $code) {
            $found = $item;
            break;
        }
    }
    if ($found === null) {
        return null;
    }
    $pdo = roster_db();
    $cases = $pdo->prepare(
        'SELECT c.*, f.name AS form_name FROM roster_cases c LEFT JOIN managed_forms f ON f.id = c.form_id '
        . 'WHERE c.group_code = :g ORDER BY c.fiscal_year DESC, c.id DESC'
    );
    $cases->execute([':g' => $code]);
    $history = roster_group_officer_history($pdo, $code);
    $target = null;
    $guard = $pdo->prepare('SELECT g.officer_form_id, g.officer_fiscal_year, f.name AS form_name FROM roster_group_apply_guards g LEFT JOIN managed_forms f ON f.id = g.officer_form_id WHERE g.group_code = :g AND g.officer_form_id IS NOT NULL AND g.officer_form_id > 0 ORDER BY g.updated_at DESC LIMIT 1');
    try {
        $guard->execute([':g' => $code]);
        $target = $guard->fetch() ?: null;
    } catch (Throwable) {
        // 第2段階のテーブルを未導入の環境
        $target = null;
    }
    return $found + [
        'source' => $list['source'],
        'error' => $list['error'],
        'kintone' => $list['kintone'],
        'cases' => $cases->fetchAll() ?: [],
        'history' => $history,
        'current_representative' => roster_group_current_representative($history),
        'officer_target' => is_array($target) ? $target : null,
        'directory' => $list['directory'],
    ];
}

/* ---------------- 代表者の履歴 ---------------- */

/** 団体の代表者の履歴（古い順）。テナントをまたいで団体識別記号で読む（運用上テナントは1つ） */
function roster_group_officer_history(PDO $pdo, string $groupCode): array
{
    try {
        $stmt = $pdo->prepare('SELECT * FROM roster_officer_history WHERE group_code = :g ORDER BY COALESCE(applied_at, created_at) ASC, id ASC');
        $stmt->execute([':g' => $groupCode]);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable) {
        // 第2段階のテーブルを未導入の環境
        return [];
    }
}

/** 履歴から分かるいまの代表者（最後の記録の後任） */
function roster_group_current_representative(array $history): ?array
{
    for ($i = count($history) - 1; $i >= 0; $i--) {
        if ((string)($history[$i]['new_student_id'] ?? '') !== '') {
            return ['student_id' => (string)$history[$i]['new_student_id'], 'name' => (string)($history[$i]['new_name'] ?? '')];
        }
    }
    return null;
}

function roster_officer_history_type_label(string $type): string
{
    return match ($type) {
        'baseline' => '基準（初回）',
        'change' => '交代（名簿の反映）',
        'manual' => '交代（手動の記録）',
        default => $type,
    };
}

/**
 * 担当者が手動で処理した代表者の交代を記録する（ID21 は変えない）。
 * @return array{id: int, group_code: string, previous_student_id: string, new_student_id: string, appointed_on: ?string}
 */
function roster_officer_history_record_manual(string $groupCode, array $input, array $actor): array
{
    $code = roster_normalize_group_code($groupCode);
    $pdo = roster_db();
    if ($code === '' || !is_array(roster_directory_get($code, $pdo))) {
        throw new RosterException('団体一覧にない団体です。団体一覧を更新してから記録してください。', 'not_found', 404);
    }
    $newSid = roster_normalize_student_id($input['new_student_id'] ?? '');
    $newName = roster_clean_text((string)($input['new_name'] ?? ''), 100);
    $prevSid = roster_normalize_student_id($input['previous_student_id'] ?? '');
    $prevName = roster_clean_text((string)($input['previous_name'] ?? ''), 100);
    $appointed = trim((string)($input['appointed_on'] ?? ''));
    if ($newSid === '' || $newName === '') {
        throw new RosterException('新しい代表者の学籍番号と氏名を入力してください。');
    }
    if (roster_student_profile($newSid) === null) {
        throw new RosterException('新しい代表者の学籍番号「' . $newSid . '」の形式が正しくありません。');
    }
    if ($prevSid !== '' && preg_match('/\A[A-Z0-9]{3,20}\z/', $prevSid) !== 1) {
        throw new RosterException('前の代表者の学籍番号「' . $prevSid . '」の形式が正しくありません。');
    }
    if ($prevSid === '' && $prevName !== '') {
        throw new RosterException('前の代表者の学籍番号も入力してください（分からない場合は氏名も空欄にしてください）。');
    }
    if ($prevSid !== '' && $prevSid === $newSid) {
        throw new RosterException('前の代表者と新しい代表者が同じ学籍番号です。');
    }
    $appointedOn = null;
    if ($appointed !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $appointed, kintone_timezone());
        if (!$date || $date->format('Y-m-d') !== $appointed || $appointed < '2000-01-01') {
            throw new RosterException('就任日の日付が正しくありません。');
        }
        if ($appointed > roster_now()->format('Y-m-d')) {
            throw new RosterException('就任日に未来の日付は記録できません。');
        }
        $appointedOn = $appointed;
    }
    $recordedBy = trim((string)($actor['display_name'] ?? '')) . ((string)($actor['login_id'] ?? '') !== '' ? '（' . $actor['login_id'] . '）' : '');
    $pdo->prepare(
        'INSERT INTO roster_officer_history (tenant, group_code, event_key, event_type, previous_student_id, previous_name, new_student_id, new_name, appointed_on, applied_at, recorded_by, created_at) '
        . 'VALUES (:tenant, :group, :key, :type, :prev_sid, :prev_name, :new_sid, :new_name, :appointed, NULL, :by, :now)'
    )->execute([
        ':tenant' => roster_guard_tenant_or_default(),
        ':group' => $code,
        ':key' => 'manual:' . bin2hex(random_bytes(12)),
        ':type' => 'manual',
        ':prev_sid' => $prevSid !== '' ? $prevSid : null,
        ':prev_name' => $prevName !== '' ? $prevName : null,
        ':new_sid' => $newSid,
        ':new_name' => $newName,
        ':appointed' => $appointedOn,
        ':by' => mb_substr($recordedBy, 0, 190, 'UTF-8') ?: null,
        ':now' => roster_now_sql(),
    ]);
    return ['id' => (int)$pdo->lastInsertId(), 'group_code' => $code, 'previous_student_id' => $prevSid, 'new_student_id' => $newSid, 'appointed_on' => $appointedOn];
}

/**
 * 手動の記録を取り消す（削除する）。名簿の反映で確定した記録（基準・交代）は消せない。
 * @return array 削除した行
 */
function roster_officer_history_delete_manual(string $groupCode, int $historyId): array
{
    $code = roster_normalize_group_code($groupCode);
    $pdo = roster_db();
    $stmt = $pdo->prepare('SELECT * FROM roster_officer_history WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $historyId]);
    $row = $stmt->fetch();
    if (!is_array($row) || (string)$row['group_code'] !== $code) {
        throw new RosterException('記録が見つかりません。画面を再読み込みしてください。', 'not_found', 404);
    }
    if ((string)$row['event_type'] !== 'manual') {
        throw new RosterException('名簿の反映で記録した履歴は取り消せません。取り消せるのは手動の記録だけです。', 'state', 409);
    }
    $pdo->prepare('DELETE FROM roster_officer_history WHERE id = :id AND event_type = :type')->execute([':id' => $historyId, ':type' => 'manual']);
    return $row;
}
