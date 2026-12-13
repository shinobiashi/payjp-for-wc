# dev-cycle 状態: docs/44-external-services-timing
- CI: あり
- 記録: docs/reviews/docs/44-external-services-timing/
- タスク: issue #44 readme の External Services に、PAY.JP API のすべての呼び出しと payments.js を読み込むすべてのページを書く
- 開始: 2026-12-13
- モード: auto-commit（Step 7 の確認ゲートを飛ばす）
- PR: 未作成
- 現在のステップ: 4（push・PR 作成）
- Copilot: 依頼 0 回
- Codex: 依頼 0 回（自動レビューしないリポジトリなので --request-codex を使う）

## ログ
| 日時(JST) | ステップ | 内容 |
|---|---|---|
| 2026-12-13 | 1 | 計画承認（要判断事項は推奨どおり: 文面は計画の案、payments.js の説明文の「on the checkout page」も消す、注文完了ページを含める） |
| 2026-12-13 | 2 | 実装コミット 1 件（0042a6f）。PO の msgid 97 件がすべて readme と一致、`msgfmt --check` OK。wp-env で payments.js の読み込みを確認（チェックアウト・注文完了・支払い方法を追加: あり / カート: なし。order-pay はコードで確認） |
| 2026-12-13 | 3 | review-loop R1: Medium 2 件を修正（5895ff7: マイアカウントの呼び出しはページを開いた時点から / 訳の画面名を WC の表示「決済方法を追加」に）。範囲外 2 件・Low 2 件を backlog へ（R1-X1「Data sent」のメールアドレス送信の場面は 1.0.2 前に要判断）。R2 で APPROVE（新規 Medium 1 件 R2-1 を 8ffea73 で修正） |
