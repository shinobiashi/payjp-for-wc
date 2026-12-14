# dev-cycle 最終報告: fix/53-renewal-status-guard

## 開発内容
- タスク: issue #53 定期購入の更新で、課金・完了の前に注文ステータスを確かめる(milestone v1.0.2)
- PR: #55 https://github.com/shinobiashi/payjp-for-wc/pull/55
- 承認された計画の要約:
  - `Payjp_Subscriptions::handle_scheduled_payment()` の先頭に許可リスト(pending / failed / on-hold)のガードを置く。$0 の分岐・通貨の確認・PAY.JP へのリクエストより前
  - 拒否した注文にはメモだけを残し、状態は変えない
  - 単体テスト、`languages/` の更新、`docs/architecture.md` への 1 段落
  - 範囲外の 2 件(課金中のキャンセルの競合、独自の支払い待ちの状態)は backlog に送る
- コミット:

| sha | メッセージ |
|---|---|
| 206aacc | fix: check the order status before charging and completing a subscription renewal |
| 0dc4f7e | docs: describe the renewal status check and record what it leaves out |
| fb5de23 | docs: state when WooCommerce Subscriptions records and retries a failed renewal |
| 71defe6 | docs: record the review-loop R1 of the renewal status check |
| 586d2ad | docs: record the review-loop R2 of the renewal status check |
| 14d91e1 | ci: raise the PHPStan memory limit to 2G |
| 9dc8d90 | docs: record dev-cycle gate round 1 |

- 設計ドキュメントからの逸脱: なし(`docs/architecture.md` には既存の規則に更新の経路の説明を足しただけ。計画の承認時に合意済み)
- 計画外の変更: CI の PHPStan のメモリ上限を 1G → 2G(14d91e1)
  - CI で並列ワーカーがメモリ不足で 2 回落ちた。main の版でもピークは約 1029MB で、上限すれすれだった
  - ユーザーに確認したうえで、この PR で ci.yml・CLAUDE.md・README.md・README-JA.md・release-version スキルを揃えた
  - release-version スキルの変更は Obsidian のノートにも反映した

## review-loop(PR 前)
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Critical/High/Medium 0・Low 1・対象外 1(独立サブエージェント併用) | 1(R1-L1: WCS の記録・リトライの条件を無条件に書いていた説明。この PR が書いた文なので修正) | 1(R1-X1: 更新の課金に Idempotency-Key なし) |
| R2 | 0 | 0 | 0 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 0 | 1 | 未収束 |
| G2 | Copilot | 0(本文は既出の 2 件のみ) | 0 | 0 | 収束 |

### 修正した指摘
なし

### 修正しなかった指摘(PR 上で未解決のまま残してある)
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G1-1 | Copilot | Medium(Copilot は High) | 課金中にキャンセルされる競合。修正前からある競合で、この PR は窓を狭めた。既存の `handle_return()` も同じ形。承認済みの計画で backlog に残すと決めた範囲(backlog `fix/53-renewal-status-guard` X1 に追記) | https://github.com/shinobiashi/payjp-for-wc/pull/55#discussion_r4921366942 |

## 品質ゲート
- CI: https://github.com/shinobiashi/payjp-for-wc/actions/runs/49421041417 green(9dc8d90)
- 品質チェック: PHPCS 0 件・PHPStan 0 件・PHPUnit 201 件 green
- 実機(wp-env、WooCommerce 11.3.2 + WooCommerce Subscriptions 9.4.1、api.pay.jp を遮断):
  - キャンセル済みの更新注文はガードで止まり、PAY.JP への通信は 0 件
  - failed の更新注文は、管理者リトライからガードを通る
  - 修正前の版では、キャンセル済みの注文が 0 円の分岐で `processing` に戻ることを再現した
- 見た目: 対象外(表示に関わらない変更)

## 次にできること(人間の判断)
- G1-1(課金中のキャンセルの競合)を直す場合: backlog X1 を issue にする。`handle_return()` と合わせて、課金成功後に読み直し、払えない状態なら自動返金と通知に回す設計を検討する
- R1-X1(更新の課金の Idempotency-Key)・X2(独自の支払い待ちの状態)も、issue にするかを判断する
- マージ(GitHub 上で人間が行う)→ マージ後は `/post-merge`
  - CLAUDE.md の PHPStan の手順は 2G に変わった。memory の「Post-Code Review」も 1G のままなら揃える
