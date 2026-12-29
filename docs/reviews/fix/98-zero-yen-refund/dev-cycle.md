# dev-cycle 状態: fix/98-zero-yen-refund
- CI: あり
- 記録: docs/reviews/fix/98-zero-yen-refund/
- タスク: #98 ¥0 の返金が PAY.JP で全額返金になるのを直す（auto-commit）
- 開始: 2026-12-29
- PR: 未作成
- 現在のステップ: 2（実装）
- Copilot: 依頼 0 回
- Codex: 依頼 0 回（push では動かない。`--request-codex` を付ける）

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-29 | 1 | 計画承認（0 円以下はエラーで断る。動きが変わる点: 金額 0・`api_refund: true` の REST の返金はエラーになる） |
