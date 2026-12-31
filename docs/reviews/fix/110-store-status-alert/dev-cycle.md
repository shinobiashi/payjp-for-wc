# dev-cycle 状態: fix/110-store-status-alert
- CI: あり（GitHub Actions）
- 記録: docs/reviews/fix/110-store-status-alert/
- タスク: #110 ストアが足した状態にある支払い済みの注文が「反映されていない」と通知される問題（1.0.6）。`auto-commit`
- 開始: 2026-12-31
- PR: #111 https://github.com/shinobiashi/payjp-for-wc/pull/111
- 現在のステップ: 6（G3 の Copilot の待ち。最後の依頼）
- Copilot: 依頼 3 回 / 未収束（G1・G2 の各 1 件は保留）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## 計画の要点（2026-12-31 承認）
- 成功の Webhook は、支払い待ちでない注文のうち `cancelled`・`refunded`・`trash`・`checkout-draft` 以外で、通知の前に取引 ID がこのフローかを直接比べる。このフローなら何もしない
- #94 の読み直し（HPOS 無効のときは 2 秒待ってもう一度）を同じ注文にも使う。読めない・状態が変わったときは 503
- オーソリの Webhook の通知と、失敗の Webhook が注文を `failed` に戻す件は、wp-env で再現したら同じ PR で直す
- メモとメールの文言は変えない。changelog は 1.0.6 の bump PR で書く

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-31 17:27 | 1 | 計画承認 |
| 2026-12-31 17:31 | 2 | 修正前の wp-env（WC 11.4.1、HPOS と従来の保存方式）で 16 場面を流し、issue の表の行をすべて再現。計画で未再現だった 2 件（オーソリの再配信の誤通知、遅れた `payment_failed` で `shipped` の注文が `failed` に戻る）も再現したので、同じ PR で直す |
| 2026-12-31 17:31 | 2 | 修正後に同じ 16 場面を流し、変わったのは狙った 7 場面だけ（両方の保存方式で同じ）。`shipped` への確定の途中（保存を 0.8 秒止める）に Webhook が重なっても誤通知なし。PHPUnit 742 件・PHPCS・PHPStan green。判定を 12 か所で 1 つずつ壊すと、すべてテストが落ちる |
| 2026-12-31 17:37 | 3 | review-loop R1: この差分が作った Critical / High なし。Medium 1 件（テスト不足）と Low 3 件を修正。前からの問題 3 件（High 1・Medium 2。うち 2 件は wp-env で再現）を backlog へ。PHPUnit 745 件・PHPCS・PHPStan green、判定を 13 か所で壊してすべて検出 |
| 2026-12-31 17:38 | 3 | review-loop R2: APPROVE（R1 の指摘はすべて解消、新規は文書の Low 1 件で補足） |
| 2026-12-31 17:39 | 4 | push して PR #111 を作成（T=2026-12-31T08:39:04Z）。CI の後に Codex と Copilot へ同時に依頼 |
| 2026-12-31 17:48 | 7 | G1: Codex は指摘なしで収束。Copilot はスレッドなし、本文で 1 件（PAY.JP のテストモードの実際の通信が未確認）。PR 本文に書いた制限と同じなので保留。コードの修正なし |
| 2026-12-31 17:57 | 7 | G2: Copilot 1 件（High。`is_advanced_by_flow()` はメタのフロー ID を先に見るべき）。指摘どおりに変えると、残っているオーソリの通知が消えることをコピーで確かめ、誤検知として保留。理由を architecture.md に書き足した。コードの修正なし |
