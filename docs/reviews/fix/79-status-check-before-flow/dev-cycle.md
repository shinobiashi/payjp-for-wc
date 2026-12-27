# dev-cycle 状態: fix/79-status-check-before-flow
- CI: あり（GitHub Actions）
- 記録: docs/reviews/fix/79-status-check-before-flow/
- タスク: #79 PAY.JP へ送る前に注文の状態を確かめる（1.0.4）。`auto-commit`
- 開始: 2026-12-27
- PR: #91 https://github.com/shinobiashi/payjp-for-wc/pull/91
- 現在のステップ: 完了（マージ待ち）
- Copilot: 依頼 2 回 / 収束（G2 で新規指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## 計画の要点（2026-12-27 承認）
- カードと PayPay の `process_payment()` で、フローを作る前に `is_payable_status()` を確かめて止める。定期購入のカード変更は今までどおり通す。課金の後の確認（#56）と ¥0 の注文の確認（#75）は残す
- 決定 B: 支払い済みの注文（`is_completed_by_flow()`）の二度払いも、この PR で止める
- 計画への追加（ユーザー承認）: 支払い済みの注文でカードと PayPay を切り替えると loader が取引 ID を消し、B の確認をすり抜ける。`correct_payment_method_before_save()` でその切り替えを巻き戻す

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-27 | 1 | 計画承認（B） |
| 2026-12-27 | 2 | wp-env（WC 11.4.1、PAY.JP への通信は差し替え）で支払いページと Store API × 新しいカード・保存カード・PayPay を main と比較。main では、片方のフィルターだけの状態と支払い済みの注文で、9 通りずつすべてフローを作った（保存カードは課金して返金）。loader の経路が残ることも確認し、ユーザーに確認して追加 |
| 2026-12-27 | 2 | 実装。修正後は同じ場面のすべてで PAY.JP への送信 0 件、支払える注文の結果は main と同じ。PHPCS・PHPStan 0 件、PHPUnit 445 件、ミューテーション 10 件すべて検出 |
| 2026-12-27 | 3 | R1: Medium 1 件（自動返金した注文を独自の状態で再開すると払えない）と Low 2 件を修正（7a3a354）、4 件を backlog。R2: APPROVE、Low 3 件を修正。PHPUnit 454 件、ミューテーション 15 件すべて検出。wp-env は返金済みの注文を足して再実行し、期待どおり |
| 2026-12-27 | 4 | push、PR #91 作成。CI green |
| 2026-12-27 | 7 | G1: Codex 0 件で収束。Copilot は Low 1 件（ログの項目）を保留 |
| 2026-12-27 | 7 | G2: Copilot は新規 0 件で収束（本文は記録済みの R1-L3 と G1-1） |
| 2026-12-27 | 8 | 最終報告 |
