# dev-cycle 最終報告: fix/95-authorized-payment-method
## 開発内容
- タスク: #95（1.0.6、Medium）/ PR #116 https://github.com/shinobiashi/payjp-for-wc/pull/116
- 承認された計画: 手動売上で、店が決済方法を変えた注文が承認されたら PAY.JP に戻す。オーソリが残ったまま決済方法が PAY.JP 以外の注文は、完了で知らせ、キャンセルで取り消す

| sha | コミット |
|---|---|
| 9f719b7 | fix: Capture or void an authorization of an order with a changed payment method (#95) |
| 6418ac7 | docs: Record how an authorization and a changed payment method are handled (#95) |
| 6b93de3 | fix: Find an authorization without the transaction ID, and keep a later change (#95) |
| 0ba5418 | docs: Record review round 1 (#95) |
| 9ce82f3 | docs: Record review round 2 and refresh the translation references (#95) |
| 6171dc8 | fix: Keep a later change of the payment method in the poller and the return URL too (#95) |
| db15a12 | docs: record dev-cycle gate round 1 |

### 計画に無かった動き（要判断）
レビューの指摘への対応で足したもので、計画の承認には含まれていない。`docs/architecture.md` にも書いた。
1. **取引 ID が空の注文も「残ったオーソリ」の対象にした**（6b93de3）。計画では「取引 ID とフロー ID が一致する注文」だけだった。承認の前に開いた編集画面から保存すると、
   WooCommerce が取引 ID を空に書き戻し、通知も取り消しも漏れるため。代わりに、手動売上で始めて別の決済に変えた注文は、完了・キャンセルのときに PAY.JP への問い合わせが 1 回増える
2. **承認の後に店が変えた注文は、遅れて届いた Webhook などでは PAY.JP に戻さない**（6b93de3、6171dc8）。「承認されたら PAY.JP に戻す」の例外になる。戻すと、別の方法で受け取った注文まで
   売上確定されうるため

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Medium 3、Low 4 | 3 | 4 |
| R2 | 0（APPROVE） | - | - |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | - | - | 収束 |
| G1 | Copilot | 3 | 1 | 2 | 未収束 |
| G2 | Copilot | 0（見出しは「Needs a closer look」。`G2.md`） | - | - | 収束 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-1 | Copilot | Low（Copilot: High） | ポーリングが、承認の後に店が変えた決済方法を戻しうる | 6171dc8 | https://github.com/shinobiashi/payjp-for-wc/pull/116#discussion_r5119668569 |

### 修正しなかった指摘
スレッドは Copilot が自分で解決済みにした（コードは変えていない）。内容は backlog に残してある。
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G1-2 | Copilot | Low（Copilot: High） | 3 つの出来事が重なる必要があり、承認の前に変えた注文と見分けられない | https://github.com/shinobiashi/payjp-for-wc/pull/116#discussion_r5119668584 |
| G1-3 | Copilot | Low（Copilot: Medium） | #95 の前からの動きで、計画で範囲外とした。注文は Webhook が進める | https://github.com/shinobiashi/payjp-for-wc/pull/116#discussion_r5119668612 |

## 品質ゲート
- CI: green（https://github.com/shinobiashi/payjp-for-wc/actions/runs/53222123374 ）。CI にあるのは PHPCS・PHPStan・JS / CSS の lint だけ
- PHPUnit 923 件 OK（6171dc8、ローカルで実行。CI には含まれない）
- wp-env（WooCommerce 11.4.1、HPOS 有効・無効、6171dc8 のコード）で修正前後を比較。結果は PR 本文の表のとおり
- 確かめていないこと:
  - PAY.JP への送信はすべてスタブで、テストモードでの実際のオーソリ・売上確定・取り消しは行っていない
  - 編集画面からの保存は、WooCommerce の保存処理を直接動かした。ブラウザーの画面では操作していない
  - 承認の後の変更を戻さない判定は、Webhook の分だけ wp-env で確かめた。ポーリングと戻り URL の分は PHPUnit だけ
- 見た目: 対象外（画面は変わらない）

## readme・マニュアル
変更なし。External Services の「When called」は、注文の完了時・キャンセル時をすでに挙げている。マニュアル 7-7 の通知メールの説明も、今回の通知に当てはまる。changelog は 1.0.6 の bump PR で書く

## 次にできること（人間の判断）
- 「計画に無かった動き」2 件でよいかの確認
- backlog の 8 件（計画 3 件、R1 4 件、G1-2）の issue 化: `/backlog-issue`
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
