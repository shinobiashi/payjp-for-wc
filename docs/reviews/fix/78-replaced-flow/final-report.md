# dev-cycle 最終報告: fix/78-replaced-flow

## 開発内容
- タスク: #78 差し替えた Payment Flow が後から成功したときの処理（1.0.6）/ PR #103 https://github.com/shinobiashi/payjp-for-wc/pull/103
- 計画の要約: 支払いのやり直し・切り替えで使わなくなったフローを注文に記録して取り消し、後から成功したら全額返金して知らせる

- `1cf3741` fix: cancel a replaced Payment Flow, and refund it if it succeeds later (#78)
- `b660544` chore: update translations and the External Services disclosure (#78)
- `262d328` docs: describe how replaced Payment Flows are handled (#78)
- `eb00021` fix: read the order again before a new flow replaces the current one (#78)
- `a964c13` fix: report a payment that an order can no longer reach (#78)
- `e2c47dd` docs: record the review of replaced Payment Flows (#78)
- `68f6ac2` fix: refund a replaced authorization that is captured after the alert (#78)
- `7230cf3` docs: record dev-cycle gate round 1 (#78)
- `d2fe552` fix: report a replaced authorization when its secret key is missing (#78)
- `308da6d` docs: record dev-cycle gate round 2 (#78)
- `48384db` fix: do not complete an order with a flow it has moved on from (#78)
- `b964c46` docs: record dev-cycle gate round 3 (#78)

### 計画からの逸脱
- 新しいクラス `Payjp_Replaced_Flow` に、4 つの経路で共用する処理をまとめた
- WCS が定期購入・更新注文へ写すメタから、フロー ID と client secret を外した。写されたままだと、親注文の決済を返金しえた
- フローを作った後に注文を読み直す `start_flow()` を足した（R1-1・R1-2）

### 判断が要る点
仮売上で `processing` になった注文を店が `pending` に戻し、お客様が支払いをやり直した後、前のフローが売上確定された場合の扱いが、
注文によって分かれる（backlog の「最終-1」）。

| 注文 | 前のフロー | 結果 |
|---|---|---|
| 支払日がある（通常の商品） | 記録も取り消しもしない | 注文は前のフローで完了し、新しいフローが開いたまま残る |
| 支払日が無い（ダウンロード商品だけ） | 記録して取り消す | 前のフローを返金して知らせ、注文は新しい支払いを待つ |

上は「一度注文を確定したフローには触らない」という計画の決定のとおり。どちらもテストモードで確認した。

## review-loop(PR 前)
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | High 1・Medium 2・Low 4・対象外 1 | 3 | 5 |
| R2（APPROVE） | Medium 1・Low 4 | 2 | 3 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 1 | 1 | 0 | 未収束 |
| G1 | Copilot | 3 | 2 | 1 | 未収束 |
| G2 | Codex | 0 | 0 | 0 | 収束 |
| G2 | Copilot | 1 | 1 | 0 | 未収束 |
| G3 | Copilot | 1 | 1 | 0 | 上限 |
| G3（依頼していないレビュー 2 回） | Copilot | 5 | 0 | 5 | 上限 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-1 | Codex | High | 取り消せなかった仮売上を知らせた後に売上確定されると、返金されない | 68f6ac2 | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5087658201 |
| G1-2 | Copilot | High | G1-1 と同じ | 68f6ac2 | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5087673167 |
| G1-3 | Copilot | Medium | 取り消し中に前の決済で確定した注文を知らせない | 68f6ac2 | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5087673257 |
| G2-1 | Copilot | Medium | 秘密鍵が無いと、残った仮売上を知らせない | d2fe552 | https://github.com/shinobiashi/payjp-for-wc/pull/103#pullrequestreview-6547362293 |
| G3-1 | Copilot | Medium | 使わなくなったフローで注文を確定することがある | 48384db | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5087958623 |

### 修正しなかった指摘(PR 上で未解決のまま残してある)
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G1-4 | Copilot | Low（Copilot: High） | 重なるのは読み直しから保存までの短い間だけで、上書きされたフローを払う場面はほぼ無い | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5087673332 |
| G3-2 | Copilot | Low（Copilot: High） | 返金の後・記録の前にプロセスごと落ちた場合だけ。R1-L1 と同じ | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5088117969 |
| G3-3 | Copilot | Low（Copilot: High） | 支払い済みの親注文には取引 ID が入るので、返金する経路は無い | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5088202679 |
| G3-4 | Copilot | Low（Copilot: High） | 再現したが、新しいフローが成功すれば進む。この PR の前からの動き | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5088202760 |
| G3-5 | Copilot | Medium（Copilot: High） | 差分範囲外。計画外-1 として記録済み（1.0.5 までに写されたフロー ID） | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5088202814 |
| G3-6 | Copilot | 誤検知 | 新しいフロー ID は `$flow_meta` で保存している | https://github.com/shinobiashi/payjp-for-wc/pull/103#discussion_r5088202880 |

## 品質ゲート
- CI: https://github.com/shinobiashi/payjp-for-wc/actions/runs/52559772359 green（b964c46）
- 品質チェック（48384db）: PHPCS 0、PHPStan 0、PHPUnit 649 件
- 実フロー（48384db。wp-env と PAY.JP のテストモード）: 10 場面すべて成功。使ったフローは返金か取り消し済み、注文の残り 0
- 見た目: 対象外（変わる表示は注文メモとメールの文面だけ。日本語で出ることは確認）
- モックだけで確認: 知らせた後の仮売上の売上確定（G1-1）、秘密鍵が無い場面（G2-1）
- 確認していない: PayPay の画面でお客様が承認する操作

## 次にできること(人間の判断)
- マージ → `/post-merge`
- backlog の R1-X1（Medium。order-pay でほかの決済を選ぶと PAY.JP に戻る。この PR の前からの問題）の issue 化: `/backlog-issue R1-X1`
- backlog の計画外-1（Medium。1.0.5 までに WCS が写したフロー ID で、更新注文が親注文の決済に触りうる）の issue 化: `/backlog-issue 計画外-1`
- 保留分の修正: `/dev-cycle fix G1-4 G3-2 G3-4`
