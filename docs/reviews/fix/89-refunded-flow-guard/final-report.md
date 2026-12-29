# dev-cycle 最終報告: fix/89-refunded-flow-guard
## 開発内容
- #89 返金済みの決済で注文を確定しない / PR #97 https://github.com/shinobiashi/payjp-for-wc/pull/97
- 返金 ID ごとの金額を注文に記録し、全額返金済みのフローでは Webhook・戻り URL・ポーリングのどれでも確定しない。返金の Webhook を実際のイベント名（`payment_refund.created` / `.completed`）に合わせた
- コミット（コード）: ebe90c4 本体 / bbf4fe9 G1-1 / f0e64f1 G2-1。ほかは文書
- 設計ドキュメントからの逸脱: なし

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1（APPROVE） | Low 3、範囲外 3 | 1（文書） | 5 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 1 | 0 | 未収束 |
| G2 | Copilot | 1 | 1 | 0 | 未収束 |
| G3 | Copilot | 0 | 0 | 0 | 収束 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-1 | Copilot | Medium | 金額の読めない返金イベントを処理済みにすると、後の正しいイベントを飛ばす | bbf4fe9 | https://github.com/shinobiashi/payjp-for-wc/pull/97#discussion_r5082598954 |
| G2-1 | Copilot | Low（bot の表示は High） | 全額返金の応答に金額が無いと、変わりうる注文の合計を記録する | f0e64f1 | https://github.com/shinobiashi/payjp-for-wc/pull/97#discussion_r5082671881 |

### 修正しなかった指摘
bot の指摘はなし。review-loop から backlog に送ったもの: R1-X1（High、#98）、R1-X2（Medium、#99）、R1-X3・R1-L1・R1-L2（Low）

## 品質ゲート
- CI: 43e9bb3 で green（PHPCS・PHPStan・JS / CSS lint。PHPUnit は CI に無い）
- f0e64f1 のコードで PHPUnit 529 件、PHPCS・PHPStan 0 件、ミューテーション 26 件すべて検出
- wp-env（WC 11.4.1）とテストモードの実際の決済・イベントで、main と f0e64f1 のコードを比較（PR 本文の表）
- 見た目: 対象外（注文メモ 1 件と既存の通知だけ）
- 未確認: PAY.JP ダッシュボードからの返金のイベント（用意したテスト決済は API で返金した）、Webhook で配信される本文そのもの、PayPay の実際の決済

## 次にできること（人間の判断）
- マージ → `/post-merge`
- #98（¥0 の返金が全額返金になる）の修正。1.0.5
- #99（手動売上で、返金・取り消し済みの注文が `processing` になる）の修正。1.0.5
