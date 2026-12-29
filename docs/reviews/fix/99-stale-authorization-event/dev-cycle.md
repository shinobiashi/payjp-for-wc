# dev-cycle 状態: fix/99-stale-authorization-event
- CI: あり（GitHub Actions）
- 記録: docs/reviews/fix/99-stale-authorization-event/
- タスク: #99 古いオーソリ通知で、返金・取り消し済みの注文を processing にしない（1.0.5）。`auto-commit`
- 開始: 2026-12-29
- PR: #101 https://github.com/shinobiashi/payjp-for-wc/pull/101
- 現在のステップ: 完了（マージ待ち）
- Copilot: 依頼 2 回 / 収束（G2 で指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で指摘なし）

## 計画の要点（2026-12-29 承認）
- `pending`・`on-hold` の注文だけ、フローを API で取り直す。`requires_capture` なら進め、`succeeded`・`canceled` は何もせず 200、それ以外と読めないときは 503（PAY.JP が 3 分間隔で最大 3 回再送する）
- 問い合わせの後に `reload_order()` で読み直し、状態が変わっていれば `alert_capturable_after_final()` に渡す
- カードの保存には、取り直したフローを渡す
- 古い通知を無視したときはデバッグログだけ（注文メモは残さない）

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-29 | 1 | 計画承認 |
| 2026-12-29 | 2 | 実装 b124d74。PHPUnit 567 件、PHPCS・PHPStan green。ミューテーション 16 件のうち 15 件を検出（残る 1 件は `is_string()` を外すもので、動作は変わらない） |
| 2026-12-29 | 2 | wp-env（WC 11.4.1）とテストモードの実際のオーソリ・イベントで main と b124d74 を比較。返金・返金での取り消し・キャンセルでの取り消しの後の再配信で、main は `processing`、修正後は `pending`。有効なオーソリと返金後の新しいフローはどちらも `processing`。通信エラー（模擬）では修正後だけ 503 で `pending`、再配信で `processing`。検証の注文は削除、オーソリは取り消し・返金済み |
| 2026-12-29 | 2 | 見た目の確認は対象外（画面に出る文言の変更なし） |
| 2026-12-29 | 3 | review-loop: R1 で APPROVE。Low 5 件のうち 4 件を修正（a8b75c6 と文書）、1 件（CLAUDE.md）は post-merge。範囲外 3 件は backlog |
| 2026-12-29 | 3 | a8b75c6 で PHPUnit 569 件、PHPCS・PHPStan green。wp-env と実際のオーソリの確認をやり直し、結果は b124d74 と同じ |
| 2026-12-29 | 4 | push（459e1fc、T=2026-12-29T09:16:02Z）、PR #101 作成 |
| 2026-12-29 | 7 | G1: Copilot 1 件（Medium）を修正（655bb4b）、Codex は指摘なし。PHPUnit 571 件、PHPCS・PHPStan green。実際のオーソリの確認をやり直し、古いフローの場面も足した |
| 2026-12-29 | 7 | G2: Copilot は指摘なし。両 bot とも収束 |
| 2026-12-29 | 8 | 最終報告 |
| 2026-12-29 | 8 | 完了前の見直し: フロー ID を保存する経路の確認、セルフレビュー 10 項目、ミューテーションの件数の訂正 |
