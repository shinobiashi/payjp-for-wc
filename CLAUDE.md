# PAY.JP for WooCommerce — Claude Code Instructions

> 詳細な開発計画・フェーズ定義・WordPress.org 要件は `DEVELOPMENT_PLAN.md` を参照。
> このファイルは Claude Code が作業する上での参照ガイドです。

---

## Git ワークフロー（必須ルール）

| 操作 | 可否 | 備考 |
|------|------|------|
| コードの編集・作成 | ✅ OK | 通常どおり行う |
| `git commit` | ❌ 禁止 | **ユーザーが手動で行う** |
| `git push` | ❌ 禁止 | **ユーザーが手動で行う** |
| `gh pr create` | ✅ OK | ユーザーに確認後に作成する |

> **コミットは絶対に自動で行わないこと。** コード変更後は「変更内容の説明」を出力し、ユーザーがコミット・プッシュするのを待つ。

---

## プロジェクト概要

| 項目 | 値 |
|------|-----|
| プラグインスラッグ / テキストドメイン | `payjp-for-wc` |
| メインファイル | `payjp-for-wc.php` |
| 決済 API | PAY.JP v2（Payment Flow API + Payment Widgets 埋め込み型）|
| 対象環境 | WordPress 6.9+ / WooCommerce 9.0+ / PHP 8.3+ |
| ライセンス | GPL-2.0-or-later |
| 配布 | ① wordpress.org standalone ② Japanized for WooCommerce 同梱 |
| ゲートウェイ | `payjp_card`（クレジットカード）/ `payjp_paypay`（PayPay）|

---

## 詳細リファレンス（必要時に Read すること）

| ファイル | 内容 | 読むタイミング |
|---------|------|--------------|
| `docs/architecture.md` | ファイル構成・定数・オーダーメタキー・アーキテクチャ決定事項の詳細 | 構造に関わる変更・調査の前 |
| `docs/testing.md` | PayPay/カード/Webhook のテスト方法・wp-env 注意点・PAY.JP ドキュメント URL | 動作確認・決済テストの前 |
| `docs/review-checklist.md` | 手動セルフレビュー 10 項目 | PHP 編集後のチェック時（必須）|

---

## スキル

コードを書く前に必ず該当スキルを呼び出すこと:

- PAY.JP API / 決済フロー → `payjp-v2-woocommerce` スキル
- WooCommerce ゲートウェイ / HPOS / Blocks → `wc-development` スキル
- WordPress プラグイン全般 → `wp-plugin-development` スキル
- WordPress セキュリティ監査 → `wp-security-check` スキル
- PHPStan → `wp-phpstan` スキル
- WooCommerce Marketplace 提出 → `woo-marketplace-submission` スキル

共有スキル（上記の `payjp-v2-woocommerce`、`wc-development`、`wp-*`、`woo-marketplace-*` と `check-pr`）はこのリポジトリに同梱しない。元本は [shinobiashi/claude-skills](https://github.com/shinobiashi/claude-skills) で、`bash install.sh` により `~/.claude/skills/` に配置して使う（2026-09-09 から）。`.claude/skills/` にはプロジェクト固有の `release-version` / `update-i18n` / `compat-check` / `flow-scenarios` だけを置く。

---

## コード作成後の必須チェック（省略不可）

**PHP ファイルを新規作成・編集した後は、必ず以下を順番に実行すること。**
コミット前に全項目がクリアされていない場合はコミットしてはならない。

```bash
# 1. PHPCS（エラー・警告 0 件。先に phpcbf で自動修正してよい）
vendor/bin/phpcbf --standard=phpcs.xml .
vendor/bin/phpcs --standard=phpcs.xml .

# 2. PHPStan（level 5、エラー 0 件）
vendor/bin/phpstan analyse --memory-limit=2G

# 3. PHPUnit
vendor/bin/phpunit
```

**4. 手動セルフレビュー**: `docs/review-checklist.md` の 10 項目を必ず確認する
（ABSPATH ガード / DocBlock / i18n / エスケープ / サニタイズ / `hash_equals()` /
HPOS / `wp_remote_*` / Yoda 条件 / `class_exists()` ガード）。

決済の状態を変えるコード（確定・売上確定・取り消し・返金・Webhook）を直したときは、`flow-scenarios` スキルで、
修正前後と HPOS の有効・無効の動きを wp-env で比べられる（PAY.JP はスタブ）。

---

## 開発コマンド

```bash
npm run env:start    # WordPress + WooCommerce 起動（localhost:8892）
npm run env:stop     # 停止
npm run start        # JS ウォッチビルド
npm run build        # JS 本番ビルド
npm run lint:js      # JS lint
npm run lint:css     # CSS lint
```

---

## コーディング規約（核心のみ・詳細はセルフレビュー 10 項目と重複）

- WordPress Coding Standards + PHPStan level 5 でゼロエラー必須
- PHP 8.3+（共変戻り値型など現代的な PHP 機能を積極的に使用）。未使用の catch 変数は
  non-capturing catch（`catch ( RuntimeException )`）で省略可。`unset()` での回避は不要
- HTTP リクエストは `wp_remote_*` のみ + `is_wp_error()` チェック。例外は `RuntimeException` で統一
- 管理画面 AJAX: `wp_verify_nonce()` + `current_user_can( 'manage_woocommerce' )`
- DB クエリ: `$wpdb->prepare()` 必須
- Payment Flow ID はサーバーサイドで API 検証（クライアントの値を信頼しない）
- 定数定義は `defined() || define()` パターン（Japanized for WooCommerce 同梱時の二重読み込み防止）
- オーダーメタは HPOS API（`$order->get_meta()` 等）のみ。`get_post_meta()` 禁止
- JS: `@wordpress/scripts` ESLint 準拠。payments.js はページ内で一度だけ初期化。
  エラー表示は `role="alert" aria-live="polite"` 付き要素へ。`src/` を必ず同梱
- i18n: テキストドメイン `payjp-for-wc`。`load_plugin_textdomain()` は `plugins_loaded` で。変数の直接結合禁止 → `sprintf()` / `printf()`。
  ユーザー向け文字列やプラグインヘッダー（Author 等。`make-pot` の抽出対象）を変えたら、同じ PR で `languages/`（POT / ja.po / ja.mo）も更新する（#35）。
  WP.org の配布物に po/mo は無く、言語パックが出るまでは英語の原文が出る。PAY.JP ダッシュボードの画面名（「発信元トークン」「API設定」）は原文にも日本語のまま入れる（#43）
- `JP4WC_Logger::log_error()` に構造化 context 引数はない（`log_event()` と違う）。
  flow_id 等の識別子はメッセージ文字列に埋め込むこと（例: `'... (flow_id=' . $flow_id . ')'`）
- Webhook ペイロードの値は truthy 判定に頼らず型を検証してから使う
  （`livemode` 等の環境判定フィールドは `isset()` + `is_bool()` で必須化。
  文字列 `"false"` は PHP では truthy になる点に注意）

---

## アーキテクチャ上の重要な決定事項（要約）

**変更前に必ず `docs/architecture.md` の該当セクション詳細を読むこと。**

1. **共有設定**: API キー・テストモード・Webhook トークン（PAY.JP の「発信元トークン」。テストと本番で共通。
   保存キーは `webhook_secret` のまま）は全決済手段で共有（`Payjp_Settings::OPTION_KEY = 'payjp_settings'`）
2. **payments.js は CDN 読み込み**: PCI 準拠目的で wordpress.org 審査上も正当。`readme.txt` の External Services 開示が必須。
   PAY.JP API を呼ぶ経路・payments.js を読み込むページ・PAY.JP へ送る個人データを足したら、When called / When loaded / Data sent も
   同じ PR で直す（`is_checkout()` は注文完了ページでも真。「決済方法を追加」はページを開いた時点で API を呼ぶ。#44）
3. **`is_available()` の連動**: `Payjp_Settings::is_method_enabled()` が false なら
   ゲートウェイもチェックアウトから非表示。通貨が JPY 以外のときも同じ（#11）
4. **支払い方法変更の正当性判定**: `class-payjp-loader.php` のガード群は
   セッションの `chosen_payment_method` を基準に正当な切り替えを判定。
   切り替え許可時は `_payjp_*` メタと **`transaction_id` の両方**をクリアする
   （支払い済みの注文〔`Payjp_Settings::is_already_paid()`〕でのカード⇔PayPay の切り替えは例外で、
   巻き戻して両方を残す。消すと二度目の課金を止められない。#79）
   セッションが無い変更（REST API・cron）は、管理画面と同じく通してメタも残す。確定の後に PAY.JP へ戻すのは、
   取引 ID が注文のフロー ID と一致するときだけ（#92）。オーソリで注文を進める経路は `payment_complete()` を通らないので、
   状態を変える前に `Payjp_Loader::restore_payment_method()` で PAY.JP に戻す。戻さないと売上確定も取り消しも動かない。
   ただし、承認の後に店が変えた注文（取引 ID がすでにこのフロー）は、先に `is_changed_after_authorization()` で止めて戻さない。
   注文の編集画面は開いたときの値を書き戻すので、取引 ID が空でも未承認とは限らない（#95）
   フロー ID を書き換える・消す経路では、その前に `Payjp_Replaced_Flow::record()`、保存の後に `cancel()` を呼ぶ。前のフローは後からでも
   支払われるので、取り消し、成功したら返金する。WCS は注文のメタを定期購入と更新注文へ写すので、1.0.5 までに
   作られた更新注文のフロー ID は親注文の決済のことがある。注文ごとの決済のメタを足したら `leave_out_of_copies()` にも足す（#78）。
   返金の前に、HPOS が無効なら待って読み直し、そのフローで支払われたか分からなければ返金せず店に知らせる。オーソリで注文を進める経路は、
   保存の後に `Payjp_Replaced_Flow::check_applied_authorization()` を呼ぶ（進める直前に取り消されていることがある。#114）。
   注文のフロー ID で課金・確定・返金・取り消しをする経路は、メタを直接読まず `Payjp_Replaced_Flow::get_own_flow_id()` を使う（写しなら空。写しは古い注文から新しい注文へだけ渡る。#104・#107）。フロー ID や取引 ID で注文を探すときも、写しを飛ばす（1 件だけ引くと、新しい更新注文が親注文を隠す）
5. **`payment_complete()` のステータス許可リストガード**: WC コアは `cancelled` からの
   payment_complete を許すため、呼ぶ前に必ず `Payjp_Settings::is_payable_status( $order )` で守る（#22）。
   ストアが足した状態は WC の 2 つの支払いフィルターの**両方**に入るときだけ受け付け（#58）、二度目の確定と更新の課金は
   その後の `Payjp_Settings::is_completed_by_flow()` で止める（`pending`・`failed`・`on-hold` では偽）。
   `process_payment()` は PAY.JP へ送る前に `ensure_payable_order()` を通す（定期購入の分岐の後。#79）。
   そこでの二度払いの判定は `is_already_paid()`（注文の取引 ID で見て、キャンセルで自動返金した取引は除く）で、
   どのフローで確定したかは分からない。更新の課金も先頭で守り、
   止めた注文は状態を変えずメモだけ残す（#53）。PAY.JP へのリクエストの後に結果を記録する経路（戻り・ポーリング・オーソリの Webhook・更新・保存カード）は、
   `Payjp_Settings::reload_order()` で読み直してから同じガードを当てる（払えなくなった課金は返金、失敗はメモだけ。#56・#57）。
   戻り・更新・ポーリングは、その前に `is_completed_by_flow()` をこのフローで見る（後だと確定済みの注文を返金する）。
   HPOS が無効だと、確定の途中の注文は取引 ID がまだ無いので、それだけでは返金を止められない。戻り・ポーリングは、ストアが足した状態なら
   待って読み直し、それでも違えば**返金せず店に知らせる**（返金するのは閉じた状態だけ）。更新は、注文のフロー ID がこの課金なら同じ扱い（#112）
   戻り・ポーリング・オーソリの Webhook は、読み直した注文のフロー ID が取得したフローと違えば、確定せず `Payjp_Replaced_Flow::settle()` に渡す。
   `is_completed_by_flow()` は支払日を見るので、ダウンロード商品だけの注文のオーソリ（`processing` でも支払日が無い）では偽になる（#78）
   確かめてから課金する形は排他にならないので、同時の更新の課金は決定 13 のキーで 1 つにする（#57）。詳細は `docs/architecture.md`
6. **遅延 Webhook はステータスを変えず通知する**: 確定済み注文への `succeeded` /
   `amount_capturable_updated` 到着時は `processing`/`refunded` へ遷移させず、
   注文メモ + 管理者メール（`Payjp_Admin_Notifier`）+ ログで可視化する（#23 の教訓）。使わなくなったフローの成功だけは返金する（決定 4）。
   支払い済みの注文への `succeeded` は、取引 ID がこのフローのときだけ黙って終わり、違えば知らせる（返金はしない）。通知の前に読み直す。
   ストアが足した、支払い済みにも支払い待ちにも入らない状態（`shipped` など）も `is_paid()` では偽なので、通知・差し戻しの前に取引 ID を見る（#110）。
   HPOS が無効だと、WC は状態を取引 ID より先に書くので、確定の途中の注文が、取引 ID の無い（開き直した注文なら前の取引 ID のままの）支払い済みに見える（#94）。
   戻り・ポーリング・更新・`succeeded` の Webhook は、取引 ID を見て返金や通知を決める前に `Payjp_Settings::wait_for_transaction()` を通す（#112）
   通知済みの目印もフローごとのキー（`…_{flow_id}`）にする。注文は、作り直したフローでもう一度支払える（#77）
   Webhook の本文は作られた時点の状態で、再配信では古い。`amount_capturable_updated` は本文の `status` で注文を進めず、
   フローを取り直して `requires_capture` のときだけ進める（読めなければ 503 で再送させる）。注文のフローかどうかは
   `_payjp_payment_flow_id` で見て、取引 ID は無いときだけ使う（古いフローのまま残ることがある。#99 の教訓）
7. **cancel と決済確定のレース**: `cancel_payment_flow()` の cancel API 呼び出しが失敗したら、
   エラー種別を判定せず必ずフローを再取得する。`succeeded` に遷移していれば
   `refund_succeeded_flow_on_cancel()`（`_payjp_cancel_refund_processed_{flow_id}` ガード共有）で
   自動返金へフォールバックする。ガードは注文単位でなくフローごと（1.0.3 までのフロー ID の無い目印は返金せずメモ。#77）。
   返金するのは状態を確かめたフロー。`do_refund()` は注文を読み直すので、フロー ID を渡す（#77）。呼び出し元の注文メモ文言は、このガードで返金が
   スキップされうる分岐も正しく表現すること（#24 の教訓）
8. **処理中フローの注文は自動キャンセルを保留し、ポーリングで確定する**:
   `Payjp_Pending_Payment_Monitor` が `_payjp_awaiting_webhook`（保留 30 分）で
   WC の未払い自動キャンセルを抑止し、Action Scheduler（+5/10/15 分・最大 3 回）で
   フロー状態を照合して確定する。**注文を確定させる経路（webhook / handle_return /
   ポーラー / 更新の課金 / 保存カード）を追加・変更したら、確定成功後に必ず
   `Payjp_Pending_Payment_Monitor::clear( $order )` を呼ぶこと**。`start()` は冪等
   （ウィンドウ内の再訪問では再アンカーしない）。`woocommerce_cancel_unpaid_order`
   フィルター内では API を呼ばずメタ参照のみで判定する（#25 の教訓）
9. **失敗 Webhook も入金済み注文を差し戻さない**: 同一フローで「1 回目失敗 → 再試行で成功」
   の後、PAY.JP のリトライ配信で古い `payment_failed` が成功処理より後に届き得る。
   `handle_payment_failed()` は `is_paid()` ガード必須（成功側 `is_paid()` ガードと対称。
   #30 の教訓）。ストアが足した状態の分は `is_advanced_by_flow()` で守る（#110）。
   見るのは取引 ID で、支払いを始めただけで書かれるフロー ID のメタではない
10. **PAY.JP API レスポンスの所有者フィールドは fail-closed で検証する**: `customer_id` 等の
    所有者判定に使うフィールドが欠落・非文字列の場合、照合を「スキップ」して通すのではなく
    「拒否」する。両者が空文字列同士で `hash_equals()` が偶然一致するような抜け道を作らない
    （Setup Flow の `customer_id` 検証漏れ、#35 の教訓）
11. **PAY.JP へ金額を送る経路は、注文の通貨を自分で確かめる**: 金額は変換せずに送られるので、
    USD 100.00 は ¥100 として課金される。フローや課金を作る経路を足したら
    `Payjp_Settings::is_supported_currency( $order->get_currency() )` で止める。
    `is_available()` だけでは足りない（Store API の既存注文の支払いには `order-pay` の
    クエリ変数が無く、ストア通貨で判定される）。`get_option( 'woocommerce_currency' )` は
    多通貨プラグインのフィルタを通らないので使わない（#38 の教訓）
12. **カード決済の確定経路は、どれも `Payjp_Token_Manager::after_card_payment()` を呼ぶ**: 最初に届いた
    経路だけが確定し他は `is_paid()` で止まるので、カード保存と定期購入へのカード記録は各経路で行う（#42 の教訓）
13. **同時に走りうる PAY.JP の作成リクエストは Idempotency-Key で 1 つにする**（`Payjp_API::post()` の第 4 引数。
    `add_user_meta( …, true )` は SELECT→INSERT、`add_option()` は存在の確認の後の `INSERT … ON DUPLICATE KEY UPDATE`（上書き）で、
    どちらも原子的でなく、排他に使えない。#42・#67 の教訓）。PAY.JP は同じキーに初回の応答を
    最低 24 時間返し、拒否（402 など）も返し直すので、やり直しのある課金はキーに試行の単位を入れ、課金が終わった後に進める
    （答えが無かったときも進める。返金したフローも同じキーには `succeeded` で返るため。止めるのは 409 だけで、例外のコードが HTTP ステータス）。
    同じキーの 2 つ目は同じフローを受け取るので、確定済みかを先に見て返金しない（更新の課金の `_payjp_renewal_attempt`。#57 の教訓）
14. **失敗の理由を `update_status()` のメモだけで残さない**: WC は状態が変わるときしかメモを残さない（failed → failed では
    捨てる）。同じ状態のまま走りうる経路（WCS の管理者「Retry Renewal Payment」は `failed` のまま決済フックを呼ぶ）では
    `add_order_note()` で足す。WCS は更新の失敗を `woocommerce_order_status_changed` で記録し（最新の更新注文のときだけ）、
    リトライのルールは、リトライが有効で定期の試行の最中のときにしか当てない。`woocommerce_order_status_failed` ではない（#47・#52 の教訓）。
    読み直した注文が `failed` で、フックに渡されたコピーは `failed` でない（課金の間に別の呼び出しが失敗にした）ときは、状態が変わらず
    WCS が失敗を受け取らないので、`payment_failed_for_related_order()` で直接渡す（#63）。WCS がサブスクリプションの状態を変えられずに
    投げる `Exception` は捕まえる。状態変化の経路では WC が受け止めるが、直接の呼び出しは決済フックの外まで出る（#63 R1-M1）
15. **`process_payment()` に渡るのは注文とは限らない**: WCS の「支払い方法の変更」は、定期購入そのものを合計 0 で渡す
    （その前に支払い方法の切り替えと「変更した」のメモを済ませている）。金額を見る前に `instanceof WC_Subscription` で分け、
    課金も `payment_complete()` もしない。断るときは、切り替えの前のフィルターで止める。¥0 の注文をその場で確定する経路にも、
    決定 5 のガードを当てる（#75 の教訓）
16. **定期購入のカードは WCS も書き換える**: カードの削除・既定の変更・「すべての定期購入に使う」で付け替えるメタキーは、
    `woocommerce_subscription_payment_meta`（`add_payment_meta()`）で WCS に教える。渡すのは記録された値そのもの
    （既定カードへのフォールバックを混ぜない）。編集画面の保存は画面を開いたときの値を書き戻すので、カードを変えていない保存では
    メタを渡さない（#84）。検証（`validate_payment_meta()`）の例外は、一緒に行った状態の変更を止めたり手動更新にしたりするので、
    変わっていない値は必ず通す。WCS は検証の前に元の決済の `cancelled` フックを呼ぶので、
    一括変更で移せない定期購入は、検証で断らず `leave_out_unsupported_currency()` で先に外す（#76 の教訓）
17. **フローが `succeeded` でも、返金済みのことがある**: PAY.JP は返金してもフローを変えず、返金をフローで絞って引く API も無い。
    `succeeded` のフローで `payment_complete()` を呼ぶ経路は、直前に `Payjp_Settings::is_flow_fully_refunded()` で止める
    （課金したばかりの更新・保存カードは除く）。注文に結び付いたフローの返金（`do_refund()`・返金の Webhook・使わなくなったフローの返金）は
    `record_flow_refund()` で返金 ID ごとに金額を残す（注文に反映していない決済を返す `refund_unapplied_payment()` は対象外）。
    返金のイベントの実際の名前は `payment_refund.created` / `.completed`（ガイドは `refund.created`）で、`succeeded` だけを数える（#89 の教訓）
    `amount` を付けない返金は全額返金になる。全額は `null` だけで表し、1 円に満たない金額は送る前に断る。返金を送る経路を足すときも
    同じ（#98 の教訓）
18. **フローの金額と通貨は、確定の直前に注文と照合する**: 支払い画面を開いた後に注文の合計が変わると、古い金額の支払いで確定する。
    注文を確定させる・オーソリで進める経路はどれも、既存のガードの後に `Payjp_Flow_Amount::hold_if_different()` を呼ぶ。違えば返金せず
    `on-hold` にして店に知らせる。保留中の注文は支払い待ちの状態なので、課金・失敗の記録をする経路は、PAY.JP へのリクエストの後に
    読み直した注文でも `is_held()` を見る（抜けると、店の判断を待つ支払いを返金・取り消しする）。金額は
    `get_charge_amount()` で出す。合計が変わった未払いの注文のフローは、保存の後に取り消す。このとき `Payjp_Replaced_Flow` は使わない
    （後から成功すると返金される）。フロー ID も消さない。残ったポーリングは取り消したフローを見て注文を `failed` にするので、
    フロー ID を残してフローを閉じる経路では、ポーリングも `clear()` で止める（#74 の教訓）

---

## テスト環境（要点）

- PayPay テスト: アカウント・上限・手順は `docs/testing.md` 参照（¥100 上限・要全額返金）
- Webhook テスト: PAY.JP ダッシュボードから送信。ローカルは着信不可のため REST 経由で手動発火
- wp-env 新規インストールは `woocommerce_coming_soon` の解除が必要（詳細は `docs/testing.md`）

---

## WordPress.org 公開・リリース（要点）

- 配布 ZIP は `.distignore` 準拠で生成し、**生成した ZIP の展開物に対して** Plugin Check を実行する
  （wp-env に plugin-check 同梱済み。リポジトリ直下への実行は開発用ファイルのノイズが大量に出る）
- Plugin Check の `wc` スラッグ警告は許容される（ソース上 "allowed, but shows a warning"）
- リリースは main でタグ `vX.Y.Z` を push → `release.yml` が CI → WP.org SVN（trunk / tags / assets）
  → GitHub Release まで自動で行う。タグと `Version:` / `Stable tag:` が食い違うとデプロイ前に止まる。
  SVN 認証情報は Environment `wp-org` の secrets（リポジトリ secrets ではない）
- 10up のデプロイはワークスペース全体を `.distignore` で rsync する。`release.yml` でワークスペースに
  生成物を足したら `.distignore` にも足す（リリース ZIP が配布物に混入しかけた。#36 の教訓）
- `Tested up to` の更新は必ず実環境で動作確認してから（`compat-check` スキル。wp-env は `core: null` で常に最新 WP。
  WC はベータ版が入ることがあるので、先に WC のバージョンを確かめる。固定する手順は `docs/testing.md`）。
  main で上げても、WP.org に出るのは次のリリースのとき（WP.org は Stable tag の readme を読み、readme だけを送るワークフローは無い。#66）
- readme.txt の Description 内の小見出しは `###` を使う。`== Description ==` の直後に `=== … ===` を
  置くと、WP.org のパーサーが Description を空と判定し、Short Description を先頭に補ってしまう（#37 の教訓）
- readme に表は使わない。WP.org の kses で除去され、翻訳対象にもならない（抽出されるのは見出し・`dt`・
  `li`・`p` だけ）。ラベル付きの箇条書きにする
- readme.txt の文言を変えたら `docs/wporg/` の PO も同じ PR で更新し（手順と照合は `update-i18n` スキルの `check-readme-po.py`）、
  取り込みは新しい readme の公開後に行う（Stable Readme の原文は stable tag の readme から作られる）。機能の主張は、クライアントの文面でも
  実装で裏を取る（#37 で「金額変更」が未実装と判明）。設定手順は、設定画面・readme（Installation と FAQ）・README.md / README-JA.md・
  `docs/manual/` の 5 か所にある。1 か所を変えたら残りも揃える（#43 で readme の FAQ だけが取り残された）
