# dev-cycle 最終報告: fix/98-zero-yen-refund
## 開発内容
- #98 ¥0 の返金が PAY.JP で全額返金になる / PR #100 https://github.com/shinobiashi/payjp-for-wc/pull/100
- 全額返金を表すのは `null` だけにし、円に丸めて 1 円に満たない金額は PAY.JP に何も送らずにエラーで断る（カード・PayPay 共通）
- コミット: 3b04f53 本体 / 219ef96 文書の訂正と R1 の記録 / 1a11eb8 G1-1（テスト名）。ほかは記録
- 設計ドキュメントからの逸脱: なし（`docs/architecture.md` に #98 の節を追記）

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1（APPROVE） | Low 4 | 4（文書とテストのコメント） | 0 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 1 | 0 | 未収束 |
| G2 | Copilot | 0 | 0 | 0 | 収束 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-1 | Copilot | Low | テスト名から、丸めて ¥1 になる金額も試すことが分からない | 1a11eb8 | https://github.com/shinobiashi/payjp-for-wc/pull/100#discussion_r5083231377 |

### 修正しなかった指摘
なし

## 品質ゲート
- CI: db3a21e で green（PHPCS・PHPStan・JS / CSS lint。PHPUnit は CI に無い）
- 1a11eb8 で PHPUnit 545 件、PHPCS・PHPStan 0 件。ミューテーション 9 件すべて検出（3b04f53）
- wp-env（WC 11.4.1）とテストモードの実際の決済で、main（563c123）と 3b04f53 を比較（PR 本文の表）。プラグインのコードの最後の変更は 3b04f53
- 注文画面（3b04f53、Playwright）: エラーのダイアログの文が日本語・英語とも一致、PAY.JP の返金 0 件、手動の返金は在庫だけ戻る。返金画面の既存の E2E は無い
- 未確認: PayPay の実際の返金、main での注文画面の操作

## 次にできること（人間の判断）
- マージ → `/post-merge`
- 1.0.5 の changelog に書くこと: 0 円の返金と、REST API で金額を省略した返金が全額返金になっていたこと。在庫だけを戻す REST の連携は `api_refund: false` が要ること
