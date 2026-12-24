---
name: compat-check
description: WordPress / WooCommerce の新しい版で PAY.JP for WooCommerce が動くかを wp-env の開発環境で確かめ、必要なら `Tested up to` / `WC tested up to` を上げる。PAY.JP の API はローカルのスタブ（mu-plugin）が答えるので、本物のキーも課金も要らない。準備（固定の商品・ショートコードのページ・顧客）・ブラウザの確認（管理画面、ブロックとショートコードのチェックアウト、注文の出し直し、マイアカウント）・注文とログの確認・後片付けをスクリプトで行う。「最新の WordPress で動くか確認して」「WC の新しい版で確かめて」「互換性を確認して」「Tested up to を上げて」などと言われたら使う。
---

# 互換性の確認（compat-check）

WordPress 7.2 と WooCommerce 11.4.1 の確認（#66）で手で行った手順を、スクリプトにしたもの。

**このスキルで確かめられること**
- 管理画面に PHP のエラーが出ないこと
- チェックアウトにカードと PayPay が出ること
- 注文 → 注文支払いページ → 戻り URL → 注文完了まで通り、注文が支払い済み（取引 ID あり）になり、カートが空になること
- 注文の出し直し、ショートコードのチェックアウト
- マイアカウントの「決済方法を追加」の REST
- Webhook がトークン無しを 401 で断ること
- `debug.log`（PHP のエラー）と WooCommerce のログに新しいエラーが無いこと

**確かめられないこと**（スタブが答えるため）
- payments.js のカード入力欄の表示と本物の決済。偽の client_secret なので、payments.js がエラーを出す
- PayPay、3D セキュア
- WooCommerce Subscriptions の更新の課金（`docs/testing.md` の「WooCommerce Subscriptions の更新・リトライを確かめる」）
- Webhook の 401 より先の処理

これらまで見るときは、本物のテストキーで確かめる。PAY.JP のテスト環境へリクエストが飛ぶので、先にユーザーに確認する。

## 前提

- 開発環境（`npm run env:start`、`localhost:8892`）だけで使う。テスト環境（8893）と `tests/e2e/` には向けない
- `COMPAT_RUN_DIR` に、リポジトリの外のディレクトリ（セッションの scratchpad など）を絶対パスで指定する。状態・スクリーンショット・顧客のパスワードがそこに入る
  （リポジトリはサイトが配信するプラグインのディレクトリなので、中は断る）
  - Claude Code の Bash は環境変数を次の呼び出しへ引き継がないので、毎回コマンドの前に付ける
- `env.sh` は、このリポジトリを payjp-for-wc としてマウントしている wp-env の CLI コンテナを `docker inspect` で探し、`docker exec` で動かす。ほかのプロジェクトの wp-env が動いていても取り違えない
- 管理者は wp-env の既定（`admin` / `password`）。違うときは `COMPAT_ADMIN_USER` と `COMPAT_ADMIN_PASS` を渡す

```bash
S=.claude/skills/compat-check/scripts
R=<scratchpad>/compat-check          # COMPAT_RUN_DIR
COMPAT_RUN_DIR=$R $S/env.sh preflight
```

## 手順

### 1. 最新版と今の環境を調べる

```bash
curl -s https://api.wordpress.org/core/version-check/1.7/ | python3 -c 'import json,sys; o=json.load(sys.stdin)["offers"][0]; print(o["version"], o["php_version"])'
curl -s https://api.wordpress.org/plugins/info/1.0/woocommerce.json | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["version"], d.get("requires"), d.get("tested"))'
COMPAT_RUN_DIR=$R $S/env.sh preflight
```

`plugins/info/1.2` は JSON 以外を返すことがあるので、1.0 の `.json` を使う。

`preflight` は何も変えずに、次を出す。wp-cli が失敗したときや、出力に要る行が無いときも `BLOCKER:` にする。

- WP・WC（読み込まれている版と DB の版）・PHP の版
- HPOS、チェックアウトがブロックか、テストモード、通貨
- ゲストの購入、Coming soon、各ゲートウェイの状態
- `BLOCKER:`（このままでは確かめられない設定）と `LEFTOVERS:`（前の確認の残り）
  - 目印のスラッグのページ（ゴミ箱も含む）と、目印のログイン名・メールのユーザーは、この確認が作ったもの（目印のメタ `_compat_check_fixture` が付いている）なら `LEFTOVERS:`、
    ストアのもの（メタが無い）なら `BLOCKER:` にする。ストアのものは `cleanup` が消さないので、「先に `cleanup`」では片付かない
  - 請求先メールが目印のメールの注文は、ゲストの注文だけを数える（登録した顧客の注文は、この確認のものではない）。
    ページ・ユーザーと同じく、目印のメタ（スタブが付ける）があれば `LEFTOVERS:`、無ければストアのものとして `BLOCKER:` にする
  - 前の確認の目印のオプション `compatcheck_run_token`（「2. 準備する」の手順 3）が残っていれば `LEFTOVERS:` にする
  - 顧客の集計（`wc_customer_lookup`）に、目印のメールのゲストの行があれば `BLOCKER:` にする。WooCommerce はゲストをメールで探すので、
    この確認のゲスト注文はその行に数えられ、`cleanup` が注文を消すと、注文の無くなったその行を WooCommerce が消す

それぞれ次のように扱う。

- **`BLOCKER:` が出たとき:** 設定を勝手に変えない。何を変えるかをユーザーに確認してから直し、確認の後で戻す。ストアのページ・ユーザー・注文・顧客の集計の行が目印と重なるときも、消したり名前やメールを変えたりする前に確認する。
- **`LEFTOVERS:` が出たとき:** 先に `cleanup` する。
- **WC の版が欲しい版と違うとき（ベータ版を含む）:** `docs/testing.md` の「WC を特定バージョンに固定して確認する」の手順 1〜3 で差し替える。
- **2 つの版を比べるとき:** 古い版で手順 2〜3 を通して基準を取ってから、差し替える。

### 2. 準備する

```bash
COMPAT_RUN_DIR=$R $S/env.sh setup
```

`setup` は次を行う。途中で失敗したら、自分で `cleanup` する。ただし DB の目印が別の `setup` のもの（2 つの `setup` が同時に preflight を通り、相手が先に書いた）なら、相手が使っている最中のものを消さないように何も片付けない。
同じ `$R` の `setup` は `state.new.env` と `wc-logs.before` を共有するので、`setup` は最初に `$R/setup.lock` を取る。取れなければ何も変えずに止まる（強制終了で残ったロックは、ほかの `setup` が動いていないのを確かめてから手で消す）。

1. `preflight` を通す
2. ゲストが買える商品を 1 つ選ぶ。在庫を管理していない商品を優先する
3. ショートコードのチェックアウトのページ（`/compat-check-classic-checkout/`）と、顧客 `compatcheck` を作る
   - どちらも、作るのと同じ呼び出しで目印のメタ `_compat_check_fixture` を付ける。`cleanup` は、このメタの付いたものしか消さない
   - 同じスラッグのページ（ゴミ箱も含む）や、同じログイン名・目印のメールのユーザーがあれば、何かを作る前に止まる。前の確認の残りでも使い回さない
   - 作った後にスラッグとメタを読み直し、違えば作ったものを ID で消して止まる（同じスラッグの添付ファイルがあると、ページは別のスラッグになる）
   - 目印のメールのゲスト注文でメタの無いもの（ストアのもの）、目印のメールのゲストの顧客の集計の行、前の確認のオプション `compatcheck_run_token` があっても、何かを作る前に止まる
   - 乱数の目印（`env.sh` が作って渡す）を、オプション `compatcheck_run_token` と `state.env` の `RUN_TOKEN` の両方に書く。`cleanup` は何かを変える前にこの 2 つを比べる。
     オプションは `add_option()`（上書きする）ではなく、ふつうの INSERT で書き、DB から読み直す。2 つの `setup` が同時に書いても、書けるのは 1 つだけで、もう 1 つは止まる
     （wp-env を `clean` したり作り直したりすると、コンテナの名前は同じまま DB だけが変わり、`state.env` の ID が別の商品や注文を指す）
4. 次を基準として `$R/state.env`（と `$R/wc-logs.before`）に控える。書いた内容を読み直して確かめてから `state.env` にする
   - `debug.log` の行数
   - WooCommerce のログのサイズ（何かを変える前に取る）
   - 商品の販売数と在庫
   - admin の確認で開く注文（直近の、支払い済みで返金の残っているカードの注文）の `_edit_lock`
   - WooCommerce のセッション・WP Mail Logging のメールの記録・顧客の lookup の各表の、いちばん大きい ID（ページや顧客を作る前に取る）
5. スタブを `wp-content/mu-plugins/zz-compat-check-payjp-stub.php` に置く。スタブは、置いてある間に作られたゲストの注文に、最初の保存の前に目印のメタ `_compat_check_fixture` を付ける。
   後の保存では付けないので、ストアの既存の注文を保存し直しても付かない。確認の途中で注文を読むとき（`order`）、メタが無ければ NG にする（`cleanup` が残してしまうため）
6. **HTTP で、URL がこのサイトかを確かめる。** CLI コンテナから一時データ `compatcheck_site_probe` に乱数のトークンを 60 秒だけ書き、
   IPv4 でトップページを開いて、スタブがヘッダー `X-Compat-Check-Probe` で返したトークンと比べる。
   同じ URL で別のサイトが応えていると（`localhost` が別のプロセスに届くなど）、トークンが返らずに止まる。`preflight` のサイト名の照合だけでは、同じ名前の別のサイトを見分けられない

スタブは置いてから 3 時間たつと、PAY.JP へのリクエストをすべて失敗させる（後片付けを忘れても、サイトが決済を装い続けず、保存済みのキーで本物の PAY.JP へも行かないように）。
`check` は、置いてから 150 分を過ぎたスタブでは始めない。そのときや、WC を差し替えた後に `check` が「the stub is not installed」と言うときは、`env.sh stub` で置き直す。

### 3. 確かめる

```bash
COMPAT_RUN_DIR=$R $S/env.sh check all        # または admin order resubmit shortcode customer
COMPAT_RUN_DIR=$R $S/env.sh orders
COMPAT_RUN_DIR=$R $S/env.sh webhook
COMPAT_RUN_DIR=$R $S/env.sh log
```

`check` と `webhook` は、始める前に次の 2 つを確かめる。どちらかが合わなければ、ブラウザーや curl を走らせずに止まる。

- DB の目印: `state.env` の `RUN_TOKEN` と、サイトのオプション `compatcheck_run_token` が同じか（「2. 準備する」の手順 3）。
  `setup` の後に wp-env を `clean` したり作り直したりすると、スタブのファイルは残るのでサイトの照合は通るが、`state.env` の ID が別の商品や注文を指す。
  止まったときは、`state.env` を `$R` の外へ移して `cleanup`（目印だけで片付ける）し、`setup` からやり直す。
  サイトが別の目印を持っていれば、別の確認が動いているかもしれないので `cleanup` も止まる（「4. 後片付けする」の手順 1）
- サイトの照合: `setup` の手順 6 と同じ

**`check` が確かめること（セクションごと）**
- **admin:** ダッシュボード、プラグイン一覧、PAY.JP のタブ、カードと PayPay の設定、決済方法の一覧（ゲートウェイの行 `#payjp_card`・`#payjp_paypay`）、
  HPOS の注文一覧、直近のカードの注文の編集画面（ゲートウェイの返金ボタン `button.do-api-refund`）
- **order:** ブロックのチェックアウトにカードと PayPay が出ること。カードで注文 → 注文支払いページ（受付フォームと payments.js）→ 戻り URL → 注文完了、カートが 0 件。
  さらに注文そのものを読み、`processing`（または `completed`）・支払い済み・取引 ID がスタブのフローであること（`paymentRecorded`）
  - 注文完了ページとカードの空は、決済が記録されなくても来る（処理中のフローや WC 自身のカートの消去）ので、それだけでは見ない
- **resubmit:** カードで出す → 戻ってカードでもう一度 → 代引きに切り替える。同じ注文が使い回されること、代引きの確定後にカートが 0 件になること、
  代引きの注文から取引 ID と `_payjp_payment_flow_id` が消えていること（`flowCleared`）
- **shortcode:** ショートコードのチェックアウトで、order と同じ流れ
- **customer:** 顧客でログインし、「決済方法を追加」で `payjp/v2/setup-flow` が 200 を返し、プラグインのカード入力欄の置き場所 `#payjp-setup-form` が出ること

**`check` の出力**
- 各ステップが `[ok]` か `[NG]` で出る。NG になるのは、期待が外れた・ステップが止まった・ページに PHP のエラー・
  payjp-for-wc のスクリプトが例外か `console.error` を出した・payjp-for-wc の REST が 5xx を返した、のどれか
- 最後に、確認の間に `debug.log` に出た PHP のエラー（スタブの行を除く）を出す。あれば NG。`.wp-env.json` は `WP_DEBUG_DISPLAY: false` なので、ページには出ない
- `!!` 付きのイベントは、payjp-for-wc のファイルから出たもの。警告でも必ず中身を見る
- 下の「既知のイベント」は種類ごとに数だけ出る
- スクリーンショットとレポートは `$R/out/` に入る

**`orders`・`webhook`・`log` で見ること**
- **orders:** 作った注文の状態・決済方法・取引 ID・`_payjp_*` メタ・注文メモ
  - order と shortcode の注文は `processing` で、取引 ID が入っている
  - 代引きに切り替えた注文は、`_payjp_*` と取引 ID が消えている
- **webhook:** トークン無しと違うトークンが、どちらも 401 になる
- **log:** 基準からの `debug.log`（スタブの行は除く）、スタブが受けた呼び出しの数、増えた WooCommerce のログのエラー・警告

影響の見当を付けるには、前後の WC の ZIP の `src/StoreApi/`、`includes/class-wc-checkout.php`、`includes/wc-cart-functions.php`、`includes/shortcodes/` を `diff` する。

### 4. 後片付けする（途中で失敗しても必ず）

```bash
COMPAT_RUN_DIR=$R $S/env.sh cleanup
# 読める state.env が無く、サイトが目印を持っていて止まったとき。別の確認が動いていないと分かっているときだけ
COMPAT_RUN_DIR=$R $S/env.sh cleanup --markers-only
```

`cleanup` は次の順で行う。

1. **`state.env` がこのサイトのものかを確かめる。** 次のどちらかなら、何も変えずに止まる。
   - `state.env` が記録した CLI コンテナが今のコンテナと違う（別の wp-env の `state.env`）
   - `state.env` の `RUN_TOKEN` が、サイトのオプション `compatcheck_run_token` と違うか、オプションが無い（`setup` の後に wp-env を `clean` したり作り直したりして、DB が変わった）

   このサイトのものだと分かっているときは、`state.env` を `$R` の外へ移してから `cleanup` すると、目印だけで片付ける。
   コンテナは同じで、ほかの理由で読めない `state.env` は目印だけで片付け、商品の数と `_edit_lock` は戻さない（途中の行で断ったファイルからは、どの値も使わない）

   目印だけで片付けるとき（`state.env` が無い・読めない・外へ移した）は、サイトがオプション `compatcheck_run_token` を持っていれば止まる。
   目印はどの確認でも同じなので、動いている別の確認のスタブ・作ったもの・目印まで消してしまうため。`setup` の失敗の後始末では、目印がその `setup` のものなら進む。
   `state.env` の `RUN_TOKEN` がサイトの目印と合い、ほかの行が読めないだけのときも進む。
   wp-env を `clean` したり作り直したりした後は、DB に目印が無いので進む。別の確認が動いていない（その `state.env` を失くした）と分かっているときだけ、`--markers-only` を付けて進める。
   `$R` で `setup` が動いている間（`$R/setup.lock` がある間）も止まる
2. **スタブを消す。** 消えたことも確かめる
3. **作ったものを消す。** 対象は次のとおり。どれも目印で選び、ID の範囲では選ばない
   - 請求先メールが `compat-check@example.invalid` のゲストの注文と、そのポーリングの予約
   - ページ、顧客
   - 注文・ページ・顧客は、どれも目印のメタが付いたものだけ。ストアのものは残して警告を出す
   - オプション `compatcheck_run_token`
   - `compatcheck_` の一時データ
   - 顧客の lookup の行、WooCommerce のセッション（カートと顧客の情報に目印のメールが入る）
   - WP Mail Logging のメールの記録（目印のメールあての注文のメール）
   - この 3 つは、`setup` が控えた ID より新しい行だけ。確認の前から目印のメールを含んでいた行は、中身では確認のものと見分けられないので残す。
     目印だけで片付けるとき（`state.env` が無いか読めない）は、どれも消さずに警告を出す
   - admin の確認で開いた注文の `_edit_lock`（基準の値に戻す。無かったなら消す）

   目印のメールを、この確認が作っていないユーザーかゲスト注文が持っていれば、そのメールで選ぶもの（セッション・メールの記録・lookup の行）は残して警告を出す。
4. **商品の販売数と在庫を、基準の値に戻す**
5. **ログを片付ける:**
   - `debug.log` から、スタブの行を消す
   - この確認の後に増えた `place-order-debug-*` のログを消す。ほかのログは残す
   - 基準（`wc-logs.before`）は `wc-logs.cleaned` に移す。同じ `COMPAT_RUN_DIR` の次の確認が、古い基準でログを消さないように

残るもの: WP の自動更新の cron が `debug.log` に書いた行、その日の `wc_logger-*`・`wc-analytics-order-import-*` のログ（確認の外でも書かれるもので、消さない）。
6. **残りを確かめる:** `after cleanup: nothing left` が出ること。残りがあれば `after cleanup: LEFT …` を出して終了コード 1

WC を差し替えた場合は、その版のまま使うか元の固定に戻すかをユーザーと決める。古い WC へ戻しても、DB の版（`woocommerce_db_version`）は戻らない。

### 5. 報告する

報告には、次を書く。

- **確かめた組み合わせ:** WP / WC / WC Subscriptions / PHP の版。新しく入れた環境か、動いていた環境のままか
- **確かめたこと:** セクションごとの結果
- **確かめていないこと:** 冒頭の「確かめられないこと」から当てはまるもの。スタブで答えたことも書く
- **メモ:** 既知のイベントで新しいもの、`debug.log`、DB の版、後片付けの結果

### 6. Tested up to を上げる（ユーザーが頼んだとき）

- `readme.txt`
  - `Tested up to:` には WP の版を、`7.2` のようにメジャー.マイナーで書く
  - `WC tested up to:` には WC の版を、`11.4.1` のように書く
- `payjp-for-wc.php` のヘッダー: `WC tested up to:` だけ。WordPress の `Tested up to` はヘッダーに無い
- `python3 .claude/skills/update-i18n/scripts/check-readme-po.py readme.txt docs/wporg/payjp-for-wc-stable-readme-ja.po` で、readme と PO の突き合わせが崩れていないこと
- PHP のファイルを変えるので、CLAUDE.md の必須チェック（PHPCS・PHPStan・PHPUnit）を通す
- ブランチを切って PR にする。WP.org に出るのは次のリリースのとき（WP.org は Stable tag の readme を読む）

## 既知のイベント

`summarize.py` が数だけ出すもの。payjp-for-wc から出るものではない。payjp-for-wc のファイルから出たイベントは、どれにも当てはめず必ず一覧に出す。

- **payments.js の「引数が不正です」「Widgets session not loaded」:** スタブの偽の client_secret のため
- **`privateApis.Menu`:** WC の管理画面のスクリプトが使っている。WP 7.2 で非推奨、7.3 で削除
- **`useSelect` の警告:** 警告がキーに `getValidationError`・`alerts`・`previewSiteBtnTrackData`（WC のセレクター）を挙げるものだけ。
  プラグインのブロック（`src/blocks/checkout/payment-method-card.js`）も `useSelect` を使うので、ほかのキーの警告は一覧に出る
- **`wc.wcBlocksData` の依存の警告:** WC Subscriptions のビルドから出る
- **WC の placeholder 画像の 404**
- **WC の管理画面の `List with items prop is deprecated`**
- **jQuery Migrate の `jQuery.fn.sort()`:** ショートコードのチェックアウトで出る。payjp-for-wc のスクリプトは `.sort()` を使わない

数が版の前後で大きく変わったときは、スクリーンショットと `$R/out/report-*.json` で中身を確かめる。

注文メモの「メールの送信に失敗」と、`log` に出る `transactional-emails` の WARNING は、wp-env にメールサーバーが無いため。`_payjp_flow_livemode` が代引きに切り替えた注文に残るのは、v1.0.3 時点の既知の動きで、実害は無い（読むのは処理中フローのポーリングだけ）。

## スクリプトの中身

`scripts/` の各ファイルの役割。

- **`env.sh`:** 入口。`preflight` / `setup` / `stub` / `check` / `orders` / `webhook` / `log` / `cleanup`
  - `state.env` はシェルとして読み込まず、決まったキーだけをデータとして読む（値はサイトから来るので、`$(…)` を含む値が手元で動かないように）。
    キーごとに値の形を確かめ、重複したキー・目印の不一致・別の CLI コンテナを断る。すべての行を確かめてから値を入れるので、断ったファイルの値はどれも使わない
  - `setup` は書いた内容を読み直してから `state.env` にする。`cleanup` は、記録した CLI コンテナか DB の目印（`RUN_TOKEN`）が違えば何かを変える前に止まり、ほかの理由で読めなければ目印だけで片付ける。
    目印だけで片付けるのは、サイトに目印が無いか、目印が失敗した `setup` のものか `state.env` の `RUN_TOKEN` と合うか、`--markers-only` を付けたときだけ
  - `setup` は `$R/setup.lock`（`mkdir`）を取ってから始める。同じ `$R` の `setup` は 1 つずつ
  - PHP から取ったログの場所と、コンテナのファイル一覧のパス・数は、形を確かめてからシェルのコマンド（`sh -c`・`$(( ))`）に入れる
  - `setup`・`check`・`webhook` は、HTTP で URL がこのサイトかを確かめる（スタブが返すトークン。「2. 準備する」の手順 6）
  - `check`・`webhook`・`cleanup` は、`state.env` の `RUN_TOKEN` をサイトのオプション `compatcheck_run_token` と比べ、違えば何も走らせない・変えない
  - `setup` が失敗したときの後始末は、DB の目印がその `setup` のものか、まだ無いときだけ走らせる（同時に走った別の `setup` のものを消さない）
- **`wp-tasks.php`:** `wp eval-file` で動く準備・一覧・後片付け
- **`payjp-api-stub.php`:** `pre_http_request` で `PAYJP_API_BASE` 宛てに答える mu-plugin
  - Payment Flow の作成・取得（最初の取得で `succeeded`）・キャンセル、返金
  - 顧客と Setup Flow の作成
  - それ以外は 404 にし、`debug.log` に `[compat-check-stub]` を残す
  - 一時データ `compatcheck_site_probe` があれば、フロントのページのヘッダー `X-Compat-Check-Probe` でそのトークンを返す（サイトの照合）
  - 置いてある間に作られたゲストの注文に、最初の保存の前に目印のメタ `_compat_check_fixture` を付ける
- **`check.js`:** Playwright で確かめる。入力欄はラベルでなく ID で探す（サイトの言語が日本語でも動くように）
  - 決済方法を選んだ後は、`networkidle` を待ってから注文する。重なると、WC の `SessionConcurrencyGuard` が 409 を返す
- **`summarize.py`:** `check.js` の出力をまとめる。NG があれば終了コード 1

目印（後片付けはこれで選ぶ）は `env.sh` の冒頭、`wp-tasks.php` の冒頭、`payjp-api-stub.php` の DocBlock にある。

- **注文の請求先メール:** `compat-check@example.invalid`（ゲストの注文だけ）
- **顧客:** `compatcheck`（`compat-check-user@example.invalid`）
- **ページのスラッグ:** `compat-check-classic-checkout`
- **作ったページ・顧客・ゲスト注文のメタ:** `_compat_check_fixture`（`1`）。これが無いものは、目印と重なってもストアのもの
- **DB の目印:** オプション `compatcheck_run_token`（`state.env` の `RUN_TOKEN` と同じ値）
- **スタブ:**
  - ID の接頭辞: `pfw_compatcheck_` など
  - 一時データ: `compatcheck_`（サイトの照合の `compatcheck_site_probe` も）
  - ログの印: `[compat-check-stub]`

片方を変えたら、もう片方も揃える。揃っていないと、`cleanup` は何も消さずに終わる。
