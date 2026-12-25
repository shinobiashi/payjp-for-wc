# dev-cycle 状態: fix/77-refund-guard-per-flow
- CI: あり（GitHub Actions）
- 記録: docs/reviews/fix/77-refund-guard-per-flow/
- タスク: #77 二度目の支払いも、キャンセルしたら返金する（1.0.4）。`auto-commit`
- 開始: 2026-12-26
- PR: #88 https://github.com/shinobiashi/payjp-for-wc/pull/88
- 現在のステップ: 完了（マージ待ち）
- Copilot: 依頼 2 回 / 収束（G2 で新規指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## 計画の要点（2026-12-26 承認）
- `_payjp_cancel_refund_processed` に、`1` でなく返金したフロー ID を保存する（G1 で、フローごとのキーに変えた）。判定は `Payjp_Settings::get_cancel_refund_state()` にまとめる
- 旧値 `1` の注文は返金せず、PAY.JP のダッシュボードで確かめるようメモを残す（案 A。返金を試す案 B は採らない）
- `_payjp_alerted_late_succeeded` / `_payjp_alerted_late_capturable` もフロー ID にする。旧値 `1` は未通知として扱う

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-26 | 1 | 計画承認。PAY.JP テストモードで ¥100 を課金し、2 回目の全額返金が 400 `already_refunded` になること、フローと返金の一覧からは返金済みかを調べられないことを確認 |
| 2026-12-26 | 2 | 実装。PHPCS・PHPStan 0 件、PHPUnit 386 件、ミューテーション 15 件すべて検出 |
| 2026-12-26 | 2 | wp-env（WC 11.4.1、PAY.JP は偽の応答）で 9 場面を main と 39eaf63 の両方で流し、main で返金漏れ・通知漏れ・void 漏れを再現、39eaf63 で解消を確認 |
| 2026-12-26 | 3 | R1: APPROVE。Low 5 件を backlog、文書の誤り 1 件を修正。コードの変更なし |
| 2026-12-26 | 4 | push、PR #88 作成 |
| 2026-12-26 | 7 | G1: Copilot 4 件を修正（685d30e）、Codex は 0 件で収束 |
| 2026-12-26 | 7 | G2: Copilot 0 件で収束。PAY.JP テストモードのカードで、支払い → キャンセルを 2 回通しで確認 |
| 2026-12-26 | 8 | 最終報告 |
