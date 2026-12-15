# dev-cycle 状態: fix/58-payable-status-filter
- CI: あり
- 記録: docs/reviews/fix/58-payable-status-filter/
- タスク: issue #58 支払い完了のガードを `woocommerce_valid_order_statuses_for_payment` に合わせる（案 1）
- 開始: 2026-12-15
- モード: 確認ゲートあり
- PR: #59 https://github.com/shinobiashi/payjp-for-wc/pull/59
- 現在のステップ: 完了（最終報告済み）
- Copilot: 依頼 2 回 / 収束（G2 で新規指摘なし）
- Codex: 依頼 2 回 / 収束（G2 で新規指摘なし）

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-15 11:57 | 1 | 計画承認（`Payjp_Settings::get_payable_statuses()` / `is_payable_status()` を足し、`handle_return()`・`payment_flow.succeeded` Webhook・`handle_scheduled_payment()` の 3 経路で使う。`pending`・`failed`・`on-hold` は常に含め、フィルターの値を足し、`cancelled`・`refunded`・`processing`・`completed`・`checkout-draft`・`trash` は常に除く。`checkout-draft` は WC Blocks の `DraftOrders` が優先度 999 で必ず足すため。オーソリの Webhook とポーリングの 2 か所は範囲外で backlog へ。更新の拒否メモの文を直して翻訳を更新） |
| 2026-12-15 12:15 | 2 | wp-env（WC 11.3.2・WCS 9.4.1・HPOS、api.pay.jp は mu-plugin で応答を差し替え・他は遮断）で、計画外の問題を発見。`WC_Order::payment_complete()` は `woocommerce_valid_order_statuses_for_payment_complete` に無い状態の注文を何も変えない。支払いのフィルターだけに足した状態を受け付けると、戻りは注文完了ページへ進むのに注文は未払いのまま残り、Webhook も #23 の通知を出さなくなる（修正前より後退）。人間に確認 →「両方のフィルターに入る状態だけ受け付ける」。ヘルパーを `array_intersect()` で絞る形に変更 |
| 2026-12-15 12:40 | 2 | 実装完了。PHPCS 0・PHPStan 0・PHPUnit 231 件 green。新しいテストは、修正を外すと独自の状態を受け付ける 3 件とメモの文の 1 件が落ち、両方のフィルターで絞る部分を外すと片方だけの 7 件が落ちる。wp-env: 実際のフィルターの値は `["pending","failed","checkout-draft"]`、ヘルパーは `["pending","failed","on-hold"]`。戻り: 片方のフィルターだけ → API を呼ばずにチェックアウトへ戻り注文は不変、両方 → 注文完了ページへ進み completed・取引 ID あり、`checkout-draft` → 拒否。更新: 両方 → 課金して processing、片方だけ → `needs_payment()` は真だが課金前に止まり日本語のメモ（PAY.JP へ 0 件）。**更新の 1 回目はトランザクションでのロールバックが効かず（HPOS のデータストアが内側でトランザクションを始め、外側がコミットされた）、ユーザー 4 の `_payjp_customer_id`・定期購入 90 の `_payjp_payment_method_id`・更新注文 106/107 が残った。元の値（`cus_26921b88…`・`pm_1c65b659…`）を同じユーザーの注文メタから確かめて戻し、注文 106/107 と追加されたメモ 2 件を削除。最終支払日も 2026-12-11 に戻ったことを確認**。一時注文 100〜105・108、mu-plugin、オプションも削除 |
| 2026-12-15 12:30 | 3 | review-loop R1: 自己レビュー + 独立サブエージェント。Medium 2 件を修正（R1-1 ストアの足した状態で同じフローを二度確定しない `is_completed_by_flow()`。取引 ID と支払い日だけではオーソリの注文のキャプチャーを止めるので `pending`・`failed`・`on-hold` は除外／R1-2 `handle_return()` のテスト）。差分外 2 件（R1-X1 Medium：`process_payment()` が状態を確かめずに課金する、R1-X2 Low）と Low 3 件を backlog へ。PHPUnit 245 件、ミューテーション 7/7 CAUGHT。コミット db721e9・66fcb0a |
| 2026-12-15 12:38 | 3 | review-loop R2: APPROVE（R1-1・R1-2 とも解消、ミューテーションで確認。新規は Low 2 件: R2-1 は backlog、R2-2 は説明の誤りなので DocBlock・docs を直した）。review-loop 完了（R1: 指摘 Medium 2・差分外 2・Low 3、修正 2、backlog 5 / R2: Low 2、backlog 1） |
| 2026-12-15 12:39 | 4 | 初回 push（HEAD 9d82a2b、T=2026-12-15T03:38:42Z）、PR #59 作成（milestone v1.0.2） |
| 2026-12-15 12:52 | 7 | G1: Codex 1 件・Copilot 1 件、どちらも修正（G1-1 支払い済みの更新注文への二重課金、G1-2 拒否メモに両方のフィルターの条件）。確認ゲート通過、7fbfb0f を push、スレッドに返信して Resolve |
| 2026-12-15 13:06 | 7 | G2: Codex・Copilot とも新規指摘なし（収束）。CI green（6547bfd） |
| 2026-12-15 13:06 | 8 | 最終報告 |
