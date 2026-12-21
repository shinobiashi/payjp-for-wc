# dev-cycle 最終報告: fix/63-renewal-retry-overlap

## 開発内容
- タスク: #63 自動リトライと管理者の「Retry Renewal Payment」が重なっても、次のリトライを予約する（v1.0.3。#62 の G1 で入った後退の修正）
- PR: #64 https://github.com/shinobiashi/payjp-for-wc/pull/64（マイルストーン v1.0.3）
- 承認された計画: 読み直した注文が `failed` で、フックに渡されたコピーは `failed` でないとき（課金の間に別の呼び出しが失敗にした）は、状態が変わらず WCS が失敗を受け取らない。そこで `WC_Subscription::payment_failed_for_related_order( 'on-hold', 読み直した注文 )` で直接渡す。409 の経路は今回直さない（backlog fix/63 計画-1）
- コミット:
  - 5c8e9d9 fix: keep the retry chain going when an admin retry overlaps an automatic retry (#63)
  - 19391b0 docs: describe how a failure reaches WooCommerce Subscriptions after an overlap (#63)
  - fb126f0 fix: catch the exception WooCommerce Subscriptions throws while recording a failure (#63)（R1-M1）
  - efc1371・c57dbb5 docs: review-loop R1・R2 の記録
  - 4b20444・f78d2ed docs: ゲート G1・G2 の記録（このあと G3 と最終報告の記録）
- 設計ドキュメントからの逸脱: なし。`docs/architecture.md` #57 の節の書き直しと CLAUDE.md 決定 14 への追記は計画で合意したもの

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Critical/High 0、Medium 1、Low 4、対象外 1 | 1（R1-M1: WCS の例外を捕まえる） | 5 |
| R2 | R1-M1 解消、新規 Critical/High/Medium 0、Low 2 → APPROVE | 0 | 2 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1（本文） | 0 | 1（G1-1） | 未収束 |
| G2 | Copilot | 1（本文） | 0（(b) は wp-env で確認） | (a) は G1-1 と同じ | 未収束 |
| G3 | Copilot | 0（既出のみ） | 0 | 0 | 収束 |

### 修正した指摘
ゲートで修正した指摘はなし。G2-1 (b)（例外の経路が実機で未確認）は、コードを変えずに wp-env で確かめた（自動リトライのアクションは `complete`、注文メモとログあり。`G2.md`）

### 修正しなかった指摘（スレッドは無い。PR のサマリコメントと本文に理由を書いた）
| ID | bot | 重大度 | 理由 | 場所 |
|---|---|---|---|---|
| G1-1（G2-1 (a)・G3 も同じ） | Copilot | Low | 直しが効くのは WCS 7.9.0（2025-09-16）以降だけ。古い版とまれな重なりの両方が揃うときだけ起きる。代わりの `payment_failed()` は 7.9.0 で非推奨で、古い WCS で試せない。ユーザー判断で保留。backlog fix/63 G1-1 | https://github.com/shinobiashi/payjp-for-wc/pull/64#pullrequestreview-6438811004 |

## 品質ゲート
- CI: https://github.com/shinobiashi/payjp-for-wc/actions/runs/50787940642 green（f78d2ed）
- 品質チェック: PHPCS 0 件、PHPStan level 5 エラーなし、PHPUnit 312 件 OK
- ミューテーション: 9 件すべて CAUGHT（R2 のサブエージェントの 3 件も CAUGHT）
- wp-env: 管理者が先の重なりで連鎖が続く（#63 の再現の逆）、自動リトライが先は変わらない、例外の経路はアクションが `complete`
- 見た目: 対象外（表示に関わらない変更）

## 次にできること（人間の判断）
- G1-1（WCS 7.9.0 未満の代わりの処理）を直すなら `/dev-cycle fix G1-1`
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`。その後 1.0.3 のリリース準備（タグの push は指示があったときだけ）
- WooCommerce.com サポート（WCS の重なりの報告）の返事がメールで届いたら、#63 と照らす
