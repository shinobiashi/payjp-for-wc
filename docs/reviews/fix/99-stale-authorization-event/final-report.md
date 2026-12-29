# dev-cycle 最終報告: fix/99-stale-authorization-event
## 開発内容
- #99 古いオーソリ通知で、返金・取り消し済みの注文を `processing` にしない / PR #101 https://github.com/shinobiashi/payjp-for-wc/pull/101
- 注文を進める前にフローを API で取り直し、`requires_capture` のときだけ進める。注文も読み直し、今使っているフローでなければ触れない。読めないときは 503 で PAY.JP に再送させる
- コミット（コード）: b124d74 本体 / a8b75c6 R1-L1・R1-L3 / 655bb4b G1-1。ほかは文書
- 設計ドキュメントからの逸脱: なし

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1（APPROVE） | Low 5、範囲外 3 | 4（残る 1 は CLAUDE.md。post-merge で） | 3 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束（459e1fc を見た。G1-1 の修正は見ていない） |
| G1 | Copilot | 1 | 1 | 0 | 未収束 |
| G2 | Copilot | 0 | 0 | 0 | 収束 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-1 | Copilot | Medium | 新しいフローを始めた注文が、古いフローの再配信で `processing` になる | 655bb4b | https://github.com/shinobiashi/payjp-for-wc/pull/101#discussion_r5084025178 |

### 修正しなかった指摘
bot の指摘はなし。review-loop から backlog に送ったもの: R1-X1・R1-X2・R1-X3（Low、どれも #99 の前から）

## 品質ゲート
- CI: 38e2508 で green（PHPCS・PHPStan・JS / CSS lint。PHPUnit は CI に無い）
- 655bb4b のコードで PHPUnit 571 件、PHPCS・PHPStan 0 件。ミューテーション 24 件のうち 23 件を検出（残る 1 件は `is_string()` を外すもので、応答は同じ 503）
- 手動セルフレビュー（`docs/review-checklist.md` の 10 項目）: 655bb4b の `includes/` の差分で違反なし
- wp-env（WC 11.4.1）とテストモードの実際のオーソリ・イベントで、main と 655bb4b のコードを比較（PR 本文の表）
- 見た目: 対象外（画面に出る文言の変更なし）
- 未確認: PayPay の実際の決済、PAY.JP のサーバーからの実際の配信と再送、問い合わせの間に注文が変わる場合（単体テストだけ）

## 次にできること（人間の判断）
- 承認された計画に無かった動き: 新しいフローを始めた注文に、まだ有効な古いフローのオーソリの通知が届いたときも、デバッグログだけで無視する。
  古いオーソリの枠は期限まで残り、店には知らされない（main では注文が `processing` になり、売上確定は新しいフローに送られていた）。注文メモで知らせるかは要判断
- マージ → `/post-merge`（CLAUDE.md 決定 5 の経路一覧に、オーソリの Webhook を足す）
- backlog の R1-X1〜X3 の起票: `/backlog-issue`
