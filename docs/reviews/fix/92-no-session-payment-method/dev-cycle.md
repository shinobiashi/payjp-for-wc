# dev-cycle 状態: fix/92-no-session-payment-method
- CI: あり（GitHub Actions）
- 記録: docs/reviews/fix/92-no-session-payment-method/
- タスク: #92 REST API・cron から PAY.JP の注文の支払い方法を変えると落ちる（1.0.4）。`auto-commit`
- 開始: 2026-12-27
- PR: #93 https://github.com/shinobiashi/payjp-for-wc/pull/93
- 現在のステップ: 完了（マージ待ち）
- Copilot: 依頼 1 回 / 収束（G1 で新規指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## 計画の要点（2026-12-27 承認）
- セッションが無ければ、`correct_payment_method_before_save()` は #79 の確認より前で何も変えずに戻る（管理画面と同じ）。PAY.JP のメタと取引 ID は残す
- 決定 A: `fix_payment_method_after_complete()` は、取引 ID が注文のフロー ID と一致するときだけ PAY.JP に戻す（REST の `set_paid`）
- 範囲外: WP-CLI からの変更が黙って巻き戻る件は backlog

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-27 | 1 | 計画承認（A） |
| 2026-12-27 | 2 | wp-env（WC 11.4.1）で main と比較。HTTP の `PUT`・`batch`・`set_paid` は 500 → 200、`DOING_CRON` の保存は `Error` → 保存。支払い方法は変わり、メタと取引 ID は残る。変更の後に成功の Webhook が届くと、自動売上の `pending`・`on-hold` は PAY.JP で確定、`processing` は何も残らない（前からの動き。backlog 計画-2）。PHPCS・PHPStan 0 件、PHPUnit 462 件、ミューテーション 7 件すべて検出 |
| 2026-12-27 | 3 | R1: APPROVE（Medium 以上なし）。Low 4 件のうち説明の誤りは修正、動きに関わる 2 件と範囲外の Medium 1 件は backlog |
| 2026-12-27 | 4 | push、PR #93 作成。CI green |
| 2026-12-27 | 7 | G1: Codex・Copilot とも新規 0 件で収束 |
| 2026-12-27 | 8 | 最終報告 |
