# dev-cycle 最終報告: fix/76-subscription-payment-meta

## 開発内容
- タスク: #76 カードの削除・既定の変更で、定期購入のカードを本当に付け替える（1.0.4）
- PR: #81 https://github.com/shinobiashi/payjp-for-wc/pull/81
- 計画の要約: `woocommerce_subscription_payment_meta` で `_payjp_payment_method_id` を WCS に教え、管理画面・REST・一括変更で渡された値を検証する
- コミット:
  - `214e86b` fix: let WooCommerce Subscriptions replace the card of a subscription (#76)
  - `7bb4ea0` docs: describe how WooCommerce Subscriptions replaces the card (#76)
  - `bc069b2` fix: leave other currencies out of "use for all my subscriptions"
  - `3024ff4` / `e87feba` とこのコミット: レビューの記録
- 設計文書からの逸脱: なし。計画に無かった追加は R1-1 の修正（`leave_out_unsupported_currency()`）だけ

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Medium 1・Low 4・対象外 2（ほかに文書の誤り） | Medium 1 と文書の誤り | 6 |
| R2 | 文書の誤り 2（Low） | 2 | 0 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1（本文だけ） | 0（コードの修正は不要。検証を追加） | 0 | 未収束 |
| G2 | Copilot | 0（G1-1 の繰り返しだけ） | 0 | 0 | 収束 |

### 対応した指摘
| ID | bot | 重大度 | 内容 | 対応 |
|---|---|---|---|---|
| G1-1 | Copilot | 表示なし（Medium 相当と判断） | WCS の各版で実際の経路が未確認 | WCS 9.4.1 で 5 場面を流し、9.5.1 と同じ結果を確認。コードの変更なし |

### 修正しなかった指摘
bot の指摘には無い。review-loop の Low・対象外 6 件は `docs/review-backlog.md`（R1-L1〜L4、R1-X1、R1-X2）

## 品質ゲート
- CI（PHPCS・PHPStan・JS / CSS Lint）: `e87feba` で green
- 手元（`bc069b2`）: PHPCS・PHPStan 0 件、PHPUnit 366 件 OK、ミューテーション 22 件すべて検出（16 件は `214e86b`、6 件は R1-1 の修正）
- 実機（`bc069b2`、WC 11.4.1、WCS 9.5.1 と 9.4.1、PAY.JP は偽の応答）: 削除 → 更新、既定の変更、一括変更、管理画面、REST の 5 場面
- 見た目（`bc069b2`）: 定期購入の編集画面の差は、増えた入力欄だけ。ラベルとエラー文は日本語で出た。この画面の既存の E2E は無い
- 試していないもの: PAY.JP のテストモードでの実際の課金、WCS の CSV インポーター

## 次にできること（人間の判断）
- マージ（GitHub 上で人間が行う）。その後は `/post-merge`
- 1.0.4 のリリース時: 1.0.3 以前にすでに食い違った定期購入は自動では直らない（R1-X1）。changelog か Upgrade Notice に書くか決める
- backlog の issue 化: `/backlog-issue`
