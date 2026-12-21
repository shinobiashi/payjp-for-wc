# dev-cycle 最終報告: fix/57-renewal-idempotency-key

## 開発内容
- タスク: issue #57 定期購入の更新課金に Idempotency-Key を付ける
- PR: #62 https://github.com/shinobiashi/payjp-for-wc/pull/62（マージは人間が行う）
- 承認された計画の要約:
  - WCS 9.4.1 の呼び出し元（定期の更新・自動リトライ・管理者の Retry）はロックせず、同じ更新注文に重なりうる
  - キー `payjp-for-wc-renewal-<注文>-<世代>-<金額>-<pm>`。世代 `_payjp_renewal_attempt` は課金が終わった後に進める
  - 同じキーで受け取った同じ成功のフローを、#56 の分岐が返金しないようにする
  - 409 はメモだけ
  - `Payjp_API` の例外コードに HTTP ステータスを入れる
- コミット（コード）:
  - 7011102 fix: send an Idempotency-Key with the subscription renewal charge (#57)
  - 491eba3 fix: move the renewal attempt on when PAY.JP does not answer either (#57)
  - 8784bed fix: record a failed renewal charge on the order read again (#57)
- コミット（翻訳・文書）:
  - 2e45e22 chore(i18n): add the #57 renewal order notes to the translations
  - 7c5f3af・c1a7b01・3041bf3 docs（architecture.md #57 節、CLAUDE.md 決定 5・13、backlog）
- ほかは記録用の docs コミット

## 設計ドキュメント・計画からの逸脱
- **答えが無いときも世代を進める（ユーザー判断、2026-12-20）:** 計画では同じキーを残すはずだった。PAY.JP テストモードで、返金したフローにも同じキーで `succeeded` が返ると分かったので変えた。残るリスクは backlog 計画-3（#57 の前と同じ二重課金）
- **失敗を読み直した注文に記録する（G1、計画外）:** 払えない状態ならメモだけ残す。fix/56 R1-X1 の更新の課金の分も、これで一緒に直った
- **要判断として残したもの:** `Payjp_API` の例外コード（型は `RuntimeException` のまま）。PHPUnit では確かめられず、wp-env で手で確かめた（backlog 計画-6）

### マージ前に確認してほしい点（auto-commit で確認ゲートを飛ばした変更）
- **G1 の計画外の振る舞い:** 失敗の課金で読み直した注文がキャンセル・別の決済で確定済みなら、状態を変えずメモだけ残す。あわせて CLAUDE.md 決定 5 に 1 文足した
- **G1 の効果の訂正:** スレッドとサマリに「WCS が次のリトライを予約する」と書いたが誤りだった。訂正を返信済み
  - 管理者の Retry と自動リトライが重なり、自動リトライが 409 を受け取ったときの動き:
    - 修正前: 注文は `pending` のまま、失敗も記録されなかった
    - 修正後: 注文は `failed` になり、失敗が記録される
  - それでもリトライの連鎖は止まる（WCS はリトライのルールを定期の試行の中でしか当てない）。main（キーなし）では自動リトライが自分で失敗してルールが当たっていたので、この重なりに限っては main より後退する
  - **要判断（backlog 最終-1）:** 定期の試行の中の 409 では注文を `failed` にしてルールを当てるか。元のリクエストの課金が後で成功する場合との兼ね合いがある
- **wp-env の端から端までの実測は 7011102（最初の実装）で行った:** 無応答の変更（491eba3）と G1（8784bed）の失敗の経路は、ユニットテストとミューテーションでだけ確かめている

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Critical/High/Medium 0、Low 5 → APPROVE | 0 | 5（R1-L1・L2 は G1 で修正済み） |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Copilot | 2 | 2 | 0 | 未収束 |
| G1 | Codex | 2 | 2 | 0 | 未収束 |
| G2 | Copilot | 2 | 0 | 2 | 未収束 |
| G2 | Codex | 0 | — | — | 収束 |
| G3 | Copilot | 1 | 0 | 1 | 上限 |

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| G1-1 | Copilot | Medium | 失敗の分岐が課金の前のコピーで世代を進め、値が戻りうる | 8784bed | https://github.com/shinobiashi/payjp-for-wc/pull/62#discussion_r4990575201 |
| G1-2 | Copilot | Medium | 課金の前のコピー（`failed`）で失敗を記録し、保存された `pending` が失敗にならない（WCS がリトライしない） | 8784bed | https://github.com/shinobiashi/payjp-for-wc/pull/62#discussion_r4990575239 |
| G1-3 | Codex | Medium | G1-2 と同じ | 8784bed | https://github.com/shinobiashi/payjp-for-wc/pull/62#discussion_r4990576072 |
| G1-4 | Codex | Medium | G1-1 と同じ | 8784bed | https://github.com/shinobiashi/payjp-for-wc/pull/62#discussion_r4990576081 |

### 修正しなかった指摘（PR 上で未解決のまま残してある）
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G2-1 | Copilot | Low | 誤検知。世代はフックの前に読み込まれた注文のメタから読むので、行の位置で値は変わらない。直前に読み直すと悪くなる | https://github.com/shinobiashi/payjp-for-wc/pull/62#discussion_r4990631009 |
| G2-2 | Copilot | Low | 読み直しと保存の間に PAY.JP へのリクエストは無い。CAS は HPOS API のみの規則に反する。backlog に記録 | https://github.com/shinobiashi/payjp-for-wc/pull/62#discussion_r4990631021 |
| G3-1 | Copilot | Low | 誤検知。`pm_id` はストアごとに作られる。複製では WCS が自動更新をしない。名前空間を足すと複製で 2 回課金する | https://github.com/shinobiashi/payjp-for-wc/pull/62#discussion_r4990662446 |

## 品質ゲート
- **CI:** https://github.com/shinobiashi/payjp-for-wc/actions/runs/50559505316 green（e22d2ae）
- **品質チェック:** green
  - PHPUnit 305 件
  - PHPCS 0
  - PHPStan level 5 エラーなし
- **ミューテーション:**
  - 実装: 7 種
  - 無応答の変更: 4 種
  - G1: 4 種
  - すべて CAUGHT
- **PAY.JP テストモード・wp-env の実測:** PR 本文の「テスト内容」
- **見た目:** 対象外（表示に関わらない）

## 次にできること（人間の判断）
- 保留分の修正: `/dev-cycle fix G2-2` など（G2-1・G3-1 は誤検知と判断）
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- リリースは 1.0.3 の予定（タグの push はユーザーの指示があるまで行わない）
- ローカルの `.wp-env.override.json` は、WC 11.3.2 の展開先をこのセッションの scratchpad に向けている。scratchpad が消えると、wp-env の WooCommerce がまた読めなくなる（`docs/testing.md` の手順で取り直す）
