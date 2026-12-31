# dev-cycle 最終報告: fix/112-store-status-refund
## 開発内容
- #112 独自の状態へ確定する店で、正しい入金が返金される問題を直す / PR #113 https://github.com/shinobiashi/payjp-for-wc/pull/113（マイルストーン 1.0.6）
- 戻り URL・ポーリング: 独自の状態の注文は、待って読み直した後の取引 ID で決める。違えば返金も取り消しもせず、店に知らせる
- 戻り URL の最初の判定: Webhook が先に確定した注文は、エラーでなく注文完了ページへ送る
- 更新の課金: 同じ返金が再現したので一緒に直した（HPOS が無効なら、独自の状態を使わない店でも起きた）
- コミット（コード）: 091d3b9 本体 / c132858 R1 / 37ff753 G1 / 3b70200 G2。ほかは文書
- 設計ドキュメントからの逸脱: #56 の「ストアの足した状態の注文は返金する」を「返金せず知らせる」に変えた（2026-12-31 にユーザーが決定）。文書も直した

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1（APPROVE） | Medium 2、Low 4、範囲外 2 | 4（Medium 2・Low 2） | 4 |
| R2（APPROVE） | Low 1 | 0 | 1 |

R1-L2 と R2-L1 は、後で G1 で直した。

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 1 | 1 | 0 | 未収束 |
| G1 | Copilot | 1 | 1 | 0 | 未収束 |
| G2 | Codex | 0 | 0 | 0 | 収束（220200a を見た。G2 の修正 3b70200 は見ていない） |
| G2 | Copilot | 2 | 2 | 0 | 未収束 |
| G3 | Copilot | 1（後から 1） | 0 | 2 | 上限 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-1 | Codex | Medium | 更新の課金で、フロー ID が一致すると別の決済を上書きしうる | 37ff753 | https://github.com/shinobiashi/payjp-for-wc/pull/113#discussion_r5109810955 |
| G1-2 | Copilot | Medium | 反映されていない課金を「確定済み」と扱い、店に知らせない | 37ff753 | https://github.com/shinobiashi/payjp-for-wc/pull/113#discussion_r5109825670 |
| G2-1 | Copilot | Medium | 開き直した更新注文を課金の間に閉じると、返金されない（G1 の修正で入った） | 3b70200 | https://github.com/shinobiashi/payjp-for-wc/pull/113#discussion_r5109959611 |
| G2-2 | Copilot | Medium | 両方の支払いフィルターに入る状態で、待たずに二度目の確定をする | 3b70200 | https://github.com/shinobiashi/payjp-for-wc/pull/113#discussion_r5109959679 |

### 修正しなかった指摘
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G3-1 | Copilot | Low（Copilot: High） | 保存が 2 秒より長く止まると `payment_complete()` が 2 回走りうる。影響は完了フックの重複だけで、main と同じ動き。止めると、1 つ目の呼び出しが落ちた注文が入金済みのまま未払いで残り、再試行でもう一度課金される | https://github.com/shinobiashi/payjp-for-wc/pull/113#discussion_r5110096279（Copilot が自分で解決済みにした） |
| G3-2 | Copilot | Low | 同じ支払いの通知が同時に走ると 2 回になりうる。既知（backlog の #94 G1-1） | 本文だけ: https://github.com/shinobiashi/payjp-for-wc/pull/113#pullrequestreview-6575487472 |

## 品質ゲート
- CI: 66076b3 で green（PHPCS・PHPStan・JS / CSS lint。PHPUnit は CI に無い）
- 3b70200 のコードで PHPUnit 822 件、PHPCS・PHPStan 0 件。足した判定を 1 つずつ壊すと、どれもテストが落ちる
- wp-env（WC 11.4.1、WCS 9.5.1。PAY.JP への送信は差し替え）: 更新の課金は 3b70200、戻り URL・ポーリングは 091d3b9 で測った（その後、この 2 つのコードは変えていない）
- 見た目: 対象外（CSS・JS・画面の文言の変更なし）
- 未確認: PAY.JP の実際の決済と配信。G3-1 の場面は、コードを読んだだけで実測していない

## 次にできること（人間の判断）
- マージ → `/post-merge`
- backlog の起票（`/backlog-issue`）: 優先は R1-X1（使わなくなったフローの返金にも、保存の途中の注文を待たない同じ形が残る。Medium）と R1-X2（最初の判定で、店が手で移した注文にエラーが出る。Medium）
