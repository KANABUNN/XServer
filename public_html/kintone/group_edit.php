<?php

declare(strict_types=1);

/**
 * 団体管理：基本情報の変更（?code=識別記号）と団体の登録（code なし）。ID7 へ保存する。
 * 担当者（operator）以上で、サーバー設定 roster.groups.write_enabled が true のときだけ保存できる。
 * 識別記号・組織は変更しない（登録のときだけ入力する）。
 */

require_once __DIR__ . '/_roster.php';
$user = kintone_auth_require_operator_access();
$rawCode = isset($_GET['code']) ? trim((string)$_GET['code']) : null;
$isCreate = $rawCode === null;
$code = $isCreate ? '' : roster_normalize_group_code($rawCode);
$back = $isCreate ? 'groups.php' : 'group_detail.php?code=' . rawurlencode($code);
$writable = roster_group_write_enabled();

$ctx = null;
$loadError = '';
try {
    $ctx = roster_group_edit_context($isCreate ? null : $rawCode);
} catch (RosterException $e) {
    http_response_code($e->httpStatus === 404 ? 404 : 200);
    $loadError = $e->getMessage();
} catch (Throwable $e) {
    error_log('[kintone group edit] ' . $e->getMessage());
    $loadError = 'ID7 を読み込めませんでした。kintone の接続（ID7 のトークン）を確認してください。';
}

$title = $isCreate ? '団体を登録' : '基本情報を変更';
kintone_page_header($title, $user, [
    'subtitle' => $isCreate ? 'ID7「公認団体・組織」に新しい団体を追加します。' : ($code . ' ・ ID7「公認団体・組織」の内容を変更します。'),
    'actions' => '<a class="btn btn--ghost" href="' . kintone_h($back) . '">' . fitsc_icon('arrow-left') . '<span class="hide-mobile">' . ($isCreate ? '団体一覧' : '団体の詳細') . '</span></a>',
]);
kintone_render_flash();

if ($loadError !== '') {
    echo '<div class="alert alert--danger">' . fitsc_icon('alert-circle') . '<div class="alert__body">' . kintone_h($loadError) . '</div></div>';
    kintone_page_footer();
    exit;
}

$g = $ctx['group'];
$form = $ctx['form'];
$choices = $ctx['belong_choices'];
$old = kt_group_form_take($isCreate ? 'new' : $code);
$options = static fn(string $key): array => (array)($form[$key]['options'] ?? []);
$default = static function (string $key) use ($g, $isCreate, $options): string {
    if (is_array($g)) {
        return match ($key) {
            'belong' => count($g['belong']) > 1 ? ROSTER_GROUP_KEEP : (string)($g['belong'][0]['code'] ?? ''),
            'org' => (string)($g['org'][0]['code'] ?? ''),
            default => (string)($g[$key] ?? ''),
        };
    }
    return match ($key) {
        'status' => in_array('結成登録中', $options('status'), true) ? '結成登録中' : '',
        'rank' => in_array('手続き中', $options('rank'), true) ? '手続き中' : '',
        default => '',
    };
};
$val = static fn(string $key): string => is_array($old) && array_key_exists($key, $old) ? (string)$old[$key] : $default($key);
$required = static fn(string $key): bool => in_array($key, ['name', 'status', 'rank', 'mail', 'belong'], true) || !empty($form[$key]['required']);
$req = static fn(string $key): string => $required($key) ? ' <span class="req">必須</span>' : '';
$orgText = static fn(array $entities): string => $entities === [] ? '—' : implode('、', array_map(static fn(array $e): string => $e['name'] !== '' && $e['name'] !== $e['code'] ? $e['name'] . '（' . $e['code'] . '）' : $e['code'], $entities));
$select = static function (string $key, array $opts) use ($val, $required): string {
    $current = $val($key);
    $html = '<select name="' . $key . '"' . ($required($key) ? ' required' : '') . '><option value="">選んでください</option>';
    if ($current !== '' && !in_array($current, $opts, true)) {
        $html .= '<option value="' . kintone_h($current) . '" selected>' . kintone_h($current) . '（選択肢にない値）</option>';
    }
    foreach ($opts as $opt) {
        $html .= '<option value="' . kintone_h($opt) . '"' . ($opt === $current ? ' selected' : '') . '>' . kintone_h($opt) . '</option>';
    }
    return $html . '</select>';
};
?>
<?php if (!$writable): ?>
  <div class="alert alert--warning"><?= fitsc_icon('lock') ?><div class="alert__body"><strong>いまは保存できません。</strong>サーバー設定（roster.groups.write_enabled）が無効です。ID7 の API トークンを閲覧・追加・編集の権限があるものに替えてから有効にしてください。それまでは kintone で直接変更してください。</div></div>
<?php endif; ?>

<form method="post" action="api/group_action.php" class="stack" data-confirm="<?= $isCreate ? 'ID7 に新しい団体を追加します。' : 'ID7 の内容を変更します。団体メール・活動状況を変えると、この団体の確認コードと確認済みのセッションが無効になります。' ?>" data-confirm-title="<?= $isCreate ? '団体を登録しますか？' : 'ID7 に保存しますか？' ?>" data-confirm-ok="<?= $isCreate ? '登録する' : '保存する' ?>" data-confirm-tone="primary">
  <?= kintone_auth_csrf_field() ?>
  <input type="hidden" name="action" value="<?= $isCreate ? 'create' : 'update' ?>">
  <?php if (!$isCreate): ?>
    <input type="hidden" name="code" value="<?= kintone_h($code) ?>">
    <input type="hidden" name="revision" value="<?= (int)$g['revision'] ?>">
  <?php endif; ?>

  <section class="card">
    <div class="card__header">
      <div><div class="card__title"><?= fitsc_icon('building') ?>基本情報</div>
        <p class="card__subtitle"><?= $isCreate ? '識別記号と組織は、登録した後は変えられません（各台帳との対応に使うため）。' : 'ID7 のレコード #' . (int)$g['record_id'] . '（リビジョン ' . (int)$g['revision'] . '）。保存するときに、この画面を開いた後に kintone で変更されていないかを確かめます。' ?></p>
      </div>
    </div>
    <div class="card__body stack">
      <?php if (!$isCreate): ?>
        <dl class="dl dl--grid">
          <div><dt>識別記号</dt><dd class="mono"><?= kintone_h($g['raw_code']) ?></dd></div>
          <div><dt>組織</dt><dd><?= kintone_h($orgText($g['org'])) ?></dd></div>
        </dl>
      <?php endif; ?>
      <div class="form-grid">
        <?php if ($isCreate): ?>
          <label class="field"><span class="field__label">識別記号<?= $req('code') ?></span><input type="text" name="code" value="<?= kintone_h($val('code')) ?>" maxlength="32" required autocomplete="off" class="mono" placeholder="例：CA057" pattern="[A-Za-z0-9_\-]+"><span class="field__hint">半角英数字・ハイフン・下線。ほかの団体と重ならないもの</span></label>
          <label class="field"><span class="field__label">組織（cybozu の組織コード）<?= $req('org') ?></span><input type="text" name="org" value="<?= kintone_h($val('org')) ?>" maxlength="100" required autocomplete="off" class="mono"><span class="field__hint">cybozu の組織管理で先に作った、この団体専用の組織のコード（多くの団体は識別記号と同じ）</span></label>
        <?php endif; ?>
        <label class="field"><span class="field__label">団体名<?= $req('name') ?></span><input type="text" name="name" value="<?= kintone_h($val('name')) ?>" maxlength="100"<?= $required('name') ? ' required' : '' ?> autocomplete="off"></label>
        <label class="field"><span class="field__label">団体名かな<?= $req('name_kana') ?></span><input type="text" name="name_kana" value="<?= kintone_h($val('name_kana')) ?>" maxlength="100"<?= $required('name_kana') ? ' required' : '' ?> autocomplete="off"></label>
        <label class="field"><span class="field__label">活動状況<?= $req('status') ?></span><?= $select('status', $options('status')) ?></label>
        <label class="field"><span class="field__label">格<?= $req('rank') ?></span><?= $select('rank', $options('rank')) ?></label>
        <label class="field"><span class="field__label">結成日<?= $req('founding_day') ?></span><input type="date" name="founding_day" value="<?= kintone_h($val('founding_day')) ?>"<?= $required('founding_day') ? ' required' : '' ?>></label>
        <label class="field"><span class="field__label">団体メール<?= $req('mail') ?></span><input type="email" name="mail" value="<?= kintone_h($val('mail')) ?>" maxlength="255" required autocomplete="off"><span class="field__hint">確認コードの送り先。ほかの団体と同じアドレスは使えません</span></label>
        <label class="field"><span class="field__label">所属<?= $req('belong') ?></span>
          <select name="belong" required>
            <option value="">選んでください</option>
            <?php if (!$isCreate && count($g['belong']) > 1): ?><option value="<?= ROSTER_GROUP_KEEP ?>"<?= $val('belong') === ROSTER_GROUP_KEEP ? ' selected' : '' ?>>変えない（<?= kintone_h($orgText($g['belong'])) ?>）</option><?php endif; ?>
            <?php foreach ($choices as $c): ?><option value="<?= kintone_h($c['code']) ?>"<?= $val('belong') === $c['code'] ? ' selected' : '' ?>><?= kintone_h(($c['name'] !== '' ? $c['name'] : $c['code']) . '（' . $c['code'] . '）') ?></option><?php endforeach; ?>
          </select>
          <span class="field__hint">ID7 の団体で使われている所属から選びます</span>
        </label>
      </div>
    </div>
  </section>

  <section class="card">
    <div class="card__header"><div class="card__title"><?= fitsc_icon('info') ?>保存したときに行うこと</div></div>
    <div class="card__body">
      <ul class="kt-list">
        <li>保存した後に ID7 を読み戻して、送った値になっているかを確かめます。変更履歴（担当者・変更前後）を残します。</li>
        <li>Forms の団体一覧（キャッシュ）の、この団体の分をすぐに更新します。格・活動状況によって Forms の団体選択に出るかが変わります。</li>
        <?php if (!$isCreate): ?>
          <li><strong>団体メール・活動状況を変えると</strong>、この団体に発行済みの確認コードと確認済みのセッションを無効にします（団体は確認コードの送信からやり直します）。</li>
          <li><strong>団体名を変えると</strong>、部室（ID28）のこの団体のレコードも団体名を取り直します。ほかのアプリ（部員名簿・役員台帳など）の団体名は、そのレコードを次に保存したときに変わります。</li>
        <?php endif; ?>
      </ul>
    </div>
  </section>

  <div class="cluster">
    <button type="submit" class="btn btn--primary"<?= $writable ? '' : ' disabled' ?>><?= fitsc_icon('check') ?><?= $isCreate ? '登録する' : '保存する' ?></button>
    <a class="btn btn--ghost" href="<?= kintone_h($back) ?>">キャンセル</a>
  </div>
</form>
<?php kintone_page_footer(); ?>
