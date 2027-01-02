# テスト環境リファレンス

> CLAUDE.md から参照される詳細資料。動作確認・決済テストの際に読むこと。

## PayPay テスト

- **テストアカウント**: 080-1111-5912 〜 080-1111-5921（10 アカウント）、
  パスワードは `Pay2test`、SMS認証コードは `1234` 固定。QRコードが出ても
  実機は不要 ―「QRコードをスキャンできない場合はこちら」リンクからブラウザ内で
  ログイン・決済まで完結できる。
- **テスト上限**: ¥100 / 回（テスト後に全額返金必須）

## カードテスト

- テスト API キー: `pk_test_xxx` / `sk_test_xxx`（v1 と共通）
- テストカード: `4242 4242 4242 4242`（Visa）、`5555 5555 5555 4444`（Mastercard）、
  `3530 1113 3330 0000`（JCB）。エラー用: `4000 0000 0000 0002` → `card_declined`
- 3DS: テストモードでは成否を選択できる専用認証画面が表示される

### キャンセル時の返金を、実際のテストモードで確かめる（#77）

チェックアウトの画面を通さず、保存カードで API から課金し、プラグインのキャンセル処理だけを通す。`wp eval-file` で流す。

1. `Payjp_Settings::get_secret_key()` が `sk_test_` で始まることを確かめ、違えば止める
2. 注文を作り（¥100、`payjp_card`）、`POST /payment_flows` に保存カードの `payment_method_id`、そのユーザーの `customer_id`、
   `confirm: true` を渡して課金する
3. 返ったフロー ID を `_payjp_payment_flow_id` に入れて `payment_complete()` を呼び、`cancelled` にする。`pending` に戻せば、
   2 回目の支払いも同じ注文で試せる
4. 終わったら、作ったフローすべてに `POST /payment_refunds`（`payment_flow_id` だけ。全額）を送る。400 `already_refunded` なら、
   プラグインが全額返金していた。返金が通ったときは、プラグインは返金していなかった（課金はこれで残らない）
5. 注文を消す。途中で止まっても 4 と 5 が走るよう `finally` に書く

PAY.JP は、取り消し済みのフローをもう一度取り消すと 400 `invalid_status` を返す（2026-12-26 確認）。

## Webhook テスト

- PAY.JP ダッシュボード > Webhook > テスト送信
- ローカル環境は外部からの Webhook 着信を受けられないため、非同期完了の検証は
  実際の Payment Flow に対しイベントを REST 経由で手動発火させる。
- 流すイベントは手で組み立てず、`GET /v2/events`（`Payjp_API::get( '/events?limit=60' )`）から実物を取る。公式ガイドの
  イベント名やキーは実物と違うことがある（返金はガイドでは `refund.created`、実物は `payment_refund.created` / `.completed`。#89）。
  一覧に載るまで数秒かかることがあるので、見つかるまで取り直す。手動売上のオーソリも、保存カードと
  `capture_method: manual`・`confirm: true` のフローで再現できる（#99）

## i18n（.pot/.po 再生成）

ローカルに `wp` コマンドが無くても、起動中の wp-env CLI コンテナ経由で `wp i18n` 系コマンドを実行できる。

```bash
# CLI コンテナ名を確認（末尾が -cli-1。-tests-cli-1 ではない方）
docker ps --format '{{.Names}}' | grep -- '-cli-1$' | grep -v tests

# プラグインディレクトリ内で .pot を再生成
docker exec -w /var/www/html/wp-content/plugins/payjp-for-wc <cli-container-name> \
  wp i18n make-pot . languages/payjp-for-wc.pot --domain=payjp-for-wc --exclude=vendor,node_modules,tests,build
```

続けてローカルで `.po` を更新し `.mo` を再コンパイルする（`msgmerge`/`msgfmt` は Homebrew の `gettext` に含まれる）:

```bash
msgmerge --update --backup=none --no-fuzzy-matching languages/payjp-for-wc-ja.po languages/payjp-for-wc.pot
msgfmt -o languages/payjp-for-wc-ja.mo languages/payjp-for-wc-ja.po
```

`msgattrib --untranslated languages/payjp-for-wc-ja.po` で未翻訳エントリを確認できる。

## WooCommerce Subscriptions の更新・リトライを確かめる

wp-env の WooCommerce Subscriptions は `.wp-env.json` に含まれていない。更新の経路はプラグインのメソッドを直接呼ばず、
WCS の入口から `wp eval-file` で動かす（#41・#47）。

- 更新: `do_action( 'woocommerce_scheduled_subscription_payment', $subscription_id )`
- 自動リトライ: `do_action( 'woocommerce_scheduled_subscription_payment_retry', $order_id )`
- 管理者の「Retry Renewal Payment」: `do_action( 'woocommerce_order_action_wcs_retry_renewal_payment', $order )`
- 同じリクエストで `pre_http_request` に api.pay.jp を記録・遮断するフィルターを足すと、課金せずに PAY.JP へ届いたかを確かめられる
- リトライの設定（`woocommerce_subscriptions_enable_retry`）は、確かめるリクエストより前に `wp option update` で変える。
  `WCS_Retry_Manager` は読み込み時にフックを登録するので、リクエストの中で変えても効かない
- 非 JPY の分岐は、既存の定期購入の通貨を一時的に USD にして作る（新規の定期購入はゲートウェイが隠れるので作れない）。
  終わったら通貨・状態・リトライ設定を戻し、残ったリトライの予約を取り消す
- スクリプトはプラグインのディレクトリ（コンテナの `wp-content/plugins/payjp-for-wc/`）に置くと `wp eval-file` から読める。終わったら消す
  - 置かずに `docker exec -i <cli-container-name> wp eval-file - < <スクリプト>` で標準入力から流してもよい（リポジトリに残らない）
  - 一番外側の変数はグローバルにならない。関数の中から使う値は `$GLOBALS['…']` に入れる（#104 の検証で、注文を作った後に止まってデータが残った）
- 確かめた後のデータを `START TRANSACTION` … `ROLLBACK` で戻さない。WCS は更新注文を作るとき（`wcs_create_order_from_subscription()` の
  `WCS_SQL_Transaction`）に自分で `START TRANSACTION` を出し、MySQL はそこで外側のトランザクションをコミットするので、ロールバックが効かない
  （#58 で、ユーザーの `_payjp_customer_id`・定期購入の `_payjp_payment_method_id`・更新注文が残った）。変わる値を先に控えて、終わったら戻す

## ユニットテスト（Brain Monkey）の注意点

- `wp_kses()` をスタブするときは素通しにせず、許可タグだけを残す（`strip_tags( $html, array_keys( $allowed ) )`）。
  素通しだと、許可リストからタグが抜けても出力のテストが落ちない（#43 R1-2）
- `wp_safe_redirect()` の後に `exit` するメソッド（`handle_return()` など）は、`wp_safe_redirect` のスタブで例外を投げて
  `exit` の前で止め、その例外を捕まえて行き先を確かめる（`tests/Unit/GatewayReturnStatusTest.php`。#58）
- `sleep()` は `patchwork.json` で差し替えられるようにしてある。待ちの入る処理は `Functions\when( 'sleep' )` で秒数を記録し、実際には待たせない。
  ほかの PHP の組み込み関数を差し替えるときも、`patchwork.json` に足す（#112）

## wp-env の注意点

- 開発環境は `http://localhost:8892`（テスト環境は `:8893`）。
- 新規インストールは `woocommerce_coming_soon` が `yes` になっており
  フロントエンドがブロックされる。
  `wp option update woocommerce_coming_soon no` で解除する。
- 開発補助プラグインを同梱している（`.wp-env.json` で自動インストール・有効化）:
  Plugin Check / WP Mail Logging / WP Crontrol / Debug Bar / Query Monitor。
  メール送信は WP Mail Logging、cron ジョブは WP Crontrol、
  クエリ・フックのデバッグは Query Monitor で確認できる。
- `tests/e2e/` は `localhost:8888` 前提のままで、`global-setup.js` が `payjp_settings`（Webhook トークン・有効な決済手段・テストモード）を
  書き換える。開発環境（8892）の DB に向けて流さない
- WP-CLI には WooCommerce のセッションがあり、REST API（Store API を除く）と cron には無い。セッションの有無で動きが変わる処理は、
  `wp eval-file` でそのまま流しても再現しない。スクリプトで `WC()->session = null` にするか、実際の HTTP と `DOING_CRON` で流す（#92）
- スクリプトの中で `new WC_Gateway_Payjp_Card()` をしない。コンストラクターが完了・キャンセルのフックを登録するので、売上確定や取り消しが
  2 回走り、2 回目が「失敗」のメモを残す。`WC()->payment_gateways()->payment_gateways()['payjp_card']` を使う（#74）
- 注文の場面を、PAY.JP をスタブにして別の版・HPOS の有効無効で比べるときは、`flow-scenarios` スキルを使う（次の 2 項目を自動で行う）
- 別の版（main と PR など）を比べるときは、作業ツリーを差し替えない。その版の全体をコンテナの `/tmp` に置き、
  `define( 'PAYJP_FOR_WC_DIR', '/tmp/<版>/' );` だけのファイルを `wp --require=<ファイル> eval-file …` で先に読ませると、
  クラスはそこから読み込まれる（メインファイルは作業ツリーのもの）。どちらを読んだかは `ReflectionClass::getFileName()` で確かめる
- HPOS の有効・無効の両方で確かめるときは、保存された設定を書き換えない。
  `WP_CLI::add_wp_hook( 'pre_option_woocommerce_custom_orders_table_enabled', static fn() => 'no' );` だけのファイルを、同じく `--require` で
  先に読ませると、そのプロセスだけ従来の保存方式になる（#110）
- 検証の後にデータが残っていないかは、注文だけでなく、WP Mail Logging の記録（`pre_wp_mail` で止めたメールも残る）と
  Action Scheduler の予約も数える。予約は引数の数字で探して消さない（注文 ID と同じ数字を、別の意味で持つ予約がある。#117）
- 注文の確定に別の処理が重なる場面は、確定する側のプロセスで `save_post` に `sleep()` を掛けて再現する。従来の保存方式では、その間、
  もう片方のプロセスから、状態は新しく取引 ID は空に見える（#94・#110）
  - 2 つのプロセスの順番は、`pre_http_request` のスタブと `save_post` で目印のファイルを作り、もう片方がそれを待つ形でそろえる。
    `sleep()` の長さだけに頼ると、重ならないまま「返金なし」に見える。最後に、どちらも目印まで進んだことをログで確かめる
  - 何通りも並列に流すときは、実行ごとの ID を自分で決めて渡す。サブシェルの `$RANDOM` は同じ値になることがあり、ログが混ざって
    すべての結果が無効になった（#114 の確認）
- 注文画面の操作は、Playwright の単独スクリプトで試す（`tests/e2e/` の設定は使わない）。`localhost` は IPv4 に固定し
  （`--host-resolver-rules=MAP localhost 127.0.0.1`）、一時的な管理者を作って最後に消す。返金は確認のダイアログを承諾しないと
  リクエストが飛ばないので、「返金されなかった」ではなく、エラーのダイアログの文が一致したことを合格の条件にする（#98）

## WC を特定バージョンに固定して確認する

`WC tested up to` を更新する前に使う。`.wp-env.json` の `woocommerce.zip` はベータ版を落とすことがあり、
`wp plugin install --force` はマウント先を壊すおそれがあるので、gitignore 済みの `.wp-env.override.json` で差し替える。

1. `https://downloads.wordpress.org/plugin/woocommerce.X.Y.Z.zip` を、リポジトリの外の残る場所（例: `~/Dev/wc-versions/X.Y.Z/`）に展開する。
   Claude Code の scratchpad はセッションが終わると消え、override がそこを指したままだと wp-env が WC を読み込まなくなる（#57 の作業の冒頭で起きた）
2. `.wp-env.override.json` の `plugins` に `.wp-env.json` の一覧を写し、WC の URL だけを展開先の絶対パスに替える
   （override は一覧を丸ごと置き換える。ディレクトリ名は `woocommerce` のままにする）。override が既にあれば WC の行だけを替える
3. `npm run env:start` のあと、`wp plugin list` で WC のバージョンを確かめる
4. `compat-check` スキル（`.claude/skills/compat-check/`）で確かめる。PAY.JP の API はスキルのスタブ（mu-plugin）が答えるので、
   テストキーはダミーでよい。管理画面、チェックアウトから戻り URL までの注文、出し直し、ショートコード、マイアカウント、
   Webhook の 401、ログを見る。偽の client_secret では、payments.js が「引数が不正です」「Widgets session not loaded」を出す（想定どおり）
5. スキルの `env.sh cleanup` で、スタブ・テスト注文・一時ページ・顧客を消し、商品の販売数と在庫を戻す
6. 確かめた版をそのまま使うか元の固定に戻すかを決め、override の WC の行だけを替えて
   `npm run env:start` する（`.wp-env.json` の URL はベータ版を落とすことがあるので戻さない。override に WC 以外の差し替えがあれば消さない）

- `localhost` が IPv6 で別のプロセスに届く環境では `curl -4` を使う。
- ブロックのチェックアウトを Playwright で押すときは、決済方法を選んだ後に `networkidle` を待ってから Place Order を押す。
  重なると WC の `SessionConcurrencyGuard` が 409（Your cart changed during checkout）を返す（#66 の確認）
- 古い WC へ差し替えても DB は戻らず、`woocommerce_version` は新しい版のまま残る。結果を報告するときに書き添える。
- 影響の見当は、前後の ZIP の `src/StoreApi/` と `includes/class-wc-checkout.php` を `diff` すると付けやすい。

## PAY.JP v2 ドキュメント

| リソース | URL |
|---------|-----|
| ガイド | https://docs.pay.jp/v2/guide |
| API リファレンス | https://docs.pay.jp/v2/api |
| LLM 向け全文 | https://docs.pay.jp/v2/llms-full.txt |

個別ページ MDX: 各ページ URL に `.mdx` を付与（例: `https://docs.pay.jp/v2/guide/payments/checkout.mdx`）
