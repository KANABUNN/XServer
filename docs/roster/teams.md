# 幹部の抽出と Teams の団体幹部チーム

部員名簿を accept した団体の幹部（役職のある部員）を、Teams の団体幹部用チームに追加する。2つの道具を使う。

| 道具 | 役割 |
| --- | --- |
| kintone管理サイト「幹部の抽出（Teams）」（`public_html/kintone/officers.php`） | 年度ごとに、accept した団体の幹部を一覧し、CSV をダウンロードする（全団体・選んだ団体・団体ごと） |
| `tools/teams/officer_team.ps1`（起動用 `officer_team.cmd`） | Teams にサインインし、CSV をドラッグ＆ドロップで読み込んでチームに追加する。所有者以外の全員削除、学籍番号での1人ずつの追加・削除もできる |

これまでの手順（部員名簿の Excel をダウンロード → Python で学籍番号を抽出 → ps1 で追加）を置き換える。
ps1 はリポジトリで管理し、ウェブサイト（public_html）には置かない。

2026年度は、Forms で提出・accept した名簿が試行の1団体（EA004）だけなので、一覧にもその団体だけが出る。全団体で使うのは、2027年度に Forms の名簿を全団体へ展開してから。

## 対象になる幹部（抽出のルール）

ルールは `apps/roster_core/officer_export.php` にある。

| 項目 | ルール |
| --- | --- |
| 団体 | その年度に部員名簿を accept した団体。accept を取り消した団体は対象外（未受理の団体として一覧の下に出る） |
| 使う版 | 団体ごとに、最後に accept した版。accept の後の再提出が確認待ち・差し戻し中のあいだは、受理済みの版のまま（一覧に「第N版が確認待ち」と出す）。同じ年度に名簿フォームが複数あっても、団体ごとに最後の accept を使う |
| kintone への反映 | 反映が済んでいなくても対象（一覧に反映の状態を出す）。反映が中止されても、accept を取り消していなければ対象 |
| 幹部 | 入部・在籍で、役職のチェックがある部員（部長・主将、副部長・副主将、会計長、副会計長、総務、マネージャー）。卒部・退部の人、役職のない人は出さない。兼務は1人にまとめ、役職を並べる |
| アドレス | 学籍番号から作る。学部・短大は s＋学籍番号、大学院は m＋学籍番号（小文字、@bene.fit.ac.jp）。Teams の大学アカウントは学籍番号で決まるため、ID22 に登録されたメールは使わない |
| 規則に合わない学籍番号 | アドレスを推測しない（別の人を追加しないため）。CSV のメールアドレスは空になり、画面で警告する。ps1 はその行を追加せずに知らせる |
| 読むデータ | XServer に保存した提出の原本（`roster_revisions`）。kintone には接続しない |

学籍番号の規則は `roster_student_profile()`（`apps/roster_core/officers.php`）と同じで、ps1 の `Get-StudentMail` にも同じ規則を書いている。規則を変えるときは両方を直す。

## kintone管理サイト「幹部の抽出（Teams）」

メニューの「部員名簿（Forms 提出）」→「幹部の抽出（Teams）」。一覧はログインした全員が見られる。CSV のダウンロードは担当者（operator）以上。

- 年度を選ぶと、accept した団体ごとに、受理した版・反映の状態・幹部（開くと学籍番号・氏名・役職）を出す。
- 上の数字：受理済みの団体／幹部（重複を除く）／アドレスを決められない人／未受理の団体。
- ダウンロード：「全団体の CSV」、チェックした団体の「選んだ団体の CSV」、各行の「CSV」（その団体だけ）。
- 確認待ち・差し戻し中の団体は「まだ受理されていない団体」に出る。accept すると上の一覧に入る。
- ダウンロードのたびに監査ログ（操作 `kintone.roster.officer_export`）に、操作した人・年度・範囲・団体・人数を残す。学籍番号・氏名は残さない。

### CSV の形式

UTF-8（BOM 付き）、改行は CRLF、1行目が見出し。Excel でそのまま開ける。ファイル名は `officers_年度_範囲_日時.csv`（範囲は all／selected／団体識別記号）。

| 列 | 内容 |
| --- | --- |
| 学籍番号 | 大文字・半角に直したもの |
| メールアドレス | 学籍番号から作ったアドレス（作れないときは空） |
| 氏名 | 名簿の氏名 |
| 役職 | 兼務は「会計長、総務」のように並べる |
| 団体識別記号・団体名 | |
| 年度・版・受理日時 | 使った版と、その版を accept した日時 |

- 同じ人が複数の団体の幹部なら、団体ごとに1行ずつ出す（ps1 が1人にまとめる）。
- Excel で式として扱われないよう、= + - @ などで始まるセルは先頭に ' を付ける（ps1 は外して読む）。
- ps1 は「学籍番号」「メールアドレス」の見出しで読む。列名は変えないこと（Excel で開いて上書き保存しても読める）。
- 学籍番号・氏名を含む。使い終わったら削除し、メールなどで回さない。

## ps1（tools/teams/officer_team.ps1）

### 準備（初回だけ）

1. MicrosoftTeams モジュールを入れる（PowerShell で1回だけ）。

   ```powershell
   Install-Module MicrosoftTeams -Scope CurrentUser
   ```

2. `tools/teams/` の `officer_team.ps1` と `officer_team.cmd` を、同じフォルダーに置く。
3. 毎回チームを選ぶのを省くなら、ps1 の先頭の `$DefaultGroupId` に団体幹部用チームの GroupId を書く（Teams でチームの「…」→「チームへのリンクを取得」の `groupId=` の後ろの値）。
   全員削除でも残したいアカウント（事務局の共用アカウントなど）があれば `$KeepUsers` に書く。
4. サインインするアカウントは、団体幹部用チームの所有者にしておく（メンバーの追加・削除には所有者の権限が要る）。

ps1 を編集したときは「UTF-8（BOM 付き）」で保存する。BOM がないと Windows PowerShell 5.1 で日本語が化けて動かない。

### 起動

- `officer_team.cmd` をダブルクリックする（実行ポリシーに関係なく起動できる）。
- または、ダウンロードした CSV を `officer_team.cmd` にドラッグ＆ドロップする。サインインとチームの確認のあと、その CSV を読み込む。
- PowerShell から起動するときは次のとおり。

  ```powershell
  powershell -NoProfile -ExecutionPolicy Bypass -File .\officer_team.ps1
  ```

起動するとサインインの画面が開く。サインインしたら、所属しているチームの一覧から番号で選ぶ（チーム名の一部を入力すると絞り込める。GroupId も入力できる）。

### メニュー

| 番号 | 操作 |
| --- | --- |
| （CSV をドロップ） | メニューの画面に CSV をドラッグ＆ドロップして Enter を押すと、1 と同じく追加を始める |
| 1 | CSV から追加。ファイルのパスを聞かれたら、ドラッグ＆ドロップして Enter（空のまま Enter でファイルを選ぶ画面） |
| 2 | 学籍番号を入力して追加（1人ずつ。全角・ハイフン混じり、s・m 付き、メールアドレスでもよい） |
| 3 | 学籍番号を入力して削除（1人ずつ確認する。所有者は削除しない） |
| 4 | メンバー一覧（所有者・メンバー・ゲストの人数） |
| 5 | 所有者以外を全員削除（年度替わり用） |
| 6 | チームを選び直す |
| 0 | 終了 |

CSV から追加するとき：

- チームの今のメンバーと比べて、チームにいない人だけを追加する（同じ CSV を何度読み込んでもよい）。
- 追加する前に、CSV の年度・団体数・行数、チームにいる人、追加する人の一覧、追加できない行（アドレスが空・大学のアドレスでない）を出す。y と答えたときだけ追加する。
- 混み合っているとき（429 など）は、5・15・30・60 秒待って再試行する。それでもだめな人と、アドレスが Microsoft 365 にない人は「失敗」として理由を出し、ほかの人は続ける。

全員削除のとき：

- 所有者、サインインしている自分、`$KeepUsers` のアカウントを残し、ほかのメンバーとゲストを全員削除する。
- 削除する人数と一覧を出し、`DELETE`（大文字）と入力したときだけ実行する。

追加・削除の結果は、ps1 と同じフォルダーの `logs` に `officer_team_日時_操作.csv` で残す（学籍番号・氏名を含む。`.gitignore` で git には入れない）。

### 年度替わりの手順

1. kintone管理サイトの「幹部の抽出（Teams）」で新しい年度を選び、「全団体の CSV」をダウンロードする。
2. ps1 を起動し、団体幹部用のチームを選ぶ。
3. 4 で今のメンバーを確かめてから、5 で所有者以外を全員削除する。
4. CSV をメニューの画面にドラッグ＆ドロップし、人数を確かめて y で追加する。
5. 「追加できない行」「失敗」の人は、学籍番号を確かめて 2 で追加するか、Teams で直接追加する。

### 年度の途中

- 新しく accept した団体：その団体の行の「CSV」をダウンロードしてドロップする（チームにいる人は飛ばす）。
- 幹部の交代：新しい版を accept したら、その団体の CSV で新しい幹部を追加し、外れた人は 3 で削除する。ps1 は CSV にいない人を自動では削除しない。

### うまくいかないとき

| 症状 | 対応 |
| --- | --- |
| 画面にドラッグ＆ドロップできない | 管理者として実行した PowerShell の画面には、ふつうに開いたエクスプローラーからはドロップできない。管理者ではなく起動する。PowerShell ISE ではドロップできないので、`officer_team.cmd` から起動する |
| 「この CSV には「学籍番号」「メールアドレス」の列がありません」 | kintone管理サイトでダウンロードした CSV を使う。Excel で列名を変えていないか確かめる |
| 「学籍番号からアドレスを決められません」 | 名簿の学籍番号の誤り、または規則にない番号。名簿を確かめて 2 で追加するか、Teams で直接追加する |
| 失敗（does not exist など） | そのアドレスのアカウントがない（入学前・卒業後・学籍番号の誤り）か、チームを変更する権限がない |
| 文字化けして動かない | ps1 が BOM なしで保存されている。UTF-8（BOM 付き）で保存し直す |
| MicrosoftTeams モジュールがない | 準備の 1 を行う |

## 変更したファイル

新規
- `apps/roster_core/officer_export.php`（抽出のルール・CSV）
- `public_html/kintone/officers.php`（画面）、`public_html/kintone/api/officer_export.php`（CSV のダウンロード。POST・operator 以上・CSRF・監査ログ）
- `tools/teams/officer_team.ps1`・`tools/teams/officer_team.cmd`（Teams への追加・削除）
- `tests/roster_officer_export_test.php`・`tests/roster_officer_export_http_test.php`・`tests/officer_team_test.ps1`（検証用。本番には配置不要）
- `.gitattributes`（ps1・cmd を CRLF で取り出す）

変更
- `apps/roster_core/bootstrap.php`（読み込み）、`public_html/kintone/_layout.php`（メニュー）、`public_html/kintone/assets/css/app.css`・`assets/js/app.js`（画面の見た目と「選んだ団体の CSV」の有効・無効）
- `.gitignore`（`tools/teams/logs/`）

本番への配置は `apps/roster_core/` の2ファイルと `public_html/kintone/` の5ファイル。DB の変更はない。

## 検証

ローカルの MariaDB（Docker の roster-test-db）と FakeKintone で確認する。本番・共有の DB では実行しないこと。

```powershell
php -d extension=pdo_mysql -d extension=mbstring tests/roster_officer_export_test.php
php -d extension=curl -d extension=pdo_mysql tests/roster_officer_export_http_test.php http://127.0.0.1:8090 <accounts.txt> <kintone_storage_dir> [<保存する CSV>]
powershell -NoProfile -ExecutionPolicy Bypass -File tests\officer_team_test.ps1 [<ダウンロードした CSV>]
```

| テスト | 内容 |
| --- | --- |
| `roster_officer_export_test.php`（36項目） | 版の選び方（最後の accept・再提出中・取り消し・別フォーム・年度）、幹部の決め方、アドレスの規則、団体の絞り込み、CSV の形 |
| `roster_officer_export_http_test.php`（33項目） | 提出→accept→一覧、閲覧者は見るだけ（直接呼んでも 403）、GET・CSRF なしの拒否、3種類のダウンロード、空の指定・未受理の団体・年度の誤り、監査ログ |
| `officer_team_test.ps1`（64項目） | Teams のコマンドと入力を模擬に置き換え、ドロップされたパスの読み方、学籍番号の規則、CSV（UTF-8・Shift_JIS・LF）、再試行、追加・全員削除・1人ずつの追加と削除、起動からメニューまで。Windows PowerShell 5.1 で確認 |

実際の Teams への追加・削除は、運用を始めるときに少人数のチームで確かめる。
