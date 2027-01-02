# アーキテクチャリファレンス

> CLAUDE.md から参照される詳細資料。アーキテクチャに関わる変更・調査の際に読むこと。

## ファイル構成

```
payjp-for-wc.php                     ← ブートストラップ・定数定義
uninstall.php                        ← プラグイン削除時のデータ削除
includes/
  class-payjp-loader.php             ← クラスロード・フック登録・支払い方法ガード
  admin/
    class-payjp-admin-settings-page.php ← 統合設定画面
  gateways/payjp/
    class-payjp-settings.php         ← 共有設定マネージャー（API キー等）
    class-payjp-api.php              ← PAY.JP API ラッパー（wp_remote_* 使用）
    class-wc-gateway-payjp.php       ← 抽象基底クラス（handle_return / do_refund / cancel_payment_flow 等の共通処理）
    class-wc-gateway-payjp-card.php  ← カード決済ゲートウェイ
    class-wc-gateway-payjp-paypay.php← PayPay 決済ゲートウェイ
    class-payjp-webhook-handler.php  ← Webhook 受信・検証・ルーティング
    class-payjp-pending-payment-monitor.php ← 処理中フローの自動キャンセル保留 + ポーリングフォールバック
    class-payjp-admin-notifier.php   ← 管理者向け異常通知メール送信
    class-payjp-replaced-flow.php    ← 作り直しで使わなくなったフローの記録・取り消し・返金（#78）
    class-payjp-flow-amount.php      ← フローの金額・通貨と注文の照合、金額が変わったときの取り消し、保留（#74）
    class-payjp-blocks-integration.php        ← Block Checkout 統合の抽象基底
    class-payjp-blocks-integration-card.php   ← Block Checkout 統合（カード）
    class-payjp-blocks-integration-paypay.php ← Block Checkout 統合（PayPay）
    class-payjp-token-manager.php    ← WC Token API + Setup Flow 管理
    class-payjp-subscriptions.php    ← WooCommerce Subscriptions 対応
  jp4wc-framework/
    class-jp4wc-logger.php           ← JP4WC 共通ロガー
src/
  blocks/checkout/
    index.js                         ← registerPaymentMethod（カード・PayPay）
    payment-method-card.js           ← カード決済 React コンポーネント
    payment-method-paypay.js         ← PayPay 決済 React コンポーネント
  frontend/
    checkout-card.js                 ← クラシックチェックアウト（カード）
    checkout-paypay.js               ← クラシックチェックアウト（PayPay）
    setup-card.js                    ← マイアカウントのカード登録（Setup Flow）
  admin/settings/index.js            ← 管理画面 JS
build/                               ← コンパイル済み（git 管理外）
tests/
  Unit/                              ← PHPUnit + Brain\Monkey ユニットテスト
  stubs/                             ← WC_Order 等の最小スタブ
```

## 定数（`payjp-for-wc.php` で定義）

```php
defined( 'PAYJP_FOR_WC_VERSION' ) || define( 'PAYJP_FOR_WC_VERSION', '1.0.0' );
defined( 'PAYJP_FOR_WC_FILE' )    || define( 'PAYJP_FOR_WC_FILE',    __FILE__ );
defined( 'PAYJP_FOR_WC_DIR' )     || define( 'PAYJP_FOR_WC_DIR',     plugin_dir_path( __FILE__ ) );
defined( 'PAYJP_FOR_WC_URL' )     || define( 'PAYJP_FOR_WC_URL',     plugin_dir_url( __FILE__ ) );
defined( 'PAYJP_API_BASE' )       || define( 'PAYJP_API_BASE',       'https://api.pay.jp/v2' );
```

`defined() || define()` パターンは Japanized for WooCommerce への同梱時の二重読み込み防止のため必須。

## オーダーメタキー

| キー | 型 | 説明 |
|------|-----|------|
| `_payjp_payment_flow_id` | string | Payment Flow ID (`pfw_xxx`) |
| `_payjp_payment_method` | string | `card` または `paypay` |
| `_payjp_capture_method` | string | `automatic` または `manual` |
| `_payjp_refund_processed_{id}` | string `'1'` | 処理済み返金 ID ごとに 1 エントリ（複数部分返金対応）|
| `_payjp_cancel_refund_processed_{flow_id}` | `'1'` | 注文キャンセル時にこのフローを自動返金した（二重返金防止。#77）。1.0.3 までは注文に 1 つの `_payjp_cancel_refund_processed` で、どのフローかは分からない（読むだけで、もう書かない） |
| `_payjp_flow_refund_{flow_id}_{refund_id}` | string（円） | このフローの返金 1 件の金額（#89）。全額返金済みかの判定に使う |
| `_payjp_refunded_flow_noted_{flow_id}` | `'1'` | 全額返金済みのこのフローで注文を確定しなかった、という注文メモを残した（#89） |
| `_payjp_replaced_flow_id` | string | 支払いのやり直しや決済方法の切り替えで、注文が使わなくなったフローの ID（#78）。**フローごとに 1 行**（同じキーで複数行）。WCS のコピーには乗せない |
| `_payjp_replaced_flow_reported_{flow_id}` | `'1'` | そのフローの返金（失敗を含む）を、メモとメールで知らせた（#78） |
| `_payjp_replaced_flow_alerted_{flow_id}` | `'1'` | そのフローをダッシュボードで操作するよう知らせた（取り消せなかったオーソリ、注文から操作できなくなった決済。#78）。上の目印と分けるのは、知らせたオーソリが後で売上確定されたら返金するため |
| `_payjp_replaced_flow_voided_{flow_id}` | `'1'` | 注文を進めた直後にオーソリが取り消されたことを、メモとメールで知らせた（#114）。上の目印と分けるのは、先に「ダッシュボードで操作を」と知らせていても「発送しないで」を出すため |
| `_payjp_amount_mismatch_{flow_id}` | `'1'` | このフローの金額・通貨が注文と違ったので、注文を保留にして店に知らせた（#74）。取引 ID と合わせて「金額違いで保留中」の判定にも使う。WCS のコピーには乗せない |
| `_payjp_customer_id` | string | PAY.JP Customer ID（トークン保存・Subscriptions 用）|
| `_payjp_save_card` | string `'1'` | 決済の確定後にカードを保存するフラグ。チェックボックス、または定期購入の注文で強制（#42）。保存に成功すると削除 |
| `_payjp_payment_method_id` | string | 定期購入の更新に使うカードの PaymentMethod ID。WCS が付け替えることもある（#76）。更新注文にも写るが、そちらは読まない |
| `_payjp_alerted_late_succeeded_{flow_id}` | `'1'` | 確定済み注文への、このフローの遅延 `payment_flow.succeeded` webhook を通知した（メール二重送信防止。#77）。1.0.3 までの `_payjp_alerted_late_succeeded` は読まない |
| `_payjp_alerted_late_capturable_{flow_id}` | `'1'` | 同上（`payment_flow.amount_capturable_updated` イベント用。自動 void も止める）|
| `_payjp_awaiting_webhook` | string | Webhook 確定待ちフラグ（`handle_return()` の in-flight 分岐で設置する Unix タイムスタンプ）。保留ウィンドウ内は未払い自動キャンセルを抑止 |
| `_payjp_flow_poll_attempts` | string | ポーリング試行回数（int を文字列保存、最大 3）|
| `_payjp_flow_livemode` | string `'0'`/`'1'` | Payment Flow 作成時のモード（`'1'` = live）。ポーラーと、使わなくなったフローの取り消しの API キー選択に使用 |
| `_payjp_renewal_attempt` | string（int） | 更新注文の課金が終わった回数（PAY.JP が答えなかった課金も数える。無ければ 0）。更新の課金の Idempotency-Key に入る（#57）|

**HPOS 必須**: オーダーメタは `$order->get_meta()` / `$order->update_meta_data()` + `$order->save()` を使う。`get_post_meta()` / `update_post_meta()` は禁止。

## 重要な決定事項（詳細）

### 共有設定 (`class-payjp-settings.php`)

API キー・テストモード・Webhook トークン（PAY.JP の「発信元トークン」。保存キーは `webhook_secret`）・異常通知メールアドレス（`alert_email`）は
**全決済手段で共有**。`Payjp_Settings::OPTION_KEY = 'payjp_settings'` に一元管理。
個別ゲートウェイの設定画面はタイトル・説明文などの表示設定のみ。

### payments.js の CDN 読み込み

`https://js.pay.jp/payments.js` を CDN から読み込む。
PCI 準拠が目的であり、wordpress.org 審査で認められているパターン（Stripe の `js.stripe.com` と同様）。
`readme.txt` の `== External Services ==` セクションへの開示が必須。

### `is_available()` の連動

`Payjp_Settings::is_method_enabled( 'card' )` が `false` を返した場合、
`WC_Gateway_Payjp_Card::is_available()` も `false` を返し、チェックアウトから非表示になる。
通貨が JPY でない場合も同様（次節）。

### 通貨は JPY のみ（#38）

注文合計は変換せずそのまま PAY.JP に送るので、USD 100.00 の注文は ¥100 として課金されてしまう。
API に届く前の入口 3 箇所で止める。判定は `Payjp_Settings::is_supported_currency()` に集約している。

| 入口 | 見る通貨 | 非対応のとき |
|---|---|---|
| `is_available()` | `order-pay` のクエリ変数があれば注文の通貨、それ以外は `get_woocommerce_currency()` | ゲートウェイを隠す。Block Checkout も `is_active()` 経由で追従する |
| `process_payment()`（card / PayPay） | `$order->get_currency()` | 通知を出して `failure`。Store API の既存注文の支払い（`CheckoutOrder`）には `order-pay` のクエリ変数が無く、`is_available()` はストア通貨で判定する。`?order-pay=` を付けた新規チェックアウトでは URL の注文の通貨で判定する。どちらも実際に支払う注文の通貨とは限らないので、ここでも止める |
| `Payjp_Subscriptions::handle_scheduled_payment()` | `$renewal_order->get_currency()` | 注文を `failed` にしてメモを残す。$0 の更新は API を呼ばないので対象外 |

- 多通貨プラグインは `woocommerce_currency` をフィルタするので、`get_option( 'woocommerce_currency' )` は
  使わない。注文があるときは注文の通貨を見る
- 通貨で隠れたゲートウェイは理由が見えないので、PAY.JP 設定ページに通知を出す（`output_currency_notice()`）
- `receipt_page()` も非対応通貨の注文にはウィジェットを出さない。`payment_scripts()` が早期 return するので、
  出すと押しても動かないボタンになる
- 公式ドキュメントに対応通貨の一覧は無い。根拠は `/v2/guide/developers/error-response` のバリデーション
  エラー例（`currency`: `Input should be 'jpy'`）と、コード例がすべて `jpy` であること

決済確定時（Webhook / `handle_return()` / ポーラー）にフローの金額・通貨を注文と照合することはしていない。
入口を閉じたので JPY 以外のフローは新規に作られず、残るのは「すでに課金された後に不一致が見つかった」ときの
扱いで、これは #22 / #23 / #25 のガードと合わせて設計する別の問題になる（`docs/review-backlog.md`）。

### 支払い方法変更の正当性判定（`class-payjp-loader.php`）

PAY.JP の Payment Flow は非同期に確定するため、注文の `payment_method` を
横取りする複数のガード（Hydration バグ対策・Blocks cart-sync 対策）が
`class-payjp-loader.php` に存在する。これらのガードが「WooCommerce 内部の
勝手な上書き」と「顧客による正当なゲートウェイ切り替え」を区別する基準は、
WooCommerce がチェックアウト処理時にセッションへ書き込む
`chosen_payment_method`。これと一致する変更は正当な切り替えとして許可し、
そうでなければ `_payjp_payment_method` メタを根拠に巻き戻す。

例外は、支払い済みの注文（`Payjp_Settings::is_already_paid()`）でのカードと PayPay の間の切り替え。セッションと
一致しても巻き戻す（#79。次の節）。

セッションが無いとき（REST API と cron。Store API は除く）は、顧客の操作ではなく外部システムやプラグインが意図して
変えたものなので、管理画面と同じく何もせずに通す（#92）。例外は WC の PayPal ボタン（`wc/v3/paypal-buttons/create-order`）で、
顧客の操作だがセッションが無い。これも通すが、メタは消えない。

`_payjp_*` メタと `transaction_id` は消さない。PAY.JP で受け取った支払いの唯一の記録で、放置したフローが後から成功したときに
Webhook が注文を見つけるのにも使う。ただし WC の返金・キャンセル時の自動返金・売上確定は、今の支払い方法のゲートウェイが
行うので、他社の決済に変えた注文では動かない（PAY.JP に戻せば動く）。放置したフローの失敗の通知も注文に届く。
支払い済みにした注文で放置したフローが成功したら、注文メモと管理者メールで店に知らせる（#94。「遅延 Webhook はステータスを変えず通知する」の節）。
WP-CLI にはセッションがあるので、WP-CLI からの変更は今も巻き戻る（ほかの残りは `docs/review-backlog.md`）。

確定の後に支払い方法を直す `fix_payment_method_after_complete()` は、取引 ID が注文の `_payjp_payment_flow_id` と一致するとき
（PAY.JP のフローで確定した注文はこうなる）だけ PAY.JP に戻す（#92）。メタが残っているだけで戻すと、REST の `set_paid` のように
外部が確定した注文の支払い方法まで PAY.JP になる。PAY.JP のフローで確定する経路は、フロー ID を `payment_complete()` に渡すこと
（フローの無い ¥0 の注文と更新は除く。支払い方法は呼ぶ前に決まっている）。

手動売上のオーソリは `payment_complete()` を呼ばないので、上のフックは動かない。店が支払い方法を変えた後にお客様が元のフローを
承認すると、売上確定も取り消しもされない注文ができていた（#95）。オーソリで注文を進める経路（Webhook・ポーリング・戻り URL）は、
`set_transaction_id()` と同じ保存で、状態を変える前に `Payjp_Loader::restore_payment_method()` を呼んで PAY.JP に戻す。
先に戻すのは、処理中メールに変えた先の決済の案内が載らないようにするためと、`after_card_payment()` が支払い方法を見るため。
店が支払い方法を変えた時点では、フローを取り消さない（2027-01-02 のユーザーの決定）。

オーソリの後に店が支払い方法を変えた注文と、1.0.5 までに上の形になった注文は、注文の記録からは見分けられない。どちらも次のように扱う
（2027-01-02 のユーザーの決定。`get_left_over_authorization()`）。
- 完了: 売上確定しない（別の方法で受け取っていると二重の請求になる）。オーソリが残っていれば、注文メモと管理者メールで知らせる
- キャンセル: 残っているオーソリだけを取り消す。売上確定済みの支払いは返金しない
- 対象は、支払い方法が PAY.JP 以外で、`_payjp_capture_method` が `manual`、取引 ID が注文のフロー ID と一致するか空の注文だけ。
  別の決済が取引 ID を書いた注文では、PAY.JP に何も送らない。空も含めるのは、注文の編集画面が開いたときの値を書き戻すため:
  承認の前に開いた画面から保存すると、取引 ID が消え、支払い方法も変えた先に戻る
- オーソリの Webhook が遅れて（または再配信で）届いても、取引 ID がすでにそのフローで、支払い方法が PAY.JP 以外なら、注文を進めず、戻さない
  （ポーリング・戻り URL も同じ。`Payjp_Settings::is_changed_after_authorization()`）。
  承認の後に店が変えたものなので、戻すと別の方法で受け取った注文まで売上確定される

正当な切り替えを許可する際は、`_payjp_*` メタだけでなく **`transaction_id`
（注文の独立したフィールド）も必ずクリアする**こと。
`Payjp_Webhook_Handler::find_order_by_flow_id()` はメタへのフォールバック
より先に `transaction_id` を検索するため、片方だけ消すと放置された
Payment Flow が後から非同期に完了した際に誤って別ゲートウェイの注文に
マッチしてしまう。

### `payment_complete()` を呼ぶ全経路に必要なステータス許可リストガード

WooCommerce コアの `payment_complete()` はデフォルトで `cancelled` も
「支払い完了に遷移してよい」許可リストに含めている。そのため
`$order->is_paid()`（`cancelled` では `false`）だけをガードにすると、
注文キャンセル後に `payment_complete()` へ到達する経路（`handle_return()`
の return URL 再訪問、遅延・再送された `payment_flow.succeeded` Webhook）で
キャンセル済み注文が `processing` に復活してしまう。`do_refund()` /
`cancel_payment_flow()` による自動返金後も PAY.JP の Payment Flow
ステータス自体は `succeeded` のまま変わらないため、この穴は悪用可能
（#22）。`payment_complete()` を呼ぶ前は必ず
`Payjp_Settings::is_payable_status( $order )` の許可リストで守ること。
許可リストは `Payjp_Settings::get_payable_statuses()` が次の 3 つの規則で作る（#58）。

1. `pending`・`failed`・`on-hold` は常に含める。フィルターが外しても今の動きを狭めない
   （`failed` は「失敗のあと再試行で成功」の Webhook に要る。#30）
2. ストアが独自に足した状態は、WooCommerce の 2 つのフィルターの両方に入っているときだけ足す。
   `WC_Order::needs_payment()` が読む `woocommerce_valid_order_statuses_for_payment` と、
   `WC_Order::payment_complete()` が読む `woocommerce_valid_order_statuses_for_payment_complete` で、
   どちらにも WC と同じ既定値と注文を渡す。見積もり系のプラグインなどが独自の支払い待ちの状態を
   足すストアでも、その注文の支払いを確定できる。片方にしか無い状態は #58 の前と同じく拒否する。
   `payment_complete()` は後者に無い状態の注文を何も変えないので、受け付けると課金済みの注文が
   未払いのまま残り、遅延 Webhook の通知（#23）も出なくなる（wp-env で確認）。配列でない値と、
   文字列でない要素は捨てる
3. `cancelled`・`refunded`・`processing`・`completed`・`checkout-draft`・`trash` は、フィルターが
   何を返しても除く。`checkout-draft` は WooCommerce Blocks の `DraftOrders` が両方のフィルターに
   優先度 999 で必ず足すので、除かないと独自の状態が無いストアでも下書き注文が許可に入る

このヘルパーを使うのは `handle_return()`・`payment_flow.succeeded` Webhook・
`handle_scheduled_payment()` の 3 経路と、PAY.JP へのリクエストの後に注文を読み直す判定（#56。下の節。
保存カードの課金とポーリングもここで使う）。`payment_flow.amount_capturable_updated` Webhook と
`Payjp_Pending_Payment_Monitor::poll_flow()` の確定の条件は `pending`・`on-hold` の固定値のままにしている
（`failed` を含まない別の規則。#23 の自動 void、#25 のポーリング）。独自の状態の注文では、
オーソリの Webhook が戻りより先に届くと誤った通知が出る、PayPay の Webhook が届かないと
ポーリングで救済されない、という食い違いが残る（`docs/review-backlog.md`）。

規則 2 で受け付けた状態には、`payment_complete()` が移す先の状態（`woocommerce_payment_complete_order_status`
でストアが変えたもの）もなりうる。その状態は `wc_get_is_paid_statuses()` に無ければ `is_paid()` が数えないので、
同じフローのもう 1 つの経路（戻りと `payment_flow.succeeded` Webhook）が `payment_complete()` をもう一度呼び、
支払い後の状態を当て直して `woocommerce_payment_complete` をもう一度発火させる。そのため 2 つの経路は、
`is_payable_status()` の後に `Payjp_Settings::is_completed_by_flow( $order, $flow_id )` で止める
（戻りは注文完了ページへ送り、Webhook は何もしない）。真になるのは、注文が `pending`・`failed`・`on-hold` 以外の
状態にあり、支払い日があり、取引 ID がこのフローのとき。許可リストの後で呼ぶので、実際に当たるのはストアの足した状態だけ
（前で呼ぶと、このフローで支払った `cancelled`・`processing` の注文にも当たり、#22・#23 の処理を飛ばす）。
`pending`・`failed`・`on-hold` では偽にして、独自の状態の無いストアの動きを変えない（オーソリの注文は取引 ID がフローで、
`processing` に移したときに支払い日も入るので、`on-hold` に戻ってからキャプチャーの Webhook が届いても確定させる必要がある）。
オーソリの注文を管理者がストアの足した状態に手で移し、PAY.JP のダッシュボードでキャプチャーした場合は、Webhook が何もしない
（プラグインのキャプチャーは `completed` への変更で動き、そこでは `is_paid()` が先に止める。`docs/review-backlog.md`）。
2 つのフィルターの両方には入らない状態は許可リストで止まるので、`payment_flow.succeeded` Webhook は、その前に取引 ID を確かめる（#110。「遅延 Webhook はステータスを変えず通知する」の節）。
戻りも、PAY.JP に聞く前に同じことを確かめ、取引 ID が注文自身のフロー（`get_own_flow_id()`）なら注文完了ページへ送る（#112。1.0.5 までは、
Webhook が先に `shipped` などへ確定した注文に「This order can no longer be paid.」を出していた）。取引 ID が違うときは、今までどおりこのエラーを出す。

支払いを始める側（カードと PayPay の `process_payment()`）も、PAY.JP へ何か送る前に
`WC_Gateway_Payjp::ensure_payable_order()` で同じ 2 つを確かめる（#79）。WC の支払いページと Store API は
`needs_payment()` だけを見て `process_payment()` を呼ぶので、`woocommerce_valid_order_statuses_for_payment` にだけある
状態の注文は、確かめないと課金してから戻りで拒否される（保存カードは課金の後に返金。#56）。支払い後の状態を両方の
フィルターに入れた店では、支払い済みの注文も `needs_payment()` が真のままなので、`Payjp_Settings::is_already_paid()` で二度目の課金を止める。
これは `is_completed_by_flow()` を注文の取引 ID で見たもの（更新の課金と同じ形）から、キャンセルで自動返金した取引
（`_payjp_cancel_refund_processed_{flow_id}`）を除いた判定。返金した注文を店が再開したら、もう一度支払えるようにするため（#77）。止めたときは「This order can no longer be paid.」を出し、
デバッグログに注文の状態と、支払い済みだったかを残す。

- カードでは、定期購入の「支払い方法の変更」の分岐の後で呼ぶ。そこに渡るのは定期購入そのもので（決定 15）、
  `active` は支払いを確定できる状態ではないため、先に呼ぶとカードを変えられなくなる
- 保存カードの課金の後の読み直し（#56）は残し、同じ判定を使う。課金の間に変わった注文は、先の確認では見えない
- 取引 ID の無い支払い（銀行振込など）は、支払い済みだと分からないので止まらない
- 支払い済みの注文で、顧客がカードと PayPay を切り替えると、`correct_payment_method_before_save()` が
  取引 ID を消し、支払い済みだと分からなくなる。そのため、支払い済みの注文では、この 2 つの間の切り替えを許さず、
  支払った方法に戻す。他社の決済への切り替えは今までどおり通して取引 ID も消すので、他社の決済を選んでやめた後に
  PAY.JP で支払うと、二度目の課金を止められない（`docs/review-backlog.md`）
- 同じ注文で追加の支払いを PAY.JP で受けるとき、管理画面から返金した注文、オーソリを取り消した注文、1.0.3 までに自動返金した
  注文（目印にフロー ID が無く、どのフローの返金か分からないので、支払い済みとみなす）を再開するときは、注文を `pending` に戻す（`is_completed_by_flow()` は `pending`・`failed`・`on-hold` では偽）
- WC 9.0 の Store API は、`process_payment()` の前に注文を `pending` へ移す（10.0.0 と 11.4.1 は、既存の注文の支払いでは移さない）。
  この版では、どの状態から来た注文も `pending` として届くので、Store API からの支払いはここでは止まらない

定期購入の更新（`Payjp_Subscriptions::handle_scheduled_payment()`）は、メソッドの
先頭でこの許可リストを確かめる。$0 の更新の分岐と PAY.JP へのリクエストより前なので、
許可されない更新注文には課金も `payment_complete()` もしない。注文メモを残すだけで
ステータスは変えない（`failed` にすると、最新の更新注文なら WooCommerce Subscriptions が
更新の失敗として記録して定期購入を保留にし、定期の試行の最中でリトライが有効ならリトライの
ルールも当てる）。WooCommerce Subscriptions の呼び出し元は、定期の更新と管理者の
「Retry Renewal Payment」が `needs_payment()` を確かめた注文、自動リトライが直前に `pending` に
戻した注文、早期更新が作ったばかりの `pending` の注文でしか呼ばないが、フック
`woocommerce_scheduled_subscription_payment_payjp_card` は公開なので、他のプラグインが
どの状態の注文でも発火できる（#53）。`needs_payment()` はフィルターを読むので、独自の
支払い待ちの状態の更新注文も管理者の操作で届く。これも上の規則 2 で受け付ける（#58。
`payment_complete` 側のフィルターに無い状態は、課金の前に拒否する）。
ストアが `payment_complete()` の移す先を両方のフィルターにある状態にしていると、支払い済みの更新注文も
`needs_payment()` が真のままで許可リストを通り、管理者の「Retry Renewal Payment」で二度課金されうる。
そのため許可リストの後で `Payjp_Settings::is_completed_by_flow( $renewal_order, 取引 ID )` を確かめ、
真ならメモだけ残す。WooCommerce Subscriptions は取引 ID と支払い日を新しい更新注文に写さない
（`WCS_Subscriptions_Data_Copier::DEFAULT_EXCLUDED_META_KEYS`）ので、当たるのはその後に支払われた注文だけ。
拒否のメモは、独自の状態が両方のフィルターに要ることも書く（片方だけだと `needs_payment()` は真で、
WCS は Retry を出すため）。
先頭の判定は課金の前の 1 回なので、課金している間に変わった注文は見えない。課金の後に注文を読み直し、
同じ判定をもう一度当てる（#56。次の節）。この判定は何もロックしないので、同じ更新注文への重なった課金は
Idempotency-Key で 1 つにする（#57。その次の節）。

### PAY.JP に問い合わせた後は、注文を読み直してから確定する（#56）

次の 5 経路は、注文を確かめてから PAY.JP にリクエストし（数秒）、その結果で注文を確定する。

- 戻り（`WC_Gateway_Payjp::handle_return()`）: `GET /payment_flows/{id}` の後に確定する
- ポーリング（`Payjp_Pending_Payment_Monitor::poll_flow()`）: 同じく `GET` の後に確定する
- オーソリの Webhook（`Payjp_Webhook_Handler::handle_payment_capturable_updated()`。#99）: 同じく `GET` の後に `processing` にする
- 更新の課金（`Payjp_Subscriptions::handle_scheduled_payment()`）: `confirm:true` の課金の後に確定する
- 保存カード（`WC_Gateway_Payjp_Card::process_payment_with_token()`）: 同じく課金の後に確定する

#56 までは、リクエストの前に読んだ `WC_Order` オブジェクトでそのまま確定していた。リクエストの間に管理者が
注文をキャンセルしても、WooCommerce は `cancelled` からの `payment_complete()` を許すので（#22）、キャンセルが
黙って取り消される。戻りでは、キャンセルのフックが返金した後に注文が `processing` に戻る。更新の課金では、
キャンセルのフック（`cancel_payment_flow()`）がまだ保存されていない新しい課金を知らないので、返金もされない。

**`wc_get_order()` を呼び直すだけでは足りない**（wp-env、WC 11.3.2 で実測）。同じリクエストの中では、HPOS だと
WooCommerce の注文キャッシュ（`OrderCache`）から古い注文が返る。HPOS のデータストアのキャッシュ（オプション
`woocommerce_hpos_datastore_caching_enabled`。既定は無効）を有効にすると、そちらにも古い値が残る。CPT
（HPOS 無効）では、投稿とメタがオブジェクトキャッシュから返る。`read_meta_data( true )` が新しくするのはメタだけで、
状態は古いまま。そこで `Payjp_Settings::reload_order()` は、まずキャッシュを消す（WooCommerce が注文の保存時に
消すものと同じ）。

1. `clean_post_cache()` を呼ぶ
2. 注文キャッシュを使っているときは、`OrderCache::remove()` を呼ぶ
3. HPOS のときは、データストアの `clear_cached_data()` を呼ぶ。このメソッドを持つのは HPOS のデータストアだけで、
   データストアのキャッシュが無効なら何もしない

その後で `wc_get_order()` と `read_meta_data( true )` を呼ぶ。読めなければ `null` を返す。2 つのプロセスを使った
実測（片方が注文を読んで待ち、その間にもう片方が状態とメタを変えて保存する）では、HPOS・HPOS とデータストアの
キャッシュ・CPT の 3 通りとも、`wc_get_order()` は古い状態を返し、`reload_order()` は新しい状態とメタを返した。
`reload_order()` は何もロックしない。読み直してから確定するまでの間に保存された変更は見えない（この間に
API の呼び出しは無いので、窓は短い。`payment_flow.succeeded` の Webhook の確定も同じ形）。

読み直した注文は、リクエストの前と同じガードでもう一度確かめる。

| 経路 | 読み直した注文 | 処理 |
|---|---|---|
| 戻り・ポーリング（フローが `succeeded` か `requires_capture`） | 読めない | 確定しない。ログを残す（戻りはチェックアウトへ戻す） |
| | ストアの足した状態（`is_in_store_status()`）で、HPOS が無効、取引 ID がこのフローでない | 2 秒待ってもう一度読み（`wait_for_transaction()`）、その注文で下の行を判定する（#112） |
| | 支払い済み、またはこのフローで確定済み（`is_completed_by_flow()`。ストアの足した状態では取引 ID だけを見る。Webhook などが先に確定した） | 戻りは注文完了ページへ送る。ポーリングは `clear()` する |
| | ストアの足した状態で、取引 ID がこのフローでない | 確定も返金もせず、`alert_payment_not_applied()` で店に知らせる。戻りは注文完了ページへ送る。ポーリングは `clear()` する（#112） |
| | 閉じている（`cancelled`・`refunded`・`checkout-draft`・`trash`） | 確定せず、`release_flow_of_closed_order()` に渡す。`clear()` も呼ぶ（ポーリング）。戻りはチェックアウトへ戻す |
| | ポーリング: `pending`・`on-hold` 以外（`failed`、支払いフィルターの両方に入るストアの足した状態） | 確定せず `clear()` する。先頭の判定と同じく、Webhook に任せる |
| | それ以外 | 読み直した注文で確定する |
| オーソリの Webhook（フローが `requires_capture`。#99） | 読めない | 進めない。503 を返して再送させる |
| | `pending`・`on-hold` でない | `alert_capturable_after_final()` に渡す（このフローで `processing`・`completed` なら何もしない） |
| | 注文の `_payjp_payment_flow_id`（無ければ取引 ID）がこのフローでない（新しいフローを作った、別の決済に変えた） | 何もしない。デバッグログだけ残す。取引 ID は古いフローのままのことがあり、売上確定はメタのフローに送られるので、メタを優先する |
| | それ以外 | 読み直した注文を `processing` にする |
| 更新・保存カード（`confirm:true` の課金が `succeeded`。保存カードのそれ以外の結果、手動キャプチャーの `requires_capture` などは、このリクエストでは確定せずに order-pay ページへ送る） | 更新: このフローで確定済み（`is_completed_by_flow()` をこのフローで）。注文のフロー ID がこのフローで確定の途中に見えるときは、待って読み直してから判定し、取引 ID が違えば店に知らせる（#112）。同じ Idempotency-Key を送った重なった呼び出しが確定した（#57） | 何もしない。返金もしない。注文メモだけ残す（次の節） |
| | 読めない、支払い待ちでない、別の決済で確定済み（更新は `is_completed_by_flow()` を注文の取引 ID で、保存カードは `is_already_paid()`） | 確定せず、`WC_Gateway_Payjp::refund_unapplied_payment()` でこのフローを返金する。保存カードは、注文が支払い済みなら注文完了ページへ送り、それ以外は失敗を返して「This order can no longer be paid.」を出す |
| | それ以外 | 読み直した注文にフローのメタ（保存カードは支払い方法も）を書いて確定し、`Payjp_Pending_Payment_Monitor::clear()` を呼ぶ（決定 8） |

戻りとポーリングでは、`is_completed_by_flow()` を `is_payable_status()` より**先に**見る。リクエストの前の判定（上の節）とは
逆の順番になる。上の節で後にしたのは、このフローで支払った `cancelled` の注文に当てて、#22・#23 の処理を飛ばさないため。
読み直した後に問うのは「このフローが、もうこの注文に反映されたか」で、反映済みなら手放してはいけない。`payment_complete()` は、
ストアが足した決済後の状態に注文を移すことがある。その状態が支払い済みの一覧にも 2 つの支払いフィルターの両方にも無いと、
Webhook が GET の間に確定した注文は「支払い済みでも支払い待ちでもない」と見え、先に手放すと反映済みの決済を返金してしまう
（R1 のレビューで判明）。

**ストアの足した状態の注文は、このフローが反映されていなくても返金しない（#112）**。#56 では `release_flow_of_closed_order()` で返金していたが、
従来の保存方式（HPOS 無効）では、WC が状態を先に、取引 ID を `save_post` のフックの後に書く。その間に読み直した注文は「`shipped`・取引 ID 空」に見え、
Webhook が確定している途中の正しい入金を全額返金した（wp-env で再現。1.0.2 から）。#94 と同じく 2 秒待って読み直すが、保存がそれより長く止まる
店もあるので、待った後も返金の根拠にはしない。HPOS でも、この状態からは支払い済みかどうかが分からない（店が手で移した注文もここに来る）ので、
Webhook（#94・#110）と同じく店に知らせて判断を任せる（ユーザーの決定）。オーソリも取り消さない。お客様は支払いを終えているので、
もう一度払わせないように注文完了ページへ送る。通知済みの目印は Webhook と共用で、どちらが先でも 1 回だけ知らせる。
保存が 2 秒より長く止まる店では、正常な注文でも通知が出ることがある。

このフローで支払ってから管理者がキャンセルした注文も、ここでは注文完了ページへ送るだけで、返金は
キャンセルのフックに任せる。

`release_flow_of_closed_order()` は閉じた注文（`Payjp_Settings::CLOSED_STATUSES`）だけに呼ぶ。注文メモとログを残してから、次のように分ける。メモは結果を言い切らず、注文メモで結果を確かめ、取り消しも返金もされていなければ PAY.JP のダッシュボードで返金するよう書く（決定 7）。`cancel_payment_flow()` には、返金しないまま終わる分岐があるため。フローの取得の失敗、取得したフローに状態が無い、キャンセルの失敗の後に再取得してもまだ `succeeded` でない（PayPay の `processing`）、返金の失敗、1.0.3 までの `_payjp_cancel_refund_processed` がある（確認を促すメモを残す。#77）の 5 つ。このフローをすでに自動返金しているときは、何も書かずに飛ばす。これらの分岐で管理者にメールは送らない（`docs/review-backlog.md`）。

- `cancelled` の注文には何もしない。キャンセルのフック（`cancel_order()` → `cancel_payment_flow()`）が、このフローの
  void か返金を試みている（#24）。ここでもう一度呼ぶと、フックの返金の最中に二度目の返金を送りうる
  （`_payjp_cancel_refund_processed_{flow_id}` のガードは排他にならない）
- それ以外（手で `refunded` にした・ゴミ箱に入れた）には、そうしたフックが無い。ゲートウェイの
  `cancel_order()` を呼んで、同じ void と返金を行う。ポーリングはゲートウェイを `WC()->payment_gateways()` から取る

`refund_unapplied_payment()` は `POST /payment_refunds`（`payment_flow_id` を指定）を送る。成功したら、フロー ID と
返金 ID を注文メモに書き、ログを残す。失敗したら注文メモと管理者メール（`Payjp_Admin_Notifier::send_alert()`）と
ログで知らせる。どちらでも注文の状態は変えない。次の 2 つを、意図して決めている。

- **フロー ID を注文に保存しない**。別の決済で支払われた注文では、その決済への参照（`_payjp_payment_flow_id`）を
  上書きしてしまう。保存すると、キャンセルのフックと `succeeded` Webhook も同じフローを見るので、返金の直前に
  Webhook が誤って #23 の「要対応」の通知を出しうる。保存しなければ、このフローの Webhook は注文が見つからずに
  無視される
- **返金に Idempotency-Key を付けない**（CLAUDE.md の決定 13 は、同時に走りうる作成リクエストが対象で、この返金は当たらない）。保存カードのフローを知っているのは、
  課金したこのリクエストだけで、同時に同じフローを返金するリクエストは無い。戻り・ポーリングの `cancelled` は
  フックに任せるので、そちらでも返金は重ならない。更新は #57 から、重なった呼び出しが同じフローを受け取る（次の節）。
  1 つ目が返金した後に 2 つ目が同じフローを返金しても、PAY.JP は `already_refunded`（400）で拒否する（2026-12-20 テストモードで確認）ので
  二重には返金されない。また、PAY.JP はエラーの応答も同じキーに返す（400・402・404・500）。キーを付けると、失敗した後のやり直しを止める

wp-env では、mu-plugin で api.pay.jp への応答を差し替え、課金とフローの取得を 8 秒遅らせた。その間に別のプロセスから
注文をキャンセルし、次の結果を確かめた（HPOS）。

- 更新の課金: 注文は `cancelled` のまま残り、返金の POST は 1 回、注文メモも残る。修正前のコードでは、同じ手順で
  更新注文が `processing` になり、返金もされない
- 戻り: 注文は `cancelled` のままでチェックアウトへ戻り、返金はキャンセルのフックの 1 回だけ

### 更新の課金は Idempotency-Key で 1 つにする（#57）

WooCommerce Subscriptions（9.4.1 で確認）は、同じ更新注文に決済フック `woocommerce_scheduled_subscription_payment_payjp_card` を
重ねて発火しうる。自動リトライ（`WCS_Retry_Manager::maybe_retry_payment()`。注文を `pending` に戻してから発火）と
管理者の「Retry Renewal Payment」（`needs_payment()` だけ確かめる）が同時に走るときと、管理者の操作が二重に送られたとき。
どれもロックしないので、#53・#56 の「確かめてから課金する」判定は両方を通す。早期更新は毎回新しい注文を作るので当たらない。

`handle_scheduled_payment()` は、`POST /payment_flows` に `payjp-for-wc-renewal-<更新注文 ID>-<世代>-<金額>-<pm_id>` を付ける
（英数字・`-`・`_` 以外を除き、255 字で切る）。PAY.JP の扱い（`/v2/guide/developers/idempotency`。2026-12-20 テストモードで確認）:

- 同じキーには初回の応答を返す。処理中なら完了を待ってから返す。同時に送った `confirm:true` の 2 本は同じフロー ID を返し、
  後から送り直しても同じフローが返った
- 本文が違うと 409 `idempotency_conflict`（金額を変えて確認）。元のリクエストを待ちきれないときも 409（`idempotency_timeout`）
- 400・402・404・500 も保存して同じキーに返す（404 で確認）。422 と冪等のエラーは保存しない。500 は処理が終わったかが
  分からないので、状態を確かめてから新しいキーで再実行するよう勧めている
- キーは最低 24 時間保持する。応答が無い（通信エラー・502・504）ときは同じキーでの再試行を勧めている
- 返金したフローに同じキーを送り直しても `succeeded` が返る。フローを GET しても返金は見えない（`status` も `amount_received` も
  そのまま）。返金をフローで絞って引く API も無い（`payment_refunds` の `payment_flow` 指定は効かなかった）

**世代**（注文メタ `_payjp_renewal_attempt`。無ければ 0）:

- WooCommerce Subscriptions の既定のリトライは 12・12・24・48・72 時間後で、最初の 2 回はキーの保持期間に入る。注文 ID だけの
  キーだと、拒否（402）が返り続ける。WooCommerce Subscriptions のリトライ番号は、管理者の Retry では増えない。そこで注文ごとに数える
- 課金の前に読み、課金が終わった後に進める。課金の前に進めると、課金の間に注文を読んだ重なった呼び出しが別のキーを送る。
  確定したときは `payment_complete()` の後で進める（その前に注文を読んだ呼び出しにも、同じフローを返すため）
- PAY.JP が答えなかった（通信エラー・502・503・504）ときも進める（2026-12-20 に決めた）。同じキーを残すと、次の試行は
  初回の結果を受け取るが、返金したフローも `succeeded` のままなので、応答が失われた課金をストアが PAY.JP のダッシュボードで
  返金した後のリトライが、入金の無いまま更新を確定してしまう。進めると次の試行は新しく課金する（#57 の前と同じ）
- 進める値は「読み直した注文の値と、使った世代の大きい方 + 1」。確定・返金・失敗のどの分岐も読み直した注文に書くので、
  ほかの呼び出しが進めた値から戻らない（読み直してから保存するまではロックしない）
- 金額と pm_id は、本文のうち変わりうる値のすべて（Customer は pm で決まり、ほかは固定）。キーに入れたので 1 つのキーは
  1 つの本文になり、409 は `idempotency_timeout` だけになる。コードは 409 の 2 つを見分けないので、本文に変わりうる値を足したら
  キーにも入れる。同じ PAY.JP アカウントを使う別のストアと、注文 ID が重なっても衝突しない

**結果ごとの扱い**:

| PAY.JP の応答 | 世代 | 注文 |
|---|---|---|
| `succeeded`。読み直した注文が、このフローで確定済み（重なった呼び出しが先に確定した） | 進めない（確定した側が進める） | 何もしない。返金しない。重なりを管理者に見せる注文メモを残す |
| `succeeded`。確定する | `payment_complete()` の後に進める | #56 のとおり |
| `succeeded`。払えない・別の決済で確定済み（#56 の返金） | 進める（読み直せたとき） | #56 のとおり返金する |
| `succeeded` 以外の状態（`requires_action` など） | 進める | 読み直した注文で `fail_charge()`（下の段落）。読めなければ何もしない |
| 例外。409 以外（PAY.JP の拒否 400・402・404・422・500 など、答えが無い 0・502・503・504） | 進める | 同上 |
| 例外。409（同じキーの元のリクエストがまだ処理中） | 進めない | 状態を変えず、注文メモだけ残す。元のリクエストが結果を記録する。`failed` にすると、その横でリトライが始まりうる |

「このフローで確定済み」は `is_payable_status()` より先に見る（#56 の戻り・ポーリングと同じ順）。後で見ると、確定済みの注文は
「払えない」と判定され、重なった呼び出しが、注文に反映された決済を返金してしまう。

確定の**途中**の注文も返金しない（#112）。従来の保存方式（HPOS 無効）では状態が取引 ID より先に書かれるので、`is_completed_by_flow()` は
まだ偽で、`processing`・`completed` の注文が「払えない」に見える。ストアの足した状態を使わない店でも起き、wp-env（HPOS 無効）で保存を 3 秒止めると、
正しい課金を全額返金した。更新の課金は `payment_complete()` の直前に `_payjp_payment_flow_id` を保存するので、メタがこのフローで、注文が
`pending`・`failed`・`on-hold` でも閉じた状態でもなければ、重なった呼び出しが確定したか、確定の途中かもしれないと見る（`is_taken_by_overlapping_call()`）。

ただし、メタだけでは確定したとは言えない。1 つ目がメタを保存した後に落ち、その間に注文が別の方法で支払われた場合も同じに見える
（PR #113 の Codex と Copilot の指摘）。そこで戻り・ポーリングと同じく `wait_for_transaction()` で待って読み直し、取引 ID で決める:

- このフロー: 確定済み。注文メモだけ残す
- 違い、支払いの先へ進んでいる（`is_past_payment()` が真、または注文の取引 ID で `is_completed_by_flow()` が真。後の条件は、支払いフィルターの両方に入る
  状態で、別の決済か前の決済の取引 ID があるとき）: 返金も確定もせず、`alert_payment_not_applied()` で店に知らせる。返金すると正しい課金を返しうるし、確定すると別の決済の取引 ID を上書きする。
  世代は進める。保存が 2 秒より長く止まる店では、正常な更新でも通知が出ることがある
- まだ支払い待ちで、ほかの決済も無い（支払いフィルターの両方に入る状態で、1 つ目が確定の前に落ちた）: この呼び出しが確定する。
  保存が 2 秒より長く止まっているだけのときもここに来て、同じフロー ID で `payment_complete()` が 2 回走る（`docs/review-backlog.md`）
- `cancelled`・`refunded` になった（前の決済の取引 ID と支払日が残っていても）、メタが別のフローになった: 今までどおり返金する

失敗も読み直した注文に記録する（`fail_charge()`。PR #62 のレビューで直し、#63 で分岐を足した）。課金の前のコピーは、ほかの呼び出しが
課金の間に変えた状態を知らない。世代は読み直した注文の値から進め、状態は読み直した注文で決める:

- `failed` でない（`pending`・`on-hold`）: `failed` にする。WooCommerce Subscriptions は状態の変化から失敗を記録し（最新の更新注文のとき）、
  定期の試行（`woocommerce_scheduled_subscription_payment(_retry)`）の中ならリトライのルールを当てる（決定 14）
- 課金の間にほかの呼び出しが `failed` にした（読み直した注文が `failed` で、**かつ**コピーは `failed` でない）: 状態はもう変わらないので、
  WooCommerce Subscriptions はこの失敗を受け取らない。注文メモを残し、`WC_Subscription::payment_failed_for_related_order( 'on-hold', 読み直した注文 )`
  で直接渡す（#63）。渡す先は `wcs_is_order_last_renewal_of_subscription()` が真のサブスクリプション（状態の変化から記録するときと同じ条件）。
  定期の試行の中かどうかはこちらで見ず、WooCommerce Subscriptions が決める（中ならルールを当て、外なら待っているリトライのルールを当て直す）。
  コピーではなく読み直した注文を渡すので、ルールが注文を `pending` に戻す。このメソッドは WooCommerce Subscriptions 7.9.0 から（無い版ではメモだけ）。
  WooCommerce Subscriptions はサブスクリプションの状態を変えられないと例外を投げる（キャンセルされた直後にルールが `on-hold` にしようとするなど）。
  状態の変化の経路では WC が受け止めるので、直接渡すときも捕まえて、注文メモとログに残す（fix/63 R1-M1）
- フックの時点ですでに `failed`（コピーも `failed`。管理者の Retry を `failed` の注文に使ったとき）: メモだけ（#47。失敗はその前に記録されている）
- キャンセルされている・別の決済で確定している: 状態を変えずメモだけ（`failed` にするとまた払える注文になる。#53・#56。fix/56 R1-X1 の更新の課金の分）

#63 の重なり: 管理者の Retry が先に始まり、自動リトライが後から始まって、どちらも拒否される（同じキーなので、2 本目は 1 本目の 402 を受け取る）。
管理者側が先に読み直して `failed` にする。定期の試行の外なのでルールは当たらず、自動リトライの試行は `processing` なので当て直すリトライも無い。
自動リトライ側が読み直した注文はもう `failed` で、PR #62 の `fail_charge()` はここでメモだけを残し、自動リトライは自分の試行を `failed` で閉じたので、
リトライの連鎖が止まった（v1.0.2 はコピーで状態を変えていたので、状態の変化として記録され、連鎖が続いた）。wp-env（HPOS、WC 11.3.2、WCS 9.4.1、
既定のリトライのルール、課金は mu-plugin で 402 に差し替え、フックの先頭で 20 秒待たせて 6 秒ずらして発火）で、v1.0.2・PR #62・#63 の修正を比べた。
修正後は注文が `pending`、サブスクリプションが `on-hold`（`payment_retry` あり）、前のリトライが `failed`、新しいリトライがちょうど 1 つ `pending` で、
注文メモは「Pending → Failed（管理者）」「状態の変化の無い拒否のメモ（自動リトライ。この分岐）」「ルールによる Failed → Pending」の順に残った。
予約されたリトライを実行すると、決済フックがもう一度呼ばれた。自動リトライが先のとき（試験 1）は、修正の前後で変わらない。

各呼び出しは、自分の拒否を 1 回だけ記録する（状態の変化か直接の通知のどちらか）。重なった 2 本が拒否されると、サブスクリプションには
「Related order #N failed.」が 2 つ残る（自動リトライが先のときも、v1.0.2 も同じ）。直接の通知は注文の状態を変えないので、WooCommerce の
「失敗した注文」のメール（`WC_Email_Failed_Order`。`pending`・`on-hold` から `failed` への変化で送る）は 1 通になる。v1.0.2 は 2 本とも状態を
変えたので 2 通だった（コードから。wp-env はメールを送れないので、届いた数は確かめていない）。

PR #62 のレビュー（G1）が前提にした「管理者の Retry が `failed` の注文を読み、その間に自動リトライが `pending` に戻す」は、注文を `failed` のまま残す
リトライのルールを使うときだけ起きる。既定のルールは注文を `pending` に戻すので、管理者の Retry も `pending` の注文を読む。

409 を見分けるため、`Payjp_API` は例外のコードに HTTP ステータスを入れる（PAY.JP のエラー本文の `status`、無ければ応答コード、
応答が無ければ 0）。ほかの呼び出し元はコードを見ないので、動きは変わらない。この対応は PHPUnit では確かめていない（テストは
`Payjp_API` のスタブを読む）。wp-env で実際の `Payjp_API` を呼び、409・404・0（通信エラー）・502（JSON でない応答）を確かめた。

wp-env（HPOS、WC 11.3.2、WCS 9.4.1、PAY.JP テストモード）で、同じ更新注文に 2 つのプロセスから同じ時刻（差 1 ミリ秒）にフックを
発火した。課金は 1 回で、片方が確定し、もう片方は注文メモだけを残した。世代は 1。main のコードでは同じ手順で課金が 2 回になり、
2 つ目は #56 の処理で課金の後に自動返金された。

残る点（`docs/review-backlog.md`）:

- 重なった 2 つの呼び出しが、どちらも確定の前に注文を読み直すと、`payment_complete()` が 2 回走る。課金は 1 回。戻りと Webhook と
  同じ窓で、`reload_order()` はロックしない
- 1 つ目が #56 の返金をした後に 2 つ目が同じフローを受け取ると、2 つ目も返金を送る。PAY.JP が `already_refunded` で拒否するので
  二重には返金されないが、`refund_unapplied_payment()` が失敗の注文メモと管理者メールを出す
- 重なった 2 つが同じ拒否を受け取り、どちらも相手の保存の前に注文を読み直すと、`fail_renewal()` が 2 回状態を変え、
  「失敗した注文」のメールが 2 通出る（キーが無いときに 2 回拒否されたのと同じ）
- 自動リトライが 409 を受けてメモだけ残し、その後で管理者の Retry の課金が拒否されると、リトライの連鎖が止まる。管理者側が状態の変化で
  失敗を記録するが、定期の試行の外で、自動リトライは自分の試行を `failed` で閉じているので、当て直すリトライも無い。管理者のリクエストが
  PAY.JP の待ちの上限を超えて長引いたときだけ起きる。直す案は 2 つあり、どちらにも欠点がある（定期の試行で 409 を受けたら失敗を記録する:
  後で成功した更新にも失敗のメールが出うる。同じキーで送り直す: 定期の処理が長く止まる）。2026-12-21 に #63 では直さないと決めた
- WooCommerce Subscriptions 7.9.0 より前は `payment_failed_for_related_order()` が無いので、#63 の重なりでは今もメモだけになり、連鎖が止まる
- 応答が失われた課金を PAY.JP が実は行っていたとき、次の試行は新しいキーで課金する（#57 の前と同じ二重課金。更新注文に
  フロー ID は残らないので、ストアが PAY.JP のダッシュボードで見つけて返金する）。同じキーを残す案は、上の理由で採らなかった
- 500 は状態を確かめずに世代を進める。PAY.JP は確かめてから新しいキーにするよう勧めている（#57 の前も確かめずに新しく課金していた）
- 409 で止めた呼び出しの元のリクエストが、結果を記録する前に終わっていた（PHP のタイムアウトなど）ときは、注文は状態を変えず
  メモだけが残り、リトライも予約されない。世代は進まないので、次の試行（管理者の Retry など）は同じキーで初回の結果を受け取る

### 遅延 Webhook はステータスを変えず通知する（#23）

`payment_flow.succeeded` / `payment_flow.amount_capturable_updated` が
確定済み（`cancelled` 等）の注文に届いた場合、上記ガードにより無言で
破棄されると PAY.JP 側は課金・オーソリ済みなのに WC 側の記録が
食い違ったまま管理者に気づかれない。そのため
`Payjp_Webhook_Handler::alert_succeeded_after_final()` /
`alert_capturable_after_final()` が注文メモ・管理者メール（`Payjp_Admin_Notifier`）・
ログで可視化する。要点:

- **注文ステータスは変更しない**（`processing` 復活は過剰販売リスク、`refunded`
  遷移は `wc_create_refund()` の帳簿と矛盾するため）。返金や手動対応の判断は
  管理者に委ねる
- **支払い済みの注文も、取引 ID がこのフローでなければ通知する（#94）**。店や外部システムが決済方法を変えて `processing`・`completed` に
  した後で、お客様が PAY.JP の支払いを終えた場合など。「終了した注文」とは文面を分ける（`is_paid()` で選ぶ）。自動では返金しない。
  お客様が選び直した #78 と違い、どちらの入金を残すかをプラグインは判断できないため（ユーザーの決定）。店が決済方法を変えずに
  手で `processing` にした注文にも届くので、二重払いとは断定しない
  - 判定は取引 ID の直接比較。`is_completed_by_flow()` は支払日を見るので、ダウンロード商品だけの注文のオーソリ → 売上確定を通知してしまう
  - 通知の前に `reload_order()` で読み直す。戻り URL が同時に確定していることが多く、従来の保存方式（HPOS 無効）では、WC が状態を先に、
    取引 ID を `save_post` のフックの後に書く。その間は、取引 ID が無い（支払い済みを `pending` に戻した注文なら、前の取引 ID のままの）
    支払い済みの注文に見える（wp-env で確認）。HPOS は両方を同じ行に一度に書く。そこで HPOS が無効で取引 ID がこのフローでないときだけ、2 秒（`Payjp_Settings::ORDER_SAVE_WAIT`）待ってもう一度読む（`wait_for_transaction()`。戻りとポーリングも使う。#112）。保存がそれより長く止まる店では、
    正常な注文を通知しうる。PAY.JP の応答期限は 10 秒（公式ガイド。過ぎると 3 分間隔で最大 3 回の再送）なので、2 秒の待ちは収まる
  - 読めない、または支払い済みでなくなっていたら 503 を返し、再送で処理し直す
  - 目印（`_payjp_alerted_late_succeeded_{flow_id}`）は、確かめてから書くので排他にならない。同じフローのイベントが同時に処理されると、
    メモとメールが 2 回になりうる（#23 から。返金も課金もしないので、そのままにしている）
  - 取引 ID にこのフローが残ったまま、別の方法で支払い済みにした注文は区別できず、通知しない
- **支払い済みにも支払い待ちにも入らない、ストアの足した状態（例: `shipped`）でも、取引 ID がこのフローなら通知しない（#110）**。
  `woocommerce_payment_complete_order_status` で移した注文、支払いやオーソリの後に手で移した注文が当たる。`is_paid()` はこの状態を数えないので、
  1.0.5 までは正常な注文に「反映されていない」と通知し、店が正しい入金を返金しかねなかった。`Payjp_Settings::is_past_payment()` が支払い済みとこの状態をまとめ、
  上の #94 と同じ比較と読み直しに渡す。取引 ID が違えば「終了した注文」の文面で知らせる
  - `cancelled`・`refunded`・`checkout-draft` は、このフローで支払った注文でも今までどおり通知する（#22・#23）。`CLOSED_STATUSES` には `trash` もあるが、
    ゴミ箱の注文は検索で見つからず（`wc_get_orders()` の既定の状態に無い）、読み直しの間に捨てられたときだけ当たる（`succeeded` では 503 を返す）
  - オーソリの再配信（`alert_capturable_after_final()`）と、遅れて届いた `payment_failed` も同じ注文に届く。1.0.5 までは、前者は
    「手動で取り消して」と知らせ、後者は支払い済みの注文を `failed` に戻した（どちらも wp-env で再現）。`is_advanced_by_flow()` で止める。
    `pending`・`failed`・`on-hold` に戻した注文は、取引 ID がこのフローでも止めない
    ここで比べるのは取引 ID で、`_payjp_payment_flow_id` ではない。メタは支払いを始めただけで書かれるので、先に見ると、別の方法で発送した注文に
    残ったオーソリを知らせられなくなる。支払いとオーソリを注文に反映する経路は、どれも取引 ID を書く
- 届いたイベントのフローが全額返金済みの注文（`Payjp_Settings::is_flow_fully_refunded()`。キャンセル時の自動返金を
  含む。#89）は誤報として扱い通知しない。一部だけの返金、別のフローの目印、1.0.3 までの目印だけなら通知する（#77）
- 通知済みの判定もフロー単位。1.0.3 までの目印は読まないので、更新前に通知したイベントが
  再配信されると、もう一度通知する。オーソリでは void も送り直す。PAY.JP は取り消し済みのフローの取り消しを
  400 `invalid_status` で拒否する（2026-12-26 テストモードで確認）ので、void が失敗したらフローを取り直し、
  `canceled` なら「失敗」と書かない
- 通知メールは `wp_mail()` 直送（`WC_Email` サブクラス化しない）。宛先は
  PAY.JP 設定ページの `alert_email` に一元管理し、WooCommerce > 設定 > メール
  との二重管理を避ける
- `amount_capturable_updated`（未キャプチャの PayPay オーソリ）のみ、
  対象注文が `cancelled`/`failed` の場合に限り自動 void を実行する
  （金銭移動を伴わないため自動化リスクが低い）
- Webhook イベントの `livemode` フラグに応じて live/test の API シークレット
  キーを選択する（プラグインの現在のテストモード設定とは独立）

詳細な設計判断（D-1〜D-5）は `docs/plans/issue-23-late-webhook-alert.md` を参照。

### キャンセル時の自動返金はフロー単位で記録する（#77）

キャンセルで自動返金した注文を支払い待ちに戻すと、新しいフローでもう一度支払える。1.0.3 までは返金済みの
目印が注文単位の `'1'` だったので、2 回目のキャンセルでは返金も注文メモも #23 の通知も出なかった。
返金したフローごとに `_payjp_cancel_refund_processed_{flow_id}` を残し、`Payjp_Settings::get_cancel_refund_state()` で
判定する。フローを作り直す経路の側で目印を消す必要は無い。

1 つのキーに最後のフロー ID だけを持つ形にはしない。フロー 1 の返金の後、フロー 2 が `payment_complete()` の前に
キャンセル・返金されると、`transaction_id` はフロー 1 のままなので、フロー 1 の `succeeded` の再配信がこの注文に当たり、
返金済みの決済を「返金するか手動で対応を」と通知してしまう。

返金するのは、状態を確かめたフロー（`do_refund()` の `$flow_id`）。`do_refund()` は注文を読み直すので、渡さないと、
PAY.JP に問い合わせている間に差し替わったフローを返金し、目印は元のフローに付く。

| 戻り値 | 目印 | キャンセル時の返金 | 遅延 `succeeded` の通知 |
|---|---|---|---|
| `CANCEL_REFUND_DONE` | このフローの目印がある | 飛ばす | しない |
| `CANCEL_REFUND_NONE` | 無い、または別のフローの目印だけ | 返金する | する |
| `CANCEL_REFUND_UNKNOWN` | 1.0.3 までの目印（フロー ID の無いキー）がある | 返金せず、PAY.JP のダッシュボードで確かめるようメモを残す（キャンセルのたび） | する |

1.0.3 までの目印からは、どのフローを返金したかを調べられない。フローのオブジェクトは返金の前後で変わらず、
返金の一覧（`GET /payment_refunds`）は `payment_flow_id` を渡しても絞り込まれない（2026-12-26 テストモードで確認）。
返金を試して PAY.JP の拒否に任せる案（カードの全額返金済みは 400 `already_refunded`）もあるが、採らなかった。
返金済みの注文に「自動返金に失敗」のメモが残り、PayPay の返金が `pending` の間の動きも確かめていないため。

### 0 円の返金は PAY.JP へ送らない（#98）

`POST /payment_refunds` は、`amount` を付けないと全額返金になる。1.0.4 までの `do_refund()` は 0 円のときに `amount` を外して
送っていたので、PAY.JP では全額が返金され、WC の返金は ¥0 のまま残った（2026-12-29 テストモードで、`wc_create_refund()` と
REST API v3 の 0 円の返金で確認）。全額返金を表すのは `null` だけにし、円に丸めて 1 円に満たない金額は、PAY.JP に何も送らずに
`WP_Error` で断る（手動売上のフローの取得より前）。

- WC は 0 円の返金を断らない（断るのは負の金額と、返金できる残額を超える金額）。エラーを返すと、WC は作りかけの返金を消し、
  在庫も戻さない
- REST API（v1〜v3）で金額を省略し、明細からも計算できないときは、ゲートウェイには空文字が届き、0 円と同じく断る。
  1.0.4 までは、これも PAY.JP で全額返金になり、WC の返金額は空だった
- REST API（v1〜v3）の返金は `api_refund` の既定が `true` なので、在庫だけを戻す連携は `false` を渡す必要がある

### 全額返金済みのフローでは注文を確定しない（#89）

返金してもフローは `succeeded` のままで、`amount_received` も変わらない。支払い → 返金 → `pending` に戻した注文は
また支払える状態なので、`payment_flow.succeeded` の再配信や戻り URL の開き直しで、入金の無いまま確定していた
（2026-12-29 テストモードで確認）。フローや返金の一覧からは調べられない（上の節）ので、返金を注文に記録する。

- **記録**: 返金 ID ごとに `_payjp_flow_refund_{flow_id}_{refund_id}` へ金額を残す。合計を 1 つのメタに足し込むと、同じ返金の
  2 つの通知や、同時に届いた 2 件の返金で数え間違える
  - `do_refund()`（注文画面・キャンセル）は、PAY.JP が受け付けた時点で記録する。PayPay の `pending` も含む（#77 と同じ扱い）
  - Webhook は `status` が `succeeded` の返金だけを記録する
- **判定**: `Payjp_Settings::is_flow_fully_refunded()`。記録の合計がフローの `amount_received`（無ければ `amount`）以上か、
  キャンセルの自動返金の目印（`CANCEL_REFUND_DONE`）があれば真。注文の合計とは比べない（支払いの後に変わりうる）。
  一部だけの返金は数えない。記録があるのにフローの金額が読めないときは真（確定しない側）にする
- **止める場所**: Webhook・戻り URL・ポーラーの `payment_complete()` の直前。状態は変えず、注文メモをフローごとに 1 回残す。
  ポーラーは `clear()` だけを呼び、`release_flow_of_closed_order()` は呼ばない（もう一度返金しようとするため）。
  新しいフローは、これまでどおり確定する
- **限界**: 1.0.4 までに注文画面から返金した注文（金額の記録が無い）と、1.0.3 までのキャンセルの目印だけの注文は、これまで
  どおり確定する。注文画面の外で行った返金は、Webhook が届かなければ分からない
  - `do_refund()` が記録した返金が後で `failed` / `canceled` になっても、記録は消えない（全額なら、残っている入金でも確定しない）
  - `pending`・`on-hold` に戻した注文への、手動売上の `amount_capturable_updated` の再配信は、この判定でなく、フローの今の状態で
    止める（#99。次の節）
  - 返金の 2 つのイベントが同時に処理されると、同じ注文メモが 2 件付くことがある。金額は返金 ID ごとなので二重に数えない

返金のイベントは、公式ガイドでは `refund.created`（フロー ID は `payment_flow`）だが、テストモードのイベント一覧
（`GET /v2/events`）にあるのは `payment_refund.created` と `payment_refund.completed`（`payment_flow_id`）で、`refund.created` は
0 件だった（2026-12-29）。1 件の返金に両方が十数ミリ秒差で付き、順序は前後する。PayPay は created が `pending`、約 5 秒後の
completed が `succeeded`。確かめたのは API で行った返金のイベントで、Webhook で届く本文そのものは見ていない。新旧どちらの
名前とキーも受ける。1.0.4 までは `refund.created` だけを見ていたので、返金の Webhook は処理されていなかったとみられる。

### オーソリの Webhook は、フローを取り直してから注文を進める（#99）

イベントの本文は作られた時点のフローなので、再配信された `payment_flow.amount_capturable_updated` は、売上確定の後の全額返金や
オーソリの取り消しの後でも `requires_capture` のまま届く。1.0.4 までは本文だけを見ていたので、`pending` に戻した注文が入金の無いまま
`processing` になった（2026-12-29 テストモードで確認）。取り消したオーソリは注文に記録が無く、#89 の判定では止められない。
`handle_payment_capturable_updated()` は、注文が `pending`・`on-hold` のときだけフローを API で取り直す（キーはイベントの `livemode` で選ぶ）。

| 取り直したフロー | 処理 | 応答 |
|---|---|---|
| `requires_capture` | 注文を読み直し（#56）、まだ `pending`・`on-hold` なら `processing` にする。変わっていれば `alert_capturable_after_final()` に渡す（変わった後にイベントが届いたのと同じ扱い） | 200 |
| `succeeded`・`canceled` | 何もしない。デバッグログだけ残す（店の対応は要らない）。売上確定は `payment_flow.succeeded` が知らせる | 200 |
| 読めない、キーが無い、それ以外の状態。注文を読み直せないときも同じ | 注文を変えず、エラーログを残す | 503 |

503 を返すと、PAY.JP は 3 分間隔で最大 3 回再送する（公式ガイドのリトライポリシー）。すべて失敗すると、オーソリがあるまま注文は
`pending` に残り、手がかりはエラーログと PAY.JP 側の配信失敗だけになる。ポーリングの開始で救済しないのは、`poll_flow()` が `canceled` の
フローの注文を `failed` にするため（返金の後に `pending` へ戻した注文まで変わる）。

フローを取り直す分、戻り URL とほぼ同時に届いたときに、両方が `pending` の注文を読んで `processing` にすることが、1.0.4 までより
起きやすい（`reload_order()` は排他にならない）。注文メモと `processing` のメールが 2 回になりうるが、課金は 1 回のまま。
`pending`・`on-hold` でない注文への通知（#23）は、今も本文の `status` だけを見る（`docs/review-backlog.md`）。

### 使わなくなったフローは取り消し、後から成功したら返金する（#78）

支払いを始めるたびに新しいフローを作り、注文は `_payjp_payment_flow_id` に最新の 1 つだけを持つ。前のフローは、開いたままの
PayPay の画面などからまだ支払える。1.0.5 までは、後から成功しても注文が見つからず、Webhook は何も残さずに終わっていた。
`Payjp_Replaced_Flow` が次のように扱う（ユーザーの決定）。

- **記録して取り消す**: 新しいフロー ID を書く前に `record()`、注文を保存した後に `cancel()` を呼ぶ。支払い画面へ進む経路は
  `WC_Gateway_Payjp::start_flow()` がまとめて行う。その場で確定する経路（保存カード・更新の課金）を足したら、同じ 2 つを入れる。切り替え（`clear_stale_payjp_meta()`）は保存の途中なので、
  取り消しは `woocommerce_after_order_object_save` で行う。その場で課金する経路では、確かめてから確定するまでの間を広げないよう、確定の後に取り消す
- **フローを作った後に、注文を読み直す**: PAY.JP の応答を待つ間に、お客様が前のフローを払い終えることも、別のタブが新しいフローを
  注文に書くこともある。`start_flow()` は読み直した注文に書き、もう支払えない注文なら新しいフローの方を捨てる（`discard()`）。
  古いコピーで続けると、注文を `processing` にしたオーソリを取り消す（PAY.JP は受け付ける）。`cancel()` も直前に読み直す
- **確定と切り替えが重なった注文は、決済を残して知らせる**: 注文はそのフローで確定したのに、フロー ID が消えたか別のフローに変わった
  状態で、注文からは売上確定も返金もできない。メモとメールでダッシュボードへ案内する。確定したかは `pays_order()` で見る。
  ダウンロード商品だけの注文は、オーソリで `processing` になっても WC が支払日を入れない（`maybe_set_date_paid()`）ので、
  支払日を見る `is_completed_by_flow()` だけでは足りない（wp-env で確認）
- **取り消しの失敗は、新しい支払いを止めない**: 待つのは 10 秒まで（`CANCEL_TIMEOUT`）で、応答が無ければ続けて問い合わせない。
  PAY.JP が応答しないからほかの決済に切り替える、という場面でお客様を待たせないため（`settle()` からのオーソリの取り消しでは問い合わせる）。 PAY.JP は `requires_payment_method`・`requires_confirmation`・`requires_action`・
  `requires_capture` のフローだけを取り消せる（それ以外は 400。テストモードで確認）。断られたらフローを取り直し、`succeeded` なら返金する
- **後から成功したら全額返金する**: 注文の状態は変えず、メモとメールを残す。返金の失敗もメールで知らせる。Webhook・戻り・ポーリング・
  断られた取り消しが同時に来ても、Idempotency-Key（`payjp-for-wc-replaced-{flow_id}`）で返金は 1 件になる。仮売上は取り消してメモだけ残す
- **検索を分ける**: `find_order()` は `find_order_by_flow_id()` に混ぜない。ここで見つかった注文を、そのフローで確定も失敗もさせない
- **成功の Webhook も、取引 ID で見つかった注文をそのまま信じない**: 仮売上の後に `pending` へ戻した注文は、新しいフローに移っても取引 ID が
  前のフローのまま残る。`has_moved_on()`（記録にあり、注文のフローでない）なら、確定せず `settle()` に渡す（オーソリの #99 と同じ見方）
- **注文に入金したフローには触らない**: 取引 ID がそのフローで支払日があれば、`pending` に戻して払い直しても記録しない（店が受け取った決済）
- **ほかの注文のフローにも触らない**: WCS は注文のメタを定期購入へ、そこから更新注文へ写す。購入をやり直した注文や、REST API で支払い済みの
  注文から作った定期購入では、1.0.5 まで、更新注文が親注文のフロー ID を持って生まれた。そのまま記録すると、次の更新で親注文の決済を
  返金する。`belongs_to_another_order()` が、別の注文の取引 ID か記録にあるフローを外す。新しいコピーには、フロー ID・client secret・
  この節のメタを乗せない（`leave_out_of_copies()`。`wc_subscriptions_object_data`）
- **すでに写されたフロー ID は、注文のものとして扱わない（#104）**: 1.0.5 までに写された分は更新注文に残る。そのまま使うと、未払いの更新の
  キャンセル・返金・売上確定が親注文の決済に届き、戻り URL やポーリングは親注文の成功済みフローで、支払いの無い更新を確定する
  （wp-env で再現）。フロー ID を読む経路は `get_own_flow_id()` を使い、写しなら空として扱う。見分け方は `is_copied()` にある。
  写しは「親注文 → 定期購入 → 更新注文」と渡り、定期購入にフロー ID を書く経路はほかに無いので、更新・再購読の注文
  （`_subscription_renewal`・`_subscription_resubscribe`）で定期購入と同じ ID なら写し。別の注文の決済に使われたフローも写しとする
  （定期購入が削除された・WCS が停止中でも分かる）。どちらでも分からなければ、今までどおり注文のものとして扱う。
  そのフローで自分も確定（かオーソリ）しているときは、「別の注文」は自分より注文 ID の小さいものだけを見る。写しは古い注文から
  新しい注文へだけ渡るため（日付は管理画面で変えられるので使わない）。確定していない注文では、新しい注文も見る（入金はそちらに付いている）。
  再購読の注文は、次の定期購入の親にもなる。新旧を見ないと、更新注文が同じフローで確定していたときに、自分の決済まで写しになり、返金も
  売上確定もできない（#107。wp-env で再現）。検索は既定では新しい順で、1 件だけ引くと古い注文が隠れるので、ID の順に引く。`record()` は新旧を問わず外す
  （更新注文を確定した決済を、やり直しで返金しないため）。
  その注文を確定していて、それより古い注文は確定していないフローは、写しでもその注文の決済なので、そこから返金できる（同じフローで確定した更新注文が
  2 件以上あれば、一番古い 1 件だけ）。定期購入そのものは、いつも空として扱う
  （戻り URL に定期購入の ID を渡すと、WCS が更新注文の `payment_complete()` を呼ぶ。wp-env で再現）
- **写しだけが見つかった成功の Webhook は、返金せず親注文で知らせる（#104）**: `find_order_by_flow_id()` は写しを飛ばす（更新注文の方が新しいので、
  1 件だけ引くと未払いの親注文が隠れる）。取引 ID での検索も同じ（1.0.5 までに同じフローで更新注文まで確定していると、両方が当たる）。記録が無い 1.0.5 までの親注文では、そのフローで一度支払われていたかが分からないので、
  #78 の自動返金はせず、親注文のメモと管理者メールで知らせる。オーソリのイベントはログだけに残し、失敗のイベントは何もしない
- **PAY.JP に聞いている間に変わった注文**: `handle_return()`・`poll_flow()`・オーソリの Webhook は、読み直した注文のフローが違えば確定せず
  `settle()` に渡す。ポーリングは `canceled`・`payment_failed` のときも読み直す（やり直しで取り消した前のフローを見て、新しい支払いを待つ注文を
  `failed` にしないため）
- **返金の前に、そのフローで確定している途中かを確かめる（#114）**: HPOS が無効だと、WC は状態を取引 ID より先に書く。やり直しと確定が重なると、
  確定の途中の注文が「`processing`・取引 ID 空」に見え、`pays_order()` が偽になって、正しい入金を全額返金していた（wp-env で再現）。
  `refund()` は、支払い済み（ストアが足した状態を含む）の注文の取引 ID がこのフローでも今のフローでもなければ、`wait_for_transaction()` を
  通してから判定する。取引 ID が今のフローなら二重払いと分かるので、待たずに返金する。空の取引 ID は、フロー ID の無い注文
  （ほかの決済に切り替えた注文）とは一致させない。待った後の扱い（HPOS が無効のときだけ。HPOS では同時に書くので、今までどおり返金する）:

  | 取引 ID | 扱い |
  |---|---|
  | このフロー | 返金しない（確定と切り替えが重なった注文として知らせる）。支払日が無くても、ストアが足した状態でも同じ |
  | 今のフロー | 返金する（二重払い） |
  | 空 | 返金せず、`alert_payment_not_applied()` で店に知らせる。保存が 2 秒を超えたのか、取引 ID を残さない決済（代引きなど）なのかが分からない |
  | それ以外で、決済方法が PAY.JP | 同上。開き直した注文に前回の取引 ID が残ったまま、このフローで確定している途中かもしれない |
  | それ以外で、ほかの決済 | 返金する（その決済で支払い済み）。2027-01-01 のユーザーの決定 |

  知らせた後は、同じフローでもう待たない。`cancel()` では待たない: `succeeded` のフローの取り消しは必ず断られて `refund()` に来るので、
  両方で待つとお客様を 4 秒待たせるだけになる（戻り URL でストアが足した状態の注文だけは、#112 の待ちと合わせて 4 秒になる）。
  入金を残した注文では、戻り URL はお客様に払い直しを求めず、注文完了ページへ送る
- **取り消したオーソリで進んだ注文は、状態を変えずに知らせる（#114）**: PAY.JP はオーソリの取り消しを受け付けるので、注文を `processing` に
  する直前にお客様がやり直すと、売上確定できない注文が `processing` で残る（HPOS でも起きる。wp-env で再現）。取り消した側は、取り消した後に
  注文を読み直す（`release()`）。その後に保存された注文は見えないので、注文を進めた側（オーソリの Webhook・戻り・ポーリング）も、保存の後に
  `check_applied_authorization()` を呼ぶ。別のフローを持つだけでは決めず、フローを取り直して `canceled` のときだけ知らせる（注文の方が先に
  保存されていれば、`cancel()` はオーソリを残している）。状態の無い応答は読めなかったものとして扱う（`Payjp_API` は JSON でない応答を空の配列で返すことがある）。取引 ID と状態の 2 回の保存の間に決済方法が切り替わると、取引 ID が消える。
  そこで、進めた側の確認だけは、取引 ID が空の支払い済みも対象にする。取り消しがエラーや無応答だったときも、注文がそのオーソリで進んでいれば
  フローを取り直し、`canceled` なら取り消し済み、`requires_capture` なら「決済は有効」と知らせる。目印は両方で同じなので、両方が気づいてもほとんどは 1 回。Webhook は、フローを読めなければ
  503 で再送させ、再送では先へ進んだ注文でも同じ確認をする。オーソリで注文を進める経路を足したら、保存の後に同じ確認を呼ぶ

残る弱点: 前の画面だけで支払ったお客様は返金され、注文は未払いのまま残る。Webhook が届かない店では、後からの成功に気づけない。
管理画面や REST で決済方法を変えた注文は、フロー ID が残るので対象外。マイアカウントの「支払う」（クラシックの order-pay）で
ほかの決済を選んだときは、WC が `chosen_payment_method` をセッションに入れないため、切り替えとして扱われず、記録も取り消しもしない。
どちらも、別の方法で支払い済みになった後にそのフローが成功したら、返金せずに店へ知らせる（#94）。
#114 の後も、次の場合は返金を止められない: Webhook が注文を読んでから状態を書くまでの間に、やり直しと返金がすべて終わる。支払い後の状態が
WC の 2 つの支払いフィルターの両方に入る店（支払い待ちと見分けられない）。前回の取引 ID が残る注文で、確定の途中にほかの決済へ切り替える。

### フローの金額と通貨を、確定の前に注文と照合する（#74）

フローの金額は作ったときの注文の合計で、お客様は PAY.JP の画面でその金額を払う。その間に店が注文の金額を変えると、5,000 円の注文が
1,000 円の支払いで確定し、メモにも残らなかった。`Payjp_Flow_Amount` が 2 段で防ぐ。

**1. 金額が変わったら、フローを取り消す**（`woocommerce_before_order_object_save` / `_after_`。管理画面・REST・チェックアウトのどれでも動く）

- 保存前の合計（`get_base_data()`）と新しい合計を円に丸めて比べる。金額の変わらない「再計算」では取り消さない
- 対象は、支払いを待つ状態で、注文自身のフローがあり、それが取引 ID になっておらず、`_payjp_client_secret` がある注文だけ。
  client secret は保存の前に消す。支払い画面は「有効期限が切れました」になり、次の変更では PAY.JP に何も聞かない
- PAY.JP へは保存の後に送る。支払いを終えたフロー（`succeeded`・`requires_capture`）は取り消さない。取り消せなくても保存は止めず、メモを残す
- **`Payjp_Replaced_Flow::record()` / `cancel()` は使わない**。使わなくなったフローは、後から成功すると自動で返金される。ここでは返金せず、
  フロー ID も注文に残す（遅れて届いた支払いから注文を見つけ、2 の照合に掛けるため）
- テストモードで確認したこと（2027-01-02）: 取り消したフローは、開いたままのカード画面・3D セキュア・PayPay の画面のどれからも支払えない。
  カード画面の `result.error.code` は `invalid_status`。PayPay の画面へ移った直後の取り消しは 500 になることがある（だから 2 が要る）

**2. 確定の直前に照合し、違えば保留にする**（`hold_if_different()`）

- 戻り URL・Webhook（`succeeded` と、取り直したオーソリ）・ポーリング・保存カード・更新の課金のすべてで、読み直した注文に対し、
  既存のガード（確定済み・使わなくなったフロー・返金済み・承認後の変更）の後、確定の直前に呼ぶ。**確定の経路を足したら、ここも足す**
- 注文側の金額は `get_charge_amount()` で出す。フローを作る側も同じメソッドを使う。`amount` が整数でない、`currency` が文字列でない
  フローは不一致として扱う（決定 10 と同じ考え方）
- 不一致なら、取引 ID をそのフローにして `on-hold` にし、メモ・メール・ログで両方の金額を知らせる。**返金はしない**。取引 ID があるので、
  店が「処理中」にすれば受け付け（オーソリは完了時に、承認された金額で売上確定）、キャンセルすれば今までどおり返金・取り消しになる
- 知らせるのはフローごとに 1 回。店が保留から戻した注文に同じ通知が再び届いても、状態を変えない
- カードの記録（決定 12）は保留でも行うが、最初の 1 回だけ。再配信で行うと、お客様が後から変えたカードを上書きする
- オーソリで保留にした後も `Payjp_Replaced_Flow::check_applied_authorization()` を呼ぶ（#114）
- PAY.JP が `requires_action` と答えてから取り消すまでの間に、お客様が承認することがある。PAY.JP はオーソリの取り消しも受け付けるので、
  取り消した側（`report_if_voided()`）と保留にした側（`check_applied_authorization()`。client secret が消えていれば、フローが同じでも確かめる）の
  両方で、取り消されたオーソリで止まった・進んだ注文を見つけて知らせる
- `on-hold` は支払い待ちの状態なので、`is_held()` で、二度目の支払い・更新の再課金・遅れた `payment_failed` による差し戻しを止める。
  店が「支払い待ち」に戻してお客様が払い直すと、前の支払いは使わなくなったフローとして自動で返金される（#78）。
  その支払いの Webhook はもう来ないので、保留の目印があるフローは、取り消しに応答が無くても状態を読んで返金まで進め、読めなければ店に知らせる
- **PAY.JP へのリクエストの後に読み直した注文にも `is_held()` を当てる**。その間に保留になっていれば、新しいフローは取り消し、課金したばかりなら
  返金し、失敗はメモだけにする（`start_flow()`・保存カード・更新の課金の成功と失敗・ポーリングの失敗）。同じキーで同じフローを受け取った更新は返金しない。
  `Payjp_Replaced_Flow` も、注文が保留で待っているフローを返金・取り消ししない（`stands_on()`）。抜けると、店に「返金していません」と知らせた
  支払いが、自動で返金・取り消しになる
- 合計が変わって閉じた決済（client secret が無い）が `canceled`・`payment_failed` でも、注文を `failed` にしない。お客様は新しい合計をまだ払おうとしていない。
  終わっていると分かった時点でポーリングを止め、取り消しの応答が失われたときは、ポーリングの側で止める

残る弱点: 保留になる前に開いた編集画面で「更新」を押すと、WC は画面を開いたときの状態と空の取引 ID を書き戻すので、保留が外れる。
オーソリの後、注文が進んでから店が金額を変えても、売上確定は承認された金額のまま（知らせない。backlog）。フローの作成と
照合で、ほかのプラグインの `woocommerce_order_get_total` が違う値を返す店では、正しい支払いも保留になる。

### 処理中フローの注文は自動キャンセルを保留し、ポーリングで確定する（#25）

PayPay は非同期確定のため、顧客が戻った時点でフローが `requires_action` /
`processing` のまま注文が `pending` で webhook 待ちになる。この待ち時間中に
WooCommerce の未払い注文自動クリーンアップ（`wc_cancel_unpaid_orders`）が
発火する、あるいは webhook が届かないと、支払い済み注文がキャンセルされうる。
`Payjp_Pending_Payment_Monitor` が発生自体を予防する:

- `handle_return()` の in-flight 分岐が `start()` を呼び、
  `_payjp_awaiting_webhook`（タイムスタンプ）を設置 + 初回ポーリングを予約
- `woocommerce_cancel_unpaid_order` フィルターで、フラグが保留ウィンドウ
  （デフォルト 30 分、`payjp_for_wc_awaiting_webhook_hold` フィルターで変更可）内の
  注文の**自動**キャンセルのみスキップ。手動キャンセルには影響しない。
  フィルター内では API を呼ばずメタ参照のみで判定する
- Action Scheduler の単発ジョブ（`payjp_for_wc_poll_flow`、+5/+10/+15 分の最大
  3 回）がフローを API 照合し、webhook handler と同じガード・遷移で注文を確定
  （`succeeded` → `payment_complete`、`requires_capture` → `processing`、
  `payment_failed`/`canceled` → `failed`。ただし、合計が変わって閉じた
  フロー〔client secret が無い〕では注文を変えない。#74）。上限到達後はフラグをクリアして
  通常の自動キャンセル対象に戻す（在庫を無期限に確保しない）
- ポーラーの API キーはフロー作成時に保存した `_payjp_flow_livemode` メタで
  選択（メタ無しの旧注文は現在のアクティブキーにフォールバック）
- クリアは `Payjp_Pending_Payment_Monitor::clear()` に集約。webhook handler・
  `handle_return()`・ポーラーの確定処理成功後に呼ばれ、フラグ・試行回数・
  未実行ジョブを削除する。クリア漏れがあってもフラグは時間経過で自然失効する
  （フェイルセーフ）
- Action Scheduler が利用できない環境では予防フィルターのみで動作し fatal に
  ならない（`function_exists` ガード）

詳細な設計判断（D-1〜D-8）は `docs/plans/issue-25-prevent-autocancel-inflight.md` を参照。

### 定期購入のカードは必ず保存し、決済を確定する全経路で保存する（#42）

自動更新は `customer_id` と PaymentMethod で課金する。初回のカードが PAY.JP の
Customer に attach されていないと、更新は失敗する（Customer が無ければ API を呼ばずに
失敗、あれば PAY.JP が `Payment method … is not owned by customer …` で拒否）。

- **保存の強制**: `process_payment()` は、`Payjp_Subscriptions::order_requires_saved_card()`
  が真の注文に、チェックボックスと関係なく `_payjp_save_card` を立てる。真になるのは、
  登録顧客の注文が `wcs_order_contains_subscription( $order, 'any' )` で、ストアが
  「自動支払いをオフ」（`wcs_is_manual_renewal_required()`）でないとき。保存済みカードでの
  支払いはフラグを立てない（attach 済みのため）
- **画面の案内**: チェックアウトは `cart_requires_saved_card()`（カートに定期購入商品か
  更新がある）で判定し、チェックボックスを隠して案内文を出す。Classic は `payment_fields()`、
  Block は `showSaveOption: false` と `saveCardNotice`、カードを入力する order-pay は
  `receipt_page()`。注文側の判定と食い違わないように保つ。`WC()->cart` は stub 上 non-null
  なので、読み込み済みかは `did_action( 'woocommerce_cart_loaded_from_session' )` で確かめる
- **確定する全経路で保存する**: `Payjp_Token_Manager::after_card_payment()` を、return URL
  （`succeeded`・`requires_capture`）、webhook（`succeeded`・`amount_capturable_updated`）、
  ポーラーの 3 経路から呼ぶ。webhook が先に届くと `handle_return()` は `is_paid()` で止まる
  ので、return URL だけでは保存が抜ける。フラグは保存に成功すると消えるので、後から来た経路は
  何もしない。webhook はペイロードの `payment_method_id` を使わず、フローを API から取り直して
  渡す（以後の更新で課金するカードになるため）。`succeeded` は、保存フラグも定期購入も無いカード注文では
  取り直さない。`amount_capturable_updated` は、注文を進める前に取り直したフロー（#99）をそのまま渡す。
  `succeeded` で取り直しに失敗したら、定期購入の注文では注文と定期購入に注文メモを残す
  （ほかの経路は `is_paid()` で止まるので、誰もカードを記録しない）。どの経路でも、確定した
  フローに `payment_method_id` が無ければ同じ注文メモを残す
  （`Payjp_Token_Manager::note_card_not_retrieved()`）
- **attach の状態を見てから動く**: `ensure_payment_method_attached()` は PaymentMethod を GET し、
  `detached_at` と `customer_id` で分類する。未 attach（`customer_id` が null）なら Customer を
  作って attach、自分の Customer ならそのまま、detach 済み（`detached_at` が null 以外）・他人の
  Customer・`customer_id` の欠落や不正な型なら例外（課金しない。fail-closed）。PAY.JP は
  detach 後も `customer_id` を残し、再 attach を拒否する（2026-12-11 テストモードで確認）。
  attach が失敗したら GET し直し、自分の Customer に付いていれば成功とみなす（webhook と
  return URL の競合）
- **Customer の作成は冪等キーで 1 つにする**: webhook と return URL が同時に確定すると、両方が
  Customer を作りうる。`ensure_payment_method_attached()` はカードから作った同じ
  `Idempotency-Key`（`payjp-for-wc-customer-<user_id>-<pm_id>`）で `POST /customers` を送るので、
  PAY.JP は 1 回だけ作り、両方に同じ Customer を返す（同時の 3 リクエストでも同じ ID になることを
  2026-12-13 テストモードで確認。キーなしでは 2 つできた）。`add_user_meta( …, true )` で保存済みの
  ID を優先する処理は、キーを持たない呼び出し（Setup Flow）向けの補助にすぎない。確認と挿入が別の
  クエリなので、両方が挿入しうる
- **更新時の修復**: `handle_scheduled_payment()` は課金の前に `ensure_payment_method_attached()`
  を呼ぶ。1.0.2 より前に保存なしで買われた定期購入はここで attach し、WC トークンを作り
  （顧客が見て削除できるように）、定期購入に注文メモを残す。顧客が削除したカードは課金せずに
  失敗させる
- **保存の失敗を見せる**: 定期購入の注文で保存に失敗したら、注文と定期購入の両方に注文メモを
  残す（ログだけにしない）
- **更新注文にもカードを記録する**: `store_payment_method_on_subscriptions()` は parent・
  switch・resubscribe・renewal の定期購入にカードを記録する。renewal の注文がここに来るのは、
  失敗した更新や早期更新を顧客がチェックアウトで支払ったときで、以後はそのカードで更新する

### 顧客が選んだカードを定期購入に記録する（#75）

WooCommerce Subscriptions（WCS）のマイアカウント「支払い方法の変更」は、$0 の注文を作らない。
`process_payment()` に**定期購入そのもの**の ID を渡し、合計を 0 に見せる（9.4.1・9.5.1 で確認）。
`wcs_order_contains_subscription()` は定期購入には偽を返すので、注文としての判定では見分けられない。

- **定期購入が渡されたら課金しない**: `process_payment()` は金額を見る前に `instanceof WC_Subscription` で
  分け、`process_subscription_card_change()` が選ばれた保存済みカードを記録する。PAY.JP へは何も
  送らず、`payment_complete()` も呼ばない（WCS は変更の要求の外では、直近の注文を支払い済みにする）
- **変更ページ以外から届いた定期購入は断る**: WC の支払いフォームと Store API は、WCS 9.5.0 より前は
  定期購入を断らない。`WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment` で見分ける
- **カードの持ち主**: `find_customer_card()` は、操作している人と定期購入の顧客が同じで、カードもその人の
  ものであることを確かめる。更新は顧客の PAY.JP Customer で課金するので、他人のカードは使えない
- **断るときは何も変えない**: WCS はゲートウェイを呼ぶ前に支払い方法を切り替え、「変更した」とメモを残す。
  使えるカードが選ばれていなければ、`keep_payment_method_without_usable_card()` が
  `woocommerce_subscriptions_update_payment_via_pay_shortcode` でその切り替えを止める。同じフィルターは
  フォームの表示（「すべての定期購入に使う」の判定）にも使われるので、送信を処理する `wp_loaded` の間だけ働く
- **フックだけでは選んだカードにならない**: `on_payment_method_updated()` はゲートウェイより先に呼ばれ、
  記録済みのカードか既定のカードしか引けない。選んだカードを記録するのは `process_payment()`
- **$0 の注文**（無料お試し・100% クーポン）: `process_free_subscription_order()` が、注文を確定する前に
  選んだカードを定期購入に記録する。記録しないと、更新は顧客の既定のカードで課金する
- **未対応**: 新しいカードの入力（#72）

### カードの付け替えを WooCommerce Subscriptions に任せる（#76）

WCS は次の 3 つの場面で、定期購入のカードを自分で書き換える。書き換えるメタキーは `woocommerce_subscription_payment_meta` で知る。
`add_payment_meta()` がこれに答える。答えないと、WCS は「別のカードに変えた」と案内してメモも残すのに、メタは古いままになる
（9.5.1 で再現し、直ったことを 9.5.1 と 9.4.1 で確認）。

- 定期購入に使っているカードを、顧客がマイアカウントで削除した
- 既定のカードを変え、「定期購入にも使いますか」で Yes を選んだ
- 「支払い方法の変更」で「すべての定期購入に使う」を選んだ（既定でチェック済み。他社の決済方法の定期購入も移る）

- **渡すのは記録された値そのもの**: `resolve_payment_method_id()` の既定カードへのフォールバックは入れない。WCS は付け替え前の
  カードと比べ、管理画面の欄にも渡した値を出すので、フォールバックを渡すと、記録していないカードを記録済みとして扱う
- **編集画面でカードを変えていない保存では、メタを渡さない**（#84）: WCS は編集画面の保存のたびに、送られたカードを検証して
  書き込む。画面を開いた後に顧客がカードを替えていると、古いカードに戻るか、そのカードが削除済みなら保存ごと断られる。1.0.4 への更新の前に
  開いた画面には欄が無く、空で上書きされる。メタを渡さなければ、WCS は検証も書き込みもしない。変えたかどうかは、
  `render_card_field()` が欄と一緒に出す hidden（`payjp_shown_payment_method_id`。画面に出した値）と、送られた値を比べて決める
  （`is_edit_screen_save_without_card_change()`）。欄が無ければ「変えていない」、欄があって hidden が無ければ「変えた」とみなす。
  ほかの決済方法からの切り替えでは必ず渡し、カードと通貨を検証する
- **`_payjp_customer_id` は渡さない**: 更新はユーザーメタの Customer を使い、定期購入のメタは読まない。渡すと、管理画面に効果の無い欄が出る
- **値の検証**: このフィルターに答えると、管理画面の編集画面と REST の `payment_details` でも値を変えられるようになる
  （REST v2・v3 の検証は `payment_details` を送ったときだけ走る。`meta_data` での書き込みは以前からでき、検証されない）。`validate_payment_meta()` は、
  定期購入の顧客の保存済みカードだけを受け付ける（操作しているのは管理者なので `find_customer_card()` は使えない）。
  空は受け付け、更新では既定のカードを使う。PAY.JP には問い合わせず、更新時の `ensure_payment_method_attached()` に任せる
- **変わっていない値は必ず通す**: REST の `payment_details` では、記録と同じカードが送られても検証が走り、例外を投げると決済方法が外れて
  手動更新になる。管理画面では、カードを変えていない保存は検証まで来ないが（#84）、来たときの例外は一緒に行った状態の変更を止める。
  1.0.2 より前の、保存済みカードの一覧に無いカードがこれに当たる
- **JPY 以外の定期購入は、ほかの決済方法から移さない**: 移すと更新が必ず失敗する。管理画面と REST の `payment_details` では検証が断る
  （`payment_details` の無い REST の切り替えは検証されず、更新時の通貨の確認で止まる。管理画面では、断る前に元のゲートウェイの
  `cancelled` フックが走る。PayPal では一時停止の `on-hold`。WCS の順序で、エラーは管理者に見える）。
  「すべての定期購入に使う」では検証で断ると遅い。WCS は検証の前に元のゲートウェイの `cancelled` フックを呼ぶので、
  それで契約を解約するゲートウェイ（PayPal Standard など）では、移らないのに元の決済が止まる。そこで
  `leave_out_unsupported_currency()` が、カードの変更を受け付けた後の同じリクエストの間だけ
  `subscription_cancellation` に対応しないと答え、WCS に最初から飛ばさせる（エラーの案内は出ず、元の決済が続く）
- **カードの違う定期購入をまとめた更新注文**: WCS の自動リトライは支払い方法が 1 つに決まらないと例外を投げる。WCS だけなら
  更新注文は定期購入ごとに作られるので起きない
