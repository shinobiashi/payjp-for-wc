# dev-cycle 状態: fix/63-renewal-retry-overlap
- CI: あり（GitHub Actions）
- 記録: docs/reviews/fix/63-renewal-retry-overlap/
- タスク: #63 自動リトライと管理者の Retry が重なっても、次のリトライを予約する（v1.0.3）
- 開始: 2026-12-21
- PR: #64 https://github.com/shinobiashi/payjp-for-wc/pull/64
- 現在のステップ: 完了（最終報告済み。マージ待ち）
- Copilot: 依頼 3 回 / 収束（G3 は既出の指摘だけ）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## 計画の要点（2026-12-21 承認）
- `fail_charge()`: 読み直した注文が `failed` で、フックのコピーが `failed` でないときは、メモを残し、最後の更新注文であるサブスクリプションに `payment_failed_for_related_order( 'on-hold', 読み直した注文 )` で失敗を渡す（WCS 7.9.0 未満はメモだけ）
- 409 は今回直さない（#63 の該当行を書き直し、backlog に残す）
- 誤った前提の文書（DocBlock・architecture.md・backlog）を直し、CLAUDE.md 決定 14 に短く足す
- wp-env で試験 1・2 をやり直す（402 のモック）

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-21 | 1 | 計画承認（409 は今回直さず backlog） |
| 2026-12-21 | 2 | ブランチ作成 |
| 2026-12-21 | 2 | `fail_charge()` に分岐（`record_failed_renewal()`）、テスト 7 件、スタブ。phpcs 0・phpstan 0・phpunit 311 件 green。ミューテーション 7/7 CAUGHT |
| 2026-12-21 | 2 | wp-env（WC 11.3.2・WCS 9.4.1・402 のモック）: 試験 1 は前と同じ。試験 2 は注文 pending・サブスクリプション on-hold（payment_retry あり）・リトライ 13 failed・リトライ 14 だけ pending。メモは Pending→Failed（管理者）→ 状態の変化の無い拒否（この分岐）→ ルールで Failed→Pending の順。次のリトライも決済フックを呼んだ。テストデータ・mu-plugin・オプションは元に戻した |
| 2026-12-21 | 2 | 文書: architecture.md #57 節、backlog（最終-1 の行・fix/63 計画-1）、CLAUDE.md 決定 14、issue #63 の Direction |
| 2026-12-21 | 3 | review-loop R1: Medium 1 件（WCS の例外を捕まえていない）を修正、翻訳を更新。Low 4 件・対象外 1 件は backlog |
| 2026-12-21 | 3 | review-loop R2: APPROVE（R1-M1 解消。新規 Critical/High/Medium なし。Low 2 件は backlog） |
| 2026-12-21 | 4 | 初回 push（c57dbb5、T=2026-12-21T10:46:27Z）、PR #64 作成（マイルストーン v1.0.3） |
| 2026-12-21 | 7 | G1: CI green の後に依頼。Codex 0 件（収束）、Copilot 本文 1 件（G1-1 WCS 7.9.0 未満）→ ユーザー判断で保留。修正なし |
| 2026-12-21 | 7 | G2: Copilot 本文 1 件（G2-1: (a) G1-1 と同じ、(b) 例外の経路が実機で未確認 → wp-env で確認、アクション complete・メモ・ログ）。修正なし |
| 2026-12-21 | 7 | G3: Copilot 本文は G1-1 と同じ点だけ（新規 0、収束）。修正なし |
| 2026-12-21 | 8 | 最終報告（final-report.md）。マージは人間が行う |
