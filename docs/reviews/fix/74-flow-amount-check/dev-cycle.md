# dev-cycle 状態: fix/74-flow-amount-check
- CI: あり（GitHub Actions）
- 記録: docs/reviews/fix/74-flow-amount-check/
- タスク: #74 決済の金額・通貨を、確定の前に注文と照合する（1.0.6）。`auto-commit`
- 開始: 2027-01-02
- PR: #118 https://github.com/shinobiashi/payjp-for-wc/pull/118
- 現在のステップ: 完了（最終報告の push へのレビューは、PR の最終報告の後のコメントを参照）
- Copilot: 依頼 3 回 / 上限（G3 の新規 1 件は誤検知）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## 計画の要点（2027-01-02 承認）
- 未払いの注文の金額が変わったら、支払い前のフローだけを取り消す。フロー ID は残し、`_payjp_client_secret` を消す。`Payjp_Replaced_Flow` の `record()` / `cancel()` は使わない（後から成功すると返金してしまう）
- 確定の直前に、読み直した注文の金額・通貨と照合する。違えば取引 ID を入れて `on-hold` にし、メモとメールで知らせる。返金しない
- オーソリ済み・支払い済みのフローは、金額が変わっても取り消さず、照合で保留にする
- 店が保留を支払い待ちに戻し、お客様が払い直したら、前の支払いは #78 の動きで返金する

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2027-01-02 15:18 | 1 | 計画承認。ブランチを作成 |
| 2027-01-02 15:32 | 2 | テストモードで確認: 取り消したフローは、カード画面・3DS・PayPay の画面のどれからも支払えない（課金なし、`canceled` のまま）。設計の前提は崩れない |
| 2027-01-02 15:32 | 2 | 実装後の確認: `flow-scenarios` 21 場面（HPOS 有効・無効で同じ、main との差は意図どおり）。管理画面の「再計算」と支払い画面をテストモードで確認（HPOS 有効・無効）。PHPUnit 986 件・PHPCS・PHPStan・lint:js・lint:css・build は green |
| 2027-01-02 15:53 | 3 | review-loop R1: 新規 Critical / High なし、Medium 4 件を修正、Low 5 件を backlog へ。ガード 20 件は外すとテストが落ちることを確認。PHPUnit 1009 件・PHPCS・PHPStan・`flow-scenarios` は green |
| 2027-01-02 16:00 | 3 | review-loop R2: APPROVE。R1 の 4 件は解消、新規 Critical / High なし。Medium 1 件（払い直しのとき、取り消しに応答が無いと前の支払いが返金されず通知も無い）を修正、Low 1 件を backlog へ。1c5ed93 で PHPUnit 1011 件・PHPCS・PHPStan・lint・`flow-scenarios` 21 場面 × HPOS 有効 / 無効が green |
| 2027-01-02 16:00 | 3 | 画面の確認は測り直し不要と判断: 測った cc2e241 から 1c5ed93 までに `src`・`readme.txt` の変更は無く、変わったのは管理者向けのメモ・メールの文言とサーバー側の判定だけ。足した文言の日本語訳は wp-env で出ることを確認 |
| 2027-01-02 16:01 | 4 | push（T=2027-01-02T07:00:48Z、HEAD fb794f9）、PR #118 を作成 |
| 2027-01-02 16:15 | 7 | G1: Codex は新規 0 件で収束。Copilot はスレッド 0 件、本文の指摘 1 件（本物の PAY.JP で未確認）。テストモードで 11 件を決済し、保留・再配信・返金・払い直し・無応答・オーソリを確認して問題なし。コードの変更なし |
| 2027-01-02 16:27 | 7 | G2: Copilot の新規 1 件（Medium。終わった決済のポーリングが注文を失敗にする）を 666c25f で修正。PHPUnit 1017 件・PHPCS・PHPStan・flow-scenarios は green |
| 2027-01-02 16:37 | 7 | G3: Copilot の新規 1 件（Copilot: High）は誤検知。WooCommerce のソースと実際の保存フック（HPOS 有効 / 無効）で確認し、保留。コードの変更なし |
| 2027-01-02 16:49 | 8 | 最終報告の前に届いたレビューは 1 件（19d0d4b、Copilot の自動レビュー。コードへの指摘なし、G3-1 を Copilot が解決済みにした）。CI green。最終報告を作成 |
