# dev-cycle 最終報告: fix/114-replaced-flow-overlap
## 開発内容
- #114 支払いのやり直しと前の決済の確定が重なると、正しい入金を返金する問題を直す / PR #115 https://github.com/shinobiashi/payjp-for-wc/pull/115（マイルストーン 1.0.6）
- 返金の前: どの決済で支払われたか分からなければ 2 秒待って読み直し、それでも分からなければ返金せず店に知らせる（HPOS 無効だけ）
- 取り消したオーソリで進んだ注文: 取り消した側と進めた側の両方で確かめ、注文メモとメールで 1 回知らせる。注文の状態は変えない
- 戻り URL: 入金を残した注文では、払い直しを求めず注文完了ページへ送る
- コミット（コード）: 96e5d59 本体 / 55c0e93 R1 / 5b2cfee テスト / ef4a443 G1。ほかは文書
- 設計ドキュメントからの逸脱: #78 の「後から成功したら全額返金する」に「分からなければ返金せず知らせる」を足した。ほかの取引 ID が残るときは、PAY.JP の注文なら知らせ、ほかの決済なら返金する（2027-01-01 にユーザーが決定）。文書も直した

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1（APPROVE） | Medium 4、Low 3、範囲外 1 | 5（Medium 4・Low 1） | 3 |
| R2（APPROVE） | Low 4 | 0 | 4 |

計画の時点で分かっていた制限 3 件（P-1〜P-3）も backlog にある。

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束（2b28d47 を見た。G1 の修正 ef4a443 は見ていない） |
| G1 | Copilot | 4 | 2 | 2 | 未収束 |
| G2 | Copilot | 1（本文のみ） | 0 | 1 | 未収束 |
| G3 | Copilot | 1（本文のみ） | 0 | 1 | 上限 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-2 | Copilot | Medium | 状態の無い応答を「取り消されていない」と扱い、Webhook が再送されない | ef4a443 | https://github.com/shinobiashi/payjp-for-wc/pull/115#discussion_r5116948920 |
| G1-3 | Copilot | Low（Copilot: Medium） | 先に出した別の通知が「発送しないで」を隠す | ef4a443 | https://github.com/shinobiashi/payjp-for-wc/pull/115#discussion_r5116948954 |

### 修正しなかった指摘
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G1-1 | Copilot | Low（Copilot: Medium） | 戻り URL とポーリングは、直後の確認に失敗してもやり直さない。重なりと読み取りの失敗の両方が要る。backlog | https://github.com/shinobiashi/payjp-for-wc/pull/115#discussion_r5116948864（Copilot が自分で解決済みにした） |
| G1-4 | Copilot | Low（Copilot: Medium） | 切り替えで取引 ID が消えた注文は、再配信で確認されない。G1-1 と同じ仕組みで直す。backlog | https://github.com/shinobiashi/payjp-for-wc/pull/115#discussion_r5116949015（同上） |
| G2-1 | Copilot | Low | 確認の範囲についての指摘で、コードの欠陥ではない。確かめた範囲を PR に書いた | 本文だけ: https://github.com/shinobiashi/payjp-for-wc/pull/115#pullrequestreview-6583892886 |
| G3-1 | Copilot | Low | 決済を残した後に注文を読めないと、払い直しを求める。読み取りの失敗が要り、再支払いは別のガードが断る。backlog | 本文だけ: https://github.com/shinobiashi/payjp-for-wc/pull/115#pullrequestreview-6583966990 |

## 品質ゲート
- CI: f99b9f1 で green（PHPCS・PHPStan・JS / CSS lint。PHPUnit は CI に無い）
- ef4a443 のコードで PHPUnit 874 件、PHPCS・PHPStan 0 件。足した判定 22 か所は、1 つずつ壊すとどれもテストが落ちる（19 か所は R2、3 か所は G1 で確認）
- wp-env（WC 11.4.1。PAY.JP への送信は差し替え、2 つのプロセスを重ねる）: 8 通りを 74e890d（コードは ef4a443 と同じ）で測り、どれも返金なし・管理者への通知 1 通
- 見た目: 対象外（CSS・JS・画面の変更なし）。足した注文メモとメールの件名が日本語で出ることは wp-env で確認
- 未確認: 実際の PAY.JP につないだ状態での重なり

## 次にできること（人間の判断）
- マージ → `/post-merge`
- backlog の起票（`/backlog-issue`）: #114 から出た行はどれも Low 相当か、受け入れ済みの制限
