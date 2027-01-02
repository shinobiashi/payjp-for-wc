# dev-cycle 最終報告: fix/74-flow-amount-check

## 開発内容
- タスク: #74 決済の金額・通貨を、確定の前に注文と照合する（1.0.6）/ PR #118 https://github.com/shinobiashi/payjp-for-wc/pull/118
- 承認された計画: 未払いの注文の合計が変わったら古い金額の決済を取り消す。それでも届いた支払いは確定の直前に照合し、違えば返金せず保留にして店に知らせる。古い支払い画面のお客様には案内を出す
- 計画からの逸脱: 照合と保留の処理を 1 つの新しいクラス `Payjp_Flow_Amount` にまとめた。操作マニュアル 07 に保留の注文の扱いを 1 行足した

| コミット | 内容 |
|---|---|
| cc2e241 | 照合・取り消し・保留・案内・翻訳・文書 |
| a32a424 | `flow-scenarios` の注文の作り方を直す（合計を先に保存） |
| 96a8430 | R1 の修正 |
| 1c5ed93 | R2 の修正 |
| 666c25f | G2 の修正 |
| fb794f9・7915a38・e2f37ce・19d0d4b | 記録 |

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Medium 4・Low 5 | 4 | 5 |
| R2 | Medium 1・Low 1 | 1 | 1 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | — | — | 収束（fb794f9 に対して。後の 666c25f は見ていない） |
| G1 | Copilot | 1（本文） | 0（確認で対応） | 0 | 未収束 |
| G2 | Copilot | 1 | 1 | 0 | 未収束 |
| G3 | Copilot | 1（誤検知） | 0 | 1 | 上限。その後の自動レビューは「No open issues」 |

### 修正・対応した指摘
| ID | bot | 重大度 | 内容 | 対応 | スレッド |
|---|---|---|---|---|---|
| G1-1 | Copilot | Medium | 保留と取り消しの失敗を、本物の PAY.JP で確かめていない | テストモードで 11 件を決済して確認。コードの変更なし | なし（本文） |
| G2-1 | Copilot | Medium（Copilot: Medium） | 合計を変えたときに決済が終わっていると、残ったポーリングが注文を失敗にする | 666c25f | https://github.com/shinobiashi/payjp-for-wc/pull/118#discussion_r5121270724 |

### 修正しなかった指摘
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G3-1 | Copilot | 誤検知（Copilot: High） | `get_base_data()` は保存済みの値を返す。ソースと実際の保存（HPOS 有効・無効）で確認 | https://github.com/shinobiashi/payjp-for-wc/pull/118#discussion_r5121306906 （返信の後、Copilot が自分で解決済みにした） |
| G3-2 | Copilot | コードへの指摘なし | 人の確認が要る、という見出し文だけ | なし（本文） |

## 品質ゲート
- CI: green（19d0d4b）https://github.com/shinobiashi/payjp-for-wc/actions/runs/53267191257
- 品質チェック（666c25f）: PHPUnit 1017 件・PHPCS・PHPStan が green。`lint:js`・`lint:css` は 1c5ed93 で green（以後 `src/` の変更なし）。`flow-scenarios` 21 場面 × HPOS 有効・無効は結果が同じ
- 画面（cc2e241。以後、画面に出る部分の変更なし）: 古い支払い画面の案内と、そこから新しい合計で支払いを始める流れを、日本語の表示で PC・スマートフォンの幅で確認
- PAY.JP のテストモード（fb794f9）: 保留・再配信・返金・払い直し・オーソリを確認（`G1.md` の表）
- 666c25f の見直し: ポーリングが始まるのは支払い画面から戻ったときだけで、client secret だけを消すのは今回の処理だけ。本当に失敗した支払いが「支払い待ち」のまま残る経路は無い

## 確かめていないこと
- PAY.JP からの Webhook の配信そのもの（取得したデータをローカルの REST に流して確認した）
- 666c25f の修正の、テストモードでの動き（PHPUnit だけ）
- 2 つの処理が同時に走る場面の実際の動き（モックだけ）

## 次にできること（人間の判断）
- マージ（GitHub 上で）→ マージ後は `/post-merge`
- backlog の起票: `/backlog-issue`（P1、R1-L1〜L5、R2-L1）
