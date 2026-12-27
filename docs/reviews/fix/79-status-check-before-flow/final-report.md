# dev-cycle 最終報告: fix/79-status-check-before-flow
## 開発内容
- タスク: #79 PAY.JP へ送る前に注文の状態を確かめる（1.0.4） / PR #91 https://github.com/shinobiashi/payjp-for-wc/pull/91
- 計画: 支払えない状態の注文を課金の前に止める。支払い済みの注文の二度払いも止める（決定 B）
- 計画への追加（ユーザー承認）: 支払い済みの注文では、カードと PayPay の切り替えを巻き戻す
- コミット: 363cd3f（修正）、7a3a354（R1 の修正）、a0ae0c5（R2 の修正）、6d61258・56d46e4（記録）
- 設計ドキュメントからの逸脱: なし（`docs/architecture.md` に追記）

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Medium 2、Low 5 | Medium 1、Low 2 | 4（Medium 1 は差分より前から） |
| R2 | Low 3 | Low 3 | 0 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 0 | 1 | 未収束 |
| G2 | Copilot | 0 | 0 | 0 | 収束 |

### 修正した指摘
なし

### 修正しなかった指摘（PR 上で未解決のまま残してある）
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G1-1 | Copilot | Low | 断る動作と表示は正しく、違うのはデバッグログの 1 項目だけ | https://github.com/shinobiashi/payjp-for-wc/pull/91#discussion_r5065841158 |

## 残る制約（backlog）
- R1-1（Low）: 支払い済みの注文を他社の決済に切り替えてやめ、PAY.JP を選び直すと、二度目の課金を止められない
- R1-L3（Low）: WC 9.0 の Store API では、支払い済みの注文への二度目の課金を止められない（9.1〜9.9 は未確認。10.0.0 と 11.4.1 では起きない）
- R1-X1（Medium、前から）: `WC()->session` が無い経路で PAY.JP の注文の支払い方法を変えると、致命的エラーになりうる
- R1-X2（Low、前から）: フローを作った後に支払えない状態へ移った注文でも、支払いのウィジェットが出る

## 品質ゲート
- CI: https://github.com/shinobiashi/payjp-for-wc/actions/runs/52097643663 green（56d46e4）
- 品質チェック（a0ae0c5）: PHPCS・PHPStan 0 件、PHPUnit 454 件、ミューテーション 15 件すべて検出
- wp-env（a0ae0c5 と同じコード。WC 11.4.1、PAY.JP への通信は差し替え）: 止める注文は送信 0 件、支払える注文の結果は main と同じ。PAY.JP への実際の課金は行っていない
- 見た目: 対象外（表示の変更なし）
