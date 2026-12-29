# dev-cycle 状態: fix/89-refunded-flow-guard
- CI: あり（GitHub Actions）
- 記録: docs/reviews/fix/89-refunded-flow-guard/
- タスク: #89 返金済みの決済で注文を確定しない（1.0.5）。`auto-commit`
- 開始: 2026-12-29
- PR: #97 https://github.com/shinobiashi/payjp-for-wc/pull/97
- 現在のステップ: 完了（マージ待ち）
- Copilot: 依頼 3 回 / 収束（G3 で指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で指摘なし）

## 計画の要点（2026-12-29 承認）
- 返金 ID ごとに、フロー ID と金額を注文メタへ残す。合計がフローの金額以上なら「全額返金済み」とし、Webhook・戻り URL・ポーラーの `payment_complete()` の手前で止める
- 実際の返金イベントは `payment_refund.created` / `payment_refund.completed`、キーは `payment_flow_id`（テストモードのイベント一覧で確認。`refund.created` は 0 件）。新旧どちらの名前とキーも受ける（backlog #77 計画-2 を含める）
- Webhook の返金は `succeeded` だけを数える。プラグインが行った返金は、PAY.JP が受け付けた時点で数える（PayPay の `pending` を含む）
- readme の `refund.created` の表記は変えない
- 更新前に注文画面から返金した注文と、1.0.3 までの目印の注文は、これまでどおり確定する

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-29 | 1 | 計画承認 |
| 2026-12-29 | 2 | 実装・テスト（PHPUnit 526 件、PHPCS・PHPStan green）。ミューテーション 24 件のうち生き残った 1 件（`payment_refund.created` だけが届く場合）のテストを追加 |
| 2026-12-29 | 2 | wp-env（WC 11.4.1）とテストモードの実際の決済・イベントで main と比較。注文画面・キャンセル・注文画面の外（API）での全額返金の後、main は Webhook の再配信でも戻り URL でも確定、修正後はどちらも `pending` のまま（メモ 1 件）。一部返金と新しいフローは確定。検証の注文は削除、決済は全額返金済み |
| 2026-12-29 | 2 | 見た目の確認は対象外（画面に出るのは注文メモ 1 件と、既存の通知だけ） |
| 2026-12-29 | 3 | review-loop: R1 で APPROVE。差分の中は Low 3 件（1 件は文書を修正、2 件は backlog）、範囲外 3 件は backlog |
| 2026-12-29 | 4 | push（04f0ab5、T=2026-12-29T06:14:32Z）、PR #97 作成 |
| 2026-12-29 | 7 | G1: Copilot 1 件を修正（bbf4fe9）、Codex は指摘なし。PHPUnit 529 件、PHPCS・PHPStan green |
| 2026-12-29 | 7 | G2: Copilot 1 件を修正（f0e64f1）。PHPUnit 529 件、PHPCS・PHPStan green、ミューテーション 26 件すべて検出 |
| 2026-12-29 | 7 | G3: Copilot は指摘なし。両 bot とも収束。R1-X1 を #98 として起票 |
| 2026-12-29 | 8 | 最終報告 |
| 2026-12-29 | 8 | 最終報告の後: R1-X2 を実際のオーソリで再現し、#99 として起票。残っていたテスト決済は API で返金。コードのコメント 1 か所を、確かめた範囲に合わせて直した |
