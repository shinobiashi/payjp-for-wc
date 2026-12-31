# dev-cycle 状態: fix/112-store-status-refund
- CI: あり
- 記録: docs/reviews/fix/112-store-status-refund/
- タスク: #112 独自の状態へ確定する店で、戻り URL とポーリングが正しい入金を返金する（1.0.6）。auto-commit
- 開始: 2026-12-31
- PR: 未作成
- 現在のステップ: 4（push と PR 作成）
- Copilot: 依頼 0 回 / 未収束
- Codex: 依頼 0 回 / 未収束

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-31 22:42 | 1 | 計画承認。待っても取引 ID が違う独自の状態の注文は返金せず店に知らせる、更新の課金も再現したら含める（どちらもユーザーの回答） |
| 2026-12-31 22:53 | 2 | 実装。phpcs・phpstan・PHPUnit 806 件 green。wp-env の 22 通り（修正後）で、重なりと独自の状態の返金・取り消しは 0 件、cancelled・refunded は修正前と同じ（修正前との比較は HPOS 無効だけ）。直した判定を 1 つずつ壊すと 21 件すべてでテストが落ちる |
| 2026-12-31 23:05 | 3 | review-loop: R1 は Medium 2・Low 2 を修正（c132858）、backlog 4 件。R2 で APPROVE（新規 Low 1 件は backlog へ） |
