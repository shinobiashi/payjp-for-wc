# dev-cycle 最終報告: fix/94-paid-order-late-success

## 開発内容
- タスク: #94 別の方法で支払い済みの注文に PAY.JP の支払いが成功しても、店に知らされない問題（1.0.6）
- PR: #109 https://github.com/shinobiashi/payjp-for-wc/pull/109
- 計画の要約: 支払い済みの注文に `payment_flow.succeeded` が届き、取引 ID がこのフローでなければ、注文メモと管理者メールで知らせる。自動では返金しない。
  店が決済方法を変えた時点でフローを取り消すかは #95 で決める
- 計画からの変更: 従来の保存方式（HPOS 無効）で 2 秒待つ条件を、「取引 ID が空」から「取引 ID がこのフローでない」に広げた（R1-1）
- 残る制限: 従来の保存方式で保存が 2 秒より長く止まる店では、正常な注文を通知しうる。取引 ID にこのフローが残ったまま別の方法で支払い済みにした注文は通知しない。
  同じイベントが同時に処理されると通知が 2 回になりうる。Webhook が届かない店では知らせられない

| sha | メッセージ |
|---|---|
| 885b3d1 | fix: Alert the store when a payment succeeds for an order paid without it (#94) |
| 2b5f79b | fix: Do not alert while a reopened order is being completed (#94) |

ほかは `docs:` コミット。

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Medium 1・Low 5・対象外 2 | 5 | 2（対象外の 2 件。R1-L5 は直さず、backlog にも送らない） |
| R2 | Low 1（CLAUDE.md の説明） | 1 | 0（APPROVE） |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 0 | 1 | 未収束 |
| G2 | Copilot | 1 | 0 | 1 | 未収束 |
| G3 | Copilot | 0 | 0 | 0 | 収束 |

### 修正しなかった指摘
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G1-1 | Copilot | Low（Copilot: Medium） | 同時の配信で通知が 2 回になりうる。#23 からの仕組みで、増えるのはメモとメールだけ。backlog に送った | https://github.com/shinobiashi/payjp-for-wc/pull/109#discussion_r5100254642 （Copilot が自分で Resolve した） |
| G2-1 | Copilot | Low | PAY.JP との実際の配信が未確認。応答期限（10 秒）と再送（3 分間隔、最大 3 回）は公式ガイドで確かめて文書に書いた | レビュー本文のみ |

## 品質ゲート
- CI: green（81bafa6）https://github.com/shinobiashi/payjp-for-wc/actions/runs/52791247511
- 品質チェック（2b5f79b。以後コードの変更なし）: PHPCS 0・PHPStan 0・PHPUnit 716 件。判定を 13 か所で 1 つずつ壊すと 12 か所でテストが失敗。残る 1 か所は、不要なときも 2 秒待つだけで結果は同じ
- wp-env（2b5f79b。WC 11.4.1、PAY.JP への送信は差し替え）: 12 場面を HPOS と従来の保存方式で流し、別の方法で支払い済みの 6 場面だけが「通知なし」から「メモ 1・メール 1」に変わった。
  戻り URL の確定との重なり（保存を 0.8 秒止める。開き直した注文を含む）では、どちらも通知なし
- 見た目: 画面の変更なし。メモとメールの日本語訳が出ることを同じ版で確認
- `docs/review-checklist.md` の 10 項目: 差分に照らして問題なし
- wp-env の後始末: 検証用の注文・商品は削除済み。それらを作ったときの予約アクション（商品属性の更新 168 件、WCS の集計 2 件）が実行待ちで残っている
- 確認していないこと: PAY.JP のテストモードとの実際の Webhook の配信・再送

## 次にできること（人間の判断）
- PR #109 のマージ（GitHub 上で人間が行う）→ `/post-merge`
- 公開環境のテストモードで実際の Webhook を確かめるなら: PayPay かカードの支払い画面を開いたまま、管理画面でその注文を代金引換の `processing` に変え、支払いを終えて、メモとメールが 1 回だけ届くかを見る
- backlog に送った 3 件（R1-X1・R1-X2・G1-1）の issue 化: `/backlog-issue`
