# dev-cycle 状態: fix/78-replaced-flow
- CI: あり（GitHub Actions）
- 記録: docs/reviews/fix/78-replaced-flow/
- タスク: #78 差し替えた Payment Flow が後から成功したときの処理（1.0.6）。`auto-commit`
- 開始: 2026-12-29
- PR: #103 https://github.com/shinobiashi/payjp-for-wc/pull/103
- 現在のステップ: 完了（マージ待ち）
- Copilot: 依頼 3 回 / 上限
- Codex: 依頼 2 回 / 収束（G2 で新規 0 件）

## 計画の要点（2026-12-29 承認）
- 古いフロー ID を `_payjp_replaced_flow_id` に残し、新しいフローの保存の後に PAY.JP で取り消す。失敗しても新しい支払いは止めない
- 差し替えたフローが成功したら全額返金し、注文メモとメールで知らせる。Webhook・戻り・ポーリング・取り消し失敗の 4 経路で共用する
- 一度注文を確定したフローは対象外。やり直した時点で成功済みなら、返金して新しい支払いへ進む
- 差し替えたフローのオーソリは自動で取り消して注文メモを残す。メールは取り消せなかったときだけ
- 普通に取り消せたときは注文メモを残さない

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-29 | 1 | 計画承認 |
| 2026-12-29 | 2 | テストモードで確認: 支払い前のフローはカード・PayPay とも取り消せる。取り消せるのは `requires_payment_method`・`requires_confirmation`・`requires_capture`・`requires_action` だけで、それ以外は 400。届くイベントは `payment_flow.canceled` だけ |
| 2026-12-29 | 2 | 計画に無い追加: WCS が注文のメタを定期購入と更新注文へ写すため、親注文の支払い済みフローを更新で「差し替え済み」とみなして返金しうることが分かった。`belongs_to_another_order()`（既存のコピー）と `leave_out_of_copies()`（新しいコピー。フロー ID と client secret も外す）で止めた。新しいファイル `class-payjp-replaced-flow.php` も計画の一覧には無い |
| 2026-12-29 | 2 | 品質チェック green（PHPCS 0・PHPStan 0・PHPUnit 633 件）。呼び出し箇所と条件 24 か所を 1 つずつ壊すと 23 か所でテストが失敗。残る 1 か所（今のフローは返金しない）には直接のテストを足した |
| 2026-12-29 | 2 | wp-env（WC 11.4.1・WCS 9.5.1・HPOS・テストモード）で実フローを確認: やり直し・決済方法の切り替え・やり直す前に成功していたフロー・後からの成功（Webhook の再送 2 回目は何もしない）・仮売上・更新注文。注文メモとメールの件名は日本語で出た。使ったフローは返金か取り消し済み、テスト注文は削除済み。お客様が PayPay の画面で支払う操作そのものは行っていない |
| 2026-12-30 | 3 | review-loop: R1 は High 1・Medium 2 を修正（Low 4・対象外 1 は backlog）。R2 で APPROVE。Medium 1・Low 1 も修正（Low 3 は backlog） |
| 2026-12-30 | 3 | 最終の測定（a964c13）: PHPCS 0・PHPStan 0・PHPUnit 646 件。wp-env のテストモードで 9 場面すべて成功（使ったフローは取り消し 14・返金 3、注文の残り 0）。新しいメモとメールの件名は日本語で出た。変わる表示は注文メモとメールだけで、画面のレイアウトの変更は無い |
| 2026-12-30 | 7 | G1: 新規 4 件（Codex 1・Copilot 3）。3 件を修正（68f6ac2）、1 件（Low）は保留して backlog。PHPUnit 647 件、wp-env の 9 場面すべて成功 |
| 2026-12-30 | 7 | G2: Codex は 0 件で収束。Copilot は本文で 1 件（Medium）、修正（d2fe552）。PHPUnit 647 件、wp-env の 9 場面すべて成功 |
| 2026-12-30 | 7 | G3: Copilot 1 件（Medium）、修正（48384db）。依頼は上限。PHPUnit 649 件、wp-env の 10 場面すべて成功 |
| 2026-12-30 | 8 | 依頼していない Copilot のレビュー 1 件は R1-L1 と同じで保留。最終報告を作成 |
