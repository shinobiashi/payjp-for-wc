---
name: release-version
description: PAY.JP for WooCommerce のバージョンを上げてリリース準備をする。バージョン番号を全箇所に反映し、前回リリース以降の変更から changelog / Upgrade Notice を作成し、必要なら Tested up to (WordPress / WooCommerce) も更新する。「バージョンを上げて」「0.9.6にアップデート」「リリース準備」等で使用する。
---

# バージョンリリーススキル（payjp-for-wc）

このプラグインをバージョンアップするたびに触る箇所は毎回同じ（手順 2 の 6 ファイル + readme の
changelog + `docs/wporg/` の PO）で、過去のリリースコミット（例: `f79d509` 0.9.4→、`d9ea11b`/`c38125b` 0.9.5→、
`d92cf4f` 1.0.0）がそのままテンプレートになる。このスキルはその手順を再現する。

## 前提

- コミット・プッシュは**ユーザーが手動で行う**（CLAUDE.md 規約）。このスキルではコミットしない。
- ブランチは切って作業する（`release/<新バージョン>` 推奨）。
- PHP ファイル（`payjp-for-wc.php`）を編集するので、作業後は必ず PHPCS / PHPStan を実行する
  （CLAUDE.md の必須チェック）。
- `readme.txt` の `== Changelog ==` は最新版が一番上（降順）。過去の全エントリはそのまま残す。

## `/release-bump` と使うとき（1.0.2 から）

bump PR は共有スキル `release-bump` で作る（`start` → `add` → `check` → マージ → `/post-merge` → `tag`）。
このスキルは、そのとき手で足す分の参照として使う。

- タグは `v` 付き（`release.yml` は `v*.*.*` で動き、`${GITHUB_REF_NAME#v}` で版を取る）。すべてのモードに `--tag-prefix v` を渡す
- `bump` が書くのは、手順 2 の `payjp-for-wc.php`・`package.json`・`package-lock.json`・`Stable tag` と、changelog の見出し・行だけ。
  Upgrade Notice（手順 3）、POT と ja.po の `Project-Id-Version` と ja.mo（手順 2）、Stable Readme の PO（手順 3）は手で足し、同じ bump コミットに入れる
- `check` の POT の判定は、版数だけを変えたコミットも「作り直し」と数える。前タグ以降に足した翻訳文字列が POT と ja.po にあるかは、
  `msggrep` で別に確かめる（msgid は折り返されるので、`grep` では見つからない）
- changelog は、前のリリースから利用者に見える変化を書く。未リリースの後退を直した PR は独立した行にせず、元の行の末尾に番号を足す
  （1.0.3 の #63 は #62 の後退だったので `(#57, #63)` にした）

## 手順

### 0. 新バージョン番号となる Tested up to の確認

- 現在のバージョンは `payjp-for-wc.php` の `Version:` ヘッダーから取得する。
- 新バージョン番号がユーザーから指定されていなければ、変更内容（バグ修正のみか新機能ありか）
  から patch/minor を判断して提案し、`AskUserQuestion` で確認する。
- WordPress / WooCommerce の Tested up to 更新も、ユーザーから具体的なバージョンが
  提示された場合のみ行う（自己判断で憶測のバージョンを書かない）。

### 1. 前回リリース以降の変更点を集める

前回のリリースタグとの差分を取る:

```bash
git log --oneline "$(git describe --tags --abbrev=0)"..HEAD
```

`chore: update/bump version` のコミットを grep しない。squash 後の題名は `chore: release X.Y.Z (#N)` なので、
古いリリースを前回と取り違える（1.0.1 の準備では 0.9.6 が返った）。

ユーザー影響のある変更（`fix:` / `feat:`、PR番号付きのマージコミット）を中心に拾う。
`docs:` や内部リファクタのみのコミットは changelog に載せない。各コミットの詳細は
`git show <hash>` や `gh pr view <PR番号>` で内容を確認してから、readme.txt 既存エントリの
文体（`* Added: ...` / `* Fixed: ...` / `* Changed: ...`、エンドユーザー向けの平易な言葉、
内部の関数名やクラス名は出さない）に合わせて要約する。

### 2. バージョン番号を更新する

以下 6 ファイル（`X.Y.Z` は新バージョン）:

```bash
# payjp-for-wc.php — 2箇所: ヘッダーコメントの Version と PAYJP_FOR_WC_VERSION 定数
# package.json — "version"
# package-lock.json — "version" 2箇所（トップレベルと packages[""]）
# readme.txt — Stable tag
# languages/payjp-for-wc.pot — "Project-Id-Version" ヘッダー
# languages/payjp-for-wc-ja.po — "Project-Id-Version" ヘッダー
```

`languages/` の 2 つの `Project-Id-Version` は要注意。POT は `wp i18n make-pot` を実行したときだけ
プラグインヘッダーの `Version` で書き換わるので、文字列を変えずにバージョンだけ上げる回は
古いまま残る（#36 の教訓）。`msgmerge` は既存 PO の `Project-Id-Version` をそのまま保持し
POT 側の値で上書きしない（#35 の教訓）。**どちらもバージョン番号だけの変更でも手動で更新し**、
`msgfmt --check -o languages/payjp-for-wc-ja.mo languages/payjp-for-wc-ja.po` で MO を再生成すること。

### 3. readme.txt に changelog / Upgrade Notice を追記する

`== Changelog ==` の直後（既存の最新エントリの直前）に新バージョンのセクションを挿入:

```
= X.Y.Z =
* Added: ...
* Fixed: ...
```

`== Upgrade Notice ==` の直後にも 1〜3 文程度の要約を追記する
（過去の例: 「Recommended update.」「No functional changes. Safe to update.」等の締め）。

追加した Changelog の各行は `docs/wporg/payjp-for-wc-stable-readme-ja.po` にも訳を足し、`PO-Revision-Date` を更新する。
既存の Changelog の項目と同じく `#. Found in changelog list item.` と `#, gp-priority: low` を付ける。
Upgrade Notice は WP.org の抽出対象ではないので PO に入れない。

### 4. Tested up to を更新する（指定があれば）

ユーザーから新しい確認済みバージョンが提示された場合のみ、2箇所を更新（動作の確認は `compat-check` スキル）:

```
readme.txt: Tested up to: <WPバージョン>
readme.txt: WC tested up to: <WCバージョン>
payjp-for-wc.php ヘッダーコメント: WC tested up to: <WCバージョン>
```

（`Requires at least` / `WC requires at least` / `Requires PHP` は最低動作要件なので、
Tested up to の更新とは別軸 — ユーザーから明示的な変更指示がない限り触らない）

### 5. 必須チェックを実行する

`payjp-for-wc.php` を編集したら必ず:

```bash
vendor/bin/phpcs --standard=phpcs.xml payjp-for-wc.php
vendor/bin/phpstan analyse --memory-limit=2G payjp-for-wc.php
```

### 6. i18n の更新漏れがないか確認する

前回リリース以降のコミットでユーザー向け文字列（`__()` 等）を追加・変更したのに
`languages/` が未更新なら、`update-i18n` スキルを先に実行してから続ける。
`languages/payjp-for-wc-ja.po` の `Project-Id-Version` 更新自体は手順 2 で済んでいるので、
ここでの `update-i18n` 実行はユーザー向け文字列自体を追加・変更した場合のみでよい。

### 7. 差分をユーザーに提示する

コミットはせず、`git diff --stat` と変更内容の要約を出力して終了する。
ユーザーがコミット・プッシュした後、依頼があれば `gh pr create` で PR を作成する
（PR作成前にユーザーに確認する）。

### 8. リリース（PR のマージ後）

main でタグ `vX.Y.Z` を push すると、`.github/workflows/release.yml` が CI → WordPress.org SVN
（trunk / tags / assets）→ GitHub Release（ZIP 添付）まで自動で行う。タグと `Version:` /
`Stable tag:` が食い違うとデプロイ前に止まる。

- **タグの push はユーザーが明示的に指示するまで行わない**（グローバル規約）。条件が揃ったら状況を報告して待つ。
- push 後は Actions の run を確認し、`https://api.wordpress.org/plugins/info/1.0/payjp-for-wc.json` の
  `version` で反映を確かめる。WP.org 側のチェックで反映まで最大 24 時間かかるので、遅くても再コミットしない。
  デプロイ直後の API は応答が揺れる（1.0.1 の直後に 1.0.0 が返った）ので、連続して同じ値が返ることと公開ページの表示で判断する。
- 公開後、`docs/wporg/payjp-for-wc-stable-readme-ja.po` を translate.wordpress.org の Stable Readme へ取り込む。
  新しい原文が GlotPress に現れてから行う。翻訳の権限が必要なので、ユーザーの作業として報告する。

## 検証

- [ ] 6ファイル全てで新バージョン番号が一致している（`languages/` の POT と ja.po の
      `Project-Id-Version` を含む）
- [ ] `== Changelog ==` の新エントリが既存エントリの直前（最新が先頭）に入っている
- [ ] `== Upgrade Notice ==` にも新バージョンの要約がある
- [ ] Changelog の新しい行の訳が `docs/wporg/` の PO に入っている
- [ ] Tested up to を更新した場合、readme.txt と payjp-for-wc.php ヘッダーの両方が揃っている
- [ ] PHPCS / PHPStan がエラー0件
- [ ] コミット・プッシュはしていない（ユーザーの手動作業として残す）

## 失敗モード

| 症状 | 原因 |
|------|------|
| package-lock.json の version が1箇所しか変わっていない | トップレベルと `packages[""]` の2箇所ある。両方 sed/Edit すること |
| changelog に内部実装の話（クラス名・メタキー名）が混ざる | エンドユーザー向けではない。既存エントリの文体を見て平易な言葉に言い換える |
| Tested up to を憶測で更新してしまう | ユーザーから明示されたバージョン以外は書かない。動作確認していない値を書くと wordpress.org 審査・利用者双方に対して不正確な申告になる |
| WC tested up to が readme.txt にしかない | `payjp-for-wc.php` のヘッダーコメントにも同じ値がある。片方だけ直すと不整合になる |
| `languages/payjp-for-wc-ja.po` の `Project-Id-Version` が旧バージョンのまま | `msgmerge` は POT から `Project-Id-Version` を同期しない。手動更新が必要（#35 の教訓） |
| `languages/payjp-for-wc.pot` の `Project-Id-Version` が旧バージョンのまま | 文字列を変えない回は `make-pot` を実行しないので POT が書き換わらない。手動更新が必要（#36 の教訓） |
