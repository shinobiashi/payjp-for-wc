# dev-cycle 状態: fix/56-cancel-during-charge
- CI: あり
- 記録: docs/reviews/fix/56-cancel-during-charge/
- タスク: issue #56 決済の問い合わせ中にキャンセルされた注文を確定しない（自動返金）
- 開始: 2026-12-15
- モード: auto-commit（確認ゲートなし）
- PR: #61 https://github.com/shinobiashi/payjp-for-wc/pull/61
- 現在のステップ: 8（完了）
- Copilot: 依頼 1 回 / 収束（G1。本文は既出の点のみ）
- Codex: 依頼 1 回 / 収束（G1 で指摘なし）

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-15 | 1 | 計画承認。wp-env で、同じリクエストの `wc_get_order()` は HPOS の注文キャッシュから古い `pending` を返し、`clean_post_cache()` と `OrderCache::remove()` の後なら `cancelled` が見えることを確認（2 プロセス）。範囲は A 戻り・B 更新・C ポーリング・D 保存カード。B・D は直接返金し `_payjp_payment_flow_id` を保存しない。A・C の `cancelled` はキャンセルのフックに任せ、それ以外は `cancel_order()`。Idempotency-Key は付けない。backlog R1-X1 は範囲外 |
| 2026-12-15 | 2 | 実装コミット a07e7f0（`Payjp_Settings::reload_order()`、A〜D の読み直しと判定、`release_flow_of_closed_order()`・`refund_unapplied_payment()`、テスト 26 件追加）。品質チェック green（PHPCS 0・PHPStan 0・PHPUnit 273 件）。ミューテーション 5 種（読み直しを外す・各経路のガードを外す）をすべて新しいテストが検出。wp-env（HPOS）で api.pay.jp を mu-plugin で差し替え、8 秒の遅延中に別プロセスからキャンセル: B は `cancelled` のまま返金 1 回（main のコードでは `processing`・返金なし）、A は `cancelled` のままチェックアウトへ（返金はフックの 1 回）。`reload_order()` は HPOS・HPOS+データストアのキャッシュ・CPT（tests 環境）の 3 通りで新しい状態とメタを返す。設定・テストデータ・mu-plugin は戻した。文書（architecture.md・CLAUDE.md 決定 5・backlog）と翻訳（新規 6 件）を更新 |
| 2026-12-15 | 2 | advisor の確認を受けて追加: キャンセル済み・閉じた注文のメモが結果を言い切らない文言に変更（決定 7。訳も更新）。保存カードの `requires_capture` は order-pay へ送るだけで #56 の形ではないことを確認し、architecture.md の表に明記。ja.po の差分を全量確認（新規・移動・日付のみ）。`docs/review-checklist.md` の 10 項目を確認。wp-env で WCS の入口（`woocommerce_scheduled_subscription_payment`）からキャンセルなしの更新を実行し、`reload_order()` の後に `processing` で確定・返金なしを確認（テストデータは削除） |
| 2026-12-15 | 3 | review-loop R1: CHANGES REQUESTED（High 2・Medium 2。独立サブエージェントの指摘を実ソースで裏取りしてマージ）。R1-1 読み直し後は `is_completed_by_flow()` を `is_payable_status()` より先に見る（Webhook が独自の状態で確定した注文の決済を返金しない）、R1-2 閉じた注文のメモが結果を言い切らない（決定 7）、R1-3 更新・保存カードの確定後に `clear()`（決定 8）、R1-4 `reload_order()` の HPOS キャッシュのテスト。修正 f7bccbb・f043b3d（翻訳）・b518529（記録）。backlog 8 件（R1-X1〜X4・R1-L1〜L4）。ミューテーション 6 件 CAUGHT、wp-env（HPOS＋データストアのキャッシュ）で `reload_order()` が新しい状態を返すことを再確認 |
| 2026-12-15 | 3 | review-loop R2: APPROVE（R1-1〜R1-4 すべて解消。新規は Low 2 件のみ）。R2-1 の DocBlock と R2-2 の architecture.md は簡単なので修正（d01503c）。CLAUDE.md 決定 5 の言い回しは backlog。ループ終了 |
| 2026-12-15 | 4 | push（HEAD 4a184fe、T=2026-12-15T10:29:43Z）、PR #61 作成（milestone v1.0.2） |
| 2026-12-15 | 5–7 | CI green（4a184fe）。G1: Codex（@codex review）は「Didn't find any major issues」、Copilot はスレッド 0 件・本文は既出の点（backlog R1-X3・R1-L1・R1-L3、#57）のみ。両 bot 収束、修正なし |
| 2026-12-15 | 8 | 最終報告 final-report.md。マージは人間が行う |
