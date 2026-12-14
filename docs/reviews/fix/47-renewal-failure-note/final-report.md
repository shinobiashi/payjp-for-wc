# dev-cycle 最終報告: fix/47-renewal-failure-note

## 開発内容
- タスク: issue #47 管理者が失敗済みの更新を再試行したときも失敗理由の注文メモを残す（backlog の issue-41 検証 V1）
- PR: #51 https://github.com/shinobiashi/payjp-for-wc/pull/51
- 承認された計画の要約:
  - `Payjp_Subscriptions::handle_scheduled_payment()` の失敗 6 分岐（JPY 以外 / 定期購入なし / 保存済みカードなし / カードが使えない / Payment Flow のリクエスト失敗 / フローが succeeded でない）を private ヘルパー `fail_renewal()` に通す
  - 更新注文がすでに `failed` なら `add_order_note()` でメモだけ足し、それ以外は従来どおり `update_status( 'failed', $note )`
  - 文言は変えない（`languages/` の更新なし）。6 分岐 × `failed` / `pending` の単体テスト。backlog の issue-41 V1 を更新。USD の分岐で実機確認
- コミット:
  - f22aab2 fix: keep the failure note when an admin retries a failed renewal
  - cb0c87a docs: mark the admin retry note finding as fixed in the backlog
  - e1d4c4c docs: describe how WCS sees a failed renewal in fail_renewal()
  - bd4b26f docs: record review-loop round 1 for #47
  - b36b2cf docs: record review-loop round 2 for #47
  - 1d82fb1 docs: record dev-cycle progress for #47
  - 7c743d4 docs: record dev-cycle gate round 1
  - （この報告の記録コミット）
- 設計ドキュメントからの逸脱: なし

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Critical/High/Medium 0、Low 3、対象外 3（独立サブエージェント併用） | 1（R1-L1: 新しく書いた DocBlock の事実誤認。Low だが修正） | 5（R1-L2・L3・X1・X2・X3） |
| R2 | 新規 0（R1-L1 解消） | 0 | 0 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Copilot | 0（Approval recommended） | 0 | 0 | 収束 |
| G1 | Codex | 0（Didn't find any major issues） | 0 | 0 | 収束 |

### 修正した指摘
なし（ゲートでの指摘なし）

### 修正しなかった指摘（PR 上で未解決のまま残してある）
なし

## 品質ゲート
- CI: https://github.com/shinobiashi/payjp-for-wc/actions/runs/49252395032 green（1d82fb1）
- 品質チェック: PHPCS 0 件 / PHPStan 0 件 / PHPUnit 186 件 green。新テスト 13 件は修正前のコードでは `failed` の 7 件が落ちる
- 実機（wp-env、WooCommerce 11.3.2 + WooCommerce Subscriptions 9.4.1、PAY.JP テストモード、api.pay.jp は記録して遮断）:
  - 管理者の再試行（`woocommerce_order_action_wcs_retry_renewal_payment`、USD の更新 #93）: WCS のメモの後に PAY.JP の JPY のメモが残る。`failed` のまま、PAY.JP への通信 0 件
  - 自動リトライ（リトライ有効、定期購入 #79 を一時 USD）: 更新 #96 が `pending` → `failed` でメモ 1 件、`woocommerce_order_status_failed` と `woocommerce_subscription_renewal_payment_failed` が各 1 回、次のリトライが予約される。`..._payment_retry` でも同じ。PAY.JP への通信 0 件
  - 確認後に #79（active・JPY・次回支払日不変）とリトライ設定（no）を戻した。#96 は #93 / #94 と同じく `failed` で残した
- 見た目: 対象外（表示に関わらない変更）

## 次にできること（人間の判断）
- backlog に送った Low 5 件（`docs/review-backlog.md` の `fix/47-renewal-failure-note` の行）を直すかどうか。特に R1-X1（クラス DocBlock と末尾コメントの「`woocommerce_order_status_failed` で WCS がリトライする」という既存の誤り）と R1-X2（更新の `payment_complete()` にルール 5 のガードが無い）
- 「未確認」の bot は無いので、`fix-copilot-review` での再確認は不要
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
