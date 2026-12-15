# dev-cycle 最終報告: fix/58-payable-status-filter

## 開発内容
- タスク: #58（支払い完了のガードを WooCommerce の支払いフィルターに合わせる。案 1）/ milestone v1.0.2
- PR: #59 https://github.com/shinobiashi/payjp-for-wc/pull/59
- 承認された計画:
  - 共通ヘルパー `Payjp_Settings::get_payable_statuses()` / `is_payable_status()` を足し、次の 3 経路で使う。
    - `handle_return()`
    - `payment_flow.succeeded` Webhook
    - `handle_scheduled_payment()`
  - `pending`・`failed`・`on-hold` は常に含める。
  - `cancelled`・`refunded`・`processing`・`completed`・`checkout-draft`・`trash` は常に除く。
  - オーソリの Webhook とポーリングは範囲外。
- コミット:
  - b3a2cb6 fix: accept the payable order statuses a store adds to both WooCommerce payment filters
  - 32ce1f4 docs: describe the payable status rules and record what #58 leaves out
  - db721e9 fix: do not complete an order twice in a store-added status（R1-1）
  - 66fcb0a test: cover the order status checks of handle_return()（R1-2）
  - 2192865 docs: record review-loop round 1 of #58
  - cb454ec docs: state where is_completed_by_flow() may be called and what it skips（R2-1・R2-2）
  - 9d82a2b docs: record the end of review-loop for #58
  - 7fbfb0f fix: do not charge a renewal already paid in a store-added status（G1-1・G1-2）
  - 6547bfd docs: record dev-cycle gate round 1
- 計画からの逸脱:
  - フィルターは `woocommerce_valid_order_statuses_for_payment` だけでなく、**両方のフィルター**の共通部分にしました（実装中に wp-env で発見し、人間判断で決定）。
    - `payment_complete()` は、`…_for_payment_complete` に無い状態の注文を何も変えません。
    - 片方だけで判定すると、課金済みの注文が未払いのまま残ります。
  - レビューで二重確定・二重課金の止め `is_completed_by_flow()` を足しました。戻りと Webhook は R1-1、更新は G1-1 です。
- 検証中の事故: wp-env のテストデータが一時的に変わりました。元に戻してあります（`dev-cycle.md` の Step 2）。

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Medium 2、差分外 2、Low 3 | 2 | 5 |
| R2 | 新規 Low 2（R1 の 2 件は解消、APPROVE） | 説明の誤り 1 | 1 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 1 | 1 | 0 | 未収束 |
| G1 | Copilot | 1 | 1 | 0 | 未収束 |
| G2 | Codex | 0 | — | — | 収束 |
| G2 | Copilot | 0 | — | — | 収束 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-1 | Codex | Medium | 支払い済みの更新注文への二重課金（ストアの足した状態） | 7fbfb0f | https://github.com/shinobiashi/payjp-for-wc/pull/59#discussion_r4923920955 |
| G1-2 | Copilot | Medium | 更新の拒否メモに両方のフィルターの条件を書く・訳の重なり | 7fbfb0f | https://github.com/shinobiashi/payjp-for-wc/pull/59#discussion_r4923925293 |

### 修正しなかった指摘（PR 上で未解決のまま残してある）
なし（ゲートの保留は 0 件）。review-loop で backlog に送ったものは PR 本文の「今回は直さない指摘」と `docs/review-backlog.md` にあります。特に **R1-X1（Medium）** は #56 と一緒に考える必要があります。カード・PayPay の `process_payment()` が状態を確かめずに課金するため、支払いのフィルターだけにある状態の注文は、課金されてから拒否されます。

## 品質ゲート
- CI: https://github.com/shinobiashi/payjp-for-wc/actions/runs/49458798142 green（6547bfd）
- 品質チェック: PHPUnit 247 件 green、PHPCS 0 件、PHPStan（level 5）エラーなし。新しい止める処理・ガードはミューテーションで CAUGHT
- 見た目: 対象外（表示に関わる変更なし）

## 次にできること（人間の判断）
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- 続けて #56（課金中・戻りの処理中にキャンセルされた注文の自動返金）。同じヘルパーを使います。R1-X1 もここで一緒に検討します
- Copilot の所感（Webhook・ポーリング・戻りの競合は人が確かめる）は、#56・#57 の範囲です
