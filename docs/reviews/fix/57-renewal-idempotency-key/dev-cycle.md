# dev-cycle 状態: fix/57-renewal-idempotency-key
- CI: あり
- 記録: docs/reviews/fix/57-renewal-idempotency-key/
- タスク: issue #57 定期購入の更新課金に Idempotency-Key を付ける
- 開始: 2026-12-17
- モード: auto-commit（確認ゲートなし）
- PR: 未作成
- 現在のステップ: 3（review-loop）
- Copilot: 依頼 0 回 / 未収束
- Codex: 依頼 0 回 / 未収束

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-17 | 1 | 計画承認（2026-12-20 に承認の返答）。WCS 9.4.1 の呼び出し元（定期の更新・自動リトライ・管理者の Retry）はどれもロックせず、同じ更新注文に重なりうる。PAY.JP は同じキーに初回の応答を返し（処理中なら待つ）、400・402・404・500 も再現する。WCS の既定リトライは 12・12・24・48・72 時間後。キーは「注文 ID・世代・金額・pm_id」、世代は PAY.JP が答えた後にだけ進める。重なった呼び出しが受け取る同じ成功のフローを #56 の分岐が返金しないようにする。`Payjp_API` の例外コードに HTTP ステータスを入れる |
| 2026-12-20 | 2 | 実装コミット 7011102（キー `payjp-for-wc-renewal-<注文>-<世代>-<金額>-<pm>`、世代 `_payjp_renewal_attempt` は PAY.JP が答えた後にだけ進める、409 はメモだけ、同じフローで確定済みなら返金しない、`Payjp_API` の例外コードに HTTP ステータス、テスト 20 件追加・既存 4 ファイルのモック調整）・7c5f3af（architecture.md #57 節・決定 5/13・backlog）・2e45e22（翻訳 2 件）。品質チェック green（PHPCS 0・PHPStan 0・PHPUnit 298 件）。ミューテーション 7 種すべて CAUGHT。PAY.JP テストモード: 同じキーの同時 2 本は同じフロー、再送も同じフロー、金額違いは 409 `idempotency_conflict`、404 は同じキーで同じ 404、返金済みの再返金は 400 `already_refunded`。実際の `Payjp_API` の例外コードは 409・404・0（通信エラー）・502（非 JSON）。wp-env（HPOS・WC 11.3.2・WCS 9.4.1）: 2 プロセス同時（差 1 ms）の発火で課金 1 回・片方が確定・もう片方はメモ・世代 1。main のコードでは課金 2 回（2 つ目は #56 で自動返金）。テストの課金 3 件は返金、更新注文 118・119 は削除。WC が読めなくなっていたので `.wp-env.override.json` の WC 11.3.2 の展開先をこのセッションの scratchpad に差し替えた（`docs/testing.md` の手順） |
