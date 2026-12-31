# dev-cycle 最終報告: fix/110-store-status-alert

## 開発内容
- タスク: #110 ストアが足した状態にある支払い済みの注文が「反映されていない」と通知される問題（1.0.6）
- PR: #111 https://github.com/shinobiashi/payjp-for-wc/pull/111
- 計画の要約: 支払い待ちでない注文に `payment_flow.succeeded` が届いたら、通知の前に取引 ID がこのフローかを見る。`cancelled` などの閉じた注文は今までどおり通知する。
  同じ注文に届くオーソリの再配信の誤通知と、遅れた `payment_failed` が注文を `failed` に戻す件も、wp-env で再現したので一緒に直した
- 計画からの逸脱: なし
- 残る制限: 従来の保存方式で保存が 2 秒より長く止まる店では、正常な注文を通知しうる（#94 と同じ）

| sha | メッセージ |
|---|---|
| d573f0e | fix: Do not report a paid order in a store status as not reflected (#110) |
| ffce749 | test: Cover payable store statuses and correct the notes on closed orders (#110) |

ほかは `docs:` コミット。

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Medium 1・Low 3・対象外 3 | 4 | 3（対象外の 3 件） |
| R2 | Low 1（文書） | 1 | 0（APPROVE） |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 0 | 1 | 未収束 |
| G2 | Copilot | 1 | 0 | 1 | 未収束 |
| G3 | Copilot | 1 | 0 | 1 | 上限 |

### 修正した指摘
なし（PR 後のコードの変更なし）

### 修正しなかった指摘
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G1-1 | Copilot | Low | PAY.JP のテストモードの実際の通信が未確認。PR 本文の「確認していないこと」と同じ | レビュー本文のみ |
| G2-1 | Copilot | Low（Copilot: High） | メタのフロー ID を先に見る案。誤検知。メタは支払いを始めただけで書かれるので、残っているオーソリを知らせられなくなる（コピーで確認） | https://github.com/shinobiashi/payjp-for-wc/pull/111#discussion_r5107587674 （未解決のまま） |
| G3-1 | Copilot | Low | 店が `cancelled` などを支払い済みの状態に足した場合。この変更の前からの動き。backlog に送った | レビュー本文のみ |

## この変更の前からある問題（backlog。未起票）
- **R1-X1（High）**: HPOS が無効で、独自の状態へ確定する店では、確定の途中に戻り URL が重なると、正しい入金を全額返金する（wp-env で返金の送信を確認。ポーリングはコードを読んだ結果）
- **R1-X2（Medium）**: 同じ設定の店（保存方式によらない）では、Webhook が先に確定すると、戻ってきたお客様に「This order can no longer be paid.」が出る（wp-env で確認）
- **R1-X3（Medium）**: `refunded` の注文、別の方法で支払われて独自の状態にある注文などが、遅れた `payment_failed` で `failed` になる（モックで確認）

## 品質ゲート
- CI: green（928f51e）https://github.com/shinobiashi/payjp-for-wc/actions/runs/52935402196
- 品質チェック（ffce749。以後コードの変更なし）: PHPCS 0・PHPStan 0・PHPUnit 745 件。判定を 13 か所で 1 つずつ壊すと、すべてテストが失敗
- wp-env（ffce749 と同じコード。WC 11.4.1、PAY.JP への送信は差し替え）: 16 場面を HPOS と従来の保存方式で流し、狙った 7 場面だけが変わった。
  確定と Webhook の重なり（保存を 0.8 秒止める。d573f0e で測定。以後のコードの変更はコメントだけ）でも通知なし
- 見た目: 対象外（画面・文言の変更なし）
- `docs/review-checklist.md` の 10 項目: 差分に照らして問題なし
- wp-env の後始末: 検証用の注文と一時ファイルは削除済み
- 確認していないこと: PAY.JP のテストモードとの実際の Webhook の配信・再送

## 次にできること（人間の判断）
- PR #111 のマージ（GitHub 上で人間が行う）→ `/post-merge`
- backlog の issue 化: `/backlog-issue`（R1-X1 は返金が起きるので先に）
